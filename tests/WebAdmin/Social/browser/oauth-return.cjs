'use strict';
// node tests/WebAdmin/Social/browser/oauth-return.cjs with playwright-core in NODE_PATH.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {randomBytes} = require('node:crypto');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright-core');
const root = path.resolve(__dirname, '../../../..');
const app = 'https://example.test';
const id = randomBytes(16).toString('hex');
const dispatch = input => execFileSync(process.env.PHP_BINARY || 'php', [path.join(__dirname, 'oauth-return.php'), id], {
    input: JSON.stringify(input), encoding: 'utf8'
});

(async () => {
    const browser = await chromium.launch({executablePath: process.env.CHROME_BIN, headless: true});
    dispatch({path: 'init'});
    try {
        for (const javaScriptEnabled of [true, false]) {
            const page = await browser.newPage({javaScriptEnabled, viewport: {width: 390, height: 780}});
            page.setDefaultTimeout(5000);
            const observed = [];
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            await page.context().addCookies([{
                name: 'admin_fixture', value: 'ready', url: app, httpOnly: true, secure: true, sameSite: 'Strict'
            }]);
            await page.route('**/*', async route => {
                const request = route.request();
                const url = new URL(request.url());
                if (url.origin === 'https://www.instagram.com' && url.pathname === '/oauth/authorize') {
                    const state = url.searchParams.get('state');
                    assert.match(state, /^[a-f0-9]{64}$/);
                    assert.equal(url.searchParams.get('redirect_uri'), app + '/admin/social/callback');
                    return route.fulfill({
                        contentType: 'text/html',
                        body: '<!doctype html><a href="' + app + '/admin/social/callback?error=access_denied&amp;state=' + state + '">Cancel</a>'
                    });
                }
                if (url.origin !== app) return route.abort();
                if (/^\/assets\/modules\/webadmin\/webadmin(-social)?\.(js|css)$/.test(url.pathname)) {
                    return route.fulfill({
                        contentType: url.pathname.endsWith('.js') ? 'application/javascript' : 'text/css',
                        body: fs.readFileSync(path.join(root, 'modules/webadmin/published/assets', path.basename(url.pathname)))
                    });
                }
                if (!url.pathname.startsWith('/admin/social')) return route.fulfill({status: 404});
                const headers = await request.allHeaders();
                const loggedIn = headers.cookie?.includes('admin_fixture=ready') ?? false;
                const post = JSON.parse(dispatch({
                    path: url.pathname, method: request.method(), loggedIn, origin: headers.origin || '',
                    query: Object.fromEntries(url.searchParams), form: Object.fromEntries(new URLSearchParams(request.postData() || ''))
                }));
                observed.push([request.method(), url.pathname, loggedIn, post.status]);
                await route.fulfill(post);
            });
            try {
                await page.goto(app + '/admin/social');
                await page.getByText('Conectar Instagram', {exact: true}).first().click();
                if (!javaScriptEnabled) await page.locator('[data-social-start]').click();
                await page.getByText('Cancel', {exact: true}).click();
                if (!javaScriptEnabled) await page.locator('[data-social-bridge] button').click();
                await page.locator('form[action$="/social/callback"] button').click();
                await page.getByText(/Has cancelado la conexión/).waitFor();
                assert.deepEqual(observed.filter(event => /callback|confirm/.test(event[1])), [
                    ['GET', '/admin/social/callback', false, 200],
                    ['POST', '/admin/social/confirm', true, 200],
                    ['POST', '/admin/social/callback', true, 303]
                ]);
                assert.deepEqual(errors, []);
                console.log('SameSite=Strict, cancel and return OK', javaScriptEnabled ? 'JS' : 'SSR');
            } catch (error) {
                console.error(observed);
                throw error;
            } finally { await page.close(); }
        }
    } finally {
        await browser.close();
        dispatch({path: 'finish'});
    }
})().catch(err => { console.error(err); process.exitCode = 1; });
