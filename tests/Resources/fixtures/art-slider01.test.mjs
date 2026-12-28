import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import {photoFrame, pointerRatio} from '../../../resources/js/_photoFrame.mjs';

// Keep the real resource lifecycle. Replace only browser layout and the
// external animation engine, so no frame, network or browser session is used.
const script = readFileSync(new URL('../../../resources/js/_artSlider01.js', import.meta.url), 'utf8')
  .replace(/^import .*;$/gm, '').replace('export default function', 'function');
const galleryScript = readFileSync(new URL('../../../resources/js/_artSlider01Gallery.js', import.meta.url), 'utf8')
  .replace(/^import .*;$/gm, '').replace(/^export \{\s*photoFrame\s*\};$/gm, '')
  .replace(/export (default )?function/g, 'function');

function slider(heights) {
  const element = () => {
    const attributes = new Map();
    return {
      style: {},
      getAttribute: name => attributes.get(name) ?? null,
      setAttribute: (name, value) => attributes.set(name, value),
      hasAttribute: name => attributes.has(name),
      removeAttribute: name => attributes.delete(name),
    };
  };
  const track = element();
  const prev = new EventTarget(), next = new EventTarget();
  const selectors = {'.artSlider01-track': track, '.artSlider01-nav .prev': prev, '.artSlider01-nav .next': next};
  const slides = heights.map(offsetHeight => Object.assign(element(), {offsetHeight, offsetWidth: 100}));
  const root = {...element(), querySelector: key => selectors[key], querySelectorAll: () => slides};
  return {root, slides, track, prev, next};
}

test('two sliders retain independent controls, tallest translated card, inertia and cleanup', () => {
  const observers = [], movements = [];
  const tween = {progress() {}, kill() {}, restart() {}};
  const gsap = {
    utils: {wrap: () => n => n, snap: (_, n) => n},
    registerPlugin() {}, set() {}, delayedCall: () => tween, getProperty: () => 0, killTweensOf() {},
    to(proxy, options) {
      if (options.x) movements.push([proxy.id, options.x]);
      return tween;
    },
  };
  let proxyId = 0;
  const runtime = {
    gsap, window: new EventTarget(), document: {createElement: () => ({id: ++proxyId})},
    InertiaPlugin: {}, Draggable: class { kill() {} },
    ResizeObserver: class {
      constructor(callback) { observers.push(this); this.callback = callback; this.slides = new Set(); }
      observe(card) { this.slides.add(card); }
      disconnect() { this.slides.clear(); }
    },
  };
  vm.runInNewContext(script, runtime);
  const a = slider([120, 180, 90]), b = slider([140, 80]), single = slider([50]);
  const dispose = runtime.initArtSlider01({querySelectorAll: () => [a.root, b.root, single.root]});
  assert.equal(observers.length, 2);
  assert.equal(single.root.hasAttribute('data-art-slider-ready'), false);
  assert.equal(a.track.style.height, '180px');
  assert.equal(b.track.style.height, '140px');
  a.prev.dispatchEvent(new Event('click'));
  b.next.dispatchEvent(new Event('click'));
  assert.deepEqual(movements, [[1, 100], [2, -100]]);
  a.slides[2].offsetHeight = 210;
  observers[0].callback();
  assert.equal(a.track.style.height, '210px');
  assert.equal(b.track.style.height, '140px');
  assert.equal(movements.length, 2);
  dispose();
  a.prev.dispatchEvent(new Event('click'));
  b.next.dispatchEvent(new Event('click'));
  assert.equal(movements.length, 2);
  assert.ok(observers.every(observer => observer.slides.size === 0));
  assert.ok([a, b].every(({root}) => !root.hasAttribute('data-art-slider-ready')));
});

function galleryFixture(name, count = 1) {
  const {root, slides, track, prev, next} = slider(Array(count).fill(100));
  const button = new EventTarget();
  const dialog = Object.assign(new EventTarget(), {
    clientWidth: 1024, clientHeight: 640, open: false,
    querySelector: () => button,
    prepend(image) { this.photo = image; },
    showModal() { this.open = true; },
    close() { this.open = false; this.dispatchEvent(new Event('close')); },
  });
  const thumb = {alt: name, getAttribute: field => ({width: '900', height: '1200', src: '/' + name})[field]};
  const link = {querySelector: () => thumb, focus() { this.focused = true; }};
  const rail = Object.assign(new EventTarget(), track, {
    querySelectorAll: () => slides, closest: () => link, firstElementChild: slides[0],
    scrollWidth: count * 100, clientWidth: 100, scrollLeft: 0,
    scrollTo({left}) { this.scrollLeft = left; },
  });
  const playback = Object.assign(new EventTarget(), {querySelectorAll: () => [{}, {}]});
  const parts = {
    '.artSlider01-track': rail, '.artSlider01-nav .prev': prev, '.artSlider01-nav .next': next,
    '.artSlider01-viewer': dialog, '.artSlider01-playback': playback,
  };
  root.querySelector = selector => parts[selector];
  root.matches = selector => selector === '.artSlider01--gallery';
  return {root, rail, dialog, button, link, next, playback};
}

test('photo galleries isolate the modal, pan in both axes and dispose without breaking another instance', () => {
  const reduced = Object.assign(new EventTarget(), {matches: true});
  const controls = [];
  const runtime = {
    photoFrame, pointerRatio,
    AbortController, window: Object.assign(new EventTarget(), {matchMedia: () => reduced}),
    document: {createElement: () => Object.assign(new EventTarget(), {
      removeAttribute(key) { delete this[key]; }, remove() { this.removed = true; },
      setPointerCapture(id) { this.captured = id; },
    })},
    gsap: {
      registerPlugin() {}, set: Object.assign,
      quickTo: () => ({tween: {pause() {}, kill() {}}}),
    },
    Draggable: {create(_, options) {
      controls.push(options);
      return [{kill() { options.killed = true; }}];
    }},
  };
  vm.runInNewContext(galleryScript + '\n' + script, runtime);
  const a = galleryFixture('first'), b = galleryFixture('second', 3);
  const mount = (...items) => runtime.initArtSlider01({querySelectorAll: () => items.map(item => item.root)});
  const cleanup = mount(a, b);
  const click = () => new Event('click', {cancelable: true});
  assert.equal(controls.length, 1);
  assert.equal(controls[0].trigger, b.rail);
  assert.equal(b.playback.hidden, true);
  assert.equal(a.rail.dispatchEvent(Object.assign(click(), {ctrlKey: true})), true);
  assert.equal(a.dialog.open, false);
  assert.equal(a.rail.dispatchEvent(click()), false);
  assert.equal(a.dialog.photo.alt, 'first');
  assert.equal(b.dialog.open, false);
  const photo = a.dialog.photo;
  assert.deepEqual([photo.width, photo.height], [1106, 1475]);
  assert.equal(photo.x * -2, photo.width - a.dialog.clientWidth);
  assert.equal(photo.y * -2, photo.height - a.dialog.clientHeight);
  a.dialog.dispatchEvent(Object.assign(new Event('pointermove'), {
    pointerType: 'mouse', pointerId: 1, clientX: 1024, clientY: 640,
  }));
  assert.equal(photo.x + photo.width, 1024);
  assert.equal(photo.y + photo.height, 640);
  const y = photo.y;
  a.dialog.dispatchEvent(Object.assign(new Event('keydown'), {key: 'ArrowUp'}));
  assert.ok(photo.y > y);
  const press = Object.assign(new Event('pointerdown'), {
    pointerType: 'touch', pointerId: 2, isPrimary: true, clientX: 0, clientY: 0,
  });
  Object.defineProperty(press, 'target', {value: photo});
  a.dialog.dispatchEvent(press);
  assert.equal(photo.captured, 2);
  a.dialog.dispatchEvent(Object.assign(new Event('pointermove'), {
    pointerType: 'touch', pointerId: 2, clientX: 900, clientY: 3000,
  }));
  assert.ok(photo.x === 0 && photo.y === 0);
  // The actual file may differ from the thumbnail. Rotating the viewport
  // must recompute the crop from the loaded photo without losing the corner.
  Object.assign(photo, {naturalWidth: 1200, naturalHeight: 900});
  photo.dispatchEvent(new Event('load'));
  assert.deepEqual([photo.width, photo.height], [1106, 830]);
  Object.assign(a.dialog, {clientWidth: 640, clientHeight: 1024});
  runtime.window.dispatchEvent(new Event('resize'));
  assert.deepEqual([photo.width, photo.height], [1475, 1106]);
  assert.ok(photo.x === 0 && photo.y === 0);
  a.button.dispatchEvent(click());
  assert.equal(a.dialog.open, false);
  assert.equal(a.link.focused, true);
  b.next.dispatchEvent(click());
  assert.equal(b.rail.scrollLeft, 100);
  const cleanupNew = mount(a);
  assert.equal(photo.removed, true);
  cleanup();
  assert.equal(controls[0].killed, true);
  assert.equal(b.rail.dispatchEvent(click()), true);
  assert.equal(a.rail.dispatchEvent(click()), false);
  cleanupNew();
  cleanupNew();
  assert.equal(a.dialog.open, false);
  assert.equal(a.rail.dispatchEvent(click()), true);
});
