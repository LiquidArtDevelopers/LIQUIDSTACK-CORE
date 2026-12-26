'use strict';
// node tests/Resources/browser/nav-side.cjs http://localhost:<lad>/es/showroom/common
const assert = require('node:assert/strict');
const {chromium} = require('playwright-core');

(async () => {
    const url = new URL(process.argv[2]);
    assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(url.hostname), 'Use a local LAD fixture');
    const browser = await chromium.launch({executablePath: process.env.CHROME_BIN, headless: true});
    try {
        for (const [width, height] of [[1366, 850], [834, 990], [390, 720], [320, 370]]) {
            const touch = width < 1000;
            const page = await browser.newPage({
                viewport: {width, height}, hasTouch: touch, reducedMotion: width < 600 ? 'reduce' : 'no-preference',
            });
            await page.goto(url.href, {waitUntil: 'domcontentloaded'});
            const panel = page.locator('#navSide01-80');
            const trigger = page.locator('[aria-controls="navSide01-80"][aria-haspopup="dialog"]');
            const close = panel.locator('[data-side-close]');
            await trigger.waitFor({state: 'visible'});
            assert.equal(await panel.count(), 1);
            assert.equal(await panel.locator('nav a').count(), 5);
            await trigger.focus();
            const open = async () => {
                await trigger.press('Enter');
                await panel.waitFor({state: 'visible'});
                await panel.evaluate(el => Promise.all(el.getAnimations({subtree: true})
                    .filter(a => a.effect.getTiming().iterations !== Infinity).map(a => a.finished)));
                assert.equal(await trigger.getAttribute('aria-expanded'), 'true');
            };
            await open();
            assert.ok(await close.evaluate(el => el === document.activeElement));
            assert.ok(await panel.evaluate(el => el.scrollWidth === el.clientWidth));
            assert.ok(await close.evaluate(el => getComputedStyle(el.firstElementChild).color === getComputedStyle(el).color));
            await page.keyboard.press('Tab');
            assert.ok(await panel.locator('nav a').first().evaluate(el => el === document.activeElement));
            await page.keyboard.press('Escape');
            await panel.waitFor({state: 'hidden'});
            assert.ok(await trigger.evaluate(el => el === document.activeElement));
            assert.equal(await trigger.getAttribute('aria-expanded'), 'false');
            await open();
            if (touch) await close.tap();
            else await page.mouse.click(15, 100);
            await panel.waitFor({state: 'hidden'});
            await open();
            await panel.locator('nav a').last().click();
            await panel.waitFor({state: 'hidden'});
            await page.close();
            console.log('navSide01 OK', width, height);
        }
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
