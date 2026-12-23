import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {test} from 'node:test';
import vm from 'node:vm';
import {applyLanguageCatalog} from '../../../resources/js/_languageCatalog.mjs';
import {createLatestLanguageRequestTracker, navigateToLanguageHref, persistLanguagePreference} from '../../../resources/js/_languagePreference.mjs';

// Execute the real document-loader boundary without booting Vite or the DOM UI.
const source = readFileSync(new URL('../../../resources/js/_traducciones.js', import.meta.url), 'utf8');
const loader = source.slice(source.indexOf('class LanguageStructureRedirectError'), source.indexOf('// console.log(rutas)', source.indexOf('const languageDocuments =')));
const languageChange = source.slice(source.indexOf('const changeLanguage ='), source.indexOf('const onLanguageClick ='));
function fixture() {
  const calls = [];
  let fetchFailure = null;
  let parseFailure = null;
  let response = {ok: true, status: 200, url: 'https://club.test/eu/private/', redirected: false, text: async () => '<main></main>'};
  const context = vm.createContext({URL, location: {origin: 'https://club.test'}, DOMParser: class {
    parseFromString() {
      if (parseFailure) throw parseFailure;
      return {documentElement: {lang: 'eu'}, querySelector: () => ({private: true})};
    }
  }, fetch: async (...args) => {
    calls.push(args);
    if (fetchFailure) throw fetchFailure;
    return response;
  }});
  vm.runInContext(loader + '\nglobalThis.loadDocument=loadLanguageDocument;globalThis.cache=languageDocuments;', context);
  return {context, calls, setResponse: value => { response = value; },
    setFetchFailure: value => { fetchFailure = value; }, setParseFailure: value => { parseFailure = value; }};
}
function navigationFixture() {
  const state = fixture();
  const errors = [];
  const assigned = [];
  Object.assign(state.context, {
    console: {error: (...args) => { errors.push(args); }},
    languageRequests: createLatestLanguageRequestTracker(),
    persistLanguagePreference, navigateToLanguageHref,
    document: {querySelector: () => null},
    window: {location: {href: 'https://club.test/private/', assign: href => { assigned.push(href); }}},
    traduccionClass: {getInstance: () => ({traducirTodo: () => state.context.loadDocument('/eu/private/', 'eu', 'same', false)})},
  });
  vm.runInContext(languageChange + '\nglobalThis.changeLanguage=changeLanguage;', state.context);
  return {...state, errors, assigned};
}

test('private locale reads reauthorize every time and leave no document in the shared cache', async () => {
  const {context, calls} = fixture();
  await context.loadDocument('/eu/private/', 'eu', 'same', false);
  await context.loadDocument('/eu/private/', 'eu', 'same', false);
  assert.equal(calls.length, 2);
  assert.equal(context.cache.size, 0);
  assert.equal(calls[0][1].credentials, 'same-origin');
  assert.equal(calls[0][1].cache, 'no-store');
});
test('a protected read clears an earlier cached copy while public reads retain their normal reuse', async () => {
  const {context, calls} = fixture();
  await context.loadDocument('/eu/private/', 'eu', 'same', true);
  await context.loadDocument('/eu/private/', 'eu', 'same', true);
  assert.equal(calls.length, 1);
  assert.equal(context.cache.size, 1);
  await context.loadDocument('/eu/private/', 'eu', 'same', false);
  assert.equal(calls.length, 2);
  assert.equal(context.cache.size, 0);
});
test('a session-expiry redirect cannot be mistaken for the translated private document', async () => {
  const {context, setResponse} = fixture();
  setResponse({ok: true, status: 200, redirected: true, url: 'https://club.test/eu/login/', text: async () => '<main></main>'});
  await assert.rejects(context.loadDocument('/eu/private/', 'eu', 'same', false), /language_structure_redirect/);
  assert.equal(context.cache.size, 0);
});

for (const redirected of [true, false]) {
  test(`a session-expiry ${redirected ? 'redirect' : 'path change'} uses native SSR without logging a console error`, async () => {
    const state = navigationFixture();
    state.setResponse({ok: true, status: 200, redirected, url: 'https://club.test/eu/login/', text: async () => '<main></main>'});
    await state.context.changeLanguage('eu', '/eu/private/');
    assert.deepEqual(state.assigned, ['https://club.test/eu/private/']);
    assert.equal(state.errors.length, 0);
    assert.equal(state.context.cache.size, 0);
  });
}

for (const failure of ['network', 'http', 'parse', 'untyped-redirect']) {
  test(`a genuine ${failure} error remains visible and retains native SSR fallback`, async () => {
    const state = navigationFixture();
    if (failure === 'network') state.setFetchFailure(new TypeError('Failed to fetch'));
    if (failure === 'http') state.setResponse({ok: false, status: 503, url: 'https://club.test/eu/private/'});
    if (failure === 'parse') state.setParseFailure(new SyntaxError('invalid SSR markup'));
    if (failure === 'untyped-redirect') state.setFetchFailure(new Error('language_structure_redirect'));
    await state.context.changeLanguage('eu', '/eu/private/');
    assert.deepEqual(state.assigned, ['https://club.test/eu/private/']);
    assert.equal(state.errors.length, 1);
    assert.equal(state.errors[0][0], 'Error al cambiar idioma:');
    assert.equal(state.errors[0][1].message, {
      network: 'Failed to fetch', http: 'language_structure_http_503',
      parse: 'invalid SSR markup', 'untyped-redirect': 'language_structure_redirect',
    }[failure]);
    assert.equal(state.context.cache.size, 0);
  });
}
test('public catalogues cannot erase a reconciled private SSR heading or file link', () => {
  const node = (tag, value, attributes, privateRegion) => ({
    tagName: tag, innerHTML: value, dataset: {}, children: [],
    getAttribute(name) { return attributes[name] ?? null; },
    setAttribute(name, next) { attributes[name] = next; },
    querySelector() { return null; },
    closest(selector) { return privateRegion && selector === '[data-language-ssr-region]' ? {} : null; },
  });
  const title = node('H2', 'Klubeko dokumentuak', {'data-lang': 'private-title'}, true);
  const attrs = {'data-lang-href': 'private-file', href: '/_liquidstack/accounts/file?id=pdf-stable'};
  const link = node('A', 'Deskargatu', attrs, true);
  const publicTitle = node('H2', 'Título', {'data-lang': 'public-title'}, false);
  const document = {defaultView: {__APP_CONFIG__: {}}, querySelectorAll(selector) {
    if (selector === '[data-lang]') return [title, publicTitle];
    if (selector === '[data-lang-href]') return [link];
    return [];
  }};
  const target = {querySelectorAll() { return []; }};
  applyLanguageCatalog(document, {'private-title': {text: ''}, 'private-file': '', 'public-title': {text: 'Izenburua'}}, 'https://club.test', 'eu', target);
  assert.equal(title.innerHTML, 'Klubeko dokumentuak');
  assert.equal(attrs.href, '/_liquidstack/accounts/file?id=pdf-stable');
  assert.equal(publicTitle.innerHTML, 'Izenburua');
});
