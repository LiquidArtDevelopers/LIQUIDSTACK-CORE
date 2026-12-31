import test from 'node:test';
import assert from 'node:assert/strict';
import {once} from 'node:events';
import {readFileSync, writeFileSync} from 'node:fs';
import {createServer} from 'node:http';
import {createHmac, randomBytes} from 'node:crypto';
import {setTimeout as delay} from 'node:timers/promises';
import {WebSocket} from 'ws';
import {readConfig, readGrant, readPublication} from './protocol.mjs';
import {fixture} from './test-support.mjs';

const wait = (ws, event) => once(ws, event, {signal: AbortSignal.timeout(6000)});
async function open(f, ticket) {
  const ws = new WebSocket(f.url, {origin: f.origin});
  await wait(ws, 'open');
  const next = wait(ws, 'message');
  ws.send(JSON.stringify(ticket));
  assert.deepEqual(JSON.parse((await next)[0]), {type: 'sync'});
  const received = [];
  ws.on('message', data => received.push(JSON.parse(data)));
  return {ws, received};
}

function publication(f, patch = {}) {
  const body = JSON.stringify({nonce: randomBytes(16).toString('hex'), issuedAt: Math.floor(Date.now()/1000), type: 'health', ...patch});
  const signature = createHmac('sha256', f.env.SCHEDULED_WS_SECRET).update('scheduled-v1:publish:' + body).digest('hex');
  return {body, method: 'POST', headers: {'Content-Type': 'application/json', 'X-Scheduled-Signature': signature}};
}

test('strong config, no implicit public publisher, same-host HTTPS only', async t => {
  const f = await fixture();
  t.after(() => f.dispose());
  for (const patch of [
    {SCHEDULED_WS_SECRET: ''}, {SCHEDULED_WS_ORIGINS: '*'},
    {SCHEDULED_WS_ORIGINS: 'http://example.test'}, {SCHEDULED_WS_PUBLISH: 'http://example.test:3100'},
    {SCHEDULED_WS_URL: 'ws://api.example.test/scheduled/ws'}, {SCHEDULED_WS_REMOTE_PUBLISH: '1'},
    {SCHEDULED_WS_PUBLISH: 'https://other.example.test', SCHEDULED_WS_REMOTE_PUBLISH: '1',
      SCHEDULED_WS_URL: 'wss://api.example.test/scheduled/ws'},
  ]) assert.throws(() => readConfig({...f.env, ...patch}));
  assert.equal(readConfig({...f.env, SCHEDULED_WS_PUBLISH: 'https://api.example.test', SCHEDULED_WS_REMOTE_PUBLISH: '1',
    SCHEDULED_WS_URL: 'wss://api.example.test/scheduled/ws'}).publisher, null);
  await f.start();
  assert.equal((await fetch(f.publicEndpoint + '/scheduled/health')).status, 204);
  assert.equal((await fetch(f.publicEndpoint + '/scheduled/publish', publication(f))).status, 404);
  assert.equal((await fetch(f.publicEndpoint + '/scheduled/ws')).status, 404);
  assert.equal(await f.call('healthy'), true, 'Needs PHP with ext-curl, use SCHEDULED_QA_PHP');
});

test('direct publication requires signed, fresh, typed events, replay protection survives restart', async t => {
  const f = await fixture();
  t.after(() => f.dispose());
  await f.start({remote: true, publisher: null});
  const post = async opts => (await fetch(f.publicEndpoint + '/scheduled/publish', opts)).status;
  const good = publication(f);
  assert.equal(await post({...good, body: good.body + ' '}), 403);
  assert.equal(await post(publication(f, {issuedAt: Math.floor(Date.now()/1000)-61})), 403);
  assert.equal(await post(publication(f, {type: 'availability', groupId: -1})), 403);
  assert.equal(await post(publication(f, {type: 'unknown'})), 403);
  assert.equal(await post({...good, headers: {...good.headers, Origin: f.origin}}), 403);
  assert.equal(await post(good), 204);
  assert.equal(await post(good), 409);
  await f.stop();
  await f.start({remote: true, publisher: null});
  assert.equal(await post(good), 409);
});

test('deny off-site handshakes, URL tickets, reused credentials and client commands', async t => {
  const f = await fixture();
  t.after(() => f.dispose());
  await f.start();
  for (const [url, origin] of [[f.url, 'https://other.example.test'], [f.url + '?token=forbidden', f.origin]]) {
    const invalid = new WebSocket(url, {origin});
    assert.match((await wait(invalid,'error'))[0].message, /403/);
  }
  const ticket = await f.call('client', 17);
  const {ws} = await open(f, ticket);
  for (const token of ['malformed', ticket.token]) {
    const invalid = new WebSocket(f.url, {origin:f.origin});
    await wait(invalid, 'open');
    const closed = wait(invalid, 'close');
    invalid.send(JSON.stringify({token}));
    assert.equal((await closed)[0], 1008);
  }
  const closed = wait(ws, 'close');
  ws.send(JSON.stringify({type: 'account', userId: 11}));
  assert.equal((await closed)[0], 1008);
});

test('public availability, targeted invalidations, restored and reordered deadlines expire once', async t => {
  const f = await fixture();
  t.after(() => f.dispose());
  await f.start();
  const issued = () => Math.floor(Date.now()/1000);
  const clients = await Promise.all([[null, false], [1,false], [2,false], [null,true]].map(async args =>
    open(f, await f.call('client', ...args))));
  const [publicClient, user, other, admin] = clients;
  assert.equal(await f.call('notify', 1), true);
  assert.equal(await f.call('publish', 42), true);
  await delay(50);
  const change = {type: 'availability', groupId: 42};
  assert.deepEqual(publicClient.received, [change]);
  assert.deepEqual(other.received, [change]);
  assert.deepEqual(user.received, [{type: 'account'}, change]);
  assert.deepEqual(admin.received, [{type: 'admin'}, change]);
  const end = issued() + 3;
  assert.equal(await f.call('restore', {42:[end,end]}), true);
  assert.equal(await f.call('publish', 42, [end]), true);
  assert.equal(await f.call('publish', 42, []), true);
  await f.stop();
  await f.start();
  const fresh = await open(f, await f.call('client'));
  await wait(fresh.ws, 'message');
  await delay(220);
  assert.ok(issued() >= end);
  assert.deepEqual(fresh.received, [change]);
});

test('only signed simulation envelopes select simulation; scoped replays are independent', () => {
  const key = randomBytes(32).toString('hex');
  const envelope = {issuedAt: Math.floor(Date.now()/1000), nonce: randomBytes(16).toString('hex')};
  const hmac = (purpose, value) => createHmac('sha256', key).update('scheduled-v1:' + purpose + ':' + value).digest('hex');
  const seen = new Map();
  const grant = (prefix, patch, scoped = true) => {
    const data = Buffer.from(JSON.stringify({...envelope, userId: 7, admin: true, ...patch})).toString('base64url');
    return readGrant(JSON.stringify({token:data+'.'+hmac(prefix+'client', data)}), key, seen, scoped);
  };
  const publish = (prefix, patch, scoped = true) => {
    const body = JSON.stringify({...envelope, type:'availability', groupId:1, expiries:[], ...patch});
    return readPublication(body, hmac(prefix+'publish', body), key, scoped);
  };
  for (const [prefix, patch] of [['', {scope:'simulation'}], ['simulation:', {}],
    ['', {scope:null}], ['simulation:', {scope:'live'}], ['simulation:', {scope:'other'}]]) {
    assert.equal(grant(prefix, patch), null);
    assert.equal(publish(prefix, patch), null);
  }
  assert.equal(grant('simulation:', {scope:'simulation'}, false), null);
  assert.equal(publish('simulation:', {scope:'simulation'}, false), null);
  assert.equal(publish('simulation:', {scope:'simulation'}).scope, 'simulation');
  assert.equal(grant('', {}).userId, 7);
  assert.equal(grant('simulation:', {scope:'simulation'}).scope, 'simulation');
  assert.equal(grant('', {}), null);
  assert.equal(grant('simulation:', {scope:'simulation'}), null);
});

test('legacy server cannot accept simulation signatures; bare 204 is insufficient for simulation health', async t => {
  const f = await fixture();
  t.after(() => f.dispose());
  const signatures = [];
  const legacy = createServer(async (req,res) => {
    let data='';
    for await (const chunk of req) data+=chunk;
    const expected=createHmac('sha256',f.env.SCHEDULED_WS_SECRET).update('scheduled-v1:publish:'+data).digest('hex');
    signatures.push([JSON.parse(data).scope, expected===req.headers['x-scheduled-signature']]);
    res.writeHead(204).end();
  });
  legacy.listen(readConfig(f.env).publisher);
  await once(legacy, 'listening');
  t.after(() => legacy.close());
  assert.equal(await f.call('healthy'),true);
  assert.equal(await f.simulation('healthy'),false);
  assert.equal(await f.simulation('publish',1),false);
  assert.deepEqual(signatures,[[undefined,true],['simulation',false],['simulation',false]]);
});

test('one WS service isolates guests, equal account IDs, staff, group IDs and expiries through restart', async t => {
  const f = await fixture();
  t.after(() => f.dispose());
  await f.start();
  assert.ok(await f.call('healthy'));
  assert.ok(await f.simulation('healthy'));
  const clients = call => Promise.all([[null,false],[7,false],[null,true]].map(async args=>open(f,await call('client',...args))));
  const [live, sim] = await Promise.all([clients(f.call), clients(f.simulation)]);
  const event={type:'availability', groupId:42};
  const received = set => set.map(c=>c.received);
  const expected = [[event],[{type:'account'},event],[{type:'admin'},event]];
  assert.ok(await f.simulation('notify',7));
  assert.ok(await f.simulation('publish',42));
  await delay(80);
  assert.deepEqual(received(sim),expected);
  assert.deepEqual(received(live),[[],[],[]]);
  assert.ok(await f.call('notify',7));
  assert.ok(await f.call('publish',42));
  await delay(80);
  assert.deepEqual(received(live),expected);
  assert.deepEqual(received(sim),expected);

  const end=Math.floor(Date.now()/1000)+3;
  assert.ok(await f.call('restore',{42:[end]}));
  assert.ok(await f.simulation('restore',{42:[end+1]}));
  await f.stop();
  const snapshot=suffix=>JSON.parse(readFileSync(f.env.SCHEDULED_WS_STATE+suffix,'utf8'));
  assert.equal(Object.hasOwn(snapshot(''),'scope'),false);
  assert.deepEqual(snapshot('').deadlines,[[42,end]]);
  assert.equal(snapshot('.simulation.json').scope,'simulation');
  assert.deepEqual(snapshot('.simulation.json').deadlines,[[42,end+1]]);
  await f.start();
  const [liveAgain, simAgain]=await Promise.all([f.call,f.simulation].map(async call=>open(f,await call('client'))));
  const notified=wait(simAgain.ws,'message');
  await wait(liveAgain.ws,'message');
  assert.deepEqual(simAgain.received,[]);
  await notified;
  await delay(80);
  assert.deepEqual(liveAgain.received,[event]);
  assert.deepEqual(simAgain.received,[event]);
});

test('a misplaced live snapshot cannot start a simulation or interrupt live traffic', async t => {
  const f=await fixture();
  t.after(()=>f.dispose());
  t.mock.method(console,'error',()=>{});
  writeFileSync(f.env.SCHEDULED_WS_STATE+'.simulation.json',JSON.stringify({version:1, deadlines:[], seen:[]}));
  await f.start();
  assert.ok(await f.call('healthy'));
  assert.equal(await f.simulation('healthy'),false);
  assert.equal(await f.simulation('notify',7),false);
  const live=await open(f,await f.call('client',7));
  assert.ok(await f.call('publish',7));
  await delay(80);
  assert.deepEqual(live.received,[{type:'availability',groupId:7}]);
});
