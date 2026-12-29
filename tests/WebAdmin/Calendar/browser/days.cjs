'use strict';
// Browser regression over the real admin shell, calendar assets and day normalizer.
// Requests, concurrent versions and failure responses stay inside the test.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const launcher = process.env.PLAYWRIGHT_BROWSER || 'chromium';
const engine = require('playwright-core')[launcher];
const assets = path.resolve(__dirname, '../../../../modules/webadmin/published/assets');
const fixture = 'https://calendar.test/panel/calendar/days';
const php = (task, data) => execFileSync(process.env.PHP_BINARY || 'php', [path.join(__dirname, 'days.php'), task],
    { input: JSON.stringify(data), encoding: 'utf8' });
const empty = scope => ({scope, lock_version: 0, types: [], ranges: []});
let useTemplate = false;
const scopes = {'': 'General', first: 'Primera agenda'};
const plans = {'': empty(''), first: empty('first')};
let canEdit = true;
let failure;
let requests = 0;
const errors = [];

async function pageFor(browser, width, javaScriptEnabled = true) {
    const page = await browser.newPage({viewport: {width, height: 810}, javaScriptEnabled});
    page.setDefaultTimeout(4500);
    page.on('pageerror', e => errors.push(e.message));
    page.on('console', e => {
        if (e.type() === 'error' && !e.text().includes('Failed to load resource')) errors.push(e.text());
    });
    await page.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.pathname === '/panel/calendar/days') {
            if (request.method() === 'GET') {
                const plan = plans[url.searchParams.get('scope') || ''];
                return route.fulfill({ contentType: 'text/html', body: php('render', {plan, scopes, can_edit: canEdit, template:useTemplate}),
                    headers: {'Content-Security-Policy': "default-src 'self'; style-src 'self'; script-src 'self'"} });
            }
            requests++;
            assert.equal(request.method(), 'POST');
            assert.match(request.headers()['content-type'], /^application\/x-www-form-urlencoded/);
            const data = new URLSearchParams(request.postData());
            assert.equal(data.get('csrf'), 'token');
            const plan = JSON.parse(data.get('plan'));
            assert.equal(request.url(), fixture);
            if (failure === 'offline') return route.abort();
            if (failure) return route.fulfill({status: failure, json: {ok: false, message: 'Revisa los datos.', field_errors: {'types.0.labels': 'required'}}});
            if (plans[plan.scope].lock_version !== plan.lock_version) return route.fulfill({status: 409, json:{ok:false}});
            const saved = JSON.parse(php('normalize', plan));
            saved.lock_version++;
            plans[plan.scope] = saved;
            await new Promise(resolve => setTimeout(resolve, 120));
            return route.fulfill({json: {ok: true, plan: saved}});
        }
        const file = path.join(assets, path.basename(url.pathname));
        if (fs.existsSync(file)) return route.fulfill({path:file});
        return route.fulfill({status:204});
    });
    await page.goto(fixture);
    return page;
}
const assertFit = async page => {
    const overflow = await page.evaluate(() => [document.documentElement, ...document.querySelectorAll('dialog[open]')]
        .map(n => [n.tagName, n.scrollWidth, n.clientWidth]).filter(([,w,available]) => w > available+1));
    assert.deepEqual(overflow, []);
};
const preview = page => page.locator('[data-days-preview]');
const dayButton = (page, iso) => preview(page).locator('button[data-day="' + iso + '"]');
const januaryDay = (page, day) => dayButton(page, '2027-01-' + day);
const assign = (page, type) => page.locator('[data-assign-day="' + type + '"]');
const view = (page, months) => page.locator('[data-view-months="' + months + '"]').click();
const assertSelection = async (page, start, end) => {
    assert.equal(await page.locator('dialog[open]').count(), 0, 'Selecting a range must not open the editor');
    const selected = await preview(page).locator('button[data-day][data-in-range]').evaluateAll(nodes =>
        nodes.map(node => node.dataset.day).sort());
    const expected = [];
    for (let t = Date.parse(start); t <= Date.parse(end); t += 86400000) {
        expected.push(new Date(t).toISOString().slice(0, 10));
    }
    assert.deepEqual(selected, expected);
};
const assertJanuary = async (page, gap) => {
    assert(await preview(page).isVisible());
    for (const day of [10, 11, 12, 13, 14, 15, 16]) {
        const painted = day >= 11 && day <= 15 && !(day === 13 && gap);
        assert.equal(await januaryDay(page, day).getAttribute('data-calendar-day-kind'),
            painted ? 'jornada-normal' : null, 'Unexpected preview for January ' + day);
    }
};
const inspectVisibleDay = async page => {
    const before = requests;
    await preview(page).locator('button[data-day]:visible').first().click();
    assert.equal(await page.locator('dialog[open]').count(), 0);
    assert.equal(requests, before);
    await assertFit(page);
};
const launch = () => engine.launch(launcher === 'chromium' ? {executablePath: process.env.CHROME_BIN} : {});

async function run(browser) {
    const p = await pageFor(browser, 1350);
    const scenario = async (label, test) => { await test(); console.log(label); };
    const typeAdd = p.locator('[data-days-add=types]');
    const rangeAdd = p.locator('[data-days-add=ranges]');
    const apply = p.locator('[open] [type=submit]');
    const cancel = p.locator('[open] [data-days-cancel]');
    const remove = p.locator('[open] [data-days-remove]');
    const save = p.locator('[data-days-save] [type=submit]');
    const typeEdit = p.locator('[data-days-list=types] [data-days-action=edit]');
    const rangeEdit = p.locator('[data-days-list=ranges] [data-days-action=edit]');
    const typeTitle = p.locator('[data-days-label=eu]');
    const status = p.locator('[data-days-save] [role=status]');
    const savePlan = async () => {
        await save.click();
        await p.locator('[data-days-save]:not([aria-busy])').waitFor();
    };
    const confirm = () => p.once('dialog', d=>d.accept());
    const dismiss = () => p.once('dialog', d=>d.dismiss());
    await assertFit(p);
    await scenario('Scope, dialogs and invalid entries', async () => {
        await p.selectOption('[name=scope]', 'first');
        await p.click('[data-days-scope] button');
        await p.waitForURL(fixture+'?scope=first');
        await typeAdd.press('Enter');
        await apply.click();
        assert.match(await p.innerText('[open] [role=alert]'), /nombre/);
        await typeTitle.fill('Ohiko jardunaldia');
        dismiss();
        await p.keyboard.press('Escape');
        assert.equal(await typeTitle.inputValue(),'Ohiko jardunaldia');
        await p.fill('[data-days-label=es]', 'Jornada normal');
        await p.fill('[name="notes[es]"]', 'Desde el lunes <img src=x>');
        await p.selectOption('[name=symbol]', 'bridge');
        await p.click('[data-days-hour-add]');
        await p.fill('[name=from]', '09:30');
        await p.fill('[name=until]', '13:00');
        await p.click('[data-days-hour-add]');
        await p.locator('[name=from]').last().fill('11:30');
        await p.locator('[name=until]').last().fill('16:30');
        await apply.click();
        assert.match(await p.innerText('[open] [role=alert]'), /solapar/);
        await p.locator('[name=from]').last().fill('14:30');
        await apply.click();
        assert.equal(await typeEdit.count(),1);
        assert.equal(await p.locator('[data-days-list] img').count(),0);
        assert.match(await status.textContent(), /sin guardar/);
        assert.equal(await typeEdit.evaluate(n=>n===document.activeElement),true);
    });
    await scenario('Inclusive dates and exceptions', async () => {
        await rangeAdd.click();
        await p.fill('[name=start]', '2027-01-11');
        await p.fill('[name=end]', '2027-01-10');
        await apply.click();
        assert.match(await p.innerText('[open] [role=alert]'), /anterior/);
        await p.fill('[name=end]', '2027-01-15');
        await p.uncheck('[name=weekday][value="6"]');
        await p.uncheck('[name=weekday][value="7"]');
        await apply.click();
        await assertJanuary(p, false);
        await typeEdit.click();
        await remove.click();
        assert.match(await p.innerText('[open] [role=alert]'), /fechas/);
        await cancel.click();
        await rangeAdd.click();
        await p.selectOption('[name=type]', '');
        await p.fill('[name=start]', '2027-01-13');
        await apply.click();
        await assertJanuary(p, true);
        const rules = p.locator('[data-days-list=ranges] li');
        assert.equal(await rules.count(), 2);
        assert.match(await rules.first().innerText(), /11\/01\/2027.*12\/01\/2027/s);
        assert.match(await rules.last().innerText(), /14\/01\/2027.*15\/01\/2027/s);
        assert.equal(await rules.locator('[data-days-action=up],[data-days-action=down]').count(), 0);
        await januaryDay(p, 12).click();
        await p.selectOption('[data-preview-language]', 'eu');
        assert.match(await p.innerText('[data-preview-month]'), /urtarrila/i);
        assert.match(await p.innerText('[data-preview-grid]'), /Al\b.*Ar\b/s);
        assert.match(await assign(p, 'jornada-normal').innerText(), /Ohiko jardunaldia/);
        await p.selectOption('[data-preview-language]', 'es');
        assert.match(await assign(p, 'jornada-normal').innerText(), /Jornada normal/);
        assert.equal(await assign(p, 'jornada-normal').getAttribute('aria-pressed'), 'true');
        await januaryDay(p, 13).click();
        await assertSelection(p, '2027-01-13', '2027-01-13');
        await assign(p, 'jornada-normal').click();
        await assertJanuary(p, false);
        assert.equal(await rules.count(), 1);
        await januaryDay(p, 13).click();
        await assign(p, '').click();
        await assertJanuary(p, true);
        assert.equal(await rules.count(), 2);
        await p.click('[data-days-undo]');
        await assertJanuary(p, false);
        await p.click('[data-days-redo]');
        await assertJanuary(p, true);
    });
    await scenario('Preview follows calendar keys without publishing pending changes', async () => {
        await januaryDay(p, 13).click();
        for (const [key, day] of [['ArrowLeft', 12], ['ArrowRight', 13], ['ArrowDown', 20], ['ArrowUp', 13]]) {
            await p.keyboard.press(key);
            assert.equal(await januaryDay(p, day).evaluate(n => n === document.activeElement), true, key);
        }
        await januaryDay(p, 12).press('Enter');
        await assertSelection(p, '2027-01-12', '2027-01-12');
        assert.equal(await assign(p, 'jornada-normal').getAttribute('aria-pressed'), 'true');
        assert.equal(await preview(p).locator('img').count(), 0);
        assert.equal(requests, 0);
        assert.deepEqual(plans.first, empty('first'));
        assert.match(await status.textContent(), /sin guardar/);
    });
    await scenario('Drag selects in both directions. The palette alone edits the draft', async () => {
        const move = async day => {
            const box = await januaryDay(p, day).boundingBox();
            await p.mouse.move(box.x + box.width/2, box.y + box.height/2, {steps: 6});
        };
        for (const [first,last] of [[15,19],[19,15]]) {
            await januaryDay(p, 17).evaluate(button => button.scrollIntoView({block:'center'}));
            await move(first);
            await p.mouse.down();
            await move(last);
            assert.equal(await p.locator('[data-in-range]').count(), 5);
            await p.mouse.up();
            await assertSelection(p, '2027-01-15', '2027-01-19');
            await assertJanuary(p, true);
            assert.equal(await rangeEdit.count(), 2);
        }
        await assign(p, 'jornada-normal').click();
        for (const day of [15,16,17,18,19]) {
            assert.equal(await januaryDay(p, day).getAttribute('data-calendar-day-kind'), 'jornada-normal');
        }
        await p.click('[data-days-undo]');
        await assertJanuary(p, true);
        assert.equal(await januaryDay(p, 19).getAttribute('data-calendar-day-kind'), null);
        assert.equal(requests, 0);
    });
    await scenario('Two presses can span months, with keyboard selection, Escape and a single day', async () => {
        const picker = p.locator('[data-pick-dates]');
        await picker.click();
        await januaryDay(p, 29).press('Enter');
        await p.click('[data-month-step="1"]');
        await dayButton(p, '2027-02-02').press('Enter');
        assert.equal(await p.locator('dialog[open]').count(), 0);
        await assign(p, 'jornada-normal').click();
        await view(p, 12);
        for (const day of ['01-29','01-30','01-31','02-01','02-02']) {
            assert.equal(await dayButton(p, '2027-' + day).getAttribute('data-calendar-day-kind'), 'jornada-normal');
        }
        assert.equal(await dayButton(p, '2027-02-03').getAttribute('data-calendar-day-kind'), null);
        await p.click('[data-days-undo]');
        await view(p, 12);
        await assertJanuary(p, true);
        await picker.click();
        await januaryDay(p, 16).click();
        await p.keyboard.press('Escape');
        assert.equal(await picker.getAttribute('aria-pressed'),'false');
        await januaryDay(p, 17).click();
        await assertSelection(p, '2027-01-17', '2027-01-17');
        await view(p, 1);
        assert.equal(requests,0);
    });
    await scenario('Save and reopen', async () => {
        await savePlan();
        assert.match(await status.textContent(), /guardadas/);
        assert.equal(requests,1);
        assert.equal(plans.first.types[0].id,'jornada-normal');
        assert.deepEqual(plans.first.types[0].hours,[['09:30','13:00'], ['14:30','16:30']]);
        assert.deepEqual(plans.first.ranges.map(r => [r.start, r.end, r.type]), [
            ['2027-01-11','2027-01-12','jornada-normal'],
            ['2027-01-14','2027-01-15','jornada-normal'],
        ]);
        assert.equal(plans[''].lock_version,0);
        await p.reload();
        assert.equal(await rangeEdit.count(),2);
    });
    await scenario('Mobile and keyboard', async () => {
        for (const width of [320,390,768,1440]) {
            await p.setViewportSize({width,height:740});
            await assertFit(p);
            await inspectVisibleDay(p);
            assert(await save.isDisabled());
            await typeEdit.click();
            await assertFit(p);
            await p.keyboard.press('Escape');
            await rangeEdit.first().click();
            await assertFit(p);
            await cancel.click();
        }
        await typeEdit.click();
        await p.fill('[data-days-label=es]', 'Cambio');
        await apply.click();
        failure = 422;
        await savePlan();
        assert.match(await status.textContent(), /Tipo 1/);
        failure = 403;
        await savePlan();
        assert.equal(await save.isEnabled(),true);
        failure = 'offline';
        await savePlan();
        assert.match(await status.textContent(), /conexión/);
        failure = null;
        await savePlan();
        assert.equal(plans.first.lock_version,2);
        assert.equal(plans.first.types[0].id,'jornada-normal');
        assert.equal(plans.first.types[0].labels.es,'Cambio');
    });
    await scenario('No script, read-only and concurrent edits', async () => {
        for (const js of [false,true]) {
            canEdit = !js;
            const read = await pageFor(browser, 390, js);
            await read.goto(fixture+'?scope=first');
            assert.equal(await read.locator('[data-days-save]').isVisible(),false);
            assert.equal(await read.locator('[data-days-add]').first().isVisible(),false);
            assert.equal(await read.locator('[data-days-list=ranges] li').count(),2);
            if (js) {
                await inspectVisibleDay(read);
                assert.equal(await read.locator('[data-pick-dates]:visible,[data-pickable],[data-assign-day]:enabled').count(),0);
                assert.equal(await read.locator('[data-days-action]').count(), 0);
            }
            await read.close();
        }
        canEdit=true;
        for (let i=0; i<2; i++) {
            await rangeEdit.first().click();
            confirm();
            await remove.click();
        }
        await typeEdit.click();
        confirm();
        await remove.click();
        assert.equal(await typeEdit.count(),0);
        plans.first.lock_version++;
        await savePlan();
        assert.match(await status.textContent(), /Otra persona/);
        assert.equal(await save.isDisabled(),true);
        assert.equal(await p.locator('[data-days-compare]').isVisible(),true);
    });
    await scenario('An initial template can be published without editing or duplicating the plan', async () => {
        useTemplate = true;
        plans[''] = {...plans.first, scope:'', lock_version:0};
        const page = await pageFor(browser, 768);
        const button = page.locator('[data-days-save] [type=submit]');
        assert(await page.locator('[data-days-template]').isVisible());
        assert(await button.isEnabled());
        await button.click();
        await page.locator('[data-days-save]:not([aria-busy])').waitFor();
        assert(await button.isDisabled());
        assert(await page.locator('[data-days-template]').isHidden());
        assert.equal(plans[''].lock_version,1);
        assert.equal(plans[''].types.length,1);
        await page.reload();
        assert.equal(await page.locator('[data-days-template]').count(),0);
        assert(await button.isDisabled());
    });
    await scenario('Two years, a school year across December and a shorter replacement at the beginning', async () => {
        useTemplate = false;
        const normal = plans.first.types[0];
        const continuous = {...normal, id:'jornada-continua', labels:{es:'Jornada continua'}, symbol:'triangle'};
        const fullYear = {start:'2026-09-07', end:'2027-06-18', weekdays:[1,2,3,4,5,6,7], type:normal.id};
        const september = {...fullYear, end:'2026-09-30', type:continuous.id};
        const before = requests;
        plans[''] = {...empty(''), types:[normal, continuous], ranges:[fullYear]};
        const page = await pageFor(browser, 1920);
        const submit = page.locator('[data-days-save] [type=submit]');
        await view(page, 2);
        assert(await dayButton(page, '2026-09-30').isVisible());
        assert(await dayButton(page, '2026-10-01').isVisible());
        await view(page, 12);
        assert.equal(await preview(page).locator('button[data-day]:visible').count(), 365);
        await view(page, 24);
        assert.equal(await preview(page).locator('button[data-day]:visible').count(), 730);
        await dayButton(page, fullYear.start).click();
        await dayButton(page, fullYear.end).click({modifiers:['Shift']});
        await assertSelection(page, fullYear.start, fullYear.end);
        assert.equal(await assign(page, normal.id).getAttribute('aria-pressed'), 'true');
        assert(await submit.isDisabled());
        await assign(page, '').click();
        assert.equal(await page.locator('[data-days-list=ranges] li').count(), 0);
        await dayButton(page, fullYear.start).click();
        await dayButton(page, fullYear.end).click({modifiers:['Shift']});
        await assign(page, normal.id).click();
        assert.equal(await page.locator('[data-days-list=ranges] li').count(), 1);
        await dayButton(page, september.start).click();
        await dayButton(page, september.end).click({modifiers:['Shift']});
        await assign(page, continuous.id).click();
        const rules = page.locator('[data-days-list=ranges] li');
        assert.equal(await rules.count(), 2);
        assert.match(await rules.first().innerText(), /07\/09\/2026.*30\/09\/2026/s);
        assert.match(await rules.last().innerText(), /01\/10\/2026.*18\/06\/2027/s);
        assert.equal(await dayButton(page, '2026-09-30').getAttribute('data-calendar-day-kind'), continuous.id);
        assert.equal(await dayButton(page, '2026-10-01').getAttribute('data-calendar-day-kind'), normal.id);
        assert.equal(requests, before);
        await submit.click();
        await page.locator('[data-days-save]:not([aria-busy])').waitFor();
        assert.equal(requests, before + 1);
        assert.deepEqual(plans[''].ranges, [september, {...fullYear, start:'2026-10-01'}]);
        await page.reload();
        assert.equal(await rules.count(), 2);
        for (const width of [320,390,768,1440,1920]) {
            await page.setViewportSize({width,height:810});
            for (const months of [1,2,12,24]) {
                await view(page, months);
                await assertFit(page);
                assert(await submit.isDisabled());
            }
        }
        await page.close();
    });
    assert.deepEqual(errors,[]);
}

(async () => {
    const browser = await launch();
    try { await run(browser); }
    finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
