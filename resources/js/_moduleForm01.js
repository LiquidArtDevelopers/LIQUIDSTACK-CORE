/** Universal form. The server projects the clock to ISO ranges; browser
 * conditions never calculate ages, fees, admission or a season of their own. */
import initFormInlineEditing from './_formInlineEditing.js';

const instances = new WeakMap();
const INVALID_VALUE = Symbol('invalidFormValue');
const own = (value, key) => value != null && Object.prototype.hasOwnProperty.call(value, key);
const object = (value) => value !== null && typeof value === 'object' && !Array.isArray(value);
const scalar = (value) => typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean';
const isoDate = (value) => {
  if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return false;
  if (value.slice(0, 4) === '0000') return false;
  const date = new Date(`${value}T12:00:00Z`);
  return !Number.isNaN(date.valueOf()) && date.toISOString().slice(0, 10) === value;
};

/** Tri-state AST, matching Core Forms RuleEvaluator. null means incomplete. */
export function evaluateFormCondition(condition, values) {
  if (!object(condition)) return null;
  if (Array.isArray(condition.all)) {
    const results = condition.all.map((item) => evaluateFormCondition(item, values));
    return results.includes(false) ? false : results.includes(null) ? null : true;
  }
  if (Array.isArray(condition.any)) {
    const results = condition.any.map((item) => evaluateFormCondition(item, values));
    return results.includes(true) ? true : results.includes(null) ? null : false;
  }
  const value = values?.[condition.field];
  if (value === INVALID_VALUE) return null;
  const filled = value !== undefined && value !== null && value !== '' && (!Array.isArray(value) || value.length > 0);
  if (condition.op === 'filled') return filled && value !== false;
  if (!filled) return null;
  if (condition.op === 'eq') return scalar(value) && value === condition.value;
  if (condition.op === 'in') return scalar(value) && Array.isArray(condition.values) && condition.values.includes(value);
  if (condition.op === 'contains') return Array.isArray(value) ? value.includes(condition.value) : typeof value === 'string' && typeof condition.value === 'string' && value.includes(condition.value);
  if (condition.op === 'between') {
    if (typeof value !== 'number' || !Number.isFinite(value)) return null;
    const number = value;
    return (condition.min == null || number >= Number(condition.min)) && (condition.max == null || number <= Number(condition.max));
  }
  if (condition.op === 'date_between') {
    if (!isoDate(value)) return null;
    return (condition.min == null || value >= condition.min) && (condition.max == null || value <= condition.max);
  }
  // Unprojected age expressions are deliberately not interpreted client-side.
  return null;
}

/** Pure projection: independent rule sets combine by intersection; alternatives
 * within one set combine by union. Missing/invalid data uses explicit fallback. */
export function projectFormRules(definition, values = {}) {
  const canonical = {};
  for (const field of definition.fields || []) {
    let value = values[field.id];
    if (!own(values, field.id)) continue;
    if (typeof value === 'string') value = value.trim();
    if (field.type === 'checkbox') value = ['1', 1, true].includes(value) ? true : ['', false, 0].includes(value) ? false : INVALID_VALUE;
    else if (field.type === 'number' && value !== '' && value != null) value = /^[-+]?(?:\d+(?:\.\d*)?|\.\d+)(?:e[-+]?\d+)?$/i.test(String(value)) && Number.isFinite(Number(value)) ? Number(value) : INVALID_VALUE;
    else if (field.type === 'date' && value) value = isoDate(value) && (!field.min || value >= field.min) && (!field.max || value <= field.max) ? value : INVALID_VALUE;
    else if (!['checkboxes', 'multiselect', 'number', 'checkbox'].includes(field.type) && value != null && typeof value !== 'string') value = INVALID_VALUE;
    if (field.options?.length && value !== '' && value != null) {
      const known = new Set(field.options.filter((item) => !item.disabled).map((item) => item.id));
      const multiple = ['checkboxes', 'multiselect'].includes(field.type);
      if (multiple !== Array.isArray(value) || (Array.isArray(value) ? value.some((item) => !known.has(item)) : !known.has(value))) value = INVALID_VALUE;
    }
    canonical[field.id] = value;
  }
  let result;
  for (let pass = 0; pass <= definition.fields.length; pass++) {
    result = projectFormPass(definition, canonical);
    let changed = false;
    for (const [id, visible] of Object.entries(result.fields)) {
      if (!visible && own(canonical, id)) { delete canonical[id]; changed = true; }
    }
    for (const [id, allowed] of Object.entries(result.options)) {
      if (!own(canonical, id)) continue;
      const selected = Array.isArray(canonical[id]) ? canonical[id] : [canonical[id]];
      if (selected.some((item) => typeof item !== 'string' || !allowed.includes(item))) { delete canonical[id]; changed = true; }
    }
    if (!changed) return result;
  }
  return result; // The server compiler rejects cycles; the loop is bounded.
}

function projectFormPass(definition, canonical) {
  const fields = {}; const blocks = {}; const options = {}; const required = new Set(); const derived = {}; const sets = {};
  for (const field of definition.fields || []) {
    fields[field.id] = true;
    if (field.required) required.add(field.id);
    if (Array.isArray(field.options) && field.options.length) options[field.id] = field.options.filter((item) => !item.disabled).map((item) => item.id);
  }
  for (const block of definition.blocks || []) blocks[block.id] = true;
  for (const set of definition.rule_sets || []) {
    const rules = Array.isArray(set.rules) ? set.rules : [];
    const results = rules.map((rule) => evaluateFormCondition(rule.when, canonical));
    const matched = rules.filter((_, index) => results[index] === true);
    sets[set.id] = matched.length ? 'matched' : results.includes(null) ? 'unknown' : 'unmatched';
    const showAll = !matched.length && set.fallback === 'show_all';
    const fieldTargets = new Set(rules.flatMap((rule) => rule.show_fields || []));
    const blockTargets = new Set(rules.flatMap((rule) => rule.show_blocks || []));
    const shownFields = new Set(matched.flatMap((rule) => rule.show_fields || []));
    const shownBlocks = new Set(matched.flatMap((rule) => rule.show_blocks || []));
    for (const id of fieldTargets) if (own(fields, id)) fields[id] = fields[id] && (showAll || shownFields.has(id));
    for (const id of blockTargets) if (own(blocks, id)) blocks[id] = blocks[id] && (showAll || shownBlocks.has(id));
    const optionTargets = new Set(rules.flatMap((rule) => Object.keys(rule.allow_options || {})));
    for (const id of optionTargets) {
      if (!own(options, id) || showAll) continue;
      const allowed = new Set(matched.flatMap((rule) => rule.allow_options?.[id] || []));
      options[id] = options[id].filter((option) => allowed.has(option));
    }
    for (const rule of matched) {
      for (const id of rule.required_fields || []) required.add(id);
      for (const [id, value] of Object.entries(rule.set_values || {})) derived[id] = value;
    }
  }
  return { fields, blocks, options, required: [...required].filter((id) => fields[id]), derived, sets };
}

export function formatFormCopy(template, facts = {}) {
  if (typeof template !== 'string') return '';
  return template.replace(/\{(year|birth_year_min|birth_year_max)(?::([a-z][a-z0-9_-]{0,63}))?\}/g, (token, type, field) => {
    if (type === 'year') return scalar(facts.year) ? String(facts.year) : token;
    const ranges = object(facts.date_ranges) ? facts.date_ranges : {};
    const keys = Object.keys(ranges);
    const range = field ? ranges[field] : keys.length === 1 ? ranges[keys[0]] : null;
    const date = range?.[type === 'birth_year_min' ? 'min' : 'max'];
    return isoDate(date) ? date.slice(0, 4) : token;
  });
}

const readCopy = (copy, path) => {
  let value = copy;
  for (const part of path.split('.')) value = value != null && own(value, part) ? value[part] : undefined;
  return scalar(value) ? String(value) : '';
};
const readConfiguration = (module) => {
  try {
    const result = JSON.parse(module.dataset.moduleForm || '');
    return object(result) && object(result.definition) && result.definition.schema_version === 1
      && Array.isArray(result.definition.fields) && object(result.definition.copy) ? result : null;
  } catch { return null; }
};
const formControls = (field) => [...field.querySelectorAll('input,select,textarea')];

function createInstance(module) {
  const initial = readConfiguration(module);
  const form = module.querySelector('[data-universal-form]');
  if (!initial || !form) return () => {};
  instances.get(module)?.();
  let state = initial; let locale = initial.locale; let pending = false; let complete = initial.status === 'success';
  let terminal = complete || initial.terminal === true;
  let destroyed = false; let currentRequest = null; let forceReview = initial.status === 'conflict';
  // SSR flash errors are rendered in the form, never in the inline editor's public model.
  const reviewFields = new Set([...form.querySelectorAll('[data-form-error]:not([hidden])')].map((node) => node.dataset.formError));
  let structuralConflict = false; let successorCleanup = null;
  const body = form.querySelector(':scope > fieldset');
  const status = form.querySelector('[data-form-status]');
  const preview = form.querySelector('[data-form-preview]');
  const submit = form.querySelector('[data-form-submit]');
  const loading = form.querySelector('[data-form-loading]');
  const fieldNodes = new Map([...form.querySelectorAll('[data-form-field]')].map((node) => [node.dataset.formField, node]));
  const blockNodes = new Map([...form.querySelectorAll('[data-form-block]')].map((node) => [node.dataset.formBlock, node]));
  const originalDisabled = new Map([...form.querySelectorAll('input,select,textarea')].map((node) => [node, node.disabled]));
  const originalRequired = new Map([...form.querySelectorAll('input,select,textarea')].map((node) => [node, node.required]));
  const originalOptions = new Map([...form.querySelectorAll('option')].map((node) => [node, { disabled: node.disabled, hidden: node.hidden }]));
  const originalOptionWrappers = new Map([...form.querySelectorAll('label[data-form-option]')].map((node) => [node, node.hidden]));
  const cleanupInline = initFormInlineEditing(module);
  const publishModel = () => {
    const { definition, facts, ui: currentUi, ui_by_locale, owner, status: currentStatus, definition_hash, inline } = state;
    module.dataset.moduleForm = JSON.stringify({ definition, facts, ui: currentUi, ui_by_locale, owner, status: currentStatus, definition_hash, inline, locale, terminal });
  };
  let previous = null;
  const ui = (key) => state.ui_by_locale?.[locale]?.[key] ?? state.ui?.[key] ?? '';
  const values = () => {
    const result = {};
    for (const definition of state.definition.fields) {
      const node = fieldNodes.get(definition.id);
      if (!node) continue;
      const controls = formControls(node);
      const multiple = definition.type === 'checkboxes' || definition.type === 'multiselect' || definition.multiple;
      if (definition.type === 'multiselect') result[definition.id] = [...(controls[0]?.selectedOptions || [])].map((option) => option.value);
      else if (multiple) result[definition.id] = controls.filter((control) => control.checked).map((control) => control.value);
      else if (definition.type === 'radio' || definition.type === 'checkbox') result[definition.id] = controls.find((control) => control.checked)?.value || '';
      else result[definition.id] = controls[0]?.value || '';
    }
    return result;
  };
  const clearField = (node) => {
    let changed = false;
    for (const control of formControls(node)) {
      if (control.matches('[type=checkbox],[type=radio]')) { changed ||= control.checked; control.checked = false; }
      else if (control.multiple) for (const option of control.options) { changed ||= option.selected; option.selected = false; }
      else { changed ||= control.value !== ''; control.value = ''; }
    }
    return changed;
  };
  const setValue = (node, value) => {
    for (const control of formControls(node)) {
      if (control.matches('[type=checkbox],[type=radio]')) control.checked = String(control.value) === String(value);
      else if (!control.multiple) control.value = String(value);
    }
  };
  const showStatus = (message, kind = 'invalid', focus = false) => {
    if (!status) return;
    status.textContent = typeof message === 'string' ? message : '';
    status.hidden = !status.textContent;
    status.dataset.status = kind;
    if (focus && !status.hidden) status.focus({ preventScroll: false });
  };
  const setBusy = (value) => {
    pending = value;
    module.setAttribute('aria-busy', String(value));
    if (body) body.disabled = value || terminal;
    if (submit) submit.disabled = value || terminal || structuralConflict;
    if (loading) loading.hidden = !value;
  };
  const updatePreview = (projection) => {
    if (!preview) return;
    preview.hidden = !Object.keys(projection.sets).length;
    preview.dataset.formMatch = Object.values(projection.sets).every((value) => value === 'matched') ? 'matched' : 'all';
    const message = preview.querySelector('[data-form-ui]');
    const list = preview.querySelector('[data-form-preview-values]');
    if (!list) return;
    const ids = new Set(Object.keys(projection.derived));
    const visit = (condition) => {
      if (!object(condition)) return;
      if (typeof condition.field === 'string') ids.add(condition.field);
      for (const child of condition.all || condition.any || []) visit(child);
    };
    for (const set of state.definition.rule_sets || []) for (const rule of set.rules || []) visit(rule.when);
    const currentValues = values(); const copy = state.definition.copy[locale];
    const fragment = document.createDocumentFragment();
    for (const field of state.definition.fields) {
      if (!ids.has(field.id)) continue;
      const value = currentValues[field.id];
      if (value == null || value === '' || (Array.isArray(value) && !value.length)) continue;
      const row = document.createElement('div'); const label = document.createElement('dt'); const display = document.createElement('dd');
      label.textContent = formatFormCopy(readCopy(copy, `fields.${field.id}.label`), state.facts);
      if (field.type === 'date' && isoDate(value)) {
        try { display.textContent = new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeZone: 'UTC' }).format(new Date(`${value}T12:00:00Z`)); }
        catch { display.textContent = value; }
      } else display.textContent = (Array.isArray(value) ? value : [value]).map((item) => readCopy(copy, `fields.${field.id}.options.${item}`) || String(item)).join(', ');
      row.append(label, display); fragment.append(row);
    }
    list.replaceChildren(fragment);
    if (message) {
      const key = forceReview ? 'fields' : list.childElementCount ? 'details' : 'empty_state';
      message.dataset.formUi = key;
      message.textContent = ui(key);
    }
  };
  const applyRules = ({ userChange = false, depth = 0 } = {}) => {
    const projection = projectFormRules(state.definition, values());
    let reconciled = false;
    for (const definition of state.definition.fields) {
      const id = definition.id; const node = fieldNodes.get(id);
      if (!node) continue;
      // Only a field actually rejected by the server may need a normally hidden
      // value for correction. Keep unrelated branches and options filtered.
      const review = reviewFields.has(id);
      const visible = projection.fields[id] !== false;
      const active = forceReview || review || visible;
      if (userChange && !active && previous?.fields[id] !== false) reconciled = clearField(node) || reconciled;
      node.hidden = !active;
      const allowed = projection.options[id];
      for (const control of formControls(node)) {
        const directOption = control.closest('[data-form-option]');
        const permitted = forceReview || !directOption || (visible && (!allowed || allowed.includes(directOption.dataset.formOption)))
          || (review && (directOption.dataset.formOption === '' ? !visible : control.checked));
        control.disabled = Boolean(originalDisabled.get(control)) || !active || !permitted || (!forceReview && !review && own(projection.derived, id));
        control.required = active && projection.required.includes(id) && (control.type !== 'checkbox' || definition.type === 'checkbox');
        if (directOption) {
          directOption.hidden = !permitted;
          if (!permitted && control.checked) { control.checked = false; reconciled = true; }
        }
        if (control.tagName === 'SELECT') {
          for (const option of control.querySelectorAll('[data-form-option]')) {
            const available = !originalOptions.get(option)?.disabled && (forceReview || (visible && (!allowed || allowed.includes(option.value))) || (review && option.selected));
            option.disabled = !available; option.hidden = !available;
            if (!available && option.selected) { option.selected = false; reconciled = true; }
          }
        }
      }
      if (!forceReview && !review && own(projection.derived, id) && active) setValue(node, projection.derived[id]);
      else if (userChange && previous && own(previous.derived, id) && !own(projection.derived, id)) clearField(node);
    }
    for (const [id, node] of blockNodes) node.hidden = !forceReview && projection.blocks[id] === false;
    updatePreview(projection);
    previous = projection;
    if (reconciled && depth < state.definition.fields.length) applyRules({ userChange: true, depth: depth + 1 });
  };
  const localize = (nextLocale) => {
    if (!state.definition.copy[nextLocale]) return;
    const previousUi = state.ui_by_locale?.[locale] ?? state.ui ?? {};
    locale = nextLocale;
    state.locale = locale;
    publishModel();
    module.dataset.formLocale = locale;
    const lang = form.querySelector('input[name="lang"]');
    if (lang) lang.value = locale;
    const copy = state.definition.copy[locale];
    for (const node of form.querySelectorAll('[data-form-copy-key]')) {
      const raw = readCopy(copy, node.dataset.formCopyKey);
      node.textContent = formatFormCopy(raw, state.facts);
      if (node.hasAttribute('data-form-optional-copy')) node.hidden = node.textContent.trim() === '';
      node.dataset.formCopyTemplate = raw;
      node.dataset.formLocale = locale;
      node.dataset.formRevision = String(state.definition.revision);
    }
    for (const node of form.querySelectorAll('[data-form-placeholder]')) node.placeholder = formatFormCopy(readCopy(copy, node.dataset.formPlaceholder), state.facts);
    for (const node of form.querySelectorAll('[data-form-ui]')) node.textContent = ui(node.dataset.formUi);
    for (const node of form.querySelectorAll('[data-form-error], [data-form-status]')) {
      const key = Object.keys(previousUi).find((candidate) => typeof previousUi[candidate] === 'string' && previousUi[candidate] !== '' && previousUi[candidate] === node.textContent);
      if (key && typeof ui(key) === 'string') node.textContent = ui(key);
    }
    if (complete) showStatus(formatFormCopy(readCopy(copy, 'success'), state.facts), 'success');
    else if (status?.dataset.status === 'network') showStatus(ui('network_error'), 'network');
    applyRules();
  };
  const clearErrors = () => {
    reviewFields.clear();
    for (const node of form.querySelectorAll('[data-form-error]')) { node.textContent = ''; node.hidden = true; }
    for (const control of form.querySelectorAll('[aria-invalid]')) control.removeAttribute('aria-invalid');
  };
  const showErrors = (errors) => {
    clearErrors();
    for (const node of form.querySelectorAll('[data-form-error]')) {
      const key = node.dataset.formError;
      if (typeof errors?.[key] !== 'string') continue;
      reviewFields.add(key);
      node.textContent = errors[key]; node.hidden = false;
      if (key === 'captcha_answer') form.querySelector('[name="captcha_answer"]')?.setAttribute('aria-invalid', 'true');
      else for (const control of formControls(fieldNodes.get(key) || document.createElement('div'))) control.setAttribute('aria-invalid', 'true');
    }
  };
  const focusErrors = () => {
    // :enabled also accounts for the disabled fieldset during submission.
    const first = [...form.querySelectorAll('[aria-invalid="true"]:enabled')].find((control) => !control.closest('[hidden], [inert]'));
    (first || status)?.focus();
  };
  const schemaSignature = (definition) => JSON.stringify({ fields: definition.fields.map(({ id, type, options, multiple }) => ({ id, type, options, multiple })), blocks: definition.blocks });
  const replaceAfterConflict = (fresh, message) => {
    if (typeof fresh.html !== 'string') return false;
    const template = document.createElement('template');
    template.innerHTML = fresh.html;
    const replacement = template.content.querySelector('[data-module-form]');
    const nextState = replacement ? readConfiguration(replacement) : null;
    if (!nextState || nextState.definition.key !== state.definition.key || template.content.querySelector('script')) return false;
    const saved = values();
    const oldFields = new Map(state.definition.fields.map((field) => [field.id, field]));
    const derivedTargets = new Set((nextState.definition.rule_sets || []).flatMap((set) => (set.rules || []).flatMap((rule) => Object.keys(rule.set_values || {}))));
    const newNodes = new Map([...replacement.querySelectorAll('[data-form-field]')].map((node) => [node.dataset.formField, node]));
    for (const field of nextState.definition.fields) {
      const old = oldFields.get(field.id); const node = newNodes.get(field.id);
      if (!old || !node || old.type !== field.type || field.derived || derivedTargets.has(field.id) || !own(saved, field.id)) continue;
      const value = saved[field.id];
      const optionIds = new Set((field.options || []).map((option) => option.id));
      for (const control of formControls(node)) {
        if (control.matches('[type=radio],[type=checkbox]')) control.checked = (Array.isArray(value) ? value : [value]).some((item) => String(item) === control.value) && (!optionIds.size || optionIds.has(control.value));
        else if (control.multiple) for (const option of control.options) option.selected = Array.isArray(value) && value.includes(option.value) && optionIds.has(option.value);
        else if (control.tagName !== 'SELECT' || optionIds.has(String(value)) || value === '') control.value = String(value);
      }
    }
    const newStatus = replacement.querySelector('[data-form-status]');
    if (newStatus) { newStatus.textContent = message; newStatus.hidden = !message; newStatus.dataset.status = 'conflict'; }
    cleanup();
    module.replaceWith(replacement);
    successorCleanup = createInstance(replacement);
    newStatus?.focus();
    return true;
  };
  const updateState = (fresh) => {
    if (!object(fresh)) return;
    if (fresh.terminal === true) terminal = true;
    for (const name of ['nonce', 'csrf', 'definition_hash']) {
      const control = form.querySelector(`input[name="${name}"]`);
      if (control && typeof fresh[name] === 'string') control.value = fresh[name];
    }
    if (typeof fresh.challenge === 'string') {
      const challenge = form.querySelector('[data-form-challenge]');
      if (challenge) challenge.textContent = fresh.challenge;
      const captcha = form.querySelector('[name="captcha_answer"]');
      if (captcha) captcha.value = '';
    }
    if (object(fresh.definition)) {
      structuralConflict = schemaSignature(fresh.definition) !== schemaSignature(state.definition);
      if (!structuralConflict) {
        state = { ...state, ...fresh };
        module.dataset.formRevision = String(state.definition.revision);
        localize(locale);
      }
    } else { state = { ...state, ...fresh }; publishModel(); }
  };
  const onChange = () => { if (!pending && !terminal) { forceReview = false; reviewFields.clear(); applyRules({ userChange: true }); } };
  const onLanguage = (event) => {
    const language = event.detail?.lang ?? event.detail?.locale;
    if (typeof language === 'string') localize(language);
  };
  const onInlineSave = (event) => {
    const detail = event.detail;
    if (!object(detail)) return;
    if (object(detail.state)) updateState(detail.state);
    else if (object(detail.definition) && detail.definition.key === state.definition.key) updateState(detail);
  };
  const onSubmit = async (event) => {
    if (pending || terminal || structuralConflict) { event.preventDefault(); return; }
    event.preventDefault();
    const data = new FormData(form); // Capture BEFORE pending fieldset is disabled.
    data.set('lang', locale);
    clearErrors();
    setBusy(true);
    const abort = new AbortController(); currentRequest = abort;
    let focusAfterValidation = false;
    let timedOut = false;
    const timeout = setTimeout(() => { timedOut = true; abort.abort(); }, 20000);
    try {
      const response = await fetch(form.action, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: data, signal: abort.signal });
      const type = response.headers.get('content-type') || '';
      if (!type.includes('application/json')) throw new Error('Unexpected form response');
      const result = await response.json();
      if (!object(result) || typeof result.ok !== 'boolean' || typeof result.message !== 'string' || !object(result.state)) throw new Error('Invalid form response');
      if (destroyed || currentRequest !== abort) return;
      if (response.status === 409 && replaceAfterConflict(result.state, result.message)) return;
      // updateState can relocalize and immediately project the rules again.
      forceReview = !result.ok && (response.status === 409 || result.status === 'conflict');
      if (!result.ok) showErrors(result.field_errors);
      updateState(result.state);
      if (result.code === 'forms.uncertain') terminal = true;
      if (result.ok && response.ok && (result.status === 'success' || result.state.status === 'success' || result.state.complete === true)) {
        complete = true;
        terminal = true;
        form.reset();
        clearErrors();
        showStatus(result.message, 'success', true);
      } else {
        applyRules();
        showStatus(result.message, result.code || 'invalid');
        focusAfterValidation = true;
      }
    } catch (error) {
      if (!destroyed && (error.name !== 'AbortError' || timedOut)) showStatus(ui('network_error'), 'network', true);
      // Never retry automatically: a timeout may follow a successful delivery.
    } finally {
      clearTimeout(timeout);
      if (!destroyed && currentRequest === abort) {
        currentRequest = null; publishModel(); setBusy(false);
        if (focusAfterValidation) focusErrors();
      }
    }
  };
  form.addEventListener('input', onChange);
  form.addEventListener('change', onChange);
  form.addEventListener('submit', onSubmit);
  window.addEventListener('app:languagechange', onLanguage);
  module.addEventListener('forms:inlineupdated', onInlineSave);
  applyRules();
  if (body) body.disabled = terminal;
  const cleanup = () => {
    if (destroyed) { successorCleanup?.(); return; }
    destroyed = true;
    currentRequest?.abort();
    cleanupInline?.();
    form.removeEventListener('input', onChange); form.removeEventListener('change', onChange); form.removeEventListener('submit', onSubmit);
    window.removeEventListener('app:languagechange', onLanguage); module.removeEventListener('forms:inlineupdated', onInlineSave);
    if (instances.get(module) === cleanup) {
      instances.delete(module);
      if (body) body.disabled = terminal;
      module.removeAttribute('aria-busy');
      for (const [node, disabled] of originalDisabled) { node.disabled = disabled; node.required = originalRequired.get(node); }
      for (const [node, original] of originalOptions) { node.disabled = original.disabled; node.hidden = original.hidden; }
      for (const [node, hidden] of originalOptionWrappers) node.hidden = hidden;
      for (const node of [...fieldNodes.values(), ...blockNodes.values()]) node.hidden = false;
      if (preview) preview.hidden = true;
      if (loading) loading.hidden = true;
      if (submit) submit.disabled = terminal;
    }
  };
  instances.set(module, cleanup);
  return cleanup;
}

export default function initModuleForm01(root = document) {
  const modules = [];
  if (root.matches?.('[data-module-form]')) modules.push(root);
  modules.push(...root.querySelectorAll('[data-module-form]'));
  const cleanups = modules.map(createInstance);
  return () => cleanups.forEach((cleanup) => cleanup());
}
