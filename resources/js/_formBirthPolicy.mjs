import { matchBirthCategory } from './_moduleBirthCategory01.js';

const owners = new WeakMap();
const controlsFor = (form, name) => [...form.elements].filter(control => control.name === name || control.name === `${name}[]`);
const plainObject = value => value && typeof value === 'object' && !Array.isArray(value);
const bindingMap = value => plainObject(value) || Array.isArray(value) && value.length === 0;
const isoDate = value => matchBirthCategory({asOf:value, rules:[]}, value).status === 'unmatched';

/** Presentation only: the server validates the same policy at submission. */
export function isFormBirthPolicy(config) {
  const validBase = Boolean(plainObject(config) && isoDate(config.asOf)
    && Array.isArray(config.rules) && config.rules.length > 0
    && config.rules.every(rule => plainObject(rule) && typeof rule.key === 'string'
      && (rule.min === null || isoDate(rule.min))
      && (rule.empty === true || isoDate(rule.max) && (rule.min === null || rule.min <= rule.max)))
    && new Set(config.rules.map(rule => rule.key)).size === config.rules.length
    && plainObject(config.targets) && bindingMap(config.targets.fields) && bindingMap(config.targets.options)
    && Array.isArray(config.selections));
  if (!validBase) return false;
  const keys = new Set(config.rules.map(rule => rule.key));
  const validBindings = value => Array.isArray(value) && value.every(key => typeof key === 'string' && keys.has(key));
  return Object.values(config.targets.fields).every(validBindings)
    && Object.values(config.targets.options).every(options => bindingMap(options) && Object.values(options).every(validBindings))
    && config.selections.every(selection => plainObject(selection) && keys.has(selection.key)
      && typeof selection.field === 'string' && typeof selection.value === 'string');
}

/**
 * Enhances one existing form. No input or policy is sent, persisted or priced.
 * Errors restore the complete SSR presentation until the birth date changes.
 */
export default function initFormBirthPolicy(form) {
  owners.get(form)?.cleanup();
  const noop = { cleanup() {}, showAll() {}, replacePolicy() {}, reset() {} };
  let config;
  try { config = JSON.parse(form.dataset.applicationBirthPolicy || 'null'); } catch { return noop; }
  const input = controlsFor(form, 'your-date').find(control => control.type === 'date');
  if (!isFormBirthPolicy(config) || !input) return noop;
  const fields = [...form.querySelectorAll('[data-application-field]')];
  const options = [...form.querySelectorAll('[data-application-option-field]')];
  const status = form.querySelector('[data-application-birth-status]');
  const messages = [...form.querySelectorAll('[data-application-birth-message]')];
  const originalDisabled = new Map([...form.elements, ...form.querySelectorAll('option')].map(control => [control, control.disabled]));
  const originalHidden = new Map([...fields, ...options].map(element => [element, element.hidden]));
  const managedWrappers = new Set(), managedControls = new Set();
  const rememberTargets = policy => {
    if (!isFormBirthPolicy(policy)) return;
    for (const wrapper of fields) if (Array.isArray(policy.targets.fields[wrapper.dataset.applicationField])) {
      managedWrappers.add(wrapper);
      wrapper.querySelectorAll('input,select,textarea').forEach(control => managedControls.add(control));
    }
    for (const wrapper of options) if (Array.isArray(policy.targets.options[wrapper.dataset.applicationOptionField]?.[wrapper.dataset.applicationOptionValue])) {
      managedWrappers.add(wrapper);
      if (wrapper.tagName === 'OPTION') managedControls.add(wrapper);
      else wrapper.querySelectorAll('input,select,textarea').forEach(control => managedControls.add(control));
    }
    for (const selection of policy.selections) controlsFor(form, selection.field).forEach(control => managedControls.add(control));
  };
  rememberTargets(config);
  let disposed = false, forceAll = form.dataset.applicationServerErrors === 'true';
  const automaticSelections = new Set();
  let previousBirth = input.value;

  const formatLabels = () => {
    if (!isFormBirthPolicy(config)) return;
    const year = config.asOf.slice(0, 4);
    const minimum = config.unmatched_mode === 'reject' && config.rules.length === 1 ? config.rules[0].min : null;
    input.max = config.asOf;
    if (minimum && /^\d{4}-\d{2}-\d{2}$/.test(minimum)) input.min = minimum;
    for (const node of form.querySelectorAll('[data-birth-format]')) {
      node.textContent = node.dataset.birthFormat.replaceAll('{year}', year)
        .replaceAll('{birth_year_min}', minimum?.slice(0, 4) || '');
    }
  };
  const onLanguageChange = event => {
    const catalog = event.detail?.catalog;
    if (catalog && typeof catalog === 'object') for (const node of form.querySelectorAll('[data-birth-format]')) {
      const text = catalog[node.dataset.lang]?.text;
      if (typeof text === 'string') node.dataset.birthFormat = text;
    }
    formatLabels();
  };

  const announce = kind => {
    messages.forEach(message => { message.hidden = message.dataset.applicationBirthMessage !== kind; });
    if (status) status.hidden = !kind;
  };
  const restore = () => {
    managedWrappers.forEach(element => { element.hidden = originalHidden.get(element) ?? false; });
    managedControls.forEach(control => { control.disabled = originalDisabled.get(control) ?? false; });
  };
  const clearControl = control => {
    if (['radio', 'checkbox'].includes(control.type)) {
      const changed = control.checked; control.checked = false; return changed;
    }
    if (control.tagName === 'OPTION') {
      const changed = control.selected;
      if (changed && control.parentElement?.tagName === 'SELECT') control.parentElement.value = '';
      return changed;
    }
    const changed = Boolean(control.value); control.value = ''; return changed;
  };
  const update = event => {
    if (disposed) return;
    if (!isFormBirthPolicy(config)) return;
    const changedBirth = Boolean(event) && previousBirth !== input.value;
    if (changedBirth) forceAll = false;
    previousBirth = input.value;
    const result = input.validity.badInput ? { status: 'invalid', key: null } : matchBirthCategory(config, input.value);
    restore();
    form.dataset.applicationBirthState = result.status;
    if (forceAll || result.status !== 'matched') {
      if (!forceAll && changedBirth) {
        automaticSelections.forEach(control => { control.checked = false; });
        automaticSelections.clear();
      }
      announce(!forceAll && result.status === 'unmatched' ? 'unmatched' : null);
      return;
    }

    const inactive = new Set(); let cleared = false;
    for (const wrapper of fields) {
      const keys = config.targets.fields[wrapper.dataset.applicationField];
      if (!Array.isArray(keys) || keys.includes(result.key)) continue;
      wrapper.hidden = true;
      wrapper.querySelectorAll('input,select,textarea').forEach(control => inactive.add(control));
    }
    for (const wrapper of options) {
      const bindings = config.targets.options[wrapper.dataset.applicationOptionField];
      const keys = bindings?.[wrapper.dataset.applicationOptionValue];
      if (!Array.isArray(keys) || keys.includes(result.key)) continue;
      wrapper.hidden = true;
      if (wrapper.tagName === 'OPTION') inactive.add(wrapper);
      else wrapper.querySelectorAll('input,select,textarea').forEach(control => inactive.add(control));
    }
    for (const control of inactive) {
      cleared = clearControl(control) || cleared;
      control.disabled = true;
      control.removeAttribute('aria-invalid');
    }
    automaticSelections.clear();
    for (const selection of config.selections) {
      for (const control of controlsFor(form, selection.field)) {
        if (!['radio','checkbox'].includes(control.type) || control.value !== selection.value) continue;
        const selected = selection.key === result.key && !control.disabled;
        if (!selected && control.checked) cleared = true;
        control.checked = selected;
        if (selected) automaticSelections.add(control);
      }
    }
    announce(cleared && changedBirth ? 'review' : 'matched');
  };
  const showAll = () => { forceAll = true; restore(); announce(null); };
  const replacePolicy = next => {
    if (next !== null && !isFormBirthPolicy(next)) return;
    config = next;
    if (next === null) {
      form.removeAttribute('data-application-birth-policy'); restore(); announce(null);
    } else {
      rememberTargets(next);
      form.dataset.applicationBirthPolicy = JSON.stringify(next);
      formatLabels();
    }
    form.dispatchEvent(new CustomEvent('app:birthpolicychange', {bubbles:true, detail:{policy:config}}));
  };
  const reset = () => { forceAll = false; update(); };
  const cleanup = () => {
    if (disposed) return;
    disposed = true;
    input.removeEventListener('input', update); input.removeEventListener('change', update);
    window.removeEventListener('app:languagechange', onLanguageChange);
    if (owners.get(form)?.cleanup === cleanup) {
      restore(); announce(null); delete form.dataset.applicationBirthState; owners.delete(form);
    }
  };
  const owner = { cleanup, showAll, replacePolicy, reset };
  owners.set(form, owner);
  input.addEventListener('input', update); input.addEventListener('change', update);
  window.addEventListener('app:languagechange', onLanguageChange);
  formatLabels();
  update();
  return owner;
}
