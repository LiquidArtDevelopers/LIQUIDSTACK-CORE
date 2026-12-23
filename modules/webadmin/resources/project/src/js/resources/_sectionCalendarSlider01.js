import gsap from 'gsap';
import {Draggable, InertiaPlugin} from 'gsap/all';

// Native GSAP/Draggable/Inertia primitives, independent of Blog resources.
const owners = new Map();
export function cleanupSectionCalendarSlider01(root) {
  if (root) { owners.get(root)?.(); owners.delete(root); return; }
  for (const cleanup of owners.values()) cleanup(); owners.clear();
}
export default function initSectionCalendarSlider01(scope = document) {
  const roots = [...(scope.matches?.('[data-calendar-slider]') ? [scope] : []), ...scope.querySelectorAll('[data-calendar-slider]')];
  for (const root of roots) {
    if (owners.has(root)) continue;
    const viewport = root.querySelector('[data-calendar-slider-viewport]'), track = root.querySelector('[data-calendar-slider-track]');
    const cards = [...root.querySelectorAll('[data-calendar-card]')], controls = root.querySelector('[data-calendar-slider-controls]');
    if (!viewport || !track || !controls || cards.length < 2 || root.hidden) { owners.set(root, () => {}); continue; }
    gsap.registerPlugin(Draggable, InertiaPlugin);
    const abort = new AbortController(), proxy = document.createElement('div');
    const reduced = matchMedia('(prefers-reduced-motion: reduce)'), originalStyle = track.getAttribute('style');
    let drag, tween, observer, disposed = false, maximum = 0, step = 1, suppressUntil = 0;
    const clamp = value => Math.max(-maximum, Math.min(0, value));
    const position = () => Number(gsap.getProperty(proxy, 'x')) || 0;
    const paint = () => gsap.set(track, {x: clamp(position())});
    const move = target => {
      if (reduced.matches || !drag) { viewport.scrollTo({left: -clamp(target), behavior: reduced.matches ? 'auto' : 'smooth'}); return; }
      drag.tween?.kill(); tween?.kill(); tween = gsap.to(proxy, {x: clamp(target), duration: .7, ease: 'power3.out', onUpdate: paint});
    };
    const rebuild = () => {
      if (disposed) return;
      const x = drag ? position() : -viewport.scrollLeft;
      tween?.kill(); drag?.kill(); drag = null;
      if (originalStyle === null) track.removeAttribute('style'); else track.setAttribute('style', originalStyle);
      root.classList.remove('sectionCalendarSlider01--enhanced');
      maximum = Math.max(0, track.scrollWidth - viewport.clientWidth);
      step = cards.length > 1 ? cards[1].offsetLeft - cards[0].offsetLeft : cards[0].offsetWidth;
      controls.hidden = maximum <= 1;
      if (reduced.matches || maximum <= 1) { viewport.scrollLeft = -clamp(x); return; }
      viewport.scrollLeft = 0; root.classList.add('sectionCalendarSlider01--enhanced');
      gsap.set(proxy, {x: clamp(x)}); paint();
      [drag] = Draggable.create(proxy, {trigger: viewport, type: 'x', inertia: true, bounds: {minX: -maximum, maxX: 0}, edgeResistance: .85,
        onPress() { tween?.kill(); this.tween?.kill(); gsap.set(proxy, {x: Number(gsap.getProperty(track, 'x')) || 0}); this.update(); },
        onDrag: paint, onThrowUpdate: paint,
        onDragEnd() { suppressUntil = performance.now() + 350; },
      });
    };
    root.querySelector('[data-calendar-slider-previous]')?.addEventListener('click', () => move((drag ? position() : -viewport.scrollLeft) + step), {signal: abort.signal});
    root.querySelector('[data-calendar-slider-next]')?.addEventListener('click', () => move((drag ? position() : -viewport.scrollLeft) - step), {signal: abort.signal});
    viewport.addEventListener('keydown', event => {
      if (event.altKey || event.ctrlKey || event.metaKey || !['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
      event.preventDefault(); const x = drag ? position() : -viewport.scrollLeft;
      move(event.key === 'Home' ? 0 : event.key === 'End' ? -maximum : x + (event.key === 'ArrowLeft' ? step : -step));
    }, {signal: abort.signal});
    viewport.addEventListener('click', event => { if (performance.now() < suppressUntil || drag?.isThrowing) { event.preventDefault(); event.stopImmediatePropagation(); } }, {capture: true, signal: abort.signal});
    track.addEventListener('load', rebuild, {capture: true, signal: abort.signal});
    reduced.addEventListener('change', rebuild, {signal: abort.signal});
    if (typeof ResizeObserver === 'function') { observer = new ResizeObserver(rebuild); observer.observe(viewport); }
    else window.addEventListener('resize', rebuild, {signal: abort.signal});
    rebuild();
    owners.set(root, () => { disposed = true; abort.abort(); observer?.disconnect(); tween?.kill(); drag?.kill(); root.classList.remove('sectionCalendarSlider01--enhanced'); controls.hidden = true; if (originalStyle === null) track.removeAttribute('style'); else track.setAttribute('style', originalStyle); });
  }
  for (const [root, cleanup] of owners) if (!root.isConnected) { cleanup(); owners.delete(root); }
  return () => roots.forEach(cleanupSectionCalendarSlider01);
}
