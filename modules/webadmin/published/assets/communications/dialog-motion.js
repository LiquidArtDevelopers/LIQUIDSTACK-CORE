// Un coordinador por pila de diálogos nativos. La navegación y el foco son del panel.
window.createDialogMotion = gsap => {
    'use strict';
    const reduced = matchMedia('(prefers-reduced-motion: reduce)');
    const water = window.createDialogWater?.();
    let running;
    let settled;
    const observer = new ResizeObserver(([entry]) => {
        const dialog = entry.target;
        if (!dialog.open || running || !settled || dialog !== settled.dialog) return;
        const previous = settled;
        settled = { dialog, ...measure(dialog) };
        // También cubre cambios asíncronos, como resultados filtrados o un adjunto nuevo.
        if (previous.viewport !== innerWidth + '/' + innerHeight) return;
        play(dialog, previous, { resize: true, backwards: settled.height < previous.height, automatic: true });
    });

    function measure(dialog) {
        const { width, height, left, top } = dialog.getBoundingClientRect();
        return { width, height, left, top, viewport: innerWidth + '/' + innerHeight,
            radius: parseFloat(getComputedStyle(dialog).borderTopLeftRadius) || 0 };
    }

    function finish() {
        if (!running) return;
        const { timeline, dialog, surface, frameStyle, contentStyle } = running;
        running = null;
        timeline.kill();
        delete dialog.dataset.morphing;
        dialog.style.cssText = frameStyle;
        surface.style.cssText = contentStyle;
    }

    function capture(dialog) {
        // Si hay un segundo clic, partir del fotograma visible, incluso a mitad de camino.
        const origin = dialog?.open ? measure(dialog) : null;
        observer.disconnect();
        settled = null;
        finish();
        return origin;
    }

    function play(dialog, origin, { backwards = false, resize = false, automatic = false, point } = {}) {
        finish();
        const surface = dialog?.querySelector(':scope > [data-dialog-surface]');
        if (!surface || !dialog.open || !gsap || reduced.matches) return;
        const target = measure(dialog);
        settled = { dialog, ...target };
        observer.observe(dialog);
        const from = origin || { width: target.width < 600 ? target.width : target.width * .94,
            height: target.height * .88, radius: target.radius };
        const dw = Math.abs(target.width - from.width);
        const dh = Math.abs(target.height - from.height);
        const distance = Math.max(dw, dh);
        if (resize && distance < 1) return;
        const duration = automatic ? .20 : origin ? Math.min(.59, .44 + distance / 2800) : .44;
        const stagger = dw > 5 && dh > 5 ? duration * .17 : 0;
        const timeline = gsap.timeline({ paused: true, onComplete: finish });
        running = { timeline, dialog, surface, frameStyle: dialog.style.cssText, contentStyle: surface.style.cssText,
            viewportWidth: innerWidth, viewportHeight: innerHeight };
        dialog.dataset.morphing = '';
        // El marco guía la cabecera y el pie. El contenido conserva el ancho de destino.
        surface.style.setProperty('--dialog-content-width', target.width + 'px');
        gsap.set(dialog, { width: from.width, height: from.height, borderRadius: from.radius });
        const frame = { duration: duration - stagger, ease: 'sine.inOut', autoRound: false };
        timeline.to(dialog, { ...frame, width: target.width }, backwards ? stagger : 0)
            .to(dialog, { ...frame, height: target.height }, backwards ? 0 : stagger);
        timeline.to(dialog, { borderRadius: target.radius, duration }, 0);
        if (!origin) timeline.fromTo(dialog, { opacity: 0 }, { opacity: 1, duration: .16 }, 0);
        // En los relevos el panel permanece opaco, incluso al pulsar Volver en mitad del cambio.
        if (!origin) timeline.fromTo(surface, { opacity: 0 }, {
            opacity: 1, duration: duration * .66, ease: 'sine.out'
        }, 0);
        timeline.play();
        if (!automatic) water?.press(dialog, point, target);
    }

    window.addEventListener('resize', () => {
        if (running && (running.viewportWidth !== innerWidth || running.viewportHeight !== innerHeight)) finish();
    });
    reduced.addEventListener('change', finish);
    return { capture, play };
};
