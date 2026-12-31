// Isolated synthetic fixtures. No project bootstrap, database, SMTP, Stripe,
// loaded dotenv files or external listener.
import {execFile} from 'node:child_process';
import {randomBytes} from 'node:crypto';
import {mkdtempSync, rmdirSync, existsSync, unlinkSync} from 'node:fs';
import {createServer} from 'node:net';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';
import {promisify} from 'node:util';
import {readConfig} from './protocol.mjs';
import {start} from './server.mjs';

export const pathInProject = file => fileURLToPath(new URL('../../' + file, import.meta.url));

export async function localPort() {
  const net = createServer();
  await new Promise((accept, reject) => net.once('error', reject).listen(0, '127.0.0.1', accept));
  const port = net.address().port;
  await new Promise(accept => net.close(accept));
  return port;
}

export async function fixture(origin = 'https://client.example.test') {
  const port = await localPort();
  let privatePort;
  do { privatePort = await localPort(); } while (privatePort === port);
  const dir = mkdtempSync(join(tmpdir(), 'scheduled-qa-'));
  const env = {
    SCHEDULED_WS_PORT: String(port), SCHEDULED_WS_ORIGINS: origin,
    SCHEDULED_WS_URL: 'ws://127.0.0.1:' + port + '/scheduled/ws',
    SCHEDULED_WS_PUBLISH: 'http://127.0.0.1:' + privatePort,
    SCHEDULED_WS_STATE: join(dir, 'deadlines.json'), SCHEDULED_WS_SECRET: randomBytes(32).toString('hex'),
  };
  let service;
  const php = process.env.SCHEDULED_QA_PHP || 'php';
  const hub = pathInProject('vendor/liquidstack/core/src/Core/Commerce/Scheduled/Realtime/Hub.php');
  const invoke = simulation => async (method, ...values) => {
    if (!['publish', 'restore', 'healthy', 'client', 'notify'].includes(method)) throw Error('Invalid test method');
    const code = 'require $argv[1]; $hub=\\App\\Core\\Commerce\\Scheduled\\Realtime\\Hub::fromEnvironment();'
      + 'echo json_encode($hub->{$argv[2]}(...json_decode($argv[3], true, 16, JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR);';
    const {stdout} = await promisify(execFile)(php, ['-r', code, hub, method, JSON.stringify(values)], {
      env: {...process.env, ...env, SCHEDULED_SIMULATION: simulation}, windowsHide: true, timeout: 5000,
    });
    return JSON.parse(stdout);
  };
  return {
    env, publicEndpoint: 'http://127.0.0.1:' + port, url: env.SCHEDULED_WS_URL, origin,
    call: invoke('0'), simulation: invoke('1'),
    async start(patch = {}) {
      if (service) throw Error('Already running');
      service = await start({...readConfig(env), ...patch});
    },
    async stop() { if (service) { await service.close(); service = undefined; } },
    async dispose() {
      await this.stop();
      for (const suffix of ['', '.tmp', '.simulation.json', '.simulation.json.tmp']) {
        const file = env.SCHEDULED_WS_STATE + suffix;
        if (existsSync(file)) unlinkSync(file);
      }
      rmdirSync(dir);
    },
  };
}
