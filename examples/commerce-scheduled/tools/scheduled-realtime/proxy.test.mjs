// Isolated TLS termination, remote signed POST and upgrade. No live DNS,
// certificate store changes, third-party accounts or test-mode TLS bypass.
import {execFile, spawn} from 'node:child_process';
import {once} from 'node:events';
import {existsSync, readFileSync, symlinkSync, unlinkSync, writeFileSync} from 'node:fs';
import {request} from 'node:http';
import {createServer} from 'node:https';
import {connect} from 'node:net';
import {dirname, join} from 'node:path';
import {promisify} from 'node:util';
import assert from 'node:assert/strict';
import {WebSocket} from 'ws';
import {fixture, pathInProject} from './test-support.mjs';

const f = await fixture();
const tmp = dirname(f.env.SCHEDULED_WS_STATE);
const alias = join(tmp,'current');
const key = join(tmp,'key.pem');
const cert = join(tmp,'cert.pem');
const cfg = join(tmp,'test.cnf');
const run = promisify(execFile);
const signal = () => ({signal:AbortSignal.timeout(6000)});
const php = process.env.SCHEDULED_QA_PHP || 'php';
const hub = pathInProject('vendor/liquidstack/core/src/Core/Commerce/Scheduled/Realtime/Hub.php');
const sockets = new Set();
const track = socket => {
  sockets.add(socket);
  socket.on('error', () => socket.destroy());
  socket.on('close', () => sockets.delete(socket));
  return socket;
};
let ps, proxy, client;
try {
  symlinkSync(dirname(pathInProject('tools/scheduled-realtime/server.mjs')), alias, 'junction');
  writeFileSync(cfg,'[req]\ndistinguished_name = dn\nx509_extensions = ext\n[dn]\n[ext]\n'
    + 'subjectAltName = IP:127.0.0.1\nbasicConstraints = CA:TRUE\n');
  await run('openssl',['req','-x509','-newkey','rsa:2048','-nodes','-days','1',
    '-keyout',key,'-out',cert,'-config',cfg,'-subj','/CN=127.0.0.1'],{windowsHide:true,timeout:15000});
  const ca = readFileSync(cert);
  const target = {hostname:'127.0.0.1', port:f.env.SCHEDULED_WS_PORT};
  proxy = createServer({cert:ca, key:readFileSync(key)}, (req,res) => {
    const upstream = request({...target, path:req.url, method:req.method, headers:req.headers}, r => {
      res.writeHead(r.statusCode,r.headers);
      r.pipe(res);
    });
    upstream.on('error',() => res.destroy());
    req.pipe(upstream);
  });
  proxy.on('upgrade', (req,socket,head) => {
    track(socket);
    const upstream = track(connect(target.port,target.hostname, () => {
      upstream.write('GET ' + req.url + ' HTTP/1.1\r\n'
        + Object.entries(req.headers).map(([k,v]) => k + ': ' + v).join('\r\n') + '\r\n\r\n');
      if (head.length) upstream.write(head);
      socket.pipe(upstream);
      upstream.pipe(socket);
    }));
    socket.on('close', () => upstream.destroy());
    upstream.on('close', () => socket.destroy());
  });
  proxy.listen(0,'127.0.0.1');
  await once(proxy,'listening',signal());
  const host = '127.0.0.1:' + proxy.address().port;
  const env = {...process.env,...f.env,
    SCHEDULED_WS_URL:'wss://' + host + '/scheduled/ws',
    SCHEDULED_WS_PUBLISH:'https://' + host,
    SCHEDULED_WS_REMOTE_PUBLISH:'1',
  };
  ps = spawn(process.execPath,[join(alias,'server.mjs')],{env, windowsHide:true});
  assert.match(String((await once(ps.stdout,'data',signal()))[0]),/listening/);
  const phpCall = async (method, simulation = '0') => {
    const code = 'require $argv[1];$hub=\\App\\Core\\Commerce\\Scheduled\\Realtime\\Hub::fromEnvironment();'
      + 'echo json_encode(match($argv[2]){"health"=>$hub->healthy(),"grant"=>$hub->client(),"publish"=>$hub->publish(57)});';
    const {stdout} = await run(php,['-d','curl.cainfo=' + cert,'-d','openssl.cafile='+cert,'-r',code,hub,method],{
      env:{...env,SCHEDULED_SIMULATION:simulation}, windowsHide:true,timeout:6000});
    return JSON.parse(stdout);
  };
  assert.equal((await run(php,['-d','curl.cainfo=' + cert,'-d','openssl.cafile='+cert,'-r','$c=curl_init(getenv("SCHEDULED_WS_PUBLISH")."/scheduled/health"); curl_exec($c); echo curl_error($c), curl_getinfo($c,CURLINFO_RESPONSE_CODE);'],{env, windowsHide:true,timeout:6000})).stdout,'204');
  assert.equal(await phpCall('health'),true);
  assert.equal(await phpCall('health','1'),true);
  const grant = await phpCall('grant');
  client = new WebSocket(grant.url,{ca,origin:f.origin,followRedirects:false,handshakeTimeout:5000});
  const [[r]] = await Promise.all(['upgrade','open'].map(event => once(client,event,signal())));
  assert.equal(r.statusCode,101);
  const sync = once(client,'message',signal());
  client.send(JSON.stringify({token:grant.token}));
  assert.deepEqual(JSON.parse((await sync)[0]),{type:'sync'});
  const messages=[];
  client.on('message', data=>messages.push(JSON.parse(data)));
  assert.equal(await phpCall('publish','1'),true);
  assert.deepEqual(messages,[]);
  const notice = once(client,'message',signal());
  assert.equal(await phpCall('publish'),true);
  assert.deepEqual(JSON.parse((await notice)[0]),{type:'availability',groupId:57});
  assert.equal(messages.length,1);
  console.log('Symlink launch, TLS, PHP signed POST, WS 101 + sync, scope separation + push verified.');
} finally {
  client?.terminate();
  proxy?.close();
  proxy?.closeAllConnections();
  for (const socket of sockets) socket.destroy();
  if (ps && ps.exitCode === null && ps.signalCode === null) {
    const exited = once(ps,'exit',signal());
    ps.kill();
    await exited;
  }
  for (const item of [alias, key, cert, cfg]) if (existsSync(item)) unlinkSync(item);
  await f.dispose();
}
