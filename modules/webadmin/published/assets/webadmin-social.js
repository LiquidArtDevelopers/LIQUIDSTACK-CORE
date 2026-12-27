(() => {
    'use strict';
    const bridge = document.querySelector('[data-social-bridge]');
    if (bridge) {
        // Keep the Strict admin cookie. The first return page contains no private
        // data; the next same-origin request restores the administrator context.
        history.replaceState(null, '', location.pathname);
        bridge.requestSubmit();
        return;
    }
    const start = document.querySelector('a[data-social-start]');
    if (start && start.origin === 'https://www.instagram.com') {
        location.replace(start.href);
        return;
    }
    const editor = document.querySelector('.socialAdmin-editor');
    if (!editor) return;
    const feedback = editor.querySelector('[data-social-feedback]');
    const fields = Array.from(editor.querySelectorAll('input[type="url"]'));
    const controls = Array.from(editor.querySelectorAll('[data-social-up]'));
    const update = () => {
        for (const button of controls) {
            button.hidden = false;
            const field = fields[Number(button.dataset.socialUp) - 1];
            button.disabled = !field?.value.trim();
        }
    };
    for (const button of controls) {
        button.addEventListener('click', () => {
            const index = Number(button.dataset.socialUp) - 1;
            const source = fields[index];
            const target = fields[index - 1];
            [target.value, source.value] = [source.value, target.value];
            feedback.textContent = 'Enlace subido a la posición ' + index + '. Publica la selección para aplicar el cambio.';
            update();
            target.focus();
        });
    }
    editor.addEventListener('input', () => {
        feedback.textContent = '';
        update();
    });
    update();
})();
