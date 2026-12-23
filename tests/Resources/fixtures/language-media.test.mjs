import test from 'node:test';
import assert from 'node:assert/strict';
import {applyLanguageCatalog} from '../../../resources/js/_languageCatalog.mjs';
import {readFile} from 'node:fs/promises';
import initModuleVideo01 from '../../../resources/js/_moduleVideo01.js';

// Keep this test independent of a consumer node_modules tree. Only playback
// and translated attributes are exercised here, with animation disabled.
async function loadResource(name) {
  const source = await readFile(new URL('../../../resources/js/' + name, import.meta.url), 'utf8');
  const code = source.replace("import gsap from 'gsap';", 'const gsap = { registerPlugin() {} };')
    .replace("import ScrollTrigger from 'gsap/ScrollTrigger';", 'const ScrollTrigger = {};')
    .replace("import initNavMegamenuContext from './_navMegamenuContext.mjs';", '');
  return import('data:text/javascript;base64,' + Buffer.from(code).toString('base64'));
}
const {default: initHeroSports01} = await loadResource('_heroSports01.js');
const {syncMenuBindings} = await loadResource('_navMegamenu01.js');

const origin = 'https://club.test';
function element(tagName, key, attrs = {}) {
  const attributes = {'data-lang': key, ...attrs};
  return {
    tagName, dataset: {}, attributes,
    closest: () => null,
    getAttribute: name => attributes[name] ?? null,
    hasAttribute: name => Object.hasOwn(attributes, name),
    setAttribute: (name, value) => { attributes[name] = value; },
    removeAttribute: name => { delete attributes[name]; },
  };
}
const documentFor = (...nodes) => ({
  querySelectorAll: selector => selector === '[data-lang]' ? nodes : [],
});

test('menu contact links and disclosure names follow plain text after language and inline updates', () => {
  const phone = element('SPAN', 'phone');
  phone.dataset.langFormat = 'text';
  const link = element('A', 'dial', {href: 'tel:1234'});
  phone.closest = selector => selector === 'a' ? link : null;
  const email = element('A', 'email', {href: 'example@club.test'});
  const label = element('SPAN', 'label');
  label.dataset.langFormat = 'text';
  const disclosure = element('BUTTON', 'toggle', {'aria-label': 'Instalaciones'});
  disclosure.parentElement = {querySelector: () => label};
  const selectors = {'[data-menu-phone]': [phone], 'a[data-menu-email]': [email], '[data-menu-disclosure]': [disclosure]};
  const menu = {querySelectorAll: selector => selectors[selector] ?? []};
  applyLanguageCatalog(documentFor(phone, label), {phone: '+34 123 456 789', label: {text: 'Instalazioak'}}, origin, 'eu');
  syncMenuBindings(menu);
  assert.equal(link.attributes.href, 'tel:+34123456789');
  assert.equal(email.attributes.href, 'mailto:example@club.test');
  assert.equal(disclosure.attributes['aria-label'], 'Instalazioak');
  phone.textContent = '';
  label.textContent = 'Sedes';
  syncMenuBindings(menu);
  assert.equal(link.hasAttribute('href'), false);
  assert.equal(email.attributes.href, 'mailto:example@club.test');
  assert.equal(disclosure.attributes['aria-label'], 'Sedes');
});

test('switching languages roots mixed editable and scalar responsive candidates at the origin', () => {
  const image = element('IMG', 'brand', {sizes: '40px', srcset: 'old.avif 100w'});
  const source = element('SOURCE', 'preview');
  const document = documentFor(image, source);
  applyLanguageCatalog(document, {
    brand: {src: 'assets/brand.avif', alt: 'Elkartea'},
    brand_srcset01: {text: 'assets/brand-160.avif 160w'},
    brand_srcset02: {text: '/assets/brand-320.avif 320w'},
    brand_srcset03: {text: ''},
    preview: {src: '/assets/photo.avif'},
    preview_srcset01: 'assets/photo-320.avif 320w',
    preview_srcset02: {text: 'https://images.test/photo-640.avif 640w'},
    preview_sizes: '(min-width: 800px) 25vw, 50vw',
  }, origin, 'eu');
  assert.equal(image.attributes.src, origin + '/assets/brand.avif');
  assert.equal(image.attributes.srcset, origin + '/assets/brand-160.avif 160w, ' + origin + '/assets/brand-320.avif 320w');
  assert.equal(image.attributes.sizes, '40px');
  assert.equal(source.attributes.srcset, origin + '/assets/photo-320.avif 320w, https://images.test/photo-640.avif 640w');
  assert.equal(source.attributes.sizes, '(min-width: 800px) 25vw, 50vw');
  applyLanguageCatalog(document, {
    brand: {src: 'assets/brand-es.avif', srcset: 'assets/small.avif 1x, assets/large.avif 1.5x'},
    brand_sizes: {text: '20px'},
    preview: {src: 'assets/new.avif'}, preview_srcset01: {text: ''}, preview_sizes: '',
  }, origin, 'es');
  assert.equal(image.attributes.srcset, origin + '/assets/small.avif 1x, ' + origin + '/assets/large.avif 1.5x');
  assert.equal(image.attributes.sizes, '20px');
  assert.equal(source.hasAttribute('srcset'), false);
  assert.equal(source.hasAttribute('sizes'), false);
});

test('controller-generated images keep their editorial overrides and clear obsolete candidates', () => {
  const current = element('IMG', 'pictogram', {alt: 'Old', width: '100', sizes: '50vw', srcset: 'old.avif 100w', class: 'live'});
  const target = element('IMG', 'pictogram', {alt: '', width: '40', src: '/assets/target.avif', sizes: '40px', srcset: '/assets/small.avif 80w'});
  const catalog = {pictogram: {alt: 'Decorative image', width: 130, src: 'fallback.avif'}, pictogram_srcset01: {text: 'other.avif 120w'}};
  applyLanguageCatalog(documentFor(current), catalog, origin, 'eu', documentFor(target));
  assert.deepEqual(current.attributes, {...target.attributes, class: 'live'});
  const plain = element('IMG', 'pictogram', {alt: '', src: '/assets/plain.avif'});
  applyLanguageCatalog(documentFor(current), catalog, origin, 'es', documentFor(plain));
  assert.deepEqual(current.attributes, {...plain.attributes, class: 'live'});
});

test('invalid image candidates are discarded without replacing valid descriptors', () => {
  const current = element('IMG', 'photo');
  const catalog = {photo: {srcset: [
    'https://name:password@other.test/asset.avif 100w', '//other.test/asset.avif 200w', 'javascript:bad 300w',
    'assets/bad.avif 20001w', 'assets/bad.avif 0w', 'assets/bad.avif 11x', 'assets/bad.avif 0.0x',
    '../photo.avif 400w', 'bad.avif 320w', 'assets/good.avif 320w',
  ].join(', ')}};
  applyLanguageCatalog(documentFor(current), catalog, origin, 'eu');
  assert.equal(current.attributes.srcset, origin + '/assets/good.avif 320w');
  applyLanguageCatalog(documentFor(current), {photo: {srcset: 'assets/legacy.avif'}}, origin, 'es');
  assert.equal(current.attributes.srcset, origin + '/assets/legacy.avif 1x');
});

test('each slider button updates its own plain text without re-rendering the button or SVG', () => {
  const labels = ['00', '98'].flatMap(index => ['previous', 'next'].map(action => {
    const node = element('SPAN', 'artSlider01_' + index + '_' + action);
    node.dataset.langFormat = 'text';
    Object.defineProperty(node, 'innerHTML', {set() { assert.fail('control labels must remain plain text'); }});
    return node;
  }));
  const texts = ['Aurrekoa', 'Hurrengoa', 'Aurreko babeslea', 'Hurrengo babeslea'];
  const catalog = Object.fromEntries(labels.map((label, index) => [label.attributes['data-lang'], {text: texts[index]}]));
  applyLanguageCatalog(documentFor(...labels), catalog, origin, 'eu');
  assert.deepEqual(labels.map(label => label.textContent), texts);
});

// Use the actual resource listeners, with an in-memory media element that
// counts load/play calls and never opens a browser or requests a video.
function player(kind) {
  const hero = kind === 'hero';
  const key = kind + '_';
  const node = (...args) => Object.assign(new EventTarget(), element(...args));
  const poster = node('IMG', key + 'img', {src: origin + '/poster.avif'});
  const video = node('VIDEO', key + 'video', {poster: origin + '/poster.avif'});
  const sources = ['webm', 'mp4'].map(format => {
    const source = node('SOURCE', key + format, {src: origin + '/shared.' + format});
    source.type = 'video/' + format;
    Object.defineProperty(source, 'src', {get: () => source.getAttribute('src') || ''});
    source.closest = query => query === 'video, audio' || (!hero && query === 'video[data-module-video-local]') ? video : null;
    return source;
  });
  Object.assign(video, {
    paused: true, hidden: false, preload: 'metadata', loads: 0, plays: 0,
    load() { this.loads++; this.paused = true; },
    play() { this.plays++; this.paused = false; this.dispatchEvent(new Event('play')); },
    pause() { this.paused = true; this.dispatchEvent(new Event('pause')); },
    querySelectorAll: selector => selector.startsWith('source') ? sources : [],
  });
  const toggle = node('BUTTON', key + 'play');
  toggle.dataset = {playLabel: 'Play', pauseLabel: 'Pause', playKey: key + 'play', pauseKey: key + 'pause'};
  const root = node('DIV', key + 'settings', kind === 'background' ? {'data-module-video-background': ''} : {});
  const selectors = {
    '.heroSports01-copy': {}, '.heroSports01-media': poster,
    '[data-hero-video]': video, '[data-hero-video-toggle]': toggle,
    '[data-module-video-local]': video, '[data-module-video-toggle]': toggle,
  };
  root.dataset.videoType = 'local';
  root.classList = {toggle() {}};
  root[Symbol.for('liquidstack.heroSports01.motionPlayed')] = true;
  root.matches = selector => selector === (hero ? '.heroSports01' : '.moduleVideo01');
  root.querySelector = selector => selectors[selector] ?? null;
  root.querySelectorAll = () => [];
  root.contains = child => [video, poster, toggle, ...sources].includes(child);
  const cleanup = hero ? initHeroSports01(root) : (() => {
    const [instance] = initModuleVideo01(root);
    return () => instance.destroy();
  })();
  function translate(path) {
    const catalog = {
      [key + 'img']: {src: path + '.avif'}, [key + 'video']: {poster: path + '.avif'},
      [key + 'webm']: {src: path + '.webm'}, [key + 'mp4']: {src: path + '.mp4'},
      [key + 'pause']: {text: 'Gelditu'}, [key + 'play']: {text: 'Erreproduzitu'},
    };
    applyLanguageCatalog(documentFor(poster, ...sources), catalog, origin, 'eu');
    window.dispatchEvent(new CustomEvent('app:languagechange', {detail: {lang: 'eu', route: 'home', catalog}}));
  }
  return {video, sources, toggle, poster, cleanup, translate};
}

test('hero, background and regular video retain playback on same-language assets and reload changed pairs once', t => {
  const previous = Object.fromEntries(['window', 'document', 'HTMLMediaElement', 'MutationObserver', 'fetch'].map(key => [key, globalThis[key]]));
  const fetchCalls = [];
  Object.assign(globalThis, {
    window: Object.assign(new EventTarget(), {location: {origin}, matchMedia: () => Object.assign(new EventTarget(), {matches: false})}),
    document: new EventTarget(), HTMLMediaElement: {NETWORK_NO_SOURCE: 3},
    MutationObserver: class { observe() {} disconnect() {} },
    fetch: (...args) => { fetchCalls.push(args); return Promise.resolve({ok: true, json: async () => ({})}); },
  });
  t.after(() => {
    for (const [key, value] of Object.entries(previous)) {
      if (value === undefined) delete globalThis[key];
      else globalThis[key] = value;
    }
  });
  const players = ['hero', 'background', 'local'].map(player);
  try {
    for (const [index, {video, sources, translate, toggle}] of players.entries()) {
      const originalPlays = video.plays;
      translate('shared');
      assert.equal(video.loads, 0);
      assert.equal(video.plays, originalPlays);
      assert.equal(video.getAttribute('poster'), origin + '/shared.avif');
      if (index < 2) assert.equal(toggle.textContent, 'Gelditu');
      translate('localized');
      assert.equal(video.loads, 1);
      assert.equal(video.getAttribute('poster'), origin + '/localized.avif');
      assert.deepEqual(sources.map(node => node.src), [origin + '/localized.webm', origin + '/localized.mp4']);
      if (index < 2) {
        assert.equal(video.paused, false);
        toggle.dispatchEvent(new Event('click'));
        translate('paused');
        assert.equal(video.loads, 2);
        assert.equal(video.paused, true);
        assert.equal(toggle.textContent, 'Erreproduzitu');
      }
    }
    const hero = players[0];
    hero.poster.setAttribute('src', origin + '/inline.avif');
    for (const source of hero.sources) source.setAttribute('src', origin + '/inline.' + source.type.split('/')[1]);
    document.dispatchEvent(new CustomEvent('liquidstack:inlineupdated', {detail: {elements: [hero.poster, ...hero.sources]}}));
    assert.equal(hero.video.getAttribute('poster'), origin + '/inline.avif');
    hero.translate('inline');
    assert.equal(hero.video.loads, 2);
    assert.equal(fetchCalls.length, 0);
  } finally {
    players.forEach(instance => instance.cleanup());
  }
});
