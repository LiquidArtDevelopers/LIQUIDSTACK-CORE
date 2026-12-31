import {createExpiryTimer} from './expiry.js';

// La sesión pertenece al aula o al panel. El estudio no almacena identidad ni credenciales.
export function watchSession({mode, home, onExit}) {
    if (mode === 'public') return {touch() {}, exit() {}};

    const timer = createExpiryTimer(exit);
    const listeners = new AbortController();
    const options = {signal: listeners.signal};
    const student = mode === 'student';
    const channel = typeof BroadcastChannel === 'function'
        ? new BroadcastChannel(student ? 'schoolpress-pupils' : 'podcast-webadmin') : null;

    function stop() {
        listeners.abort();
        timer.reset(0);
        channel?.close();
    }

    function exit() {
        if (listeners.signal.aborted) return;
        stop();
        try {
            onExit();
        } finally {
            location.replace(home);
        }
    }

    // Solo una respuesta autenticada amplía el plazo. Despertar una pestaña solo lo comprueba.
    function touch(seconds) {
        if (listeners.signal.aborted || !Number.isFinite(seconds)) return;
        if (seconds <= 0) exit();
        else timer.reset(seconds);
    }

    channel?.addEventListener('message', event => {
        if (event.data === (student ? 'changed' : 'logout')) exit();
    }, options);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) timer.check();
    }, options);
    window.addEventListener('focus', timer.check, options);
    window.addEventListener('pagehide', stop, options);
    return {touch, exit};
}
