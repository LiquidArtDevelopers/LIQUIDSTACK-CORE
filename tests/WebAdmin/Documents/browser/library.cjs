'use strict';
// Chrome regression on PHP-rendered markup and the unbundled resource. No server or real PDFs.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const {chromium} = require('playwright-core');
const url = 'https://library.test/';
const script = path.resolve(__dirname, '../../../../resources/js/_sectionDocumentLibrary01.js');
const html = execFileSync(process.env.PHP_BINARY || 'php', [path.join(__dirname, 'library.php')], {encoding: 'utf8'});
const errors = [];

async function fixture(browser, javaScriptEnabled) {
    const page = await browser.newPage({javaScriptEnabled});
    page.setDefaultTimeout(4000);
    page.on('pageerror', e => errors.push(e.message));
    await page.route('**/*', route => {
        switch (route.request().url()) {
            case url: return route.fulfill({contentType: 'text/html; charset=utf-8', body: html});
            case url + 'library.js': return route.fulfill({contentType: 'text/javascript', path: script});
            default:
                errors.push('Unexpected request: ' + route.request().url());
                return route.abort();
        }
    });
    await page.goto(url);
    return page;
}

const visibleIds = scope => scope.locator('a[download]:visible')
    .evaluateAll(links => links.map(link => new URL(link.href).searchParams.get('id')));
const yearOf = async page => Number(await page.locator('body').getAttribute('data-year'));
const current = root => root.locator('[role=tabpanel]:visible');
const tabs = root => root.locator('[role=tab]');
const firstPage = ['dec1', 'dec2', 'dec3', 'dec4', 'dec5'];

async function assertNative(page) {
    const year = await yearOf(page);
    assert.equal(await page.locator('[role=tablist], [role=tabpanel], .documentLibrary-pager, [hidden]').count(), 0);
    for (const lang of ['es', 'eu']) {
        const root = page.locator('#library-' + lang);
        const archive = root.locator('.documentLibrary-archive');
        assert.equal(await root.locator('.documentLibrary-fixed a[download]:visible').count(), 7);
        assert.equal(await archive.locator('details[open] summary').innerText().then(s => s.trim()), String(year));
        assert.equal(await archive.locator('a[download]:visible').count(), 12);
        const previous = archive.locator('details').last();
        await previous.locator('summary').press('Enter');
        assert.deepEqual(await visibleIds(previous), ['past']);
        await previous.locator('summary').press('Enter');
    }
}

async function assertTab(root, year, focused = false) {
    const selected = root.locator('[role=tab][aria-selected=true]');
    assert.equal(await selected.innerText(), String(year));
    assert.equal(await selected.getAttribute('tabindex'), '0');
    assert.equal(await root.locator('[role=tab][aria-selected=false][tabindex="-1"]').count(), 2);
    assert.equal(await current(root).getAttribute('id'), await selected.getAttribute('aria-controls'));
    assert.equal(await current(root).getAttribute('aria-labelledby'), await selected.getAttribute('id'));
    if (focused) assert(await selected.evaluate(node => node === document.activeElement));
}

async function run(browser) {
    const native = await fixture(browser, false);
    await assertNative(native);
    await native.close();
    console.log('Native disclosures and complete file lists without JavaScript');

    const page = await fixture(browser, true);
    const year = await yearOf(page);
    const es = page.locator('#library-es');
    const eu = page.locator('#library-eu');
    await page.evaluate(async () => {
        window.initLibrary = (await import('/library.js')).default;
        window.disposeLibrary = window.initLibrary();
        window.initLibrary(); // A second initialization must not duplicate controls or event listeners.
    });
    assert.equal(await page.getByRole('tablist').count(), 2);
    const ids = await page.locator('[id]').evaluateAll(nodes => nodes.map(n => n.id));
    assert.equal(new Set(ids).size, ids.length);
    await assertTab(es, year);
    await assertTab(eu, year);
    await tabs(es).nth(1).focus();
    for (const [key, offset] of [['ArrowLeft', 1], ['ArrowLeft', -1], ['ArrowRight', 1], ['End', -1], ['Home', 1]]) {
        await page.keyboard.press(key);
        await assertTab(es, year + offset, true);
        assert.deepEqual(await visibleIds(current(es)), [offset === 1 ? 'future' : 'past']);
        assert.equal(await current(es).locator('.documentLibrary-pager').count(), 0);
        await assertTab(eu, year);
    }
    await tabs(es).nth(1).click();
    await assertTab(es, year, true);
    console.log('Current year, tab keyboard navigation, focus, wrapping and independent instances');

    const panel = current(es);
    const next = panel.getByRole('button', {name: 'Página siguiente'});
    const previous = panel.getByRole('button', {name: 'Página anterior'});
    const count = panel.getByRole('status');
    const months = panel.getByRole('combobox', {name: 'Mes'});
    assert.deepEqual(await visibleIds(panel), firstPage);
    assert.equal(await count.textContent(), '1–5 / 12');
    assert(await previous.isDisabled());
    await next.click();
    assert.deepEqual(await visibleIds(panel), ['dec6', 'jan1', 'jan2', 'jan3', 'jan4']);
    assert.equal(await count.textContent(), '6–10 / 12');
    assert.deepEqual(await panel.locator('time:visible').allTextContents(),
        ['20/12/' + year, '18/01/' + year, '01/01/' + year]);
    await next.click();
    assert.deepEqual(await visibleIds(panel), ['jan5', 'jan6']);
    assert.equal(await count.textContent(), '11–12 / 12');
    assert(await next.isDisabled());
    assert(await previous.evaluate(node => node === document.activeElement));
    await previous.click();
    assert.deepEqual(await months.locator('option').allTextContents(), ['Todos los meses', 'Diciembre', 'Enero']);
    await months.selectOption({label: 'Enero'});
    assert.equal(await count.textContent(), '1–5 / 6');
    assert.deepEqual(await visibleIds(panel), ['jan1', 'jan2', 'jan3', 'jan4', 'jan5']);
    assert.deepEqual(await panel.locator('h4:visible').allTextContents(), ['Enero']);
    await next.click();
    assert.deepEqual(await visibleIds(panel), ['jan6']);
    assert.deepEqual(await panel.locator('time:visible').allTextContents(), ['01/01/' + year]);
    await months.selectOption({label: 'Todos los meses'});
    assert.deepEqual(await visibleIds(panel), firstPage);
    assert.deepEqual(await visibleIds(current(eu)), firstPage);
    assert.equal(await current(eu).getByRole('combobox', {name: 'Hilabetea'}).inputValue(), '');
    console.log('Five files per page, same-day splits, month filter and page reset');

    const fixed = es.locator('.documentLibrary-fixed');
    assert.equal(await fixed.getByRole('combobox').count(), 0);
    assert.equal(await fixed.getByRole('status').textContent(), '1–5 / 7');
    await fixed.getByRole('button', {name: 'Página siguiente'}).click();
    assert.deepEqual(await visibleIds(fixed), ['fixed6', 'fixed7']);
    assert.deepEqual(await visibleIds(panel), firstPage);
    assert.equal(await eu.locator('.documentLibrary-fixed [role=status]').textContent(), '1–5 / 7');
    const open = fixed.getByRole('link', {name: 'Abrir · Acta fixed6'});
    assert.equal(await open.getAttribute('href'), '/files?id=fixed6&mode=open');
    assert.equal(await open.getAttribute('target'), '_blank');
    assert.equal(await open.getAttribute('rel'), 'noopener noreferrer');
    assert.equal(await open.getAttribute('data-family-pdf'), 'Acta fixed6');
    const download = fixed.getByRole('link', {name: 'Descargar · Acta fixed6'});
    assert.equal(await download.getAttribute('href'), '/files?id=fixed6&mode=download');
    assert.notEqual(await download.getAttribute('download'), null);
    assert.equal(await download.getAttribute('target'), null);
    assert.equal(await download.getAttribute('data-family-pdf'), null);
    assert.equal(await eu.locator('[data-family-pdf]').count(), 0);
    assert.equal(await current(eu).getByRole('link', {name: 'Ireki · Akta dec1'}).getAttribute('href'), '/files?id=dec1&mode=open');
    console.log('Independent fixed documents and localized open, viewer and download links');

    await months.selectOption({label: 'Enero'});
    await tabs(es).last().click();
    await page.evaluate(() => window.disposeLibrary());
    await assertNative(page);
    await page.evaluate(() => window.initLibrary());
    await assertTab(es, year);
    assert.deepEqual(await visibleIds(panel), firstPage);
    assert.equal(await fixed.getByRole('status').textContent(), '1–5 / 7');
    await next.click();
    assert.equal(await count.textContent(), '6–10 / 12');
    assert.deepEqual(errors, []);
    console.log('Destroy restores native markup and a fresh mount is usable');
}

(async () => {
    const browser = await chromium.launch(process.env.CHROME_BIN ? {executablePath: process.env.CHROME_BIN} : {channel: 'chrome'});
    try { await run(browser); }
    finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
