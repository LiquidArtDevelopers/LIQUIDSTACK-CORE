import ScrollSmoother from 'gsap/ScrollSmoother';

const instances = new WeakMap();

// The native popover remains usable without the bundle. With JS, showModal
// also isolates focus and puts the panel above transformed smooth content.
export default function initNavSide01(scope = document) {
    const disposers = [];
    for (const root of scope.querySelectorAll('.navSide01')) {
        if (instances.has(root)) continue;
        const open = root.querySelector(':scope > [data-side-open]');
        const panel = root.querySelector(':scope > [data-side-panel]');
        const close = panel?.querySelector('[data-side-close]');
        if (!open || !close || !panel.showModal || open.getAttribute('aria-controls') !== panel.id) continue;

        const events = new AbortController();
        const options = {signal: events.signal};
        const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
        const expand = state => open.setAttribute('aria-expanded', String(state));
        let resume;
        let leaving;
        let animations = [];
        const resetMotion = () => {
            for (const animation of animations) animation.cancel();
            animations = [];
            leaving = null;
        };
        const release = () => {
            resetMotion();
            expand(false);
            resume?.();
            resume = null;
        };
        const finish = () => {
            if (panel.open) panel.close();
            release();
        };
        const hide = () => {
            if (!panel.open || leaving) return;
            if (reduced.matches || !panel.animate) return finish();
            // Start from the current position even when interrupted during reveal.
            const transform = getComputedStyle(panel).transform;
            resetMotion();
            leaving = panel.animate([{transform}, {transform: 'translateX(100%)'}], {
                duration: 230, easing: 'cubic-bezier(.5,0,.8,.4)', fill: 'both',
            });
            animations.push(leaving);
            leaving.onfinish = finish;
        };
        const show = () => {
            if (panel.open) return;
            const smoother = ScrollSmoother.get();
            if (smoother && !smoother.paused()) {
                smoother.paused(true, true);
                resume = () => smoother.paused(false);
            } else if (!smoother) {
                const style = document.documentElement.style;
                const previous = style.overflow;
                style.overflow = 'hidden';
                resume = () => { style.overflow = previous; };
            }
            panel.showModal();
            expand(true);
            panel.scrollTop = 0;
            close.focus({preventScroll: true});
            if (reduced.matches || !panel.animate) return;
            const easing = 'cubic-bezier(.2,.82,.22,1)';
            animations.push(panel.animate([
                {transform: 'translateX(100%)'}, {transform: 'translateX(0)'},
            ], {duration: 500, easing}));
            const rows = panel.querySelectorAll(':scope > nav > ul > li');
            rows.forEach((row, i) => {
                animations.push(row.animate([
                    {transform: 'translateY(90%) rotate(2deg)', opacity: 0, clipPath: 'inset(0 0 100%)'},
                    {transform: 'translateY(0)', opacity: 1, clipPath: 'inset(0)'},
                ], {duration: 390, delay: 95 + i * Math.min(42, 320 / rows.length), easing, fill: 'backwards'}));
            });
        };

        // Preserve the native Ctrl + double-click inline editing gesture.
        open.removeAttribute('popovertarget');
        close.removeAttribute('popovertarget');
        panel.removeAttribute('popover');
        expand(false);
        open.setAttribute('aria-haspopup', 'dialog');
        open.addEventListener('click', event => {
            if (!event.ctrlKey && !event.defaultPrevented) show();
        }, options);
        close.addEventListener('click', event => {
            if (!event.ctrlKey && !event.defaultPrevented) hide();
        }, options);
        panel.addEventListener('cancel', event => {
            event.preventDefault();
            hide();
        }, options);
        panel.addEventListener('close', () => {
            if (!panel.open) release();
        }, options);
        panel.addEventListener('click', event => {
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.defaultPrevented) return;
            if (event.target.closest('a[href]')) {
                // Release synchronously for same-document ScrollSmoother targets.
                finish();
            } else if (event.target === panel && event.clientX < panel.getBoundingClientRect().left) {
                hide();
            }
        }, options);
        window.addEventListener('pagehide', finish, options);
        const dispose = () => {
            events.abort();
            finish();
            panel.setAttribute('popover', 'auto');
            open.setAttribute('popovertarget', panel.id);
            close.setAttribute('popovertarget', panel.id);
            open.removeAttribute('aria-haspopup');
            open.removeAttribute('aria-expanded');
            instances.delete(root);
        };
        instances.set(root, dispose);
        disposers.push(dispose);
    }
    return () => disposers.splice(0).forEach(dispose => dispose());
}
