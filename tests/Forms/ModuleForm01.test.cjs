'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../resources/js/_moduleForm01.js'), 'utf8')
  .replace(/^import .*;\r?\n/gm, '').replace(/^export (?:default )?/gm, '');

// Exercise the real event handlers with a synthetic DOM. No network or browser dependency.
function fixture({ initialErrors = [], selected = '', response = {}, http = 422 } = {}) {
  const events = {};
  const focused = [];
  const fieldset = { disabled: false };
  const status = { dataset: {}, focus() { focused.push('status'); } };
  const other = { dataset: { formBlock: 'other' } };
  const choiceIds = ['blocked', 'valid', 'hidden'];
  const definition = {
    key: 'example', schema_version: 1, revision: 1, copy: { es: {} },
    fields: [
      { id: 'group', type: 'text' }, { id: 'email', type: 'email' },
      { id: 'plan', type: 'radio', options: choiceIds.map(id => ({ id })) },
      { id: 'extra', type: 'text' },
    ],
    blocks: [{ id: 'other' }],
    rule_sets: [{ id: 'prices', fallback: 'hide', rules: [
      { when: { field: 'group', op: 'eq', value: 'A' }, allow_options: { plan: ['valid'] } },
      { when: { field: 'group', op: 'eq', value: 'B' }, show_fields: ['extra'], show_blocks: ['other'], allow_options: { plan: ['blocked'] } },
    ] }],
  };
  const controls = [];
  const makeInput = (id, value, field, label) => {
    const input = {
      value, checked: Boolean(label && value === selected), type: label ? 'radio' : 'text',
      disabled: false, required: false, invalid: initialErrors.includes(id),
      setAttribute(key, value) { if (key === 'aria-invalid') this.invalid = value === 'true'; },
      removeAttribute(key) { if (key === 'aria-invalid') this.invalid = false; },
      closest(query) { return query === '[data-form-option]' ? label : field.hidden || label?.hidden ? field : null; },
      focus() { if (!fieldset.disabled && !this.disabled && !field.hidden && !label?.hidden) focused.push(label ? value : id); },
      matches() { return Boolean(label); },
    };
    controls.push(input);
    return input;
  };
  const labels = choiceIds.map(value => ({ dataset: { formOption: value }, hidden: false }));
  const fields = definition.fields.map(({ id }) => {
    const field = { dataset: { formField: id } };
    const inputs = id === 'plan' ? labels.map(label => makeInput(id, label.dataset.formOption, field, label))
      : [makeInput(id, id === 'group' ? 'A' : '', field)];
    field.querySelectorAll = () => inputs;
    return field;
  });
  const errors = [...definition.fields.map(item => item.id), 'captcha_answer']
    .map(key => ({ dataset: { formError: key }, hidden: !initialErrors.includes(key) }));
  const captcha = makeInput('captcha_answer', '', {});
  const form = {
    addEventListener(type, fn) { events[type] = fn; },
    querySelector(selector) {
      return { ':scope > fieldset': fieldset, '[data-form-status]': status, '[name="captcha_answer"]': captcha }[selector];
    },
    querySelectorAll(selector) {
      return {
        '[data-form-field]': fields, '[data-form-block]': [other], 'input,select,textarea': controls,
        'label[data-form-option]': labels, '[data-form-error]': errors,
        '[data-form-error]:not([hidden])': errors.filter(item => !item.hidden),
        '[aria-invalid]': controls.filter(item => item.invalid),
        '[aria-invalid="true"]:enabled': controls.filter(item => item.invalid && !item.disabled && !fieldset.disabled),
      }[selector] || [];
    },
  };
  const root = {
    dataset: { moduleForm: JSON.stringify({ definition, locale: 'es', status: initialErrors.length ? 'invalid' : 'idle' }) },
    matches: () => true, querySelectorAll: () => [], querySelector: () => form,
    setAttribute() {}, addEventListener() {},
  };
  vm.runInNewContext(source + '\ninitModuleForm01(root);', {
    root, window: { addEventListener() {} }, initFormInlineEditing() {}, AbortController, setTimeout, clearTimeout,
    FormData: class { set() {} },
    fetch: async () => ({
      status: http, ok: false, headers: { get: () => 'application/json' },
      json: async () => ({ ok: false, message: 'Review', state: { definition, status: 'invalid' }, ...response }),
    }),
  });
  return {
    focused, other, fieldset, extra: fields[3], plans: fields[2].querySelectorAll(),
    visiblePlans: () => labels.filter(label => !label.hidden).map(label => label.dataset.formOption),
    submit: () => events.submit({ preventDefault() {} }), change: () => events.change(),
  };
}

test('invalid email keeps the selected branch and focuses the field after re-enabling the form', async () => {
  const f = fixture({ selected: 'valid', response: { field_errors: { email: 'Invalid' } } });
  const result = f.submit();
  assert.equal(f.fieldset.disabled, true);
  await result;
  assert.equal(f.fieldset.disabled, false);
  assert.deepEqual(f.focused, ['email']);
  assert.deepEqual(f.visiblePlans(), ['valid']);
  assert.equal(f.plans[1].checked, true);
  assert.equal(f.other.hidden, true);
  assert.equal(f.extra.hidden, true);
});

test('missing radio choice focuses the first allowed input and keeps other options filtered', async () => {
  const f = fixture({ response: { field_errors: { plan: 'Required' } } });
  await f.submit();
  assert.deepEqual(f.visiblePlans(), ['valid']);
  assert.deepEqual(f.focused, ['valid']);
});

test('SSR can expose a rejected choice for correction without exposing unrelated options', () => {
  const f = fixture({ selected: 'blocked', initialErrors: ['plan'] });
  assert.deepEqual(f.visiblePlans(), ['blocked', 'valid']);
  assert.equal(f.plans[0].checked, true);
  assert.equal(f.other.hidden, true);
  f.plans[0].checked = false;
  f.plans[1].checked = true;
  f.change();
  assert.deepEqual(f.visiblePlans(), ['valid']);
});

test('a rejected hidden field can be corrected while unrelated blocks remain hidden', async () => {
  const f = fixture({ response: { field_errors: { extra: 'Clear' } } });
  assert.equal(f.extra.hidden, true);
  await f.submit();
  assert.equal(f.extra.hidden, false);
  assert.deepEqual(f.focused, ['extra']);
  assert.equal(f.other.hidden, true);
  assert.deepEqual(f.visiblePlans(), ['valid']);
});

test('captcha errors focus the challenge and global errors fall back to the status', async () => {
  const f = fixture({ response: { field_errors: { captcha_answer: 'Incorrect' } } });
  await f.submit();
  assert.deepEqual(f.focused, ['captcha_answer']);
  assert.equal(f.other.hidden, true);
  const global = fixture();
  await global.submit();
  assert.deepEqual(global.focused, ['status']);
});

test('conflicts retain the full review until the next edit', async () => {
  const f = fixture({ http: 409, response: { status: 'conflict' } });
  await f.submit();
  assert.equal(f.other.hidden, false);
  assert.deepEqual(f.visiblePlans(), ['blocked', 'valid', 'hidden']);
  f.change();
  assert.equal(f.other.hidden, true);
  assert.deepEqual(f.visiblePlans(), ['valid']);
});
