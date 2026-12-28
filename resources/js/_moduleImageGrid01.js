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

// A native modal keeps the browser URL, the SSR link and the scroll position
// intact. Read the current image and caption on every open (inline editor/i18n).
function openViewer(grid, opener) {
  const dialog = grid.querySelector(':scope > .moduleImageGrid01-viewer');
  if (!dialog?.showModal || dialog.open) return null;
  const links = [...grid.querySelectorAll(':scope > figure > a[data-grid-image-link][href]')];
  const stage = dialog.querySelector('[data-grid-stage]');
  const position = dialog.querySelector('[data-grid-position]');
  const caption = dialog.querySelector('[data-grid-caption]');
  const close = dialog.querySelector('[data-grid-close]');
  const controller = new AbortController();
  const options = { signal: controller.signal };
  let current = links.indexOf(opener);
  let start;
  let resume;
  if (!stage || !close || current < 0) return null;

  function display(index) {
    current = (index + links.length) % links.length;
    const link = links[current];
    const thumb = link.querySelector('img');
    const full = galleryHref(thumb);
    const photo = dialog.ownerDocument.createElement('img');
    photo.draggable = false;
    photo.alt = thumb.alt;
    const text = link.parentElement.querySelector('figcaption')?.textContent.trim() || '';
    caption.textContent = text;
    position.textContent = (current + 1) + ' / ' + links.length;
    dialog.setAttribute('aria-label', text || photo.alt || position.textContent);
    photo.addEventListener('error', () => {
      if (thumb.currentSrc && thumb.currentSrc !== full) photo.src = thumb.currentSrc;
    }, { once: true });
    if (full) photo.src = full;
    stage.replaceChildren(photo);
  }

  function dismiss() {
    if (controller.signal.aborted) return;
    controller.abort();
    if (dialog.open) dialog.close();
    stage.replaceChildren();
    resume?.();
    if (opener.isConnected) opener.focus({ preventScroll: true });
  }

  // The close event is queued. A rapid reopen must not close the new session.
  dialog.addEventListener('close', () => { if (!dialog.open) dismiss(); }, options);
  dialog.addEventListener('cancel', event => { event.preventDefault(); dismiss(); }, options);
  // A native dialog can tab out to browser chrome, especially with just one photo.
  dialog.addEventListener('keydown', event => {
    if (event.key !== 'Tab' || event.altKey || event.ctrlKey || event.metaKey) return;
    const buttons = dialog.querySelectorAll('button:not([hidden]):not(:disabled)');
    const first = buttons[0];
    const last = buttons[buttons.length - 1];
    if (!first || event.target !== (event.shiftKey ? first : last)) return;
    event.preventDefault();
    (event.shiftKey ? last : first).focus({ preventScroll: true });
  }, options);
  const action = callback => event => {
    if (!event.ctrlKey || !event.currentTarget.hasAttribute('data-inline-group')) callback();
  };
  close.addEventListener('click', action(dismiss), options);
  dialog.addEventListener('click', event => {
    if (event.target === dialog || event.target === stage) dismiss();
  }, options);
  if (links.length > 1) {
    dialog.querySelector('[data-grid-prev]').addEventListener('click', action(() => display(current - 1)), options);
    dialog.querySelector('[data-grid-next]').addEventListener('click', action(() => display(current + 1)), options);
    dialog.addEventListener('keydown', event => {
      if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
      event.preventDefault();
      display(current + (event.key === 'ArrowLeft' ? -1 : 1));
    }, options);
    stage.addEventListener('pointerdown', event => {
      start = event.isPrimary && event.pointerType === 'touch' ? event : null;
    }, options);
    stage.addEventListener('pointercancel', () => { start = null; }, options);
    stage.addEventListener('pointerup', event => {
      if (!start || event.pointerId !== start.pointerId) return;
      const dx = event.clientX - start.clientX;
      const dy = event.clientY - start.clientY;
      start = null;
      if (Math.abs(dx) > Math.max(50, Math.abs(dy) * 1.5)) display(current + (dx > 0 ? -1 : 1));
    }, options);
  }
  display(current);
  dialog.showModal();
  const smoother = gsap.core.globals().ScrollSmoother?.get();
  if (smoother && !smoother.paused()) {
    smoother.paused(true, true);
    resume = () => smoother.paused(false);
  }
  return dismiss;
}

function bindGalleryLinks(root) {
  root[galleryCleanup]?.();
  const selector = 'a[data-grid-image-link] > img';
  const doc = root.ownerDocument ?? root;
  let dismiss;
  const open = event => {
    if (event.defaultPrevented || event.button || event.metaKey || event.shiftKey || event.altKey) return;
    const link = event.target.closest?.('a[data-grid-image-link][href]:not([download])');
    const grid = link?.closest('.moduleImageGrid01');
    if (!grid || !link.querySelector('img')) return;
    if (event.ctrlKey) {
      // Ctrl+double click belongs to the development editor. Preserve Ctrl+click in production.
      if (grid.querySelector('[data-grid-close][data-inline-group]')) event.preventDefault();
      return;
    }
    dismiss?.();
    dismiss = openViewer(grid, link);
    if (dismiss) event.preventDefault();
  };
  const sync = () => {
    dismiss?.();
    root.querySelectorAll(selector).forEach(image => {
      const href = galleryHref(image);
      if (href) image.parentElement.setAttribute('href', href);
      else image.parentElement.removeAttribute('href');
    });
  };
  root.addEventListener('click', open);
  doc.addEventListener('liquidstack:inlineupdated', sync);
  doc.defaultView.addEventListener('app:languagechange', sync);
  const cleanup = () => {
    dismiss?.();
    root.removeEventListener('click', open);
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
        .to(item.details, { opacity: active ? 1 : 0, y: active ? 0 : distance }, 0)
        .to(item.tint, { opacity: active ? .76 : 0 }, 0)
        .to(item.image, { scale: active ? 1.045 : 1, filter: active ? 'saturate(0.35)' : 'saturate(1)' }, 0);
    } else {
      gsap.set(item.heading, { y: active ? 0 : distance });
      gsap.set(item.details, { opacity: active ? 1 : 0, y: active ? 0 : distance });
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

/** GSAP teasers and progressive enhancement of direct image links only. */
export default function initModuleImageGrid01(root = document) {
  const grids = [];
  if (root?.matches?.('.moduleImageGrid01--teaser')) grids.push(root);
  grids.push(...(root?.querySelectorAll?.('.moduleImageGrid01--teaser') ?? []));
  const cleanups = grids.map(initGrid);
  cleanups.push(bindGalleryLinks(root));
  return () => cleanups.forEach(cleanup => cleanup());
}
