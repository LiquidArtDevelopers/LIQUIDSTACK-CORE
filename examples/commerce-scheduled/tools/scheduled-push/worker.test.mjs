import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { runInNewContext } from 'node:vm';
import { deliver } from './worker.mjs';
import webpush from 'web-push';

const vapid = webpush.generateVAPIDKeys();
const env = {
    SCHEDULED_PUSH_ENABLED: '1',
    SCHEDULED_PUSH_SUBJECT: 'mailto:ops@example.test',
    SCHEDULED_PUSH_PUBLIC_KEY: vapid.publicKey,
    SCHEDULED_PUSH_PRIVATE_KEY: vapid.privateKey
};
const task = {
    subscription: {
        endpoint: 'https://updates.push.services.mozilla.com/wpush/v2/testing',
        keys: { p256dh: webpush.generateVAPIDKeys().publicKey, auth: Buffer.alloc(16, 1).toString('base64url') },
        extra: 'sensitive'
    },
    unread: 2, locale: 'eu', body: 'never sent'
};

test('prepares an encrypted request without network access or message text', async () => {
    let details;
    const result = await deliver(task, env, async (sub, payload, options) => {
        assert.deepEqual(JSON.parse(payload), { type: 'scheduled.chat', unread: 2, locale: 'eu' });
        assert.equal(sub.extra, undefined);
        details = webpush.generateRequestDetails(sub, payload, options);
    });
    assert.equal(result, 'sent');
    assert.equal(details.method, 'POST');
    assert.equal(details.headers.Topic, 'scheduled-chat');
    assert.ok(details.body.length > 50);
    assert.ok(!details.body.includes('scheduled.chat'));
});

test('rejects invalid providers and missing activation and handles provider failures', async () => {
    let calls = 0;
    const fail = async () => { calls++; };
    for (const endpoint of ['http://localhost/x', 'https://fcm.googleapis.com@x.test/fcm', 'https://web.push.apple.com:8080/a']) {
        assert.equal(await deliver({ ...task, subscription: { ...task.subscription, endpoint } }, env, fail), 'gone');
    }
    assert.equal(await deliver(task, {}, fail), 'retry');
    assert.equal(calls, 0);
    for (const statusCode of [404, 410, 429, 500]) {
        const status = await deliver(task, env, async () => { throw { statusCode }; });
        assert.equal(status, [404, 410].includes(statusCode) ? 'gone' : 'retry');
    }
});

test('service worker updates badge, opens a local thread only and does not intercept requests', async () => {
    const events = {}, urls = [], alerts = [], counters = [];
    runInNewContext(await readFile(new URL('../../public/assets/scheduled-push/sw.js', import.meta.url), 'utf8'), {
        self: {
            location: {href:'https://demo.test/assets/scheduled-push/sw.js?es=/talleres/&eu=/eu/tailerrak/&en=//evil.test/'},
            addEventListener: (name, handler) => { events[name] = handler; },
            registration: { showNotification: (title, metadata) => alerts.push({ title, metadata }) },
            navigator: { setAppBadge: count => counters.push(count) },
            clients: { matchAll: async () => [], openWindow: path => urls.push(path) }
        }, URL
    });
    let pending;
    const waitUntil = promise => { pending = promise; };
    events.push({ waitUntil, data: { json: () => ({ ...task, type:'scheduled.chat' }) } });
    await pending;
    assert.equal(alerts[0].title, 'Ikastaroak');
    assert.ok(!JSON.stringify(alerts).includes('never sent'));
    assert.deepEqual(counters, [2]);
    assert.equal(events.fetch, undefined);
    for (const data of [alerts[0].metadata.data,{path:'https://example.test/'},{locale:'en'}]) {
        events.notificationclick({ waitUntil, notification: { close() {}, data } });
        await pending;
    }
    assert.deepEqual(urls, ['/eu/tailerrak/#chat', '/talleres/#chat', '/talleres/#chat']);
});
