// Real browser test with native WS, four independent contexts and actual PHP
// tickets. Supply a Playwright installation from the test runner.
import {createRequire} from 'node:module';
import {readFileSync} from 'node:fs';
import {createServer} from 'node:http';
import assert from 'node:assert/strict';
import {setTimeout as delay} from 'node:timers/promises';
import {fixture, localPort, pathInProject} from './test-support.mjs';

const {chromium} = createRequire(import.meta.url)(process.env.SCHEDULED_QA_PLAYWRIGHT_MODULE || 'playwright-core');
const port = await localPort();
const origin = 'http://127.0.0.1:' + port;
const f = await fixture(origin);
const bundle = readFileSync(pathInProject('src/js/scheduled/realtime.js'));
const actors = {guest: [null, false], first: [135, false], second: [808, false], admin: [null, true]};
let grants = 0;
const web = createServer(async (req, res) => {
  const role = req.url.slice(1);
  res.setHeader('Cache-Control', 'no-store');
  if (req.url === '/') return res.end('<!doctype html><meta name="viewport" content="width=device-width"><button disabled>Reserve</button>');
  if (req.url === '/realtime.js') return res.writeHead(200, {'Content-Type': 'text/javascript'}).end(bundle);
  if (!Object.hasOwn(actors, role)) return res.writeHead(404).end();
  grants++;
  const grant = await f.call('client', ...actors[role]);
  res.writeHead(200, {'Content-Type': 'application/json'}).end(JSON.stringify(grant));
});
let browser;
const pages = {};
try {
  await new Promise((ok, fail) => web.once('error', fail).listen(port, '127.0.0.1', ok));
  await f.start();
  browser = await chromium.launch({channel: 'chrome'});
  const errors = [];
  await Promise.all(Object.keys(actors).map(async (role, i) => {
    const p = await browser.newPage({viewport: {width:[375,834,1600,2560][i], height:940}, hasTouch:i < 2});
    pages[role] = p;
    p.setDefaultTimeout(10500);
    p.on('pageerror', err => errors.push(err.name));
    await p.goto(origin);
    await p.evaluate(async who => {
      const {connectRealtime} = await import('/realtime.js');
      window.observed = [];
      window.statuses = [];
      window.shutdown = connectRealtime({
        getConfig: async () => (await fetch('/' + who)).json(),
        onChange: event => { observed.push(event); },
        onStatus: state => {
          statuses.push(state);
          document.querySelector('button').disabled = state !== 'online';
        },
      });
    },role);
    await p.waitForFunction(() => statuses.at(-1) === 'online');
  }));
  const each = fn => Promise.all(Object.values(pages).map(fn));
  const read = p => p.evaluate(() => observed);
  const ready = p => p.waitForFunction(() => statuses.at(-1) === 'online');
  assert.equal(grants, 4);
  const end = Math.floor(Date.now()/1000) + 4;
  assert.equal(await f.call('publish', 24, end), true);
  await each(p => p.waitForFunction(() => observed.length === 2));
  assert.equal(await f.call('notify', 135), true);
  await pages.first.waitForFunction(() => observed.length === 3);
  await pages.admin.waitForFunction(() => observed.length === 3);
  const everyone = [{type:'sync'}, {type:'availability', groupId:24}];
  for (const [role, p] of Object.entries(pages)) {
    const expected = [...everyone];
    if (role === 'admin') expected.push({type: 'admin'});
    if (role === 'first') expected.push({type: 'account'});
    assert.deepEqual(await read(p), expected);
  }
  console.log('Chrome 375/834/1600/2560: one public signal, private user and admin isolated');
  await each(p => p.waitForFunction(() => observed.filter(e => e.type === 'availability').length === 2));
  assert.ok(Math.floor(Date.now()/1000) >= end);
  assert.equal(grants, 4, 'No polling');
  console.log('All four received server expiration without polling');
  await f.stop();
  await each(p => p.waitForFunction(() => document.querySelector('button').disabled));
  await f.start();
  await each(ready);
  await each(p => p.waitForFunction(() => observed.filter(e => e.type === 'sync').length >= 2));
  assert.equal(await f.call('publish', 42), true);
  await each(p => p.waitForFunction(() => observed.at(-1).groupId === 42));
  console.log('Offline disables all reserve buttons, restart forces fresh tickets and resync');
  await pages.first.context().setOffline(true);
  await pages.first.waitForFunction(() => statuses.at(-1) === 'offline');
  await pages.first.context().setOffline(false);
  await ready(pages.first);
  await each(p => p.evaluate(() => shutdown()));
  await delay(700);
  await each(async p => assert.equal(await p.evaluate(() => statuses.at(-1)), 'closed'));
  assert.deepEqual(errors, []);
  console.log('Network recovery and teardown OK');
} finally {
  await browser?.close();
  web.close();
  web.closeAllConnections();
  await f.dispose();
}
