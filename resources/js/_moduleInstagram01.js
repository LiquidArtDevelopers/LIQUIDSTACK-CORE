import { observeMediaConsent } from './_mediaConsent.js';

const instances = new WeakMap();

function setup(root) {
    instances.get(root)?.();
    const slides = Array.from(root.querySelectorAll('[data-instagram-path]'));
    const notice = root.previousElementSibling?.matches('[data-instagram-consent]') ? root.previousElementSibling : null;
    const button = notice?.querySelector('button');
    const open = event => {
        if (event.ctrlKey || event.metaKey) return;
        if (window.dispatchEvent(new Event('cookielad:open', { cancelable: true }))) button.hidden = true;
    };
    button?.addEventListener('click', open);
    // Los embeds públicos de Instagram notifican su altura al cargar y al cambiar de ancho.
    // El perfil a veces comunica cero. En ese caso conserva la altura de reserva del CSS.
    const resize = event => {
        if (root.hidden || event.origin !== 'https://www.instagram.com' || !event.source) return;
        const frame = Array.from(root.querySelectorAll('iframe')).find(node => node.contentWindow === event.source);
        if (!frame || typeof event.data !== 'string' || event.data.length > 4096) return;
        let message;
        try { message = JSON.parse(event.data); } catch { return; }
        const height = message?.details?.height;
        if (message?.type !== 'MEASURE' || !Number.isFinite(height) || height < 220 || height > 1300) return;
        const value = Math.ceil(height) + 'px';
        if (frame.style.height === value) return;
        frame.style.height = value;
        window.dispatchEvent(new Event('resize'));
    };
    window.addEventListener('message', resize);
    const draw = allowed => {
        root.hidden = !allowed;
        if (notice) notice.hidden = allowed;
        if (button) button.hidden = !window.CookieLAD;
        for (const slide of slides) {
            const stage = slide.querySelector('.moduleInstagram01-window');
            const link = slide.querySelector('.moduleInstagram01-link');
            const path = slide.dataset.instagramPath;
            if (!allowed || !path || path.endsWith('.') || path.includes('..')
                || !/^(?:(?:p|reel)\/[\w-]{5,32}|[a-zA-Z0-9_][a-zA-Z0-9_.]{0,29})$/.test(path)) {
                stage.replaceChildren();
                link.removeAttribute('href');
                continue;
            }
            const href = 'https://www.instagram.com/' + path + '/';
            const title = link.querySelector('[data-lang]').textContent.trim();
            const current = stage.querySelector('iframe');
            if (current && current.src === href + 'embed/') {
                current.title = title;
                continue;
            }
            const frame = document.createElement('iframe');
            frame.title = title;
            frame.loading = 'lazy';
            frame.referrerPolicy = 'strict-origin-when-cross-origin';
            frame.allow = 'fullscreen; picture-in-picture';
            frame.src = href + 'embed/';
            link.href = href;
            stage.replaceChildren(frame);
        }
    };
    const stop = observeMediaConsent(draw);
    const cleanup = () => {
        if (instances.get(root) !== cleanup) return;
        stop();
        button?.removeEventListener('click', open);
        window.removeEventListener('message', resize);
        draw(false);
        if (button) button.hidden = true;
        instances.delete(root);
    };
    instances.set(root, cleanup);
    return cleanup;
}

export default function initModuleInstagram01(scope = document) {
    const galleries = scope.matches?.('[data-instagram-gallery]') ? [scope] : scope.querySelectorAll('[data-instagram-gallery]');
    const cleanups = Array.from(galleries, setup);
    return () => cleanups.forEach(cleanup => cleanup());
}
