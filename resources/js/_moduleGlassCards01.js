import gsap from 'gsap';
import { Draggable, InertiaPlugin } from 'gsap/all';

const instances = new Map();

function mount(root) {
    const viewport = root.querySelector('[data-glass-viewport]');
    const track = root.querySelector('[data-glass-track]');
    const controls = root.querySelector('[data-glass-controls]');
    const abort = new AbortController();
    const options = {signal: abort.signal};
    const reduce = matchMedia('(prefers-reduced-motion: reduce)');
    const pointer = matchMedia('(hover: hover) and (pointer: fine)');

    // Keep the lens on the card, including during an inertial scroll.
    let active;
    const clearLight = () => {
        active?.style.removeProperty('--light-x');
        active?.style.removeProperty('--light-y');
        active = undefined;
    };
    root.addEventListener('pointermove', event => {
        if (reduce.matches || event.buttons || event.pointerType !== 'mouse') return;
        const card = event.target.closest('.artPricingGlass01-card');
        if (active !== card) clearLight();
        if (!card) return;
        active = card;
        const rect = card.getBoundingClientRect();
        card.style.setProperty('--light-x', (event.clientX - rect.left) + 'px');
        card.style.setProperty('--light-y', (event.clientY - rect.top) + 'px');
    }, options);
    root.addEventListener('pointerleave', clearLight, options);
    reduce.addEventListener('change', clearLight, options);
    const cleanup = () => { abort.abort(); clearLight(); };
    if (!viewport || !track || !controls) return cleanup;

    const prev = controls.querySelector('[data-glass-previous]');
    const next = controls.querySelector('[data-glass-next]');
    const proxy = document.createElement('div');
    let limit = 0, step = 0, drag, observer, tween, lastDrag = -Infinity;
    const status = () => {
        const x = viewport.scrollLeft;
        prev.disabled = x < 1;
        next.disabled = x >= limit - 1;
        const progress = (viewport.clientWidth + x) / Math.max(1, viewport.scrollWidth);
        controls.style.setProperty('--glass-progress', Math.min(1, progress) * 100 + '%');
    };
    const stop = () => {
        tween?.kill();
        drag?.tween?.kill();
    };
    const move = destination => {
        stop();
        const x = gsap.utils.clamp(0, limit, destination);
        if (!drag || reduce.matches) {
            viewport.scrollTo({left: x, behavior: reduce.matches ? 'instant' : 'smooth'});
        } else {
            tween = gsap.to(viewport, {scrollLeft: x, duration: .46, ease: 'power3.out'});
        }
    };
    const paint = () => { viewport.scrollLeft = -Number(gsap.getProperty(proxy, 'x')); };
    const layout = () => {
        stop();
        drag?.kill();
        drag = undefined;
        root.removeAttribute('data-glass-drag');
        limit = Math.max(0, viewport.scrollWidth - viewport.clientWidth);
        const [first, second] = track.children;
        step = second ? second.offsetLeft - first.offsetLeft : 0;
        controls.hidden = !step || limit <= 1;
        status();
        // Keep native touch momentum, browser focus scrolling and scroll-snap as fallback.
        if (controls.hidden || reduce.matches || !pointer.matches) return;
        root.setAttribute('data-glass-drag', '');
        gsap.registerPlugin(Draggable, InertiaPlugin);
        gsap.set(proxy, {x: -viewport.scrollLeft});
        [drag] = Draggable.create(proxy, {
            type: 'x', trigger: viewport, inertia: true, dragClickables: false, minimumMovement: 6,
            bounds: {minX: -limit, maxX: 0}, edgeResistance: .9, allowNativeTouchScrolling: true,
            snap: {x: gsap.utils.snap([...Array.from(track.children, card => first.offsetLeft - card.offsetLeft), -limit].filter(x => x >= -limit))},
            onPress() { stop(); gsap.set(proxy, {x: -viewport.scrollLeft}); this.update(); },
            onDrag: paint, onThrowUpdate: paint,
            onDragEnd() { lastDrag = performance.now(); },
        });
    };
    prev.addEventListener('click', () => move(viewport.scrollLeft - step), options);
    next.addEventListener('click', () => move(viewport.scrollLeft + step), options);
    viewport.addEventListener('scroll', status, {...options, passive: true});
    viewport.addEventListener('wheel', stop, {...options, passive: true});
    viewport.addEventListener('focusin', stop, options);
    viewport.addEventListener('keydown', event => {
        if (event.altKey || event.metaKey || event.ctrlKey || event.target.closest('input,textarea,select')) return;
        const positions = {ArrowLeft: viewport.scrollLeft - step, ArrowRight: viewport.scrollLeft + step, Home: 0, End: limit};
        if (!Object.hasOwn(positions, event.key)) return;
        event.preventDefault();
        move(positions[event.key]);
    }, options);
    viewport.addEventListener('click', event => {
        if (event.detail === 0 || !event.target.closest('a') || performance.now() - lastDrag > 250) return;
        event.preventDefault();
        event.stopImmediatePropagation();
    }, {...options, capture: true});
    reduce.addEventListener('change', layout, options);
    pointer.addEventListener('change', layout, options);
    if (typeof ResizeObserver === 'function') {
        observer = new ResizeObserver(layout);
        observer.observe(viewport);
    } else window.addEventListener('resize', layout, options);
    layout();
    return () => {
        cleanup();
        observer?.disconnect();
        stop();
        drag?.kill();
        gsap.killTweensOf(proxy);
        root.removeAttribute('data-glass-drag');
        controls.hidden = true;
        controls.style.removeProperty('--glass-progress');
    };
}

export function cleanupModuleGlassCards01(scope = document) {
    for (const [root, dispose] of instances) {
        if (scope !== document && !scope.contains(root) && root.isConnected) continue;
        dispose();
        instances.delete(root);
    }
}

export default function initModuleGlassCards01(scope = document) {
    for (const [root, dispose] of instances) {
        if (!root.isConnected) { dispose(); instances.delete(root); }
    }
    const roots = [...scope.querySelectorAll('[data-glass-cards]')];
    if (scope.matches?.('[data-glass-cards]')) roots.unshift(scope);
    for (const root of roots) {
        if (!instances.has(root)) instances.set(root, mount(root));
    }
    return () => cleanupModuleGlassCards01(scope);
}

if (import.meta.hot) import.meta.hot.dispose(() => cleanupModuleGlassCards01());
