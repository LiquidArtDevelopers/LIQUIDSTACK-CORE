'use strict';
// From a consumer with the Media showroom built, using the existing QA toolchain:
// node <core>/tests/Resources/browser/video-background.cjs [vite-output-directory]
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright-core');

const dist = path.resolve(process.argv[2] || 'public');
const manifest = JSON.parse(fs.readFileSync(path.join(dist, '.vite/manifest.json'), 'utf8'));
const sheets = new Set(), seen = new Set();
function add(key) {
  if (seen.has(key)) return;
  seen.add(key);
  const entry = manifest[key];
  assert.ok(entry, 'Required Vite entry: ' + key);
  for (const child of entry.imports || []) add(child);
  for (const file of entry.css || []) sheets.add(file);
}
add('src/js/templates.js');
add('src/js/showroom/media.js');
const css = [...sheets].map(file => fs.readFileSync(path.join(dist, file), 'utf8')).join('\n');
const fragment = execFileSync(process.env.PHP_BINARY || 'php', [path.join(__dirname, 'video-background.php')], {encoding: 'utf8'});

(async () => {
  const browser = await chromium.launch({executablePath: process.env.CHROME_BIN, headless: true});
  let cases = 0;
  try {
    const page = await browser.newPage({viewport: {width: 900, height: 1000}});
    await page.route('**/*', route => route.abort());
    await page.setContent('<!doctype html><html lang="es"><style>' + css + '</style><main>' + fragment + '</main></html>');
    const video = page.locator('.moduleVideo01--background');
    await video.locator('.moduleVideo01-toggle').evaluate(el => { el.hidden = false; });
    for (const width of [200, 320, 390, 768]) {
      for (const percent of [100, 150, 200]) {
        for (const label of ['Reproducir vídeo', 'Erreproduzitu bideoa', 'Play video']) {
          const result = await video.evaluate((el, {width, percent, label}) => {
            document.documentElement.style.fontSize = percent + '%';
            el.parentElement.style.width = width + 'px';
            const toggle = el.querySelector('.moduleVideo01-toggle');
            const editor = el.querySelector('.moduleVideo01-editorHandle');
            toggle.textContent = label;
            const outer = el.getBoundingClientRect();
            const a = toggle.getBoundingClientRect(), b = editor.getBoundingClientRect();
            const visible = [a, b].every(r => r.width > 0 && r.height > 0 && r.left >= outer.left
              && r.right <= outer.right && r.top >= outer.top && r.bottom <= outer.bottom);
            const separate = a.bottom <= b.top || a.top >= b.bottom || a.right <= b.left || a.left >= b.right;
            const hit = [toggle, editor].every(button => {
              const r = button.getBoundingClientRect();
              return document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2) === button;
            });
            return {visible, separate, hit};
          }, {width, percent, label});
          assert.deepEqual(result, {visible: true, separate: true, hit: true}, JSON.stringify({width, percent, label, result}));
          cases++;
        }
      }
    }
    await video.locator('.moduleVideo01-editorHandle').evaluate(el => el.remove());
    const publicRatio = await video.evaluate(el => el.clientWidth / el.clientHeight);
    assert.ok(Math.abs(publicRatio - 16 / 9) < 0.02, 'Public aspect ratio');
    console.log('Background video checks passed:', cases, 'editor cases and public aspect ratio');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
