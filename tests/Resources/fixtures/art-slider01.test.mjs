import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

// Keep the real resource lifecycle. Replace only browser layout and the
// external animation engine, so no frame, network or browser session is used.
const script = readFileSync(new URL('../../../resources/js/_artSlider01.js', import.meta.url), 'utf8')
  .replace(/^import .*;$/gm, '').replace('export default function', 'function');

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
