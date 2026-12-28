import {test} from 'node:test';
import assert from 'node:assert/strict';
import mountCurtain, {curtainBands} from '../../../resources/js/_heroVideoCurtain.mjs';

test('Video bands partition every pixel, including fractional column widths', () => {
  for (const [width, height, count] of [[375, 812, 5], [393, 852, 3], [1366, 768, 7], [1919, 1080, 8], [2560, 1440, 15]]) {
    for (const progress of [0, 0.13, 0.5, 0.94, 1]) {
      const bands = curtainBands(width, height, count, progress, 0.31);
      assert.equal(bands.length, count);
      let next = 0;
      for (const band of bands) {
        assert.equal(band.left, next);
        assert.ok(Number.isInteger(band.width) && Math.abs(band.width - width / count) < 1);
        next += band.width;
      }
      assert.equal(next, width);
    }
  }
});

test('Odd and even curtains lift symmetrically, never reverse and completely uncover the next section', () => {
  const width = 1366;
  const height = 769;
  for (const count of [3, 5, 7, 8, 15]) {
    for (const stagger of [0.01, 0.2, 0.31]) {
      let previous = Array(count).fill(0);
      for (let tick = 0; tick <= 100; tick++) {
        const lifts = curtainBands(width, height, count, tick / 100, stagger).map(band => band.lift);
        assert.deepEqual(lifts, [...lifts].reverse());
        for (const [i, lift] of lifts.entries()) {
          assert.ok(Number.isInteger(lift) && lift >= previous[i] && lift <= height);
          if (tick === 0) assert.equal(lift, 0);
          if (tick === 100) assert.equal(lift, height);
        }
        if (tick === 50) assert.ok(new Set(lifts).size > 1, 'Bands must separate during the reveal');
        previous = lifts;
      }
    }
  }
});

test('Stagger changes the reveal and returning to a scroll position restores its frame', () => {
  const frame = (progress, stagger) => curtainBands(1920, 1080, 7, progress, stagger);
  const spread = bands => {
    const lifts = bands.map(band => band.lift);
    return Math.max(...lifts) - Math.min(...lifts);
  };
  const halfway = frame(0.5, 0.31);
  assert.ok(spread(halfway) > spread(frame(0.5, 0.01)));
  frame(1, 0.31);
  assert.deepEqual(frame(0.5, 0.31), halfway);
});

test('A single video supplies all bands, honours manual pause and releases the surface on teardown', t => {
  let trigger, cleanup;
  const ticker = new Set();
  const draws = [];
  const canvas = Object.assign(new EventTarget(), {
    style: {}, setAttribute() {},
    getContext: () => ({clearRect: () => { draws.length = 0; }, drawImage: (...args) => draws.push(args)}),
    remove() { this.isConnected = false; },
  });
  globalThis.window = {devicePixelRatio: 2};
  globalThis.document = {createElement: tag => { assert.equal(tag, 'canvas'); return canvas; }};
  globalThis.getComputedStyle = () => ({objectPosition: '50% 50%'});
  t.after(() => {
    delete globalThis.window;
    delete globalThis.document;
    delete globalThis.getComputedStyle;
  });
  const hero = {
    clientWidth: 2560, clientHeight: 1440, offsetHeight: 1440,
    classList: {add() {}, remove() {}, contains: () => false},
    style: {setProperty() {}, removeProperty() {}},
    prepend(node) { node.isConnected = true; },
  };
  const video = Object.assign(new EventTarget(), {
    dataset: {heroCurtain: '7', heroCurtainMobile: '5', heroCurtainStagger: '0.31'},
    readyState: 2, paused: false, videoWidth: 3840, videoHeight: 2160, clientHeight: 1440,
    pause() { this.paused = true; },
  });
  const gsap = {
    registerPlugin() {},
    ticker: {add: fn => ticker.add(fn), remove: fn => ticker.delete(fn)},
    matchMedia: () => ({
      add(query, run) {
        assert.match(query, /prefers-reduced-motion: no-preference/);
        cleanup = run();
      },
      revert: () => cleanup(),
    }),
  };
  const destroy = mountCurtain(hero, video, gsap, {create(config) { trigger = config; }}, () => { video.paused = false; });
  const scroll = progress => trigger.onUpdate({progress, start: 0, end: 1440});
  scroll(0.5);
  assert.equal(draws.length, 7);
  assert.ok(draws.every(([source]) => source === video));
  assert.ok(canvas.width * canvas.height <= 1920 * 1080);
  assert.equal(ticker.size, 1);
  scroll(1);
  assert.equal(video.paused, true);
  assert.equal(ticker.size, 0);
  assert.equal(canvas.isConnected, false);
  hero.clientWidth = 375;
  scroll(0.4);
  assert.equal(video.paused, false);
  assert.equal(draws.length, 5);
  video.pause();
  scroll(1);
  scroll(0.4);
  assert.equal(video.paused, true);
  destroy();
  video.dispatchEvent(new Event('loadeddata'));
  assert.equal(canvas.isConnected, false);
  assert.equal(ticker.size, 0);
});
