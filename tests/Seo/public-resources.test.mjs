import test from 'node:test';
import assert from 'node:assert/strict';
import {EventEmitter} from 'node:events';
import {watchPublicResources} from '../../.codex/skills/seo-content/scripts/public-resources.mjs';

const origin = 'https://example.test';
const service = 'https://webda.eus/apis/cookielad';
const respond = (page, path, status = 200, domain = origin) => page.emit('response', {
    url: () => path + '?key=private-value', status: () => status,
    request: () => ({resourceType: () => 'fetch'}),
    json: async () => ({valid: true, domain}),
});

test('CookieLAD is optional and cleanup allows a second visit', async () => {
    const page = new EventEmitter();
    await watchPublicResources(page, origin)();
    const finish = watchPublicResources(page, origin, {cookieLad: true});
    respond(page, service + '/loader.js');
    respond(page, service + '/api/validate-key.php');
    await finish();
    assert.equal(page.listenerCount('requestfailed') + page.listenerCount('response'), 0);
});

test('detects local requests, missing or duplicate calls and domain mismatch without logging credentials', async () => {
    const page = new EventEmitter();
    const finish = watchPublicResources(page, origin, {cookieLad: true});
    respond(page, origin + '/catalog/api/validate-key.php', 503);
    respond(page, service + '/api/validate-key.php', 200, 'https://other.test');
    respond(page, service + '/api/validate-key.php');
    await assert.rejects(finish(), err => {
        for (const word of ['503', 'origen', 'cargas 0', 'proveedor 2', 'locales 1']) assert.ok(err.message.includes(word));
        return !err.message.includes('private-value');
    });
});
