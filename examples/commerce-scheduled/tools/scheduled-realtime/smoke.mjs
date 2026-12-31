// Read-only proxy test with a PHP guest grant, never a customer account.
// Run on the trusted machine holding the private profile, with variables
// exported to the process only. No requests to the publication endpoint.
import {spawnSync} from 'node:child_process';
import {once} from 'node:events';
import assert from 'node:assert/strict';
import {WebSocket} from 'ws';
import {pathInProject} from './test-support.mjs';

const origin = process.env.SCHEDULED_WS_SMOKE_ORIGIN;
if (!origin || new URL(origin).origin !== origin) throw Error('Set SCHEDULED_WS_SMOKE_ORIGIN');
const php = process.env.SCHEDULED_QA_PHP || 'php';
const issue = spawnSync(php, ['-r',
  'require $argv[1];echo json_encode(\\App\\Core\\Commerce\\Scheduled\\Realtime\\Hub::fromEnvironment()->client());',
  pathInProject('vendor/liquidstack/core/src/Core/Commerce/Scheduled/Realtime/Hub.php')], {encoding:'utf8', windowsHide:true});
if (issue.status !== 0) throw Error('PHP ticket issuer unavailable');
const {url, token} = JSON.parse(issue.stdout);
if (!url || !token) throw Error('Check the WS profile and PHP ext-curl');
const client = new WebSocket(url, {origin, followRedirects:false, handshakeTimeout:6000});
try {
  const [[response]] = await Promise.all(['upgrade','open'].map(event =>
    once(client, event, {signal:AbortSignal.timeout(8000)})));
  assert.equal(response.statusCode, 101);
  const event = once(client, 'message', {signal:AbortSignal.timeout(7000)});
  client.send(JSON.stringify({token}));
  assert.equal(JSON.parse((await event)[0]).type, 'sync');
  console.log('HTTP 101 and authenticated guest sync verified');
} finally { client.close(); }
