import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';

const source = new URL(
  '../../../modules/commerce/resources/project/src/js/resources/_commerce.js',
  import.meta.url,
);
const script = await readFile(source);
const { initCommerce } = await import('data:text/javascript;base64,' + script.toString('base64'));

function catalog(fixture) {
  const root = new EventTarget();
  const location = new URL('https://example.test/es/catalog?items=sample-2');
  const form = { hasAttribute: (key) => fixture && key === 'data-commerce-development-fixture' };
  const counter = { textContent: '1' };
  const link = { href: '/es/list' };
  const button = {
    dataset: { itemId: 'sample-2', defaultLabel: 'Add', addedLabel: 'Remove' },
    textContent: 'Add',
    pressed: 'false',
    closest: (selector) => selector === 'form' ? form : button,
    setAttribute: (key, value) => {
      if (key === 'aria-pressed') button.pressed = value;
    },
  };
  const controls = {
    '[data-commerce-interest-add]': [button],
    '[data-commerce-interest-count]': [counter],
    '[data-commerce-interest-link]': [link],
  };
  root.ownerDocument = { defaultView: { location } };
  root.dataset = { commerceSelectedItems: 'sample-1', commerceInquiryUrl: '/es/list' };
  root.querySelector = (selector) => (
    fixture && selector === 'form[data-commerce-development-fixture]' ? form : null
  );
  root.querySelectorAll = (selector) => controls[selector] ?? [];
  root.contains = (target) => target === button;
  const click = () => {
    const event = new Event('click', { cancelable: true });
    Object.defineProperty(event, 'target', { value: button });
    root.dispatchEvent(event);
    return event.defaultPrevented;
  };
  return { root, button, counter, link, click };
}

const real = catalog(false);
const preview = catalog(true);
const page = {
  querySelectorAll: (selector) => (
    selector === '[data-commerce-interest-scope]' ? [real.root, preview.root] : []
  ),
};
initCommerce(page);
const dispose = initCommerce(page);
assert.equal(real.root.dataset.commerceSelectedItems, 'sample-1');
assert.equal(real.counter.textContent, '1');
assert.equal(real.link.href, '/es/list');
assert.equal(real.button.pressed, 'false');
assert.equal(real.click(), false);
assert.equal(preview.counter.textContent, '2');
assert.equal(preview.button.pressed, 'true');
assert.equal(preview.click(), true);
assert.equal(preview.counter.textContent, '1');
assert.equal(preview.link.href, '/es/list?items=sample-1');
real.button.textContent = 'Remove';
real.button.pressed = 'true';
real.root.dispatchEvent(new Event('liquidstack:commerce-results-updated'));
assert.equal(real.button.textContent, 'Remove');
assert.equal(real.button.pressed, 'true');
dispose();
assert.equal(preview.click(), false);
