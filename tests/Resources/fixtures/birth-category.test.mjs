import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';

const source = await readFile(new URL('../../../resources/js/_moduleBirthCategory01.js', import.meta.url), 'utf8');
const {default: init, matchBirthCategory} = await import(`data:text/javascript;base64,${Buffer.from(source).toString('base64')}`);
const config = {asOf:'2026-11-11',rules:[{key:'a',min:'2018-01-01',max:'2020-12-31'}, {key:'b',min:'2015-01-01',max:'2017-12-31'}]};

test('Inclusive server-provided bounds, gaps, reset and future dates', () => {
  for (const [date,status,key] of [['','missing',null],['2018-01-01','matched','a'],['2020-12-31','matched','a'],['2017-12-31','matched','b'],['2014-12-31','unmatched',null],['2026-11-12','invalid',null]]) {
    assert.deepEqual(matchBirthCategory(config,date),{status,key});
  }
});
test('Gregorian validation does not accept rolled dates or malformed input', () => {
  for (const date of ['2019-02-29','2020-02-30','0000-01-01','2018-13-01','2018-2-01','2018-01-00','<script>']) assert.equal(matchBirthCategory(config,date).status,'invalid');
  assert.equal(matchBirthCategory(config,'2020-02-29').key,'a');
});
test('Ambiguous or empty ranges never select a category', () => {
  assert.equal(matchBirthCategory({...config,rules:[...config.rules, config.rules[0]]},'2018-01-01').status,'unmatched');
  assert.equal(matchBirthCategory({...config,rules:[{key:'empty',empty:true,min:null,max:null}]},'2018-01-01').status,'unmatched');
});

test('Incomplete or reversed ranges leave the full unfiltered server content in place', () => {
  for (const rules of [null, [null], [{key:'a',min:'2022-01-01',max:'2021-12-31'}]]) {
    assert.equal(matchBirthCategory({...config, rules}, '2019-01-01').status, 'invalid');
  }
  const input = {disabled: true};
  const cards = [{dataset:{birthRule:'a'}}, {dataset:{birthRule:'a'}}];
  const root = {
    dataset: {birthConfig: JSON.stringify(config)},
    matches: selector => selector === '[data-birth-category]',
    querySelector: selector => selector === '[data-birth-date]' ? input : {},
    querySelectorAll: selector => selector === '[data-birth-rule]' ? cards : [],
  };
  const cleanup = init(root);
  assert.equal(input.disabled, true);
  assert.equal(cards.some(card => card.hidden), false);
  cleanup();
});

test('Filtering and reset survive reinitialization and cleanup restores the non-JS fallback', () => {
  const input = Object.assign(new EventTarget(), {
    value: '', disabled: true, validity: {badInput:false}, focused:false,
    setAttribute(name, value) { this[name] = value; },
    removeAttribute(name) { delete this[name]; },
    focus() { this.focused = true; },
  });
  const all = Object.assign(new EventTarget(), {hidden:true});
  const cards = ['a','b'].map(birthRule => ({dataset:{birthRule}}));
  const messages = ['missing','matched','invalid','unmatched'].map(birthMessage => ({dataset:{birthMessage}}));
  const root = {
    dataset: {birthConfig:JSON.stringify(config)},
    matches: selector => selector === '[data-birth-category]',
    querySelector: selector => selector === '[data-birth-date]' ? input : all,
    querySelectorAll: selector => selector === '[data-birth-rule]' ? cards
      : selector === '[data-birth-message]' ? messages : [],
  };
  const previous = init(root);
  const cleanup = init(root);
  previous();
  assert.equal(input.disabled, false);
  input.value = '2017-12-31';
  input.dispatchEvent(new Event('input'));
  assert.deepEqual(cards.map(card => card.hidden), [true,false]);
  assert.equal(root.dataset.birthStatus, 'matched');
  assert.equal(all.hidden, false);
  all.dispatchEvent(new Event('click'));
  assert.equal(input.value, '');
  assert.equal(input.focused, true);
  assert.deepEqual(cards.map(card => card.hidden), [false,false]);
  input.validity.badInput = true;
  input.dispatchEvent(new Event('change'));
  assert.equal(input['aria-invalid'], 'true');
  assert.equal(root.dataset.birthStatus, 'invalid');
  cleanup();
  input.dispatchEvent(new Event('change'));
  assert.equal(input.disabled, true);
  assert.equal(input['aria-invalid'], undefined);
  assert.equal(root.dataset.birthStatus, undefined);
  assert.deepEqual(messages.map(message => message.hidden), [false,true,true,true]);
});
