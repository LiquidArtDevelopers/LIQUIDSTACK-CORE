import assert from 'node:assert/strict';
import test from 'node:test';
import init from '../../../resources/js/_moduleContactMessage01.js';

// Comprobar el protocolo y el ciclo de vida sin red, sin credenciales y sin correo.
function fixture(preview = false) {
  const form = new EventTarget();
  const node = () => ({
    attributes: new Map(),
    setAttribute(key, value) { this.attributes.set(key, value); },
    removeAttribute(key) { this.attributes.delete(key); },
    focus() { form.focused = this; },
  });
  const fields = ['name', 'email', 'phone', 'message', 'privacy'];
  const errors = fields.map(name => ({
    hidden: true, id: name + '-error', dataset: { contactError: name },
  }));
  const states = ['sending', 'sent', 'expired', 'invalid', 'limited', 'uncertain', 'unavailable'];
  const messages = states.map(name => ({ ...node(), hidden: true, dataset: { contactStatus: name } }));
  const controls = Object.fromEntries([...fields, 'csrf'].map(name => [name, {
    ...node(), name, type: 'text', value: name + '-value', defaultValue: name + '-value',
  }]));
  Object.assign(controls.privacy, { type: 'checkbox', value: '1', checked: true, defaultChecked: true });
  Object.assign(controls.phone, { type: 'tel', value: '+34 600 123 456' });
  if (preview) delete controls.csrf;
  const button = node();
  form.hasAttribute = name => name === (preview ? 'data-contact-preview' : 'data-contact-async');
  form.matches = selector => selector.includes(preview ? 'data-contact-preview' : 'data-contact-async');
  form.querySelector = selector => selector.startsWith('button') ? button : null;
  form.querySelectorAll = selector => selector.includes('contact-status') ? messages : errors;
  form.elements = { namedItem: name => controls[name] };
  form.controls = controls;
  const submit = () => form.dispatchEvent(new Event('submit', { cancelable: true }));
  const fieldEvent = (name, type) => {
    const event = new Event(type, { cancelable: true });
    Object.defineProperty(event, 'target', { value: controls[name] });
    return form.dispatchEvent(event);
  };
  const shown = () => messages.filter(node => !node.hidden).map(node => node.dataset.contactStatus);
  return { form, controls, submit, shown, button, fieldEvent };
}

function install(t) {
  globalThis.window = globalThis;
  const original = globalThis.FormData;
  globalThis.FormData = class {
    constructor(form) {
      return Object.entries(form.controls).filter(([, field]) => !field.disabled)
        .map(([name, field]) => [name, field.value]);
    }
  };
  t.after(() => {
    globalThis.FormData = original;
    delete globalThis.window;
  });
  const requests = [];
  t.mock.method(globalThis, 'fetch', (_, options) => new Promise((resolve, reject) => {
    requests.push({ ...options, resolve, reject });
  }));
  return requests;
}

async function reply(request, status, result) {
  request.resolve({ status, json: async () => result });
  await new Promise(resolve => setImmediate(resolve));
}

test('Doble clic, validación, foco y segundo envío con token renovado', async t => {
  const requests = install(t);
  const { form, controls, submit, shown, button } = fixture();
  const cleanup = init(form);
  t.after(cleanup);
  submit();
  submit();
  assert.equal(requests.length, 1);
  assert.equal(button.disabled, true);
  assert.equal(requests[0].body.get('privacy'), '1');
  assert.equal(requests[0].body.get('phone'), '+34 600 123 456');
  assert.equal(requests[0].body.get('csrf'), 'csrf-value');
  assert.deepEqual(shown(), ['sending']);
  await reply(requests[0], 422, { status: 'invalid', errors: ['email', 'phone'], csrf: 'second' });
  assert.equal(button.disabled, false);
  assert.equal(form.focused, controls.email);
  assert.equal(controls.email.attributes.get('aria-describedby'), 'email-error');
  assert.equal(controls.phone.attributes.get('aria-describedby'), 'phone-error');
  assert.equal(controls.phone.value, '+34 600 123 456');
  assert.equal(controls.message.value, 'message-value');
  assert.deepEqual(shown(), ['invalid']);
  submit();
  assert.equal(requests[1].body.get('csrf'), 'second');
  await reply(requests[1], 200, { status: 'sent', errors: [], csrf: 'third' });
  assert.equal(controls.email.attributes.has('aria-invalid'), false);
  for (const name of ['name', 'email', 'phone', 'message']) {
    assert.equal(controls[name].value, '');
    assert.equal(controls[name].defaultValue, '');
  }
  assert.equal(controls.privacy.checked, false);
  assert.equal(controls.privacy.defaultChecked, false);
  assert.equal(controls.csrf.value, 'third');
  assert.deepEqual(shown(), ['sent']);
});

test('El showroom valida, recupera el foco y admite reinicios sin red ni credenciales', t => {
  const requests = install(t);
  const { form, controls, submit, shown, fieldEvent } = fixture(true);
  let resets = 0;
  form.reset = () => { resets++; };
  const first = init(form);
  const cleanup = init(form);
  first();
  assert.equal(fieldEvent('email', 'invalid'), true);
  assert.equal(fieldEvent('privacy', 'invalid'), true);
  assert.equal(controls.email.attributes.get('aria-describedby'), 'email-error');
  assert.equal(controls.privacy.attributes.get('aria-invalid'), 'true');
  assert.deepEqual(shown(), ['invalid']);
  fieldEvent('email', 'input');
  assert.equal(controls.email.attributes.has('aria-invalid'), false);
  assert.deepEqual(shown(), ['invalid']);
  fieldEvent('privacy', 'input');
  assert.deepEqual(shown(), []);
  assert.equal(submit(), false);
  assert.equal(resets, 1);
  assert.deepEqual(shown(), ['sent']);
  assert.equal(form.focused.dataset.contactStatus, 'sent');
  fieldEvent('message', 'input');
  assert.deepEqual(shown(), []);
  cleanup();
  fieldEvent('privacy', 'invalid');
  assert.deepEqual(shown(), []);
  assert.equal(submit(), true);
  assert.equal(resets, 1);
  assert.equal(requests.length, 0);
});

test('Reinicio, varias instancias y respuesta tardía sin falso positivo', async t => {
  const requests = install(t);
  const first = fixture();
  const second = fixture();
  const cleanup = init({ querySelectorAll: () => [first.form, second.form] });
  first.submit();
  const dispose = init(first.form);
  assert.equal(requests[0].signal.aborted, true);
  assert.deepEqual(first.shown(), ['uncertain']);
  assert.deepEqual(second.shown(), []);
  await reply(requests[0], 200, { status: 'sent', errors: [], csrf: 'obsolete' });
  assert.equal(first.controls.csrf.value, 'csrf-value');
  cleanup();
  assert.equal(second.submit(), true);
  assert.equal(first.submit(), false);
  await reply(requests[1], 503, { status: 'sent', errors: [], csrf: 'invalid' });
  assert.deepEqual(first.shown(), ['uncertain']);
  assert.equal(first.controls.message.value, 'message-value');
  assert.equal(requests.length, 2);
  dispose();
  assert.equal(first.submit(), true);
});
