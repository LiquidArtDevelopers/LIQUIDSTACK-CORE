import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';

const js = await readFile(new URL('../../../resources/js/_heroSports01.js', import.meta.url), 'utf8');
const {default: init} = await import('data:text/javascript;base64,' + Buffer.from(
  js.replace("import gsap from 'gsap';", 'const gsap = {};')
    .replace("import ScrollTrigger from 'gsap/ScrollTrigger';", 'const ScrollTrigger = {};')
).toString('base64'));

test('Reduced motion, explicit playback, language changes and inline poster updates survive remount', () => {
  const view = new EventTarget();
  const motion = Object.assign(new EventTarget(), {matches: true});
  view.matchMedia = () => motion;
  globalThis.window = view;
  globalThis.document = new EventTarget();
  const video = Object.assign(new EventTarget(), {
    paused: true,
    querySelectorAll: () => [],
    play() { this.paused = false; this.dispatchEvent(new Event('play')); },
    pause() { this.paused = true; this.dispatchEvent(new Event('pause')); },
    setAttribute(key, value) { this[key] = value; },
    getAttribute(key) { return this[key]; },
  });
  const button = Object.assign(new EventTarget(), {
    dataset: {playKey: 'play', pauseKey: 'pause', playLabel: 'Play', pauseLabel: 'Pause'},
    setAttribute(key, value) { this[key] = value; },
  });
  const nodes = {
    '.heroSports01-copy': {},
    '.heroSports01-media': {getAttribute: () => '/poster.avif'},
    '[data-hero-video]': video,
    '[data-hero-video-toggle]': button,
  };
  const root = Object.assign(new EventTarget(), {
    matches: () => true,
    querySelector: key => nodes[key],
    closest: () => null,
    contains: element => element === video,
  });
  const first = init(root);
  const cleanup = init(root);
  first();
  assert.equal(video.paused, true);
  assert.equal(button.textContent, 'Play');
  button.dispatchEvent(new Event('click'));
  assert.equal(button.textContent, 'Pause');
  document.dispatchEvent(Object.assign(new Event('liquidstack:inlineupdated'), {detail: {elements: [video]}}));
  assert.equal(video.poster, '/poster.avif');
  view.dispatchEvent(Object.assign(new Event('app:languagechange'), {
    detail: {catalog: {pause: {text: 'Pausatu'}}},
  }));
  assert.equal(button.textContent, 'Pausatu');
  video.NETWORK_NO_SOURCE = 3;
  video.networkState = 3;
  video.dispatchEvent(new Event('error'));
  assert.equal(button.hidden, true);
  video.networkState = 1;
  video.dispatchEvent(new Event('loadedmetadata'));
  assert.equal(button.hidden, false);
  button.dispatchEvent(new Event('click'));
  root[Symbol.for('liquidstack.heroSports01.motionPlayed')] = true;
  motion.matches = false;
  motion.dispatchEvent(new Event('change'));
  assert.equal(video.paused, true);
  button.dispatchEvent(new Event('click'));
  assert.equal(video.paused, false);
  cleanup();
  button.dispatchEvent(new Event('click'));
  assert.equal(video.paused, true);
  assert.equal(button.hidden, true);
});
