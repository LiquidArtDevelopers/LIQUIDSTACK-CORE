const instances = new WeakMap();

export default function initNavInline01(scope = document) {
    const disposers = [];
    for (const root of scope.querySelectorAll('.navInline01')) {
        if (instances.has(root)) continue;
        const toggle = root.querySelector('[data-nav-toggle]');
        const links = root.querySelector('ul[id]');
        if (!toggle || !links || toggle.getAttribute('aria-controls') !== links.id) continue;
        const events = new AbortController();
        const options = {signal: events.signal};
        const mobile = matchMedia('(max-width: 900px)');
        const expand = state => toggle.setAttribute('aria-expanded', String(state));
        const close = () => {
            expand(false);
            for (const item of root.querySelectorAll('details[open]')) item.open = false;
        };
        root.dataset.navReady = 'true';
        toggle.addEventListener('click', () => {
            const next = toggle.getAttribute('aria-expanded') !== 'true';
            close();
            expand(next);
            if (next) links.querySelector('a')?.focus({preventScroll:true});
        }, options);
        document.addEventListener('click', e => {
            if (!root.contains(e.target) || links.contains(e.target)) close();
            else if (!e.target.closest('details')) {
                for (const item of root.querySelectorAll('details[open]')) item.open = false;
            }
        }, options);
        document.addEventListener('focusin', e => {
            if (!root.contains(e.target)) close();
        }, options);
        root.addEventListener('keydown', e => {
            if (e.key !== 'Escape') return;
            const summary = root.querySelector('details[open] > summary');
            if (summary) summary.focus();
            else if (toggle.getAttribute('aria-expanded') === 'true') toggle.focus();
            close();
        }, options);
        mobile.addEventListener('change', close, options);
        const dispose = () => {
            events.abort();
            close();
            delete root.dataset.navReady;
            instances.delete(root);
        };
        instances.set(root, dispose);
        disposers.push(dispose);
    }
    return () => disposers.forEach(dispose => dispose());
}
