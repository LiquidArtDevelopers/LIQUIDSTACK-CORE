// Las categorías se leen siempre del gestor, nunca del estado visual de un botón.
export function mediaAllowed(source = document.cookie) {
    const cookies = source.split(';').map(entry => entry.trim());
    return ['cookie_LAD', 'cookie_social', 'cookie_marketing'].every(name => {
        const values = cookies.filter(entry => entry.startsWith(name + '='));
        return values.length === 1 && values[0] === name + '=true';
    });
}

export function observeMediaConsent(update) {
    const controller = new AbortController();
    const options = { signal: controller.signal, capture: true };
    const sync = () => update(mediaAllowed());
    for (const name of ['cookielad:consent-change', 'cookielad:ready', 'pageshow', 'focus', 'app:languagechange']) {
        window.addEventListener(name, sync, options);
    }
    document.addEventListener('visibilitychange', sync, options);
    document.addEventListener('liquidstack:inlineupdated', sync, options);
    window.cookieStore?.addEventListener('change', sync, options);
    sync();
    return () => controller.abort();
}

export function initCookiePreferences(scope = document) {
    const controller = new AbortController();
    const options = { signal: controller.signal };
    let pending = null;
    const show = button => {
        const opened = !window.dispatchEvent(new Event('cookielad:open', {cancelable: true}));
        const warning = button.closest('[data-cookie-controls]')?.querySelector('[role="status"]');
        if (warning) warning.hidden = opened;
        pending = opened ? null : button;
    };
    scope.querySelectorAll('[data-cookie-open]').forEach(button => {
        button.addEventListener('click', () => show(button), options);
    });
    window.addEventListener('cookielad:ready', () => {
        if (pending?.isConnected) show(pending);
    }, options);
    return () => controller.abort();
}
