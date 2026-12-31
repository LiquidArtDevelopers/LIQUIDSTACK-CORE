// Opt in with an installed playwright-core and sass, or point PLAYWRIGHT_CORE
// and SASS_MODULE at their module directories. Requires Chromium touch input.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const sass = require(process.env.SASS_MODULE || 'sass');
const root = new URL('../../../modules/commerce/resources/project/src/', import.meta.url);
const css = sass.compile(fileURLToPath(new URL('scss/scheduled/_planner.scss', root))).css;
const app = 'https://planner.test/';
const files = new Map();
for (const name of ['planner.js', 'availability.js', 'courseOptions.js']) {
    files.set(app + name, await readFile(new URL('js/scheduled/' + name, root)));
}
const html = '<!doctype html><html lang="es"><meta charset="utf-8">'
    + '<meta name="viewport" content="width=device-width, initial-scale=1">'
    + '<style>*{box-sizing:border-box}body{margin:1rem;font:16px system-ui}'
    + 'input,select,button{font:inherit}' + css + '</style><main></main>'
    + '<script type="module">import {renderPlanner} from "./planner.js";'
    + 'renderPlanner(document.querySelector("main"),{groups:[],channels:{guided:"Cursos"}});</script></html>';

async function verify(browser, width, height) {
    const page = await browser.newPage({viewport: {width, height}, isMobile: true, hasTouch: true});
    page.setDefaultTimeout(5000);
    try {
        await page.route('**/*', route => {
            const url = route.request().url();
            if (url === app) return route.fulfill({contentType: 'text/html', body: html});
            if (files.has(url)) return route.fulfill({contentType: 'text/javascript', body: files.get(url)});
            return route.abort();
        });
        await page.goto(app);
        await page.getByRole('button', {name: 'Nuevo curso', exact: true}).tap();
        const body = page.locator('dialog .scp-scroll-form');
        const rect = await body.boundingBox();
        assert.ok(rect && rect.height > 100 && rect.width <= width);
        // Start on blank space, not on a label, text field or button.
        const x = Math.round(rect.x + 8);
        const y = Math.round(rect.y + rect.height * 0.8);
        assert.equal(await body.evaluate((el, [x, y]) =>
            el.contains(document.elementFromPoint(x, y)) && el.scrollTop === 0, [x, y]), true);
        const touch = await page.context().newCDPSession(page);
        try {
            for (let i = 0; i <= 8; i++) {
                await touch.send('Input.dispatchTouchEvent', {
                    type: i === 0 ? 'touchStart' : 'touchMove',
                    touchPoints: [{x, y: y - 16 * i}],
                });
                await page.waitForTimeout(20);
            }
            await touch.send('Input.dispatchTouchEvent', {type: 'touchEnd', touchPoints: []});
            await page.waitForFunction(() => document.querySelector('dialog .scp-scroll-form').scrollTop > 0);
        } finally {
            await touch.detach();
        }
        assert.equal(await body.evaluate(el => el.scrollWidth <= el.clientWidth + 1), true);
        console.log(width + 'px: course form scroll OK');
    } finally {
        await page.close();
    }
}

const browser = await chromium.launch({channel: process.env.PLAYWRIGHT_CHANNEL || undefined});
try {
    for (const [width, height] of [[320, 568], [375, 812], [834, 960]]) {
        await verify(browser, width, height);
    }
} finally {
    await browser.close();
}
