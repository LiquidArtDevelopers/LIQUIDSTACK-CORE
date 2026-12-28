import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
const source = await readFile(new URL('../../../resources/js/_moduleImageGrid01.js', import.meta.url), 'utf8');
const {default: initImageGrid} = await import('data:text/javascript;base64,' + Buffer.from(
  source.replace("import gsap from 'gsap';", 'const gsap = { core: { globals: () => ({}) } };')
).toString('base64'));

function fixture() {
  const doc = Object.assign(new EventTarget(), {
    defaultView: new EventTarget(), location: {origin: 'https://example.test'},
  });
  const link = {
    href: '/original.avif',
    setAttribute(name, value) { this[name] = value; },
    removeAttribute(name) { delete this[name]; },
  };
  const attributes = {src: 'assets/main.avif', width: '600', srcset: ''};
  const image = {ownerDocument: doc, parentElement: link, getAttribute: name => attributes[name]};
  const selector = 'a[data-grid-image-link] > img';
  doc.querySelectorAll = query => query === selector ? [image] : [];
  doc.querySelector = query => doc.querySelectorAll(query)[0];
  return {doc, link, attributes};
}

test('Gallery follows the largest current derivative after an inline edit or a language change', () => {
  const {doc, link, attributes} = fixture();
  const cleanup = initImageGrid(doc);
  attributes.srcset = 'assets/old.avif 1200w, assets/small.avif 400w, assets/new.avif 1200w';
  doc.dispatchEvent(new Event('liquidstack:inlineupdated'));
  assert.equal(link.href, 'https://example.test/assets/new.avif');
  attributes.srcset = 'assets/small.avif 400w';
  attributes.src = 'assets/localized.avif';
  doc.defaultView.dispatchEvent(new Event('app:languagechange'));
  assert.equal(link.href, 'https://example.test/assets/localized.avif');
  cleanup();
});

test('Invalid media and discarded grid instances never leave stale active destinations', () => {
  const {doc, link, attributes} = fixture();
  const first = initImageGrid(doc);
  const active = initImageGrid(doc);
  first();
  attributes.srcset = 'javascript:bad 1200w, ../outside.avif 1600w, https://user@example.test/item.avif 2000w';
  doc.dispatchEvent(new Event('liquidstack:inlineupdated'));
  assert.equal(link.href, 'https://example.test/assets/main.avif');
  attributes.src = '';
  doc.dispatchEvent(new Event('liquidstack:inlineupdated'));
  assert.equal(link.href, undefined);
  active();
  attributes.src = 'assets/late.avif';
  doc.defaultView.dispatchEvent(new Event('app:languagechange'));
  doc.dispatchEvent(new Event('liquidstack:inlineupdated'));
  assert.equal(link.href, undefined);
});

test('A photo survives rapid reopen and releases its focus and media on language changes and disposal', () => {
  const {doc, link, attributes} = fixture();
  const stage = {replaceChildren(image) { this.image = image; }};
  const controls = {
    '[data-grid-close]': new EventTarget(),
    '[data-grid-caption]': {},
    '[data-grid-position]': {},
    '[data-grid-stage]': stage,
  };
  const dialog = Object.assign(new EventTarget(), {
    ownerDocument: doc, open: false, setAttribute() {},
    showModal() { this.open = true; },
    close() { this.open = false; },
    querySelector: key => controls[key],
  });
  const grid = {
    querySelector: key => key.endsWith('.moduleImageGrid01-viewer') ? dialog : null,
    querySelectorAll: () => [link],
  };
  const [thumb] = doc.querySelectorAll('a[data-grid-image-link] > img');
  thumb.alt = 'A river';
  Object.assign(link, {
    closest: () => grid, isConnected: true, querySelector: () => thumb,
    parentElement: {querySelector: () => null},
    focus(options) { this.restored = options.preventScroll; },
  });
  doc.closest = () => link;
  doc.createElement = () => new EventTarget();
  const click = (ctrlKey = false) => doc.dispatchEvent(Object.assign(new Event('click', {cancelable: true}), {ctrlKey}));
  const cleanup = initImageGrid(doc);
  assert.equal(click(true), true);
  assert.equal(dialog.open, false);
  assert.equal(click(), false);
  assert.equal(stage.image.alt, thumb.alt);
  controls['[data-grid-close]'].dispatchEvent(new Event('click'));
  assert.ok(link.restored);
  assert.equal(dialog.open, false);
  assert.equal(click(), false);
  dialog.dispatchEvent(new Event('close'));
  assert.equal(dialog.open, true);
  attributes.src = 'assets/eu.avif';
  doc.defaultView.dispatchEvent(new Event('app:languagechange'));
  assert.equal(dialog.open, false);
  assert.equal(stage.image, undefined);
  assert.equal(click(), false);
  assert.equal(stage.image.src, 'https://example.test/assets/eu.avif');
  cleanup();
  assert.equal(dialog.open, false);
  assert.equal(stage.image, undefined);
  assert.equal(click(), true);
});
