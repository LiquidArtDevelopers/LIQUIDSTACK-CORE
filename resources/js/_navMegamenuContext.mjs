const cleanupKey = Symbol.for('liquidstack.navMegamenu01.context.cleanup');
const permissionPattern = /^[a-z][a-z0-9._:-]{0,127}$/;
const REQUEST_TIMEOUT_MS = 12_000;
const noop = () => {};

const contextValue = value => {
  if (!value || typeof value !== 'object' || Array.isArray(value)
    || Object.keys(value).sort().join(',') !== 'authenticated,permissions'
    || typeof value.authenticated !== 'boolean'
    || !Array.isArray(value.permissions) || value.permissions.length > 256
    || value.permissions.some(permission => typeof permission !== 'string'
      || !permissionPattern.test(permission))
    || (!value.authenticated && value.permissions.length !== 0)) return null;
  return {authenticated: value.authenticated, permissions: new Set(value.permissions)};
};

const sourceUrl = (source, view) => {
  if (typeof source !== 'string' || !source.trim() || !view.location?.href) return null;
  try {
    const url = new URL(source, view.location.href);
    return ['http:', 'https:'].includes(url.protocol)
      && url.origin === view.location.origin && !url.username && !url.password && !url.hash
      ? url : null;
  } catch { return null; }
};

/** An optional presentation context; every protected URL still authorizes its own request. */
export default function initNavMegamenuContext(nav) {
  const menu = nav?.querySelector?.('.megamenu[data-menu-context-source]');
  menu?.[cleanupKey]?.();
  const nodes = [...(menu?.querySelectorAll?.('[data-menu-when], [data-menu-permission]') ?? [])];
  if (!menu || nodes.length === 0) return {refresh: noop, dispose: noop};
  const documentRef = nav.ownerDocument;
  const view = documentRef?.defaultView ?? globalThis;
  const focusTarget = nav.querySelector?.('#toggleLabel');
  const previousState = menu.getAttribute('data-menu-context-state');
  let disposed = false;
  let generation = 0;
  let controller = null;
  let timer = null;
  let pending = null;

  const apply = context => {
    for (const node of nodes) {
      const when = node.getAttribute('data-menu-when') ?? 'always';
      const permission = node.getAttribute('data-menu-permission');
      const valid = ['always', 'guest', 'authenticated'].includes(when)
        && (permission === null || permissionPattern.test(permission));
      const visible = !!context && valid
        && (when === 'always' || (when === 'guest' ? !context.authenticated : context.authenticated))
        && (permission === null || (context.authenticated && when !== 'guest'
          && context.permissions.has(permission)));
      if (!visible && node.contains?.(documentRef?.activeElement)) {
        focusTarget?.focus?.({preventScroll: true});
      }
      node.hidden = !visible;
      node.inert = !visible;
    }
  };
  const clearTimer = () => {
    if (timer !== null) view.clearTimeout(timer);
    timer = null;
  };
  const invalidate = () => {
    generation += 1;
    clearTimer();
    controller?.abort();
    controller = null;
    pending = null;
  };
  const unavailable = () => {
    apply(null);
    menu.setAttribute('data-menu-context-state', 'unavailable');
  };
  const refresh = () => {
    if (disposed) return Promise.resolve();
    // Opening a menu while its initial read is pending does not duplicate that read.
    if (pending) return pending;
    const url = sourceUrl(menu.getAttribute('data-menu-context-source'), view);
    if (!url || typeof view.fetch !== 'function' || typeof view.AbortController !== 'function') {
      unavailable();
      return Promise.resolve();
    }
    const ownGeneration = ++generation;
    const ownController = new view.AbortController();
    controller = ownController;
    menu.setAttribute('data-menu-context-state', 'loading');
    const current = () => !disposed && ownGeneration === generation && controller === ownController;
    timer = view.setTimeout(() => {
      if (!current()) return;
      invalidate();
      unavailable();
    }, REQUEST_TIMEOUT_MS);
    pending = Promise.resolve().then(async () => {
      if (!current()) return;
      try {
        const response = await view.fetch(url.href, {
          method: 'GET', credentials: 'same-origin', cache: 'no-store',
          headers: {Accept: 'application/json'}, signal: ownController.signal,
        });
        if (!current()) return;
        const responseUrl = response.url ? sourceUrl(response.url, view) : url;
        if (!response.ok || response.redirected || !responseUrl || responseUrl.href !== url.href
          || !/^application\/json(?:\s*;|$)/i.test(response.headers?.get?.('content-type') ?? '')) {
          throw new Error('menu_context_unavailable');
        }
        const value = contextValue(await response.json());
        if (!current()) return;
        if (!value) throw new Error('menu_context_invalid');
        apply(value);
        menu.setAttribute('data-menu-context-state', 'ready');
      } catch {
        if (current()) unavailable();
      } finally {
        if (current()) {
          clearTimer();
          controller = null;
          pending = null;
        }
      }
    });
    return pending;
  };
  const restart = () => { invalidate(); return refresh(); };
  const beforeLanguageChange = () => { invalidate(); apply(null); };
  const onVisibility = () => {
    if (documentRef.visibilityState !== 'hidden') void restart();
  };
  const dispose = () => {
    if (disposed) return;
    disposed = true;
    invalidate();
    apply(null);
    view.removeEventListener('focus', restart);
    view.removeEventListener('pageshow', restart);
    view.removeEventListener('app:beforelanguagechange', beforeLanguageChange);
    view.removeEventListener('app:languagechange', refresh);
    documentRef.removeEventListener('visibilitychange', onVisibility);
    if (previousState === null) menu.removeAttribute('data-menu-context-state');
    else menu.setAttribute('data-menu-context-state', previousState);
    if (menu[cleanupKey] === dispose) delete menu[cleanupKey];
  };
  apply(null);
  menu[cleanupKey] = dispose;
  view.addEventListener('focus', restart);
  view.addEventListener('pageshow', restart);
  view.addEventListener('app:beforelanguagechange', beforeLanguageChange);
  view.addEventListener('app:languagechange', refresh);
  documentRef.addEventListener('visibilitychange', onVisibility);
  void refresh();
  return {refresh, dispose};
}
