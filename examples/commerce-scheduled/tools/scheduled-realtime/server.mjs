import {createServer} from 'node:http';
import {chmodSync, existsSync, realpathSync} from 'node:fs';
import {WebSocketServer, WebSocket} from 'ws';
import {readConfig, readGrant, readPublication, WS_PATH, POST_PATH} from './protocol.mjs';
import {Deadlines} from './deadlines.mjs';

const MAX_PUBLISH = 32768;
const heartbeatMs = 20000;
const anonymous = Symbol('awaiting authentication');
const limits = {maxHeaderSize: 8192, headersTimeout: 5000, requestTimeout: 8000, keepAliveTimeout: 1000};

function listen(server, options) {
  return new Promise((resolve, reject) => {
    server.once('error', reject);
    server.listen(options, () => {
      server.off('error', reject);
      resolve();
    });
  });
}

function stop(server) {
  if (!server?.listening) return;
  return new Promise(resolve => {
    server.close(resolve);
    server.closeAllConnections();
  });
}

function send(client, event) {
  if (client.readyState !== WebSocket.OPEN) return;
  if (client.bufferedAmount > 65536) return client.terminate();
  client.send(JSON.stringify(event));
}

function deny(socket) {
  socket.end('HTTP/1.1 403 Forbidden\r\nConnection: close\r\nContent-Length: 0\r\n\r\n');
}

export async function start(config = readConfig()) {
  const {port, secret, origins, remote, publisher, state} = config;
  const clients = new Map();
  const grants = new Map();
  const sockets = new WebSocketServer({
    noServer: true, clientTracking: false, perMessageDeflate: false, maxPayload: 1536,
  });
  const broadcast = event => {
    for (const [client, identity] of clients) {
      if (identity === anonymous || identity.scope !== event.scope) continue;
      if (event.type === 'availability') send(client, {type: 'availability', groupId: event.groupId});
      if (event.type === 'account') {
        if (identity.admin) send(client, {type: 'admin'});
        else if (identity.userId === event.userId) send(client, {type: 'account'});
      }
    }
  };

  let deadlines, simulation;
  const simulationFile = state + '.simulation.json';
  // An incomplete rollout or rollback must leave the new scope unavailable,
  // never forward it through a legacy broadcaster or timer implementation.
  const supportsSimulation = Deadlines.supportsSimulation === true;
  // Live continues to use its original file, including on rollback. No need
  // to create a second file on installations that never run a simulation.
  function timers(scope) {
    if (scope === undefined) return deadlines;
    if (scope !== 'simulation') throw Error('Unknown scheduled WS scope');
    return simulation ??= new Deadlines(simulationFile, broadcast, scope);
  }
  async function publish(req, res) {
    const reply = status => res.writeHead(status, {'Cache-Control': 'no-store', Connection: 'close'}).end();
    if (req.url !== POST_PATH || req.method !== 'POST') return reply(404);
    if (!deadlines) return reply(503);
    if (req.headers.origin || !/^[0-9a-f]{64}$/.test(req.headers['x-scheduled-signature'] ?? '')) return reply(403);
    if (req.headers['content-type'] !== 'application/json') return reply(415);
    if (!/^[0-9]+$/.test(req.headers['content-length'] ?? '') || Number(req.headers['content-length']) > MAX_PUBLISH) {
      return reply(413);
    }
    const chunks = [];
    let length = 0;
    try {
      for await (const chunk of req) {
        length += chunk.length;
        if (length > MAX_PUBLISH) return reply(413);
        chunks.push(chunk);
      }
    } catch { return reply(400); }
    const event = readPublication(Buffer.concat(chunks), req.headers['x-scheduled-signature'], secret, supportsSimulation);
    if (!event) return reply(403);
    try {
      if (!timers(event.scope).accept(event)) return reply(409);
    } catch {
      console.error('Scheduled WS cannot persist publication');
      return reply(503);
    }
    broadcast(event);
    if (event.scope === 'simulation') res.setHeader('X-Scheduled-Scope', 'simulation');
    return reply(204);
  }

  const web = createServer(limits, (req, res) => {
    if (req.method === 'GET' && req.url === '/scheduled/health') {
      return res.writeHead(deadlines ? 204 : 503, {'Cache-Control': 'no-store'}).end();
    }
    if (remote) return publish(req, res);
    res.writeHead(404).end();
  });
  const internal = publisher ? createServer(limits, publish) : null;

  web.on('upgrade', (req, socket, head) => {
    socket.on('error', () => socket.destroy());
    if (!deadlines || !origins.has(req.headers.origin) || req.url !== WS_PATH
        || req.method !== 'GET' || req.headers['sec-websocket-protocol'] || clients.size >= 5000) {
      return deny(socket);
    }
    sockets.handleUpgrade(req, socket, head, client => {
      let alive = true;
      let timer = setTimeout(() => client.terminate(), 5000);
      clients.set(client, anonymous);
      client.on('error', () => client.terminate());
      client.on('close', () => {
        clearTimeout(timer);
        clients.delete(client);
      });
      client.on('pong', () => { alive = true; });
      client.checkLiveness = () => {
        if (!alive) return client.terminate();
        alive = false;
        client.ping();
      };
      client.on('message', (message, binary) => {
        if (binary || clients.get(client) !== anonymous) return client.close(1008);
        const identity = readGrant(message, secret, grants, supportsSimulation);
        if (!identity) return client.close(1008);
        try { timers(identity.scope); } catch { return client.close(1011); }
        clearTimeout(timer);
        // Renew via a new server-side grant, never a browser-selected role.
        timer = setTimeout(() => client.close(4001), 15 * 60 * 1000);
        clients.set(client, identity);
        send(client, {type: 'sync'});
      });
    });
  });

  // Acquire the listeners before writing state. A second process may not own
  // the same port or overwrite the snapshot of the active instance.
  try {
    await listen(web, {host: '127.0.0.1', port});
    if (internal) {
      await listen(internal, publisher);
      if (publisher.path) chmodSync(publisher.path, 0o600);
    }
    deadlines = new Deadlines(state, broadcast);
    if (supportsSimulation && existsSync(simulationFile)) {
      try { timers('simulation'); }
      catch { console.error('Scheduled WS simulation state unavailable'); }
    }
  } catch (error) {
    await Promise.all([stop(internal), stop(web)]);
    sockets.close();
    throw error;
  }

  const heartbeat = setInterval(() => {
    const now = Math.floor(Date.now() / 1000);
    for (const [key, until] of grants) if (until <= now) grants.delete(key);
    for (const [client, identity] of clients) {
      if (identity === anonymous || client.readyState !== WebSocket.OPEN) continue;
      client.checkLiveness();
      send(client, {type: 'heartbeat'});
    }
  }, heartbeatMs);
  heartbeat.unref();

  return {
    async close() {
      clearInterval(heartbeat);
      deadlines.close();
      simulation?.close();
      for (const client of clients.keys()) client.terminate();
      sockets.close();
      await Promise.all([stop(internal), stop(web)]);
    },
  };
}

// The managed process may launch from a symlink (/releases/current).
// Resolve both names, without executing the service when imported by tests.
function isMain() {
  if (!process.argv[1]) return false;
  try { return realpathSync(process.argv[1]) === realpathSync(new URL(import.meta.url)); }
  catch { return false; }
}

if (isMain()) {
  try {
    process.umask(0o077);
    const service = await start();
    console.log('Scheduled WS listening on loopback');
    const onShutdown = async () => { await service.close(); };
    process.once('SIGINT', onShutdown);
    process.once('SIGTERM', onShutdown);
  } catch (error) {
    console.error('Scheduled WS startup failed. Check config, state, listeners and permissions.', error?.code ?? '');
    process.exitCode = 1;
  }
}
