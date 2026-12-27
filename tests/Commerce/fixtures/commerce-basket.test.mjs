import assert from 'node:assert/strict';
import test from 'node:test';
import { readFile } from 'node:fs/promises';

const file = new URL('../../../modules/commerce/resources/project/src/js/resources/_commerceBasket.js', import.meta.url);
const script = await readFile(file);
const { initCommerceBasket: initBasket } = await import('data:text/javascript;base64,' + script.toString('base64'));

const endpoint = '/_liquidstack/commerce/basket/';
const origin = 'https://example.test';
const add = '[data-commerce-interest-add]';
const remove = '[data-commerce-interest-remove]';
const scope = '[data-commerce-interest-scope]';
const inquiry = '[data-commerce-inquiry-root]';
const list = '[data-commerce-interest-list]';
const empty = '[data-commerce-interest-empty]';
const fixture = '[data-commerce-development-fixture]';
const updated = 'liquidstack:commerce-results-updated';

// Superficie mínima de los formularios SSR. No abrir una sesión ni hacer solicitudes reales.
function page(lang = 'es') {
  const doc = new EventTarget();
  const view = new EventTarget();
  const requests = [];
  const catalog = '/' + lang + '/catalog';
  const cartUrl = origin + catalog + '/list';
  view.location = new URL(origin + catalog + '?q=test&category=small&page=2');
  view.AbortController = AbortController;
  view.FormData = class { constructor(form) { return Object.entries(form.fields); } };
  view.DOMParser = class { parseFromString(snapshot) { return snapshot; } };
  view.fetch = (url, options) => new Promise((resolve, reject) => {
    requests.push({ url, options, resolve, reject });
  });
  function node(data = {}) {
    const attributes = new Map();
    return {
      dataset: data, textContent: '', isConnected: true,
      getAttribute(key) { return attributes.get(key) ?? null; },
      setAttribute(key, value) { attributes.set(key, value); },
      removeAttribute(key) { attributes.delete(key); },
      remove() { this.isConnected = false; },
      focus() { doc.activeElement = this; },
    };
  }
  const badge = node();
  const cart = Object.assign(node({ cartAdded: 'Added', cartRemoved: 'Removed', cartError: 'Error' }), {
    href: cartUrl, title: 'List', querySelector: () => badge,
  });
  function control(id, kind = 'stock', active = false) {
    const button = node({ itemId: id });
    const fields = { product: id, locale: lang, return_to: catalog, csrf: 'sample' };
    const form = Object.assign(node(), {
      method: 'post', fields, elements: { namedItem: name => ({ value: fields[name] }) },
      matches: selector => selector === fixture && form.demo,
      closest(selector) { return selector === inquiry ? form.panel : form.catalog; },
      querySelector: selector => selector.includes(kind === 'row' ? remove : add) ? button : null,
      append(note) { form.note = note; },
    });
    form.setAttribute('action', endpoint + (active ? 'remove' : 'add'));
    button.form = form;
    button.closest = () => button;
    button.setAttribute('aria-pressed', String(active));
    if (kind === 'stock') button.textContent = 'Add Remove';
    if (kind === 'catalog' || kind === 'item') {
      Object.assign(button.dataset, { defaultLabel: 'Add', addedLabel: 'Remove' });
      button.textContent = active ? 'Remove' : 'Add';
      if (kind === 'catalog') button.setAttribute('aria-label', button.textContent + ': Vehicle');
      form.catalog = block;
    }
    return button;
  }
  const counter = node();
  const status = node();
  const block = Object.assign(node(), {
    querySelectorAll: () => [counter],
    querySelector: selector => selector === fixture ? null : status,
  });
  function basket(ids) {
    const notice = Object.assign(node(), { hidden: ids.length > 0 });
    const items = {
      replaceChildren(...rows) { this.children = rows; },
      after(note) { this.note = note; },
    };
    const root = { querySelector: selector => ({ [list]: items, [empty]: notice })[selector] };
    items.children = ids.map(id => {
      const button = control(id, 'row', true);
      button.form.panel = root;
      return {
        dataset: { itemId: id }, matches: selector => selector === '[data-commerce-interest-row]',
        contains: element => button === element,
        querySelector: selector => selector === 'form' ? button.form : button,
      };
    });
    return root;
  }
  doc.defaultView = view;
  doc.documentElement = { lang };
  doc.createElement = () => node();
  doc.buttons = [];
  doc.cart = cart;
  doc.querySelector = selector => ({ '[data-commerce-basket]': doc.cart, [inquiry]: doc.panel })[selector];
  doc.querySelectorAll = selector => {
    if (selector === scope) return [block];
    if (selector === add) return doc.buttons;
    return [...doc.buttons, ...doc.panel?.querySelector(list).children.map(item => item.querySelector(remove)) ?? []];
  };
  function fire(type, target, detail = 1) {
    const event = new Event(type, { cancelable: true });
    Object.defineProperty(event, 'target', { value: target });
    event.detail = detail;
    return doc.dispatchEvent(event);
  }
  async function reply(ids, overrides = {}, request = requests.at(-1)) {
    request.resolve({
      ok: true, url: cartUrl, headers: new Headers({ 'Content-Type': 'text/html; charset=utf-8' }),
      text: async () => ({ documentElement: { lang }, querySelector: () => basket(ids) }),
      ...overrides,
    });
    await new Promise(resolve => setImmediate(resolve));
  }
  return { doc, view, cart, cartUrl, badge, control, block, counter, status, requests, fire, reply, basket };
}

test('Stock y ficha comparten la selección completa sin reemplazar textos editables ni repetir el POST', async t => {
  const { doc, cart, badge, control, requests, fire, reply, cartUrl } = page('eu');
  const stock = control('one');
  const item = control('one', 'item');
  doc.buttons = [stock, item];
  t.after(initBasket(doc));
  assert.equal(fire('submit', stock.form), false);
  assert.equal(fire('submit', stock.form), false);
  assert.equal(requests.length, 1);
  const { url, options } = requests[0];
  assert.equal(url, endpoint + 'add');
  assert.equal(options.method, 'POST');
  assert.equal(options.credentials, 'same-origin');
  assert.equal(options.mode, 'same-origin');
  assert.equal(options.cache, 'no-store');
  assert.deepEqual(Object.fromEntries(options.body), {
    ...stock.form.fields, return_to: new URL(cartUrl).pathname,
  });
  assert.equal(stock.form.fields.return_to, '/eu/catalog');
  assert.equal(stock.getAttribute('aria-disabled'), 'true');
  assert.equal(cart.getAttribute('aria-busy'), 'true');
  await reply(['one', 'other']);
  assert.equal(stock.textContent, 'Add Remove');
  assert.equal(stock.getAttribute('aria-pressed'), 'true');
  assert.equal(stock.form.note.textContent, 'Added');
  assert.equal(item.textContent, 'Remove');
  assert.equal(badge.textContent, '2');
  assert.equal(cart.getAttribute('aria-label'), 'List (2)');
  assert.equal(fire('click', stock, 2), false);
  fire('submit', item.form);
  assert.equal(requests[1].url, endpoint + 'remove');
  await reply(['other']);
  assert.equal(stock.form.getAttribute('action'), endpoint + 'add');
  assert.equal(stock.getAttribute('aria-pressed'), 'false');
  assert.equal(item.textContent, 'Add');
  assert.equal(badge.textContent, '1');
});

test('Los filtros de CORE pueden renovar el catálogo antes o después del POST', async t => {
  const { doc, control, fire, reply, block, counter, view } = page();
  const url = view.location.href;
  doc.buttons = [control('one', 'catalog')];
  t.after(initBasket(doc));
  fire('submit', doc.buttons[0].form);
  doc.buttons = [control('two', 'catalog')];
  fire(updated, block);
  assert.equal(doc.buttons[0].getAttribute('aria-disabled'), 'true');
  await reply(['one', 'two', 'three']);
  assert.equal(counter.textContent, '3');
  assert.equal(block.dataset.commerceSelectedItems, 'one,two,three');
  assert.equal(doc.buttons[0].getAttribute('aria-label'), 'Remove: Vehicle');
  doc.buttons = [control('one', 'catalog'), control('four', 'catalog', true)];
  fire(updated, block);
  assert.equal(doc.buttons[0].getAttribute('aria-label'), 'Remove: Vehicle');
  assert.equal(doc.buttons[1].getAttribute('aria-label'), 'Add: Vehicle');
  assert.equal(view.location.href, url);
});

test('La consulta conserva el formulario, traslada el foco y revela el aviso al quitar la última', async t => {
  const { doc, cart, badge, basket, fire, reply } = page();
  doc.panel = basket(['one', 'two']);
  const items = doc.panel.querySelector(list);
  const notice = doc.panel.querySelector(empty);
  const inquiryForm = { method: 'post', matches: selector => selector === '[data-commerce-inquiry-form]', getAttribute: () => '/inquiry/submit' };
  const first = items.children[0].querySelector(remove);
  t.after(initBasket(doc));
  first.focus();
  fire('submit', first.form);
  assert.equal(fire('submit', inquiryForm), false);
  await reply(['two']);
  assert.equal(fire('submit', inquiryForm), true);
  assert.equal(items.children.length, 1);
  assert.equal(doc.activeElement, items.children[0].querySelector(remove));
  assert.equal(notice.hidden, true);
  fire('submit', doc.activeElement.form);
  await reply([]);
  assert.equal(items.children.length, 0);
  assert.equal(notice.hidden, false);
  assert.equal(doc.activeElement, notice);
  assert.equal(badge.hidden, true);
  assert.equal(cart.getAttribute('aria-label'), 'List (0)');
});

test('Un error, un destino incorrecto o una respuesta sin confirmar conservan el estado anterior', async t => {
  const { doc, control, fire, reply, requests, cart } = page();
  const stock = control('one');
  doc.buttons = [stock];
  t.after(initBasket(doc));
  for (const response of [{ ok: false, status: 409 }, { url: origin + '/other' }, {}]) {
    fire('submit', stock.form);
    await reply([], response);
    assert.equal(stock.form.note.textContent, 'Error');
    assert.equal(stock.getAttribute('aria-pressed'), 'false');
    assert.equal(stock.getAttribute('aria-disabled'), null);
    assert.equal(cart.getAttribute('aria-busy'), null);
  }
  assert.equal(requests.length, 3);
});

test('Sin Commerce o fetch, con fixtures y tras desmontar se conserva el comportamiento nativo', async () => {
  const { doc, view, control, fire, requests, reply, cart, badge } = page();
  const stock = control('one');
  doc.buttons = [stock];
  doc.cart = null;
  initBasket(doc);
  assert.equal(fire('submit', stock.form), true);
  doc.cart = cart;
  const fetch = view.fetch;
  view.fetch = null;
  initBasket(doc);
  assert.equal(fire('submit', stock.form), true);
  view.fetch = fetch;
  initBasket(doc);
  stock.form.demo = true;
  assert.equal(fire('submit', stock.form), true);
  stock.form.demo = false;
  fire('submit', stock.form);
  const dispose = initBasket(doc);
  assert.equal(requests[0].options.signal.aborted, true);
  await reply(['one']);
  assert.equal(stock.getAttribute('aria-pressed'), 'false');
  view.dispatchEvent(Object.assign(new Event('pageshow'), { persisted: true }));
  assert.equal(requests[1].options.body, undefined);
  await reply(['two']);
  assert.equal(badge.textContent, '1');
  dispose();
  assert.equal(fire('submit', stock.form), true);
  assert.equal(requests.length, 2);
});

test('La mejora es opcional, de mismo origen y no intercepta acciones del proyecto', () => {
  const { doc, cart, cartUrl, control, requests, fire } = page();
  const button = control('one');
  for (const target of ['https://[', 'https://other.example/list', cartUrl + '?q=test', cartUrl + '#preview']) {
    cart.href = target;
    initBasket(doc);
    assert.equal(fire('submit', button.form), true);
  }
  cart.href = cartUrl;
  cart.dataset.cartError = '';
  initBasket(doc);
  assert.equal(fire('submit', button.form), true);
  cart.dataset.cartError = 'Error';
  const dispose = initBasket(doc);
  button.form.setAttribute('action', '/custom/add');
  assert.equal(fire('submit', button.form), true);
  assert.equal(requests.length, 0);
  dispose();
});

test('El servidor debe confirmar una lista íntegra en el mismo idioma', async t => {
  const { doc, badge, basket, control, requests, fire, reply } = page();
  const item = control('one');
  doc.buttons = [item];
  t.after(initBasket(doc));
  for (const [ids, language] of [[['one', 'one'], 'es'], [['one'], 'eu']]) {
    fire('submit', item.form);
    await reply(ids, { text: async () => ({ documentElement: { lang: language }, querySelector: () => basket(ids) }) });
    assert.equal(item.form.note.textContent, 'Error');
    assert.equal(item.getAttribute('aria-pressed'), 'false');
    assert.equal(badge.textContent, '');
  }
  fire('submit', item.form);
  requests.at(-1).reject(new Error('offline'));
  await new Promise(resolve => setImmediate(resolve));
  assert.equal(item.form.note.textContent, 'Error');
  assert.equal(requests.length, 3);
});
