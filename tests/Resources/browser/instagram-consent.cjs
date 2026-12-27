'use strict';
// node tests/Resources/browser/instagram-consent.cjs con playwright-core en NODE_PATH.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright-core');

const root = path.resolve(__dirname, '../../..');
const fragment = execFileSync(process.env.PHP_BINARY || 'php', [path.join(__dirname, 'instagram-consent.php')], {encoding: 'utf8'});
const origin = 'https://preview.test';

(async () => {
  const browser = await chromium.launch({executablePath: process.env.CHROME_BIN, headless: true});
  try {
    const page = await browser.newPage();
    const errors = [], external = [];
    page.on('pageerror', err => errors.push(err.message));
    await page.route('**/*', route => {
      const url = new URL(route.request().url());
      if (url.origin !== origin) {
        external.push(url.href);
        return route.fulfill({status: 200, contentType: 'text/html', body: '<!doctype html>'});
      }
      if (['_mediaConsent.js', '_moduleInstagram01.js', '_moduleVideo01.js'].includes(url.pathname.slice(1))) {
        return route.fulfill({contentType: 'application/javascript', body: fs.readFileSync(path.join(root, 'resources/js', url.pathname.slice(1)))});
      }
      return route.fulfill({contentType: 'text/html', body: '<!doctype html><meta charset="utf-8">' + fragment});
    });
    await page.goto(origin);
    await page.evaluate(async () => {
      const {default: video} = await import('/_moduleVideo01.js');
      const {default: instagram} = await import('/_moduleInstagram01.js');
      window.CookieLAD = {};
      window.openCount = 0;
      window.addEventListener('cookielad:open', event => { event.preventDefault(); window.openCount++; });
      window.players = video();
      window.gallery = instagram;
      window.stop = instagram();
    });
    const set = names => page.evaluate(names => {
      for (const name of ['LAD', 'social', 'marketing']) {
        document.cookie = 'cookie_' + name + '=' + (names.includes(name) ? 'true' : 'false') + ';path=/';
      }
      window.dispatchEvent(new Event('cookielad:consent-change'));
    }, names);
    const count = selector => page.locator(selector).count();
    const cards = '.moduleInstagram01 iframe';
    const preview = '[data-module-video-thumbnail][src]';
    const playback = '[data-module-video-iframe]';
    const button = page.locator('[data-instagram-consent] button');
    await button.focus();
    await page.keyboard.press('Enter');
    assert.equal(await page.evaluate(() => openCount), 1);
    await set(['LAD', 'marketing']);
    assert.equal(await count('iframe, [src], a[href]'), 0);
    assert.deepEqual(external, []);
    await set(['LAD', 'social']);
    assert.equal(await count(cards), 0);
    assert.equal(await count(preview), 1);
    assert.equal(await count('.moduleVideo01_01_classVar ' + preview), 0);
    await set(['social', 'marketing']);
    assert.equal(await count(cards), 0);
    assert.equal(await count(preview), 1);
    await set(['LAD', 'social', 'marketing']);
    assert.equal(await count(cards), 3);
    assert.equal(await count(preview), 2);
    assert.equal(await count(playback), 0);
    assert.equal(await button.isVisible(), false);
    await page.locator('.moduleVideo01_01_classVar [data-module-video-play]').click();
    assert.equal(await count(playback), 1);
    await page.evaluate(() => {
      document.querySelector('.moduleInstagram01-link [data-lang]').textContent = 'New title';
      document.dispatchEvent(new CustomEvent('liquidstack:inlineupdated'));
    });
    assert.equal(await page.locator(cards).first().getAttribute('title'), 'New title');
    await set(['LAD', 'social']);
    assert.equal(await count(playback + ', ' + cards + ', a[href]'), 0);
    assert.equal(await count(preview), 1);
    await set(['LAD', 'social', 'marketing']);
    await page.evaluate(() => {
      const old = window.stop;
      window.stop = window.gallery();
      old();
    });
    assert.equal(await count(cards), 3);
    await set(['LAD', 'marketing']);
    assert.equal(await count('iframe, [src], a[href]'), 0);
    await page.evaluate(() => {
      window.stop();
      window.players.forEach(p => p.destroy());
    });
    await set(['LAD', 'social', 'marketing']);
    assert.equal(await count('iframe, [src], a[href]'), 0);
    assert.deepEqual(errors, []);
    console.log('Instagram and YouTube consent, revocation and cleanup OK');
  } finally { await browser.close(); }
})().catch(err => { console.error(err); process.exitCode = 1; });
