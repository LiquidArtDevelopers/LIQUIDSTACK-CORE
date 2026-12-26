'use strict';
// node tests/Resources/browser/ani-background.cjs http://localhost:<vite>
const assert = require('node:assert/strict');
const {chromium} = require('playwright-core');

(async () => {
    const url = new URL('/clock-resize-fixture', process.argv[2]);
    assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(url.hostname), 'Use a local Vite origin');
    const browser = await chromium.launch({executablePath: process.env.CHROME_BIN, headless: true});
    try {
        const page = await browser.newPage({viewport: {width: 1440, height: 840}});
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.route(url.href, route => route.fulfill({
            contentType: 'text/html',
            body: '<!doctype html><div class="aniBackground01" style="width:320px;height:240px"></div>',
        }));
        await page.goto(url.href);
        const root = page.locator('.aniBackground01');
        await root.evaluate(async node => {
            const {default: init} = await import('/src/js/resources/_aniBackground01.js');
            node.start = () => init({countDesktop: 8, countTablet: 6, countMobile: 4, dofEnabled: false});
            node.start();
            node.firstCanvas = node.querySelector('canvas');
            node.losses = 0;
            node.firstCanvas.addEventListener('webglcontextlost', () => node.losses++);
        });

        const expectLive = async sameCanvas => {
            assert.equal(await root.locator('canvas').count(), 1);
            const state = await root.evaluate(node => {
                const canvas = node.querySelector('canvas');
                const gl = canvas.getContext('webgl2');
                return {
                    alive: !!gl && !gl.isContextLost(),
                    mounted: typeof node._aniBackgroundCleanup === 'function',
                    sameCanvas: canvas === node.firstCanvas,
                };
            });
            assert.deepEqual(state, {alive: true, mounted: true, sameCanvas});
            assert.deepEqual(errors, []);
        };
        await expectLive(true);
        for (const width of [390, 820, 1440]) {
            await root.evaluate(node => { node.beforeResize = node._aniBackgroundCleanup; });
            await page.setViewportSize({width, height: 840});
            await page.waitForFunction(() => {
                const node = document.querySelector('.aniBackground01');
                return node._aniBackgroundCleanup && node._aniBackgroundCleanup !== node.beforeResize;
            }, null, {timeout: 5000});
            await expectLive(true);
        }
        await root.evaluate(node => node.start());
        await expectLive(true);
        assert.equal(await root.evaluate(node => node.losses), 0);
        await root.evaluate(node => node._aniBackgroundCleanup());
        assert.equal(await root.locator('canvas').count(), 0);
        await root.evaluate(node => node.start());
        await expectLive(false);
        await root.evaluate(node => node._aniBackgroundCleanup());
        console.log('aniBackground01: resize, reinitialization and remount OK');
    } finally {
        await browser.close();
    }
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
