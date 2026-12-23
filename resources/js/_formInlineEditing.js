import initInlineEditor from './_inlineEditor.js';
import { registerInlineEditProvider } from './_inlineEditProviders.mjs';

const contexts = new WeakMap();
let registered = false;
const publicModel = root => {
  try { return JSON.parse(root.getAttribute('data-module-form') || '{}'); } catch { return {}; }
};
const rootFor = element => element?.closest?.('[data-module-form]');
const devMode = () => window.APP_CONFIG?.devMode === true || window.__APP_CONFIG__?.devMode === true;
const valueAt = (object, path) => path.split('.').reduce((value, key) => value?.[key], object);
const localEndpoint = value => typeof value === 'string' && value.startsWith('/') && !value.startsWith('//') && !/[\s\\<>"`]/.test(value) ? value : null;
const translateError = root => root.dataset.formLocale === 'eu'
  ? 'Ezin izan da gorde. Edukia edo saioa aldatu da; kargatu berriro eta berrikusi.'
  : 'No se ha podido guardar. El contenido o la sesión ha cambiado; recarga y revisa.';

async function contextFor(root, force = false) {
  const existing = contexts.get(root);
  const model = publicModel(root);
  const locale = root.dataset.formLocale || model.locale;
  if (!force && existing?.locale === locale) return existing;
  if (root.dataset.formOwner === 'code') {
    if (!devMode()) return null;
    const context = { owner: 'code', editable: true, locale, saveUrl: localEndpoint(model.inline?.save) || '/_liquidstack/forms/inline' };
    contexts.set(root, context);
    return context;
  }
  const parameters = new URLSearchParams({ key: root.dataset.formKey, locale });
  const contextUrl = localEndpoint(model.inline?.context);
  const saveUrl = localEndpoint(model.inline?.save);
  if (!contextUrl || !saveUrl) return null;
  const response = await fetch(contextUrl + '?' + parameters, {
    credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' },
  });
  if (!response.ok || response.redirected) return null;
  const result = await response.json();
  const context = result.context || result;
  if (typeof context.csrf !== 'string' || (context.editable !== true && context.pending_draft !== true)) return null;
  const notice = context.pending_draft === true ? (locale === 'eu'
    ? 'Argitaratu gabeko zirriborroa dago. Berrikusi eta argitaratu Administrazioan; ondoren kargatu orria berriro.'
    : 'Hay un borrador pendiente. Revísalo y publícalo en Administración; después recarga esta página.')
    : context.hash !== model.definition_hash ? (locale === 'eu'
      ? 'Edukiaren bertsioa aldatu da. Kargatu orria berriro editatu aurretik.'
      : 'La versión del contenido ha cambiado. Recarga la página antes de editar.') : '';
  contexts.set(root, { ...context, owner: 'admin', locale, notice, saveUrl });
  return contexts.get(root);
}

function installProvider() {
  if (registered) return;
  registered = true;
  registerInlineEditProvider('forms', {
    canEdit: element => {
      const context = contexts.get(rootFor(element));
      return context?.editable === true || Boolean(context?.notice);
    },
    async resolve({ element }) {
      const root = rootFor(element);
      const context = await contextFor(root, true);
      if (!context) return null;
      if (context.notice) return { notice: context.notice };
      const model = publicModel(root);
      const path = element.dataset.formCopyKey;
      const raw = valueAt(model.definition?.copy?.[context.locale], path);
      if (typeof raw !== 'string') return null;
      const related = [];
      const addRelated = (copyPath, label = copyPath) => {
        const text = valueAt(model.definition.copy[context.locale],copyPath);
        if (typeof text !== 'string' || copyPath === path || related.some(entry => entry.key === copyPath)) return;
        related.push({key:copyPath,suffix:copyPath,type:'scalar',fields:{text},meta:{formCopyPath:copyPath,label}});
      };
      if (path === 'title') {
        for (const key of ['intro','submit','success']) addRelated(key);
        // Entirely empty informational blocks have no visible gesture target.
        // Keep them reachable from the title without exposing visitor input.
        for (const [id, block] of Object.entries(model.definition.copy[context.locale].blocks || {})) {
          if (!String(block.title || '').trim() && !String(block.text || '').trim()) {
            addRelated('blocks.'+id+'.title');addRelated('blocks.'+id+'.text');
          }
        }
      }
      const blockMatch = /^blocks\.([a-z][a-z0-9_]*)\.(title|text)$/.exec(path);
      if (blockMatch) {
        addRelated('blocks.'+blockMatch[1]+'.title');addRelated('blocks.'+blockMatch[1]+'.text');
      }
      const fieldMatch = /^fields\.([a-z][a-z0-9_]*)\.label$/.exec(path);
      if (fieldMatch) {
        const fieldPath = 'fields.' + fieldMatch[1];
        const fieldCopy = valueAt(model.definition.copy[context.locale], fieldPath);
        for (const [suffix, text] of Object.entries({ help: fieldCopy.help, placeholder: fieldCopy.placeholder,
          ...Object.fromEntries(Object.entries(fieldCopy.options || {}).map(([id, label]) => ['options.' + id, label])) })) {
          if (typeof text !== 'string') continue;
          addRelated(fieldPath+'.'+suffix,suffix);
        }
      }
      return { scope: 'forms', type: 'scalar', fields: { text: raw }, related,
        fieldMeta: { text: { controlType: 'textarea', richText: false, label: path } } };
    },
    async save({ values, element, applyMeta }) {
      const root = rootFor(element);
      const context = await contextFor(root);
      if (!context || context.notice || context.editable !== true || typeof values.text !== 'string') throw new Error(context?.notice || translateError(root));
      const model = publicModel(root);
      const copyPath = applyMeta?.formCopyPath || element.dataset.formCopyKey;
      if (valueAt(model.definition?.copy?.[context.locale], copyPath) === values.text) return;
      const payload = {
        key: root.dataset.formKey, locale: context.locale, path: copyPath,
        value: values.text, expected_revision: context.expected_revision ?? context.revision ?? model.definition?.revision,
        expected_hash: context.expected_hash ?? context.hash ?? model.definition_hash,
        csrf: context.csrf ?? root.querySelector('[name="csrf"]')?.value,
      };
      if (context.owner === 'code') payload.nonce = root.querySelector('[name="nonce"]')?.value;
      const response = await fetch(context.saveUrl, {
        method: 'POST', credentials: 'same-origin', cache: 'no-store',
        headers: { 'Content-Type': context.owner === 'code' ? 'application/json' : 'application/x-www-form-urlencoded', Accept: 'application/json' },
        body: context.owner === 'code' ? JSON.stringify(payload) : new URLSearchParams(payload),
      });
      const result = await response.json().catch(() => ({}));
      if (!response.ok || result.ok === false) throw new Error(result.message || translateError(root));
      let definition = result.definition ?? result.state?.definition ?? result.form?.definition;
      if (!definition && typeof result.value === 'string' && Number.isInteger(result.revision)) {
        definition = structuredClone(model.definition);
        const parts = payload.path.split('.');
        const leaf = parts.pop();
        const parent = parts.reduce((node, part) => node?.[part], definition.copy?.[context.locale]);
        if (!parent || !Object.prototype.hasOwnProperty.call(parent, leaf)) throw new Error(translateError(root));
        parent[leaf] = result.value;
        definition.revision = result.revision;
      }
      if (!definition) throw new Error(translateError(root));
      // Other instances of this form retain their own visitor values and nonces.
      document.querySelectorAll('[data-module-form]').forEach(instance => {
        if (instance.dataset.formKey !== root.dataset.formKey) return;
        const previous = publicModel(instance);
        const detail = { definition, definition_hash: result.definition_hash ?? result.hash ?? result.state?.definition_hash };
        if (instance === root && result.state) detail.state = result.state;
        if (result.facts ?? result.state?.facts) detail.facts = result.facts ?? result.state.facts;
        const publicUpdate = { definition: detail.definition, definition_hash: detail.definition_hash ?? previous.definition_hash };
        if (detail.facts) publicUpdate.facts = detail.facts;
        instance.setAttribute('data-module-form', JSON.stringify({ ...previous, ...publicUpdate }));
        instance.dataset.formRevision = String(definition.revision);
        instance.dispatchEvent(new CustomEvent('forms:inlineupdated', { detail }));
        contexts.delete(instance);
        void contextFor(instance, true);
      });
    },
  });
}

/** Uses Ctrl + double click and the native modal; no parallel editor is added. */
export default function initFormInlineEditing(root) {
  if (!(root instanceof Element) || !root.matches('[data-module-form]')) return () => {};
  installProvider();
  let disposed = false;
  void contextFor(root).then(context => {
    if (!disposed && (context?.editable || context?.notice)) initInlineEditor({ providersOnly: true });
  }).catch(() => {});
  const onLanguage = () => { contexts.delete(root); queueMicrotask(() => { if (!disposed) void contextFor(root).catch(() => {}); }); };
  window.addEventListener('app:languagechange', onLanguage);
  return () => { disposed = true; contexts.delete(root); window.removeEventListener('app:languagechange', onLanguage); };
}
