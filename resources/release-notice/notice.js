/* LiquidStack · A deployment marker is public. Do not send the current page URL or form data. */
(() => {
    'use strict';
    const boot = document.currentScript;
    const valid = value => /^[0-9a-f]{16}$/.test(value);
    const current = boot?.dataset.lsRelease;
    const marker = boot?.dataset.lsPoll;
    if (!valid(current) || !marker || !window.HTMLDialogElement ||
        typeof HTMLDialogElement.prototype.showModal !== 'function') return;
    let endpoint;
    try {
        endpoint = new URL(marker, location.href);
    } catch { return; }
    if (endpoint.origin !== location.origin || endpoint.username || endpoint.password ||
        !endpoint.pathname.endsWith('/_liquidstack/release/check.js')) return;

    if (document.querySelector('.moduleReleaseNotice01[data-release-version][data-release-marker]')) return;
    const singleton = Symbol.for('liquidstack.release.notice');
    if (window[singleton]) return;
    window[singleton] = true;
    const nonce = boot.nonce;
    const manual = boot.hasAttribute('data-ls-manual');
    const storageKey = 'ls:rv';
    const interval = 60000;
    let timer, inFlight, candidate, pending, notice;
    let hidden = false, postponeUntil = 0, lastCheck = 0, submitted = false, edited = false;
    const active = () => !hidden && document.visibilityState === 'visible' && navigator.onLine !== false;

    const messages = {
        es: {
            title: 'Hay una actualización disponible', close: 'Cerrar y posponer un minuto',
            auto: 'La página se recargará al terminar la cuenta atrás.',
            manual: 'Guarda tu trabajo y actualiza la página cuando quieras continuar.',
            blocked: 'Hay una operación en curso. Inténtalo de nuevo cuando termine.',
            confirm: 'Hay datos sin guardar. Si recargas la página, puedes perderlos.',
            later: 'Posponer 1 min', now: 'Actualizar ahora', back: 'Volver', discard: 'Recargar de todas formas'
        },
        eu: {
            title: 'Eguneratzea prest dago', close: 'Itxi eta minutu batez atzeratu',
            auto: 'Atzerako kontaketa amaitzean, orria berriz kargatuko da.',
            manual: 'Gorde lana eta eguneratu orria jarraitzeko prest zaudenean.',
            blocked: 'Eragiketa bat abian da. Saiatu berriro amaitzen denean.',
            confirm: 'Datu batzuk gorde gabe daude. Orria berriz kargatuz gero, gal ditzakezu.',
            later: 'Minutu batez atzeratu', now: 'Orain eguneratu', back: 'Itzuli', discard: 'Hala ere, berriz kargatu'
        },
        en: {
            title: 'An update is available', close: 'Close and remind me in one minute',
            auto: 'This page will reload when the countdown ends.',
            manual: 'Save your work and refresh the page when you’re ready.',
            blocked: 'An operation is in progress. Try again when it finishes.',
            confirm: 'You have unsaved changes. Reloading this page may discard them.',
            later: 'Remind me in 1 min', now: 'Update now', back: 'Back', discard: 'Reload anyway'
        },
        fr: {
            title: 'Une mise à jour est disponible', close: 'Fermer et reporter d’une minute',
            auto: 'Cette page se rechargera à la fin du compte à rebours.',
            manual: 'Enregistrez votre travail puis actualisez la page quand vous le souhaitez.',
            blocked: 'Une opération est en cours. Réessayez une fois celle-ci terminée.',
            confirm: 'Vous risquez de perdre les modifications non enregistrées en rechargeant la page.',
            later: 'Reporter d’une minute', now: 'Mettre à jour', back: 'Retour', discard: 'Recharger quand même'
        }
    };

    // A public page can contain a pristine form. Check actual controls too: autofill
    // and password managers do not always dispatch an event.
    const editor = '[contenteditable]:not([contenteditable="false"]),[role="textbox"]:not(input,textarea),.ProseMirror,.ql-editor,.tox-tinymce,[data-ls-editor]';
    const privatePath = /\/(?:admin|webadmin|_liquidstack|account|accounts|cuenta|kontua|compte|private|privado|privada|zona-privada|area-privada|editor|login|acceder|checkout)(?:\/|$)/i;
    const restricted = () => manual || privatePath.test(location.pathname) ||
        Array.from(document.querySelectorAll('meta[name="robots" i]')).some(meta => /\b(noindex|none)\b/i.test(meta.content)) ||
        Boolean(document.querySelector('[data-webadmin-shell-toggle],[data-ls-manual]:not(script),' + editor));
    const busy = () => Boolean(document.querySelector(
        '[aria-busy="true"],[data-uploading="true"],[data-submitting="true"],[data-ls-reload-blocked]'
    ));
    const anotherDialog = () => Array.from(document.querySelectorAll(
        'dialog[open],[role="dialog"],[role="alertdialog"],[aria-modal="true"]'
    )).some(el => el !== notice && el.getClientRects().length && getComputedStyle(el).visibility !== 'hidden');

    function changed(field) {
        if (field.type === 'hidden' || /^(button|submit|reset|image)$/.test(field.type)) return false;
        if (field.type === 'file') return Boolean(field.files?.length);
        if (window.CSS?.supports('selector(:autofill)') && field.matches(':autofill')) return true;
        if (field.type === 'checkbox' || field.type === 'radio') return field.checked !== field.defaultChecked;
        if (field instanceof HTMLSelectElement) {
            const options = Array.from(field.options);
            if (!field.multiple && !options.some(o => o.defaultSelected)) {
                return field.selectedIndex > 0;
            }
            return options.some(o => o.selected !== o.defaultSelected);
        }
        if (field.value && /^(password|email|tel)$/.test(field.type)) return true;
        if (field.type === 'range' || field.type === 'color') {
            const original = field.cloneNode();
            original.value = field.defaultValue;
            return field.value !== original.value;
        }
        return field.value !== field.defaultValue;
    }

    const dirty = () => edited || submitted ||
        Array.from(document.querySelectorAll('input,textarea,select')).some(changed);
    const trackEdit = event => {
        if (event.target instanceof Element && event.target.closest(editor + ',input,textarea,select')) edited = true;
    };
    document.addEventListener('input', trackEdit, true);
    document.addEventListener('change', trackEdit, true);
    document.addEventListener('submit', () => { submitted = true; }, true);

    function schedule(delay, action = check) {
        clearTimeout(timer);
        if (active()) timer = setTimeout(action, delay);
    }

    // One same-origin script at a time. This also works where connect-src
    // excludes fetch. If the deployment rolls back, skip the transient marker.
    function check() {
        if (!active() || inFlight || notice) return;
        const now = Date.now();
        const wait = Math.max(postponeUntil, lastCheck + 3000) - now;
        if (wait > 0) return schedule(wait);
        lastCheck = now;
        const probe = document.createElement('script');
        endpoint.searchParams.set('t', String(now));
        probe.src = endpoint.href;
        probe.referrerPolicy = 'no-referrer';
        if (nonce) probe.nonce = nonce;
        const finish = value => {
            if (inFlight !== cancel) return;
            clearTimeout(timeout);
            probe.onload = probe.onerror = null;
            probe.remove();
            inFlight = null;
            if (!active()) return;
            if (!valid(value) || value === current) {
                candidate = null;
                return schedule(interval);
            }
            if (value !== candidate) {
                candidate = value;
                return schedule(3000);
            }
            pending = value;
            candidate = null;
            present();
        };
        const cancel = () => finish(null);
        inFlight = cancel;
        const timeout = setTimeout(cancel, 10000);
        probe.onload = () => finish(probe.dataset.lsCurrent);
        probe.onerror = cancel;
        document.head.append(probe);
    }

    function present() {
        if (!pending || notice || !active()) return;
        if (anotherDialog() || busy()) return schedule(2000, present);
        const lang = [document.documentElement.lang, boot.dataset.lsDefaultLang, 'es']
            .map(value => (value || '').trim().toLowerCase().split(/[-_]/)[0])
            .find(code => Object.prototype.hasOwnProperty.call(messages, code));
        const copy = messages[lang];
        const dialog = document.createElement('dialog');
        notice = dialog;
        dialog.id = 'ls-release-notice';
        dialog.lang = lang;
        dialog.setAttribute('aria-labelledby', 'ls-release-title');
        dialog.setAttribute('aria-describedby', 'ls-release-message');

        function add(parent, tag, role, text = '') {
            const node = document.createElement(tag);
            node.className = 'ls-r-' + role;
            node.textContent = text;
            if (tag === 'button') node.type = 'button';
            parent.append(node);
            return node;
        }
        const close = add(dialog, 'button', 'close', '×');
        close.setAttribute('aria-label', copy.close);
        add(dialog, 'h2', 'title', copy.title).id = 'ls-release-title';
        const message = add(dialog, 'p', 'message');
        message.id = 'ls-release-message';
        message.setAttribute('aria-live', 'polite');
        const clock = add(dialog, 'span', 'clock');
        clock.id = 'ls-release-timer';
        clock.setAttribute('role', 'timer');
        clock.setAttribute('aria-live', 'off');
        const actions = add(dialog, 'div', 'actions');
        const later = add(actions, 'button', 'later', copy.later);
        later.autofocus = true;
        const now = add(actions, 'button', 'now', copy.now);

        let confirmed = false, automatic = false, seconds = 10;
        try {
            automatic = sessionStorage.getItem(storageKey) !== pending && !restricted() && !dirty();
        } catch { /* Without a loop guard the user must choose when to reload. */ }

        function pause(text, ask = false) {
            clearTimeout(timer);
            automatic = false;
            confirmed = ask;
            clock.hidden = true;
            dialog.setAttribute('aria-describedby', 'ls-release-message');
            message.textContent = text;
            later.textContent = ask ? copy.back : copy.later;
            now.textContent = ask ? copy.discard : copy.now;
            if (ask) later.focus();
        }
        function postpone() {
            if (notice !== dialog) return;
            postponeUntil = Date.now() + interval;
            pending = null;
            notice = null;
            dialog.close();
            dialog.remove();
            schedule(interval);
        }
        function reload(auto) {
            if (notice !== dialog || !active()) return;
            if (busy() || anotherDialog()) return pause(copy.blocked);
            if (auto && (restricted() || dirty())) return pause(copy.manual);
            if (!auto && !confirmed && dirty()) return pause(copy.confirm, true);
            const allowed = window.dispatchEvent(new CustomEvent('liquidstack:before-reload', {
                cancelable: true, detail: { automatic: auto }
            }));
            if (!allowed || busy() || anotherDialog()) return pause(copy.blocked);
            if (auto && (restricted() || dirty())) return pause(copy.manual);
            try {
                sessionStorage.setItem(storageKey, pending);
            } catch {
                if (auto) return pause(copy.manual);
            }
            // Keep the modal usable if an existing beforeunload handler cancels navigation.
            pause(copy.manual);
            window.location.reload();
        }
        function tick() {
            if (!automatic || !active() || notice !== dialog) return;
            if (busy() || anotherDialog() || restricted() || dirty()) return pause(copy.manual);
            if (--seconds <= 0) return reload(true);
            clock.textContent = seconds + ' s';
            schedule(1000, tick);
        }

        close.addEventListener('click', postpone);
        later.addEventListener('click', () => confirmed ? pause(copy.manual) : postpone());
        now.addEventListener('click', () => reload(false));
        dialog.addEventListener('cancel', event => { event.preventDefault(); postpone(); });
        dialog.addEventListener('close', postpone);
        message.textContent = automatic ? copy.auto : copy.manual;
        clock.hidden = !automatic;
        clock.textContent = seconds + ' s';
        if (automatic) dialog.setAttribute('aria-describedby', 'ls-release-message ls-release-timer');
        document.body.append(dialog);
        dialog.showModal();
        if (automatic) schedule(1000, tick);
        dialog.addEventListener('ls-pause', () => pause(copy.manual), { once: true });
    }

    function suspend() {
        clearTimeout(timer);
        inFlight?.();
        candidate = null;
        pending = notice ? pending : null;
        // Never finish a countdown that started before the tab was hidden.
        notice?.dispatchEvent(new Event('ls-pause'));
    }
    function resume() {
        if (active() && !notice) check();
    }
    window.addEventListener('pagehide', () => { hidden = true; suspend(); });
    window.addEventListener('pageshow', event => { hidden = false; if (event.persisted) resume(); });
    window.addEventListener('online', resume);
    window.addEventListener('offline', suspend);
    document.addEventListener('visibilitychange', () => active() ? resume() : suspend());
    schedule(interval);
})();
