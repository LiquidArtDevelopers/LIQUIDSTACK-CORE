import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {runInNewContext} from 'node:vm';

const source = await readFile(new URL('../../../resources/js/_gsapScroll.js', import.meta.url), 'utf8');

test('Switching motion in place keeps the scroll offset and does not enable smoothing on touch devices', () => {
  const motion = Object.assign(new EventTarget(), {matches: false});
  const window = Object.assign(new EventTarget(), {location: {hash: ''}, scrollY: 813, matchMedia: () => motion});
  const content = {transform: 'translateY(-813px)'};
  const wrapper = {position: 'fixed'};
  let duration;
  const smoother = {
    smooth(seconds) { duration = seconds; },
    content: () => content,
    wrapper(element) {
      if (element) element.position = duration ? 'fixed' : 'relative';
      return wrapper;
    },
    scrollTo(y, animate) { assert.equal(animate, false); window.scrollY = y; },
  };
  const ScrollTrigger = {isTouch: 0, refresh() { window.scrollY = 0; }};
  runInNewContext(source.replace(/^import .*$/gm, '').replaceAll('import.meta.hot', 'false'), {
    window, document: new EventTarget(), ScrollTrigger,
    ScrollSmoother: {create: () => smoother},
    gsap: {registerPlugin() {}, set(node, options) { delete node[options.clearProps]; }},
  });
  for (const [touch, reduce, seconds] of [[0, true, 0], [0, false, 2], [1, true, 0], [1, false, 0]]) {
    ScrollTrigger.isTouch = touch;
    motion.matches = reduce;
    motion.dispatchEvent(new Event('change'));
    assert.equal(window.scrollY, 813);
    assert.equal(duration, seconds);
    assert.equal(wrapper.position, seconds ? 'fixed' : 'relative');
    assert.equal(content.transform, undefined);
  }
});
