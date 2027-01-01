'use strict';

// node tests/Podcast/loader.cjs — Chrome aislado. Todo el tráfico se resuelve en memoria.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {join} = require('node:path');
const {chromium} = require('playwright');

const ui = join(__dirname, '../../resources/podcast/ui');
const site = 'https://studio.test';
const ready = '#workspace[aria-busy="false"]';

async function check(browser, mode, lang, width, height, outcome, motion = 'no-preference') {
    const page = await browser.newPage({viewport: {width, height}, reducedMotion: motion, javaScriptEnabled: outcome !== 'noscript'});
    const html = execFileSync('php', ['-r',
        '[$mode,$lang]=array_slice($argv,1); $school=in_array($mode,["student","teacher"]); $base="/panel"; $title="Podcast"; require "studio.php";',
        mode, lang], {cwd: ui});
    const errors = [], posts = [];
    let release, calls = 0;
    const pending = new Promise(resolve => { release = resolve; });
    page.on('pageerror', e => errors.push(e.message));
    page.setDefaultTimeout(5000);
    if (outcome === 'timeout') await page.clock.install();
    await page.route('**/*', async route => {
        const {origin, pathname} = new URL(route.request().url());
        if (origin !== site) return route.abort();
        if (pathname === '/podcast/studio') return route.fulfill({contentType: 'text/html; charset=utf-8', body: html});
        if (/^\/podcast\/ui\/[a-z]+\.(js|css)$/.test(pathname)) {
            const name = pathname.split('/').pop();
            return route.fulfill({path: join(ui, name === 'expiry.js' ? '../../schoolpress/ui/expiry.js' : name)});
        }
        if (route.request().method() === 'POST') {
            const payload = route.request().postDataJSON();
            posts.push(payload.op);
            if (posts.length === 1) return route.fulfill({status: 503, json:{error:'server'}});
            return route.fulfill({json:{selected:'episode', episodes:[{...payload,id:'episode'}]}});
        }
        if (['/panel', '/panel/schoolpress', '/egunkaria/ikasleak/'].includes(pathname)) {
            return route.fulfill({contentType:'text/html', body:'<p>OK</p>'});
        }
        if (pathname.endsWith('/api') || pathname === '/podcast/feed') {
            if (++calls === 1) {
                await pending;
                if (outcome === 'timeout') return route.abort();
                if (outcome === 'expired') return route.fulfill({status: 401, json: {error:'expired'}});
                if (outcome === 'error') return route.fulfill({status: 503, json: {error:'server'}});
            }
            return route.fulfill({json: {episodes: [], languages:[lang], seconds:60, idleSeconds:600}});
        }
        return route.fulfill({status: 204});
    });
    try {
        const started = outcome === 'noscript' ? null : page.waitForRequest(/\/(?:feed|api)(?:\?|$)/);
        await page.goto(site + '/podcast/studio', {waitUntil:'domcontentloaded'});
        const ring = page.locator('#workspace[aria-busy="true"] .studio-loader[role="status"]');
        if (!started) {
            assert.equal(await ring.isVisible(), false);
            assert.match(await page.locator('main').innerText(), /Aktibatu JavaScript/);
            return;
        }
        await started;
        const box = await ring.boundingBox();
        const rem = await page.evaluate(() => parseFloat(getComputedStyle(document.documentElement).fontSize));
        assert.equal(box.width, 3 * rem);
        assert.equal(box.height, 3 * rem);
        assert.equal(box.x + box.width / 2, width / 2);
        assert.equal(box.y + box.height / 2, height / 2);
        assert.match(await ring.textContent(), lang === 'eu' ? /Estudioa irekitzen/ : mode === 'public' ? /Cargando pódcasts/ : /Abriendo el estudio/);
        const style = await ring.evaluate(element => {
            const css = getComputedStyle(element, '::before');
            return [css.animationName, css.borderRadius, css.borderTopColor !== css.borderLeftColor];
        });
        assert.equal(style[0], motion === 'reduce' ? 'none' : 'studio-spin');
        assert.equal(style[1], '50%');
        assert.equal(style[2], true);
        if (outcome === 'timeout') await page.clock.fastForward(16000);
        release();
        await page.waitForSelector(ready);
        assert.equal(await page.locator('.studio-loader').count(), 0);
        const alert = page.locator('#workspace [role="alert"]');
        if (outcome === 'expired') {
            assert.match(await alert.textContent(), /sesión/);
            assert.equal(await page.locator('[data-reopen]').count(), 0);
        } else {
            if (outcome === 'timeout' || outcome === 'error') {
                assert.match(await alert.textContent(), outcome === 'timeout' ? /Konexioa/ : /operación/);
                await page.getByRole('button', {name: lang === 'eu' ? 'Saiatu berriro' : 'Reintentar'}).click();
                await page.waitForSelector(ready);
                assert.equal(calls, 2);
            }
            assert.equal(await alert.count(), 0);
            await page.waitForSelector(mode === 'public' ? '.blank' : '#title');
            const panel = page.locator('#bar a[data-do="panel"]');
            const paper = page.locator('#bar a[data-do="paper"]');
            assert.equal(await page.locator('#bar [data-do="logout"]').count(), 0);
            assert.equal(await panel.count(), Number(['admin','teacher'].includes(mode)));
            assert.equal(await paper.count(), Number(['teacher','student'].includes(mode)));
            if (await panel.count()) assert.equal(await panel.getAttribute('href'), '/panel');
            if (await paper.count()) assert.equal(await paper.locator('svg[aria-hidden]').count(), 1);
            if (mode === 'teacher') {
                // A failed save must leave the teacher in the editor with the title intact.
                await page.locator('#title').fill('Irrati proba');
                await paper.press('Enter');
                await page.waitForSelector('#status.error');
                assert.equal(await page.locator('#title').inputValue(), 'Irrati proba');
                assert.equal(page.url(), site+'/podcast/studio');
                await paper.press('Enter');
                await page.waitForURL(site+'/panel/schoolpress?lang='+lang);
                assert.deepEqual(posts, ['save','save']);
            } else if (mode === 'student') {
                await paper.click();
                await page.waitForURL(site+'/egunkaria/ikasleak/?resume=podcast&lang='+lang);
                assert.equal(await page.evaluate(()=>sessionStorage.getItem('schoolpress-podcast-return')), '1');
            } else if (mode === 'admin') {
                await panel.press('Enter');
                await page.waitForURL(site+'/panel');
            }
            if (mode !== 'teacher') assert.deepEqual(posts, []);
        }
        assert.deepEqual(errors, []);
    } finally {
        release();
        await page.close();
    }
}

(async () => {
    const browser = await chromium.launch({channel:'chrome', headless:true});
    try {
        await check(browser, 'student', 'eu', 375, 813, 'success');
        await check(browser, 'admin', 'es', 1366, 768, 'expired');
        await check(browser, 'public', 'es', 768, 1024, 'error');
        await check(browser, 'student', 'eu', 390, 844, 'timeout', 'reduce');
        await check(browser, 'student', 'eu', 390, 844, 'noscript');
        await check(browser, 'teacher', 'eu', 390, 844, 'success');
        await check(browser, 'admin', 'es', 1366, 768, 'success');
        console.log('Podcast loader and navigation OK');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
