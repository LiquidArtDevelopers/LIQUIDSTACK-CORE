import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {test} from 'node:test';

const source = await readFile(new URL(
  '../../../modules/commerce/resources/project/src/js/resources/_sectionCommerceStock01.js',
  import.meta.url
), 'utf8');
const {initSectionCommerceStock01: init} = await import(
  'data:text/javascript;base64,' + Buffer.from(source).toString('base64')
);

function stock(preview = true) {
  const root = new EventTarget();
  root.matches = selector => preview && selector === '.sectionCommerceStock01[data-stock-showroom]';
  const button = {
    pressed: 'false',
    closest: selector => root.matches(selector) ? root : null,
    getAttribute(name) {
      assert.equal(name, 'aria-pressed');
      return this.pressed;
    },
    setAttribute(name, value) {
      assert.equal(name, 'aria-pressed');
      this.pressed = value;
    },
  };
  root.closest = selector => selector === 'button[data-commerce-interest-add]' ? button : null;
  root.click = (prevented = false) => {
    const event = new Event('click', {cancelable: true});
    if (prevented) event.preventDefault();
    root.dispatchEvent(event);
    return button.pressed;
  };
  return root;
}

test('Preview selection stays local across reloads, editing and stale cleanup', () => {
  const first = stock();
  const second = stock();
  const live = stock(false);
  const scope = {
    querySelectorAll: selector => [first, second, live].filter(root => root.matches(selector)),
  };
  const initial = init(scope);
  assert.equal(first.click(), 'true');
  assert.equal(second.click(true), 'false');
  assert.equal(live.click(), 'false');
  const newer = init(first);
  assert.equal(first.click(), 'false');
  initial();
  assert.equal(first.click(), 'true');
  assert.equal(second.click(), 'false');
  newer();
  assert.equal(first.click(), 'true');
  const restart = init(scope);
  assert.equal(first.click(), 'false');
  assert.equal(second.click(), 'true');
  restart();
  assert.equal(second.click(), 'true');
});
