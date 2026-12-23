import gsap from 'gsap';

const cleanupKey = Symbol.for('liquidstack.moduleImageGrid01.teaserCleanup');
const galleryCleanup = Symbol.for('liquidstack.moduleImageGrid01.galleryCleanup');

// Gallery links are derived from the image. Destination links belong to their own catalogue entry.
function galleryHref(image) {
  const asset = value => {
    if (!value || /[\x00-\x20\x7f\\<>"\x60,]|%0[ad]/i.test(value) || value.startsWith('//')) return '';
    if (!/^https?:\/\//i.test(value) && /(?:^|\/)\.\.(?:\/|$)/.test(value)) return '';
    try {
      const url = new URL(value, image.ownerDocument.location.origin + '/');
      return ['https:', 'http:'].includes(url.protocol) && !url.username && !url.password ? url.href : '';
    } catch { return ''; }
  };
  let largest = asset(image.getAttribute('src'));
  if (!largest) return '';
  const baseWidth = Number(image.getAttribute('width')) || 600;
  let width = baseWidth;
  for (const candidate of (image.getAttribute('srcset') || '').split(',')) {
    const match = /^(\S+)\s+([1-9]\d{0,4})w$/.exec(candidate.trim());
    if (!match) continue;
    const descriptor = Number(match[2]);
    if (descriptor <= baseWidth || descriptor < width || descriptor > 20000) continue;
    const url = asset(match[1]);
    if (url) { largest = url; width = descriptor; }
  }
  return largest;
}

function bindGalleryLinks(root) {
  root[galleryCleanup]?.();
  const selector = 'a[data-grid-image-link] > img';
  if (!root.querySelector?.(selector)) return () => {};
  const doc = root.ownerDocument ?? root;
  const sync = () => {
    root.querySelectorAll(selector).forEach(image => {
      const href = galleryHref(image);
      if (href) image.parentElement.setAttribute('href', href);
      else image.parentElement.removeAttribute('href');
    });
  };
  doc.addEventListener('liquidstack:inlineupdated', sync);
  doc.defaultView.addEventListener('app:languagechange', sync);
  const cleanup = () => {
    doc.removeEventListener('liquidstack:inlineupdated', sync);
    doc.defaultView.removeEventListener('app:languagechange', sync);
    if (root[galleryCleanup] === cleanup) delete root[galleryCleanup];
  };
  root[galleryCleanup] = cleanup;
  return cleanup;
}

function listenQuery(query, handler) {
  if (typeof query.addEventListener === 'function') {
    query.addEventListener('change', handler);
    return () => query.removeEventListener('change', handler);
  }
  query.addListener(handler);
  return () => query.removeListener(handler);
}

function initGrid(grid) {
  grid[cleanupKey]?.();
  if (typeof window.matchMedia !== 'function') return () => {};

  const fineHover = window.matchMedia('(hover: hover) and (pointer: fine)');
  const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const cards = Array.from(grid.querySelectorAll('.moduleImageGrid01-card')).map(card => ({
    card,
    link: card.querySelector('.moduleImageGrid01-link'),
    image: card.querySelector('img'),
    tint: card.querySelector('.moduleImageGrid01-tint'),
    heading: card.querySelector('.moduleImageGrid01-heading'),
    details: card.querySelector('.moduleImageGrid01-details'),
    hovering: false,
    focused: false,
    touching: false,
    timeline: null,
    restore: null,
  })).filter(item => item.link && item.image && item.tint && item.heading && item.details);
  let disposed = false;

  const interactive = () => fineHover.matches && !reducedMotion.matches;
  const show = (item, animate = true) => {
    item.timeline?.kill();
    item.timeline = null;
    const active = !interactive() || item.touching || item.hovering || item.focused;
    const distance = item.details.getBoundingClientRect().height;
    if (animate && interactive()) {
      item.timeline = gsap.timeline({ defaults: { duration: .42, ease: 'power2.out', overwrite: 'auto' } })
        .to(item.heading, { y: active ? 0 : distance }, 0)
        .to(item.details, { opacity: active ? 1 : 0, y: active ? 0 : 12 }, 0)
        .to(item.tint, { opacity: active ? .76 : 0 }, 0)
        .to(item.image, { scale: active ? 1.045 : 1, filter: active ? 'saturate(0.35)' : 'saturate(1)' }, 0);
    } else {
      gsap.set(item.heading, { y: active ? 0 : distance });
      gsap.set(item.details, { opacity: active ? 1 : 0, y: 0 });
      gsap.set(item.tint, { opacity: active ? .76 : 0 });
      gsap.set(item.image, { scale: 1, filter: 'saturate(1)' });
    }
  };
  const sync = () => { if (!disposed) cards.forEach(item => show(item, false)); };
  const unlistenHover = listenQuery(fineHover, sync);
  const unlistenMotion = listenQuery(reducedMotion, sync);
  const unbind = [];

  cards.forEach(item => {
    item.focused = item.link.contains(document.activeElement);
    const targets = [item.heading, item.details, item.tint, item.image];
    const styles = targets.map(target => target.getAttribute('style'));
    item.restore = () => targets.forEach((target, index) => {
      if (styles[index] === null) target.removeAttribute('style');
      else target.setAttribute('style', styles[index]);
    });
    const onEnter = event => {
      if (event.pointerType === 'touch') return;
      item.hovering = true;
      show(item);
    };
    const onLeave = () => { item.hovering = false; show(item); };
    // Touch follows the native link on the first activation; it never toggles a hidden face.
    const onTouch = event => { if (event.pointerType === 'touch') { item.touching = true; show(item, false); } };
    const onFocus = () => { item.focused = true; show(item, false); };
    const onBlur = event => {
      if (!item.link.contains(event.relatedTarget)) { item.focused = false; show(item); }
    };
    item.link.addEventListener('pointerenter', onEnter);
    item.link.addEventListener('pointerleave', onLeave);
    item.link.addEventListener('pointerdown', onTouch);
    item.link.addEventListener('focusin', onFocus);
    item.link.addEventListener('focusout', onBlur);
    unbind.push(() => {
      item.link.removeEventListener('pointerenter', onEnter);
      item.link.removeEventListener('pointerleave', onLeave);
      item.link.removeEventListener('pointerdown', onTouch);
      item.link.removeEventListener('focusin', onFocus);
      item.link.removeEventListener('focusout', onBlur);
    });
  });
  const resizeObserver = typeof ResizeObserver === 'function' ? new ResizeObserver(sync) : null;
  cards.forEach(item => resizeObserver?.observe(item.details));
  window.addEventListener('resize', sync, { passive: true });

  const cleanup = () => {
    if (disposed) return;
    disposed = true;
    unlistenHover();
    unlistenMotion();
    unbind.forEach(remove => remove());
    resizeObserver?.disconnect();
    window.removeEventListener('resize', sync);
    cards.forEach(item => { item.timeline?.kill(); item.restore?.(); });
    if (grid[cleanupKey] === cleanup) delete grid[cleanupKey];
  };
  grid[cleanupKey] = cleanup;
  sync();
  return cleanup;
}

/** Opt-in GSAP teaser movement. Gallery, mosaic and logo instances stay native. */
export default function initModuleImageGrid01(root = document) {
  const grids = [];
  if (root?.matches?.('.moduleImageGrid01--teaser')) grids.push(root);
  grids.push(...(root?.querySelectorAll?.('.moduleImageGrid01--teaser') ?? []));
  const cleanups = grids.map(initGrid);
  cleanups.push(bindGalleryLinks(root));
  return () => cleanups.forEach(cleanup => cleanup());
}
