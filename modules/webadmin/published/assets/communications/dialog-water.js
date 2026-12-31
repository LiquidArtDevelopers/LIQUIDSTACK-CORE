// El diálogo nativo se mantiene en la capa superior. Solo el panel que queda
// detrás sirve de textura a la superficie WebGL de hero05Photo.
window.createDialogWater = () => {
    'use strict';
    const reduced = matchMedia('(prefers-reduced-motion: reduce)');
    const shell = document.querySelector('.webadminShell');
    if (!shell || !CanvasRenderingContext2D.prototype.drawElementImage) return;
    const glass = document.createElement('canvas');
    glass.className = 'cx-water';
    glass.setAttribute('aria-hidden', 'true');
    const engine = import('./hero05-water.js').catch(() => null);
    const nextFrame = () => new Promise(resolve => requestAnimationFrame(resolve));
    let active, frame, surface, started, last, speed, fadeStart, remainder, sequence = 0;
    const fadeDuration = 1070;

    // Solo se pinta la portada. Ni el formulario ni los diálogos privados pasan a la textura.
    function copyPanel(node) {
        const clone = node.cloneNode(false);
        if (node.nodeType !== Node.ELEMENT_NODE) return clone;
        clone.removeAttribute('id');
        clone.removeAttribute('data-proposal');
        for (const child of node.childNodes) {
            if (child.nodeType === Node.ELEMENT_NODE &&
                child.matches('dialog,template,form,script,.compose-panel,input,textarea,select,[hidden]')) continue;
            clone.appendChild(copyPanel(child));
        }
        return clone;
    }

    async function backdrop() {
        const source = document.createElement('canvas');
        source.width = innerWidth;
        source.height = innerHeight;
        source.className = 'cx-water-source';
        source.inert = true;
        source.setAttribute('aria-hidden', 'true');
        source.setAttribute('content', 'drawable');
        const page = copyPanel(shell);
        page.setAttribute('drawable', '');
        source.appendChild(page);
        document.body.appendChild(source);
        try {
            await nextFrame();
            await nextFrame();
            const ctx = source.getContext('2d');
            ctx.drawElementImage(page, -scrollX, -scrollY);
            return source;
        } finally {
            source.remove();
            page.remove();
        }
    }

    function stop() {
        ++sequence;
        cancelAnimationFrame(frame);
        glass.remove();
        if (active) delete active.dataset.water;
        active = null;
        surface?.clear();
    }

    function tick(now) {
        const age = Math.max(0, now - started);
        if (!active?.open || age >= fadeStart + fadeDuration || document.hidden || reduced.matches) return stop();
        // El paso físico es fijo. El reloj regula la velocidad en pantallas de 60 o 120 Hz.
        remainder += Math.min(60, Math.max(0, now - last)) * speed;
        last = now;
        const steps = Math.floor(remainder);
        if (steps) {
            remainder -= steps;
            surface.advance(steps);
            const fade = Math.max(0, (age - fadeStart) / fadeDuration);
            surface.draw(1 - fade * fade * (3 - 2 * fade));
        }
        frame = requestAnimationFrame(tick);
    }

    async function press(dialog, point, target) {
        if (!point || reduced.matches || document.hidden) return stop();
        const token = ++sequence;
        if (active) delete active.dataset.water;
        active = dialog;
        if (glass.isConnected) dialog.dataset.water = '';
        cancelAnimationFrame(frame);
        try {
            const module = await engine;
            if (token !== sequence) return;
            if (!module || !dialog.open) return stop();
            surface ??= module.createSurface(glass);
            if (!surface) return stop();
            const source = await backdrop();
            if (token !== sequence) return;
            if (!dialog.open || document.hidden || reduced.matches) return stop();
            document.body.appendChild(glass);
            dialog.dataset.water = '';
            if (!surface.resize(false)) return stop();
            surface.setBackground(source);
            surface.clear();
            // La ventana de destino puede ser mucho más alta que la que se pulsa.
            // Cuenta solo el trayecto oculto desde el clic al borde más cercano.
            const distance = Math.max(0, Math.min(point.x - target.left, target.left + target.width - point.x,
                point.y - target.top, target.top + target.height - point.y));
            const depth = surface.drop(point, distance);
            speed = (.128 + Math.random() * .028) * (1 + depth * .72);
            fadeStart = 480 + depth * 380;
            remainder = 1;
            started = performance.now();
            last = started;
            tick(started);
        } catch {
            // Si el navegador no puede pintar la superficie, se mantiene el fondo normal.
            if (token === sequence) stop();
        }
    }

    glass.addEventListener('webglcontextlost', event => {
        event.preventDefault();
        stop();
        surface = null;
    });
    reduced.addEventListener('change', stop);
    window.addEventListener('resize', stop);
    window.addEventListener('pagehide', () => { stop(); surface?.dispose(); surface = null; });
    document.addEventListener('visibilitychange', () => { if (document.hidden) stop(); });
    return { press };
};
