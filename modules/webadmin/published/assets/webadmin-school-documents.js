(() => {
    'use strict';
    const workspace = document.querySelector('.waDocs');
    if (!workspace) return;
    workspace.querySelectorAll('.waDocs-form').forEach(form => {
        const scope = form.querySelector('.waDocs-audience');
        const type = form.querySelector('select[name="type"]');
        const level = form.querySelector('select[name="level"]');
        const titles = form.querySelector('.waDocs-titles');
        const sync = () => {
            if (scope) {
                const categories = scope.querySelector('.waDocs-categories');
                if (categories) {
                    const active = form.elements.scope.value === 'categories';
                    categories.hidden = !active;
                    const boxes = [...categories.querySelectorAll('input')];
                    boxes.forEach(box => { box.disabled = !active; });
                    boxes[0].required = active && !boxes.some(box => box.checked);
                }
            }
            if (type && level && titles) {
                const timetable = type.value === 'timetable';
                const general = level.querySelector('option[value="general"]');
                if (general) {
                    general.disabled = timetable;
                    if (timetable && level.value === 'general') level.value = '';
                    if (!timetable && !level.value) level.value = 'general';
                }
                titles.hidden = timetable;
                form.querySelector('.waDocs-pair + p').hidden = !timetable;
            }
        };
        form.addEventListener('change', sync);
        window.addEventListener('pageshow', sync);
        sync();
    });
})();
