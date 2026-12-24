const cleanupKey = Symbol.for('liquidstack.sectionCommerceStock01.preview');
const preview = '.sectionCommerceStock01[data-stock-showroom]';

// Solo el showroom simula la selección. Los formularios públicos usan POST.
export function initSectionCommerceStock01(scope = document) {
  const cleanups = [];
  const roots = scope.matches?.(preview) ? [scope] : scope.querySelectorAll(preview);
  for (const root of roots) {
    root[cleanupKey]?.();
    const onClick = event => {
      const button = event.target.closest('button[data-commerce-interest-add]');
      if (!button || event.defaultPrevented || button.closest(preview) !== root) return;
      button.setAttribute('aria-pressed', String(button.getAttribute('aria-pressed') !== 'true'));
    };
    root.addEventListener('click', onClick);
    const cleanup = () => {
      root.removeEventListener('click', onClick);
      if (root[cleanupKey] === cleanup) delete root[cleanupKey];
    };
    root[cleanupKey] = cleanup;
    cleanups.push(cleanup);
  }
  return () => cleanups.forEach(cleanup => cleanup());
}
