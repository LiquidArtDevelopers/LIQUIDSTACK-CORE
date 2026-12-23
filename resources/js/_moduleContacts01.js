const cleanupKey = Symbol.for('liquidstack.moduleContacts01.cleanup');

/** The href is derived from editable copy, never a second source of content. */
export function deriveContactHref(kind, value) {
  const text = String(value ?? '').trim();
  if (kind === 'phone') {
    const digits = text.replace(/[^0-9+]/g, '');
    return /^\+?[0-9 ().-]{6,25}$/.test(text) && /^\+?[0-9]{6,15}$/.test(digits)
      ? `tel:${digits}` : '';
  }
  if (kind === 'email') {
    return /^[^\s<>@]+@(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?\.)+[a-zA-Z]{2,63}$/.test(text)
      && !/%0[ad]/i.test(text) ? `mailto:${text}` : '';
  }
  return '';
}

/** Keep derived links coherent after inline edits and reactive locale updates. */
export default function initModuleContacts01(scope = document) {
  const roots = [];
  if (scope?.matches?.('.moduleContacts01')) roots.push(scope);
  roots.push(...(scope?.querySelectorAll?.('.moduleContacts01') ?? []));
  const cleanups = roots.map(root => {
    root[cleanupKey]?.();
    const documentRef = root.ownerDocument;
    const view = documentRef.defaultView;
    const sync = () => {
      for (const kind of ['phone', 'email']) {
        root.querySelectorAll(`[data-contact-${kind}]`).forEach(link => {
          const href = deriveContactHref(kind, link.textContent);
          if (href) link.setAttribute('href', href);
          else link.removeAttribute('href');
        });
      }
    };
    let disposed = false;
    const cleanup = () => {
      if (disposed) return;
      disposed = true;
      documentRef.removeEventListener('liquidstack:inlineupdated', onInline);
      view.removeEventListener('app:languagechange', onLanguage);
      if (root[cleanupKey] === cleanup) delete root[cleanupKey];
    };
    const ensureConnected = () => {
      if (!root.isConnected) { cleanup(); return false; }
      return true;
    };
    const onInline = event => {
      if (ensureConnected() && event.detail?.elements?.some(element => root.contains(element))) sync();
    };
    const onLanguage = () => { if (ensureConnected()) sync(); };
    documentRef.addEventListener('liquidstack:inlineupdated', onInline);
    view.addEventListener('app:languagechange', onLanguage);
    root[cleanupKey] = cleanup;
    return cleanup;
  });
  return () => cleanups.forEach(cleanup => cleanup());
}
