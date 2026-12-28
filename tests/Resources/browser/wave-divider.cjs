'use strict';
// node tests/Resources/browser/wave-divider.cjs http://localhost:1309/es/showroom/common
const assert = require('node:assert/strict');
const {chromium} = require('playwright-core');

(async () => {
    const url = new URL(process.argv[2]);
    assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(url.hostname), 'Use a local LAD fixture');
    const browser = await chromium.launch(process.env.CHROME_BIN
        ? {executablePath: process.env.CHROME_BIN} : {channel: 'chrome'});
    try {
        for (const [width, scale, reduce] of [[320, 1, true], [390, 2, false], [834, 1.5, true], [1440, 1.25, false], [2507, 1, false]]) {
            const page = await browser.newPage({
                viewport: {width, height: 600}, deviceScaleFactor: scale,
                reducedMotion: reduce ? 'reduce' : 'no-preference',
            });
            await page.goto(url.href, {waitUntil: 'domcontentloaded'});
            const divider = page.locator('.moduleWaveDivider01');
            await divider.waitFor({state: 'visible'});
            assert.equal(await divider.count(), 1);
            await page.waitForFunction(() => getComputedStyle(document.querySelector('.moduleWaveDivider01'), '::after').content === '""');
            assert.equal(await divider.evaluate(el => el.getAnimations({subtree: true}).length), reduce ? 0 : 3);

            // Move the real example out of the showroom's scroll transform for
            // controlled fractional positions. Paint a known, opaque target.
            await divider.evaluate(el => {
                const frame = document.createElement('div');
                frame.style.cssText = 'position:fixed;inset:0;z-index:2147483647;background:white;pointer-events:none';
                document.documentElement.append(frame);
                frame.append(el);
                el.style.cssText = 'position:absolute;bottom:300px;--wave-start:black;--wave-end:white';
            });
            for (const offset of [0.2, 0.5, 0.8]) {
                await divider.evaluate((el, y) => { el.style.transform = 'translateY(' + y + 'px)'; }, offset);
                const png = await page.screenshot({clip: {x: 0, y: 299, width, height: 6}});
                const worstRow = await page.evaluate(async data => {
                    const image = new Image();
                    image.src = 'data:image/png;base64,' + data;
                    await image.decode();
                    const canvas = document.createElement('canvas');
                    canvas.width = image.width;
                    canvas.height = image.height;
                    const ctx = canvas.getContext('2d');
                    ctx.drawImage(image, 0, 0);
                    let worst = 0;
                    for (let y = 0; y < image.height; y++) {
                        const row = ctx.getImageData(0, y, image.width, 1).data;
                        let count = 0;
                        for (let x = 0; x < row.length; x += 4) {
                            if (Math.min(row[x], row[x+1], row[x+2]) < 253) count++;
                        }
                        worst = Math.max(worst, count / image.width);
                    }
                    return worst;
                }, png.toString('base64'));
                assert.ok(worstRow < .05, 'Visible seam at width ' + width + ', offset ' + offset + ', coverage ' + worstRow);
            }
            await page.close();
        }
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
