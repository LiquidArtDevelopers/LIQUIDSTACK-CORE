// Run from a checkout with Composer dependencies, PHP and Playwright installed.
// No WebAdmin session, database, network or persistent draft is needed.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import { join } from 'node:path';

const root = fileURLToPath(new URL('../../../', import.meta.url));
const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const html = execFileSync('php', [join(root, 'tests/Blog/fixtures/blog-editor-reading.php')]);
const browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL });
try {
  const page = await browser.newPage({ offline: true, serviceWorkers: 'block' });
  page.setDefaultTimeout(5000);
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  await page.route('**/*', route => {
    const { pathname } = new URL(route.request().url());
    if (pathname === '/editor') return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html });
    const asset = pathname.match(/^\/assets\/modules\/(blog|webadmin)\/([a-zA-Z0-9._-]+)$/);
    if (!asset || asset[2].startsWith('.')) return route.abort();
    return route.fulfill({ path: join(root, 'modules', asset[1], 'published/assets', asset[2]) });
  });
  const canvas = page.locator('dialog[open] .blogEditor__richCanvas');
  // A partial-width paragraph should never switch the entire article to full bleed.
  await page.setViewportSize({ width: 2530, height: 1120 });
  await page.goto('https://fixture.invalid/editor');
  const paragraph = page.locator('.blogEditor__builderModule--paragraph').nth(1);
  await paragraph.locator('.blogEditor__builderContent').click();
  for (const [size, pixels] of [['40', 272], ['60', 408], ['80', 544], ['full', 680]]) {
    const choice = page.locator('[data-blog-v2-config="width"][data-blog-v2-value="' + size + '"]');
    await choice.click();
    const measure = await paragraph.evaluate(element => {
      const box = element.getBoundingClientRect();
      const content = element.querySelector('.blogEditor__builderContent').getBoundingClientRect();
      return { outer: box.width, inner: content.width, delta: content.x - box.x };
    });
    console.log('Editor', size, measure);
    assert.ok(Math.abs(measure.inner - pixels) < 1 && Math.abs(measure.delta - 24) < 1);
    assert.equal(measure.outer - measure.inner, 48);
  }
  for (const mode of ['preview', 'public']) {
    for (const [size, pixels] of [['40', 272], ['60', 408], ['80', 544], ['full', 680]]) {
      const article = execFileSync('php', [join(root, 'tests/Blog/fixtures/blog-editor-reading.php'), mode, size]);
      await page.goto('about:blank');
      await page.route('https://fixture.invalid/article', route => route.fulfill({ contentType: 'text/html; charset=utf-8', body: article }));
      await page.goto('https://fixture.invalid/article');
      const items = await page.locator('.artBlogArticle01-reading .blogDocument__section > .blogDocument__text')
        .evaluateAll(rows => rows.map(row => row.getBoundingClientRect().width));
      console.log(mode, size, items);
      assert.deepEqual(items, [680, pixels]);
      await page.unroute('https://fixture.invalid/article');
    }
  }
  for (const [width, height] of [[320, 640], [390, 844], [768, 1024], [1366, 768], [1440, 900]]) {
    await page.setViewportSize({ width, height });
    await page.goto('https://fixture.invalid/editor');
    await paragraph.hover();
    await page.locator('.blogEditor__builderModule--paragraph [data-blog-v2-action="edit"]').nth(1).click();
    await canvas.waitFor();
    const metrics = await canvas.evaluate(el => {
      const css = getComputedStyle(el);
      const bar = document.querySelector('.blogEditor__richToolbar');
      const panel = document.querySelector('.blogEditor__richVisualPanel');
      const controls = Array.from(bar.querySelectorAll('button,select')).filter(b => b.offsetWidth);
      const clipped = controls.filter(b => {
        const rect = b.getBoundingClientRect();
        return !b.contains(document.elementFromPoint(rect.x + rect.width / 2, rect.y + rect.height / 2));
      });
      return {
        width: el.clientWidth - parseFloat(css.paddingLeft) - parseFloat(css.paddingRight),
        visible: Math.min(el.getBoundingClientRect().bottom, panel.getBoundingClientRect().bottom)
          - Math.max(el.getBoundingClientRect().top, bar.getBoundingClientRect().bottom),
        overflow: [bar, panel, el].map(e => e.scrollWidth - e.clientWidth),
        controls: controls.length,
        clipped: clipped.length,
      };
    });
    const label = width + ' ' + JSON.stringify(metrics);
    assert.ok(metrics.width <= 681 && metrics.width >= Math.min(width - 110, 620), label);
    assert.ok(metrics.visible > height * 0.37, label);
    assert.ok(metrics.controls >= 14 && metrics.clipped === 0, label);
    assert.deepEqual(metrics.overflow, [0, 0, 0], label);
    if (width <= 640) {
      const bar = page.locator('.blogEditor__richToolbar');
      const panel = await page.locator('.blogEditor__richVisualPanel').boundingBox();
      const controls = bar.locator('[data-blog-tooltip]:visible');
      for (const control of [controls.first(), controls.last()]) {
        await control.hover();
        const tip = await control.locator('.blogEditor__tooltip').first().boundingBox();
        assert.ok(tip && tip.x >= panel.x && tip.x + tip.width <= panel.x + panel.width, label);
      }
    }
    const expand = page.locator('dialog[open] [data-blog-rich-action="toggle-size"]');
    const normal = await canvas.boundingBox();
    await expand.click();
    assert.equal(await expand.getAttribute('aria-pressed'), 'true');
    assert.ok((await canvas.boundingBox()).height >= normal.height, label);
    await expand.click();
    assert.equal(await expand.getAttribute('aria-pressed'), 'false');
    await canvas.focus();
    await page.keyboard.press('Control+Home');
    await page.keyboard.press('Shift+ArrowRight');
    await page.locator('dialog[open] [data-blog-rich-action="block-quote"]').click();
    await page.locator('dialog[open] .blogEditor__richFlowMetadata').waitFor();
    assert.equal(await canvas.locator('blockquote').count(), 1);
    assert.equal(await canvas.evaluate(el => el.scrollWidth <= el.clientWidth + 1), true);
    console.log(label);
  }
  assert.deepEqual(errors, []);
} finally {
  await browser.close();
}
