const owners = new Map();
export function isCalendarCategoryCss(value) {
  // Only accept the two exact rule shapes emitted by CalendarPublicPage.
  return typeof value === 'string' && /^(?:(?:\.calendarCategory)?\.calendarCategory--[a-f0-9]{12}\{background-color:#[a-f0-9]{6};color:#(?:000000|ffffff);(?:--calendar-category-ink:#(?:000000|ffffff);)?\})*(?:\.moduleCalendarGrid01 \[data-calendar-day-color="([a-f0-9]{6})"\]\{--calendar-day-color:#\1;\})*$/.test(value);
}
const cleanBlueprint = node => {
  const clone = document.importNode(node, true);
  clone.querySelectorAll('script').forEach(script => script.remove());
  for (const element of [clone, ...clone.querySelectorAll('*')]) for (const attr of [...element.attributes]) if (/^on/i.test(attr.name)) element.removeAttribute(attr.name);
  return clone;
};
export function cleanupModuleCalendarGrid01() { for (const cleanup of owners.values()) cleanup(); owners.clear(); }
export default function initModuleCalendarGrid01(scope = document) {
  const roots = [...(scope.matches?.('[data-calendar-region]') ? [scope] : []), ...scope.querySelectorAll('[data-calendar-region]')];
  for (const root of roots) {
    if (owners.has(root)) continue;
    const abort = new AbortController(); let request, sequence = 0, disposed = false;
    const allowedPaths = new Set([location.pathname, new URL(root.querySelector('form[data-calendar-form]')?.action || location.href).pathname]);
    const status = () => root.querySelector('[data-calendar-status]');
    const load = async (href, push = true) => {
      const url = new URL(href, location.origin); if (url.origin !== location.origin || !allowedPaths.has(url.pathname)) return;
      const token = ++sequence; request?.abort(); request = new AbortController();
      root.setAttribute('aria-busy', 'true'); if (status()) status().textContent = status().dataset.loading || '';
      try {
        const endpoint = root.dataset.calendarEndpoint ? new URL(root.dataset.calendarEndpoint, location.origin) : new URL(url);
        if (endpoint.origin !== location.origin) throw Error('calendar_endpoint');
        endpoint.search = url.search;
        const response = await fetch(endpoint, {headers: {Accept: 'text/html'}, credentials: 'same-origin', cache: 'no-store', signal: request.signal});
        if (!response.ok || new URL(response.url).origin !== location.origin || new URL(response.url).pathname !== endpoint.pathname) throw Error('calendar_http');
        // A disabled calendar has no replacement markup. Reload its host page,
        // never the fragment endpoint, to drop the old grid and slider together.
        if (response.headers?.get?.('X-Calendar-Visible') === '0') {
          if (token === sequence && !disposed) location.replace(url.href);
          return;
        }
        const source = new DOMParser().parseFromString(await response.text(), 'text/html');
        const next = source.getElementById(root.id);
        if (!next?.matches('[data-calendar-region]') || next.dataset.calendarCollection !== root.dataset.calendarCollection || source.documentElement.lang !== document.documentElement.lang) throw Error('calendar_shape');
        if (token !== sequence || disposed) return;
        const clone = cleanBlueprint(next); root.replaceWith(clone);
        if (push) history.pushState({...history.state, calendar: true}, '', url.pathname + url.search + url.hash);
        document.dispatchEvent(new CustomEvent('liquidstack:calendar-updated', {detail: {root: clone, sourceDocument: source, url: url.href}}));
        const heading = clone.querySelector('h2,h3'); if (heading) { heading.tabIndex = -1; heading.focus({preventScroll: true}); }
      } catch (error) {
        if (token !== sequence || disposed || error.name === 'AbortError') return;
        if (status()) { status().textContent = status().dataset.error || ''; status().dataset.state = 'error'; }
      } finally { if (token === sequence && !disposed) root.removeAttribute('aria-busy'); }
    };
    root.addEventListener('click', event => {
      if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
      // The target belongs to this month. Keep local jumps out of the route/history loader.
      const jump = event.target.closest('a.moduleCalendarGrid01-jump');
      if (jump) {
        const target = document.getElementById(jump.hash.slice(1));
        if (target && root.contains(target)) {
          event.preventDefault();
          target.focus({preventScroll: true});
          target.scrollIntoView({block: 'center', inline: 'nearest', behavior: 'instant'});
        }
        return;
      }
      const link = event.target.closest('a[data-calendar-nav]');
      if (!link) return;
      event.preventDefault(); void load(link.href);
    }, {signal: abort.signal});
    root.addEventListener('submit', event => {
      const form = event.target.closest('form[data-calendar-form]'); if (!form) return;
      event.preventDefault(); const url = new URL(form.action, location.origin); url.search = new URLSearchParams(new FormData(form)).toString(); void load(url.href);
    }, {signal: abort.signal});
    window.addEventListener('popstate', () => { if (root.isConnected && !document.querySelector('.idiomas')?.hasAttribute('aria-busy')) void load(location.href, false); }, {signal: abort.signal});
    owners.set(root, () => { disposed = true; ++sequence; request?.abort(); abort.abort(); });
  }
  for (const [root, cleanup] of owners) if (!root.isConnected) { cleanup(); owners.delete(root); }
  return () => roots.forEach(root => { owners.get(root)?.(); owners.delete(root); });
}
export {cleanBlueprint as calendarBlueprint};
