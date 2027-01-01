'use strict';

// node tests/SchoolPress/navigation.cjs · Chrome aislado con todas las rutas interceptadas.
const assert = require('node:assert/strict');
const path = require('node:path');
const {chromium} = require('playwright');

async function check(browser, base, lang, width) {
    const origin = 'https://schoolpress.test';
    const studio = base ? base + '/schoolpress' : '/egunkaria/ikasleak/';
    const ui = path.join(__dirname, '../../resources/schoolpress/ui');
    const page = await browser.newPage({viewport:{width,height:800},reducedMotion:'reduce'});
    page.setDefaultTimeout(5000);
    const errors = [], posts = [];
    page.on('pageerror', e => errors.push(e.message));
    page.on('dialog', d=>{errors.push(d.type());return d.dismiss();});
    const state = {
        role:base?'teacher':'student', actor:base?'teacher':'fox', csrf:'fixture',
        availableLanguages:['eu','es'], studentLanguages:['eu'], profiles:[],
        stories:[], issues:[], photos:[], canManagePhotos:!!base, podcast:true,
        identity:{shortName:'AZM?',name:'Agiña, zer moduz?',school:'Aginagako Herri Eskola',theme:'baserri'}
    };
    const cookie = {url:origin,name:'ls_wa_lang',value:'es',httpOnly:true};
    const session = {...cookie,name:'LS_WEBADMIN_SID',value:'fixture-session'};
    await page.context().addCookies(base?[cookie,session]:[]);
    let expired = false;
    await page.route('**/*', route => {
        const request = route.request();
        const url = new URL(request.url());
        const p = url.pathname;
        if (url.origin !== origin) return route.abort();
        if (request.method() === 'POST') posts.push(p);
        if (p === studio) return route.fulfill({path:path.join(ui,'index.html')});
        if (p === studio.replace(/\/$/,'')+'/api') {
            if (expired) return route.fulfill({status:401,json:{error:'expired'}});
            if (request.method() === 'POST') {
                if (base || request.postDataJSON().action !== 'logout' || request.headers()['x-csrf'] !== state.csrf)
                    return route.fulfill({status:403});
                state.role = 'guest';
            }
            return route.fulfill({json:state});
        }
        if (p === base+'/media/catalog') return route.fulfill({json:{
            ok:true, pagination:{}, items:[{public_id:'sample',title:'Irudia',thumbnail:{url:base+'/media/file'}}]
        }});
        if (p === base || p === base+'/login') return route.fulfill({contentType:'text/html',body:'WebAdmin'});
        if (/^\/assets\/egunkaria\/[\w-]+\.(js|css)$/.test(p)) return route.fulfill({path:path.join(ui,path.basename(p))});
        return route.fulfill({status:204});
    });
    await page.goto(origin+studio+'?lang='+lang+'&next=https://other.test');
    await page.locator('#stage .dashboard').waitFor();
    const back = page.locator('a[data-do=panel]');
    const exit = page.locator('button[data-do=logout]');
    if (base) {
        assert.equal(await exit.count(),0);
        assert.equal(await back.getAttribute('href'),base);
        assert.equal(await back.textContent().then(s=>s.trim()),lang==='eu'?'Panelera itzuli':'Volver al panel');
        assert.equal(await back.locator('.page-arrow-back[aria-hidden=true]').count(),1);
        assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
        if (width>550) {
            await page.locator('[data-do=photos]').click();
            await page.locator('.photo-card input[type=checkbox]').check();
            await back.click();
            await page.locator('#popup .cancel').click();
            await page.locator('.photo-card input:checked').waitFor();
            assert.equal(new URL(page.url()).pathname,studio);
            await back.click();
            await page.locator('#popup .confirm').click();
        } else {
            await back.press('Enter');
        }
        await page.waitForURL(origin+base);
        const cookies = await page.context().cookies();
        for (const original of [cookie,session]) {
            assert.equal(cookies.find(c=>c.name===original.name).value,original.value);
        }
        // Una sesión caducada mantiene la redirección al acceso de la ruta configurada.
        expired = true;
        await page.goto(origin+studio);
        await page.waitForURL(origin+base+'/login');
        assert.deepEqual(posts,[]);
    } else {
        assert.equal(await back.count(),0);
        await exit.click();
        await page.locator('#stage .entry').waitFor();
        assert.equal(await exit.count(),0);
        assert.deepEqual(posts,['/egunkaria/ikasleak/api']);
    }
    assert.deepEqual(errors,[]);
    await page.close();
}

(async()=>{
    const browser = await chromium.launch({channel:'chrome',headless:true});
    try {
        await check(browser,'/admin','eu',320);
        await check(browser,'/panel','es',360);
        await check(browser,'/panel','es',1280);
        await check(browser,'','eu',390);
        console.log('OK: teacher return, custom panel, language, pending changes and pupil logout');
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
