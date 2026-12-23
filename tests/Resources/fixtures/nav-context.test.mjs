import assert from 'node:assert/strict';
import {test} from 'node:test';
import initNavMegamenuContext from '../../../resources/js/_navMegamenuContext.mjs';

const flush = () => new Promise(resolve => setImmediate(resolve));
const signedIn = {authenticated: true, permissions: ['portal', 'documents.read', 'communications.read']};
const guest = {authenticated: false, permissions: []};
class Target extends EventTarget {
  listeners = new Map();
  addEventListener(type, listener, options) {
    super.addEventListener(type, listener, options);
    if (!this.listeners.has(type)) this.listeners.set(type, new Set());
    this.listeners.get(type).add(listener);
  }
  removeEventListener(type, listener, options) {
    super.removeEventListener(type, listener, options);
    this.listeners.get(type)?.delete(listener);
  }
  count() { return [...this.listeners.values()].reduce((total, set) => total + set.size, 0); }
}
class Node {
  constructor(attributes = {}) { this.attributes = new Map(Object.entries(attributes)); this.hidden = true; this.inert = true; }
  getAttribute(name) { return this.attributes.get(name) ?? null; }
  setAttribute(name, value) { this.attributes.set(name, String(value)); }
  removeAttribute(name) { this.attributes.delete(name); }
  contains(value) { return value === this || value === this.child; }
}
function response(value, overrides = {}) {
  return {ok: true, status: 200, redirected: false, url: 'https://club.test/_liquidstack/accounts/context',
    headers: {get: () => 'application/json; charset=utf-8'}, json: async () => value, ...overrides};
}
function fixture(options = {}) {
  const doc = new Target(); doc.visibilityState = 'visible'; doc.activeElement = null;
  const view = new Target(); doc.defaultView = view;
  view.location = new URL('https://club.test/atletismo/'); view.AbortController = AbortController;
  const calls = [], timers = new Map(); let nextTimer = 0;
  view.setTimeout = (callback, milliseconds) => { const id = ++nextTimer; timers.set(id, {callback, milliseconds}); return id; };
  view.clearTimeout = id => timers.delete(id);
  view.fetch = (url, init) => new Promise((resolve, reject) => calls.push({url, init, resolve, reject}));
  const nodes = options.nodes ?? [
    new Node({'data-menu-when': 'guest'}),
    new Node({'data-menu-when': 'authenticated'}),
    new Node({'data-menu-when': 'authenticated', 'data-menu-permission': 'portal'}),
    new Node({'data-menu-when': 'authenticated', 'data-menu-permission': 'documents.read'}),
    new Node({'data-menu-when': 'always', 'data-menu-permission': 'communications.read'}),
  ];
  const publicNode = new Node(); publicNode.hidden = false; publicNode.inert = false;
  const menu = new Node(options.source === null ? {} : {'data-menu-context-source': options.source ?? '/_liquidstack/accounts/context'});
  menu.querySelectorAll = () => nodes;
  const label = {focusCalls: 0, focus() { this.focusCalls += 1; doc.activeElement = this; }};
  const nav = {ownerDocument: doc, querySelector(selector) {
    if (selector === '.megamenu[data-menu-context-source]') return menu.attributes.has('data-menu-context-source') ? menu : null;
    if (selector === '#toggleLabel') return label;
    return null;
  }};
  const result = {nav, menu, nodes, publicNode, label, view, doc, calls, timers,
    async resolve(index, value, overrides) { calls[index].resolve(response(value, overrides)); await flush(); },
    tick() { for (const [id, timer] of [...timers]) { timers.delete(id); timer.callback(); } },
  };
  result.api = initNavMegamenuContext(nav);
  return result;
}
const hidden = fixture => fixture.nodes.map(node => node.hidden);

test('legacy and empty menus neither fetch nor install context listeners', async () => {
  for (const options of [{source: null}, {nodes: []}]) {
    const f = fixture(options); await f.api.refresh(); await flush();
    assert.equal(f.calls.length, 0); assert.equal(f.view.count(), 0); assert.equal(f.doc.count(), 0);
    assert.equal(f.publicNode.hidden, false); f.api.dispose();
  }
});

test('one initial read is reused when the menu opens before it resolves', async t => {
  const f = fixture(); t.after(() => f.api.dispose());
  const first = f.api.refresh(), second = f.api.refresh();
  assert.equal(first, second); await flush(); assert.equal(f.calls.length, 1);
  assert.equal(f.calls[0].url, 'https://club.test/_liquidstack/accounts/context');
  assert.equal(f.calls[0].init.method, 'GET'); assert.equal(f.calls[0].init.credentials, 'same-origin');
  assert.equal(f.calls[0].init.cache, 'no-store'); assert.equal(f.calls[0].init.headers.Accept, 'application/json');
  await f.resolve(0, guest);
  assert.deepEqual(hidden(f), [false, true, true, true, true]);
  assert.equal(f.nodes[0].inert, false); assert.equal(f.publicNode.hidden, false); assert.equal(f.timers.size, 0);
});

test('a signed-in reader sees only links permitted by the current context', async t => {
  const f = fixture(); t.after(() => f.api.dispose()); await flush();
  await f.resolve(0, {authenticated: true, permissions: ['documents.read']});
  assert.deepEqual(hidden(f), [true, false, true, false, true]);
  assert.equal(f.nodes[3].inert, false); assert.equal(f.publicNode.inert, false);
});

test('an authenticated identity without grants cannot expose permission-bound links', async t => {
  const f = fixture(); t.after(() => f.api.dispose()); await flush();
  await f.resolve(0, {authenticated: true, permissions: []});
  assert.deepEqual(hidden(f), [true, false, true, true, true]);
});

test('revocation hides old links and returns focus from a newly hidden item to the menu control', async t => {
  const f = fixture(); t.after(() => f.api.dispose()); await flush(); await f.resolve(0, signedIn);
  f.nodes[3].child = {}; f.doc.activeElement = f.nodes[3].child;
  const next = f.api.refresh(); await flush(); await f.resolve(1, guest); await next;
  assert.deepEqual(hidden(f), [false, true, true, true, true]); assert.equal(f.label.focusCalls, 1);
  assert.equal(f.doc.activeElement, f.label); assert.equal(f.publicNode.hidden, false);
});

for (const [name, value] of [
  ['null', null], ['extra identity', {...signedIn, email: 'fixture@example.invalid'}],
  ['missing grants', {authenticated: true}], ['truthy auth', {authenticated: 'yes', permissions: []}],
  ['guest grants', {authenticated: false, permissions: ['portal']}],
  ['invalid grant', {authenticated: true, permissions: ['<script>']}],
  ['unbounded grant list', {authenticated: true, permissions: Array(257).fill('portal')}],
]) test(`malformed context (${name}) fails closed without affecting public links`, async t => {
  const f = fixture(); t.after(() => f.api.dispose()); await flush(); await f.resolve(0, value);
  assert(f.nodes.every(node => node.hidden && node.inert)); assert.equal(f.publicNode.hidden, false);
  assert.equal(f.menu.getAttribute('data-menu-context-state'), 'unavailable');
});

for (const [name, overrides] of [
  ['HTTP 503', {ok: false, status: 503}], ['redirect', {redirected: true}],
  ['foreign response', {url: 'https://foreign.test/_liquidstack/accounts/context'}],
  ['different response path', {url: 'https://club.test/area-socio/acceso/'}],
  ['HTML response', {headers: {get: () => 'text/html'}}],
  ['bad JSON', {json: async () => { throw new SyntaxError('bad'); }}],
]) test(`a failed context read (${name}) cannot expose private links`, async t => {
  const f = fixture(); t.after(() => f.api.dispose()); await flush(); await f.resolve(0, signedIn, overrides);
  assert(f.nodes.every(node => node.hidden)); assert.equal(f.publicNode.hidden, false);
});

test('invalid and cross-origin sources never receive a request', async () => {
  for (const source of ['https://foreign.test/context', '//foreign.test/context', 'javascript:alert(1)', '/context#secret', 'https://u:p@club.test/context']) {
    const f = fixture({source}); await flush(); assert.equal(f.calls.length, 0);
    assert(f.nodes.every(node => node.hidden)); f.api.dispose();
  }
});

test('network failures and synchronous transport errors settle and allow another attempt', async t => {
  const f = fixture(); t.after(() => f.api.dispose()); await flush();
  f.calls[0].reject(new TypeError('offline')); await flush(); assert(f.nodes.every(node => node.hidden));
  const fetch = f.view.fetch; f.view.fetch = () => { throw new TypeError('transport'); };
  await f.api.refresh(); assert.equal(f.menu.getAttribute('data-menu-context-state'), 'unavailable');
  f.view.fetch = fetch; const pending = f.api.refresh(); await flush(); await f.resolve(1, signedIn); await pending;
  assert.deepEqual(hidden(f), [true, false, false, false, false]);
});

test('last request wins even when an obsolete fetch ignores its aborted signal', async t => {
  const f = fixture(); t.after(() => f.api.dispose()); await flush();
  f.view.dispatchEvent(new Event('focus')); await flush(); assert.equal(f.calls.length, 2);
  assert.equal(f.calls[0].init.signal.aborted, true); await f.resolve(1, guest); await f.resolve(0, signedIn);
  assert.deepEqual(hidden(f), [false, true, true, true, true]);
});

test('timeout aborts, hides context links, ignores its late response, and permits recovery', async t => {
  const f = fixture(); t.after(() => f.api.dispose()); await flush();
  assert.equal([...f.timers.values()][0].milliseconds, 12000); f.tick();
  assert.equal(f.calls[0].init.signal.aborted, true); assert(f.nodes.every(node => node.hidden));
  await f.resolve(0, signedIn); assert(f.nodes.every(node => node.hidden));
  const pending = f.api.refresh(); await flush(); await f.resolve(1, signedIn); await pending;
  assert.deepEqual(hidden(f), [true, false, false, false, false]);
});

test('reactive language changes cancel old reads and preserve the bindings and URLs owned by translation', async t => {
  const f = fixture(); t.after(() => f.api.dispose()); await flush(); await f.resolve(0, signedIn);
  const pending = f.api.refresh(); await flush();
  f.view.dispatchEvent(new Event('app:beforelanguagechange')); assert(f.nodes.every(node => node.hidden));
  f.nodes[3].label = 'Dokumentuak'; f.nodes[3].href = '/eu/bazkide-gunea/klubeko-dokumentuak/';
  f.view.dispatchEvent(new Event('app:languagechange')); await flush(); await f.resolve(2, signedIn);
  await f.resolve(1, guest); await pending;
  assert.equal(f.nodes[3].hidden, false); assert.equal(f.nodes[3].label, 'Dokumentuak');
  assert.equal(f.nodes[3].href, '/eu/bazkide-gunea/klubeko-dokumentuak/');
});

test('pageshow, focus and becoming visible revalidate; hidden tabs do not start reads', async t => {
  const f = fixture(); t.after(() => f.api.dispose()); await flush(); await f.resolve(0, signedIn);
  f.doc.visibilityState = 'hidden'; f.doc.dispatchEvent(new Event('visibilitychange')); await flush(); assert.equal(f.calls.length, 1);
  f.doc.visibilityState = 'visible'; f.doc.dispatchEvent(new Event('visibilitychange')); await flush(); assert.equal(f.calls.length, 2);
  f.view.dispatchEvent(new Event('pageshow')); await flush(); assert.equal(f.calls.length, 3);
  f.view.dispatchEvent(new Event('focus')); await flush(); assert.equal(f.calls.length, 4);
  assert.equal(f.calls[1].init.signal.aborted, true); assert.equal(f.calls[2].init.signal.aborted, true);
  await f.resolve(3, guest); assert.deepEqual(hidden(f), [false, true, true, true, true]);
});

test('invalid item conditions and contradictory guest permissions stay hidden', async t => {
  const f = fixture({nodes: [new Node({'data-menu-when': 'other'}),
    new Node({'data-menu-permission': ''}), new Node({'data-menu-when': 'guest', 'data-menu-permission': 'portal'})]});
  t.after(() => f.api.dispose()); await flush(); await f.resolve(0, signedIn); assert(f.nodes.every(node => node.hidden));
});

test('cleanup aborts pending reads, removes lifecycle listeners and remains idempotent', async () => {
  const f = fixture(); await flush(); f.api.dispose(); f.api.dispose();
  assert.equal(f.calls[0].init.signal.aborted, true); assert.equal(f.timers.size, 0);
  assert.equal(f.view.count(), 0); assert.equal(f.doc.count(), 0); assert(f.nodes.every(node => node.hidden && node.inert));
  assert.equal(f.menu.getAttribute('data-menu-context-state'), null);
  f.view.dispatchEvent(new Event('focus')); await f.resolve(0, signedIn); await f.api.refresh();
  assert.equal(f.calls.length, 1); assert(f.nodes.every(node => node.hidden)); assert.equal(f.publicNode.hidden, false);
});

test('disposing during the initialization turn does not start a deferred request', async () => {
  const f = fixture(); f.api.dispose(); await flush();
  assert.equal(f.calls.length, 0); assert.equal(f.timers.size, 0);
  assert.equal(f.view.count(), 0); assert.equal(f.doc.count(), 0);
});

test('a second initialization disposes the previous context rather than adding listeners', async () => {
  const f = fixture(); await flush();
  const second = initNavMegamenuContext(f.nav); await flush();
  assert.equal(f.calls[0].init.signal.aborted, true); assert.equal(f.view.count(), 4); assert.equal(f.doc.count(), 1);
  f.view.dispatchEvent(new Event('focus')); await flush(); assert.equal(f.calls.length, 3);
  await f.resolve(0, signedIn); await f.resolve(1, signedIn); await f.resolve(2, guest);
  assert.deepEqual(hidden(f), [false, true, true, true, true]); second.dispose();
});
