(() => {
    'use strict';
    const workspace = document.querySelector('.waDocs');
    if (!workspace) return;
    workspace.querySelectorAll('.waDocs-form').forEach(form => {
        const scope = form.querySelector('.waDocs-audience');
        const type = form.querySelector('select[name="type"]');
        const level = form.querySelector('select[name="level"]');
        const titles = form.querySelector('.waDocs-titles');
        const location = form.querySelector('.waDocs-location');
        const date = location?.querySelector('input[name="date"]');
        const levelHint = form.querySelector('.waDocs-levelHint');
        const titleFields = titles ? [...titles.querySelectorAll('input')] : [];
        const syncTitles = () => {
            if (titleFields.length) {
                titleFields[0].required = !titles.hidden && !titleFields.some(field => field.value.trim());
            }
        };
        const review = scope?.querySelector('[data-doc-review]');
        const people = review ? Object.entries(JSON.parse(review.dataset.docReview)) : [];
        const proof = Object.assign(document.createElement('input'), {type:'hidden', name:'reviewed'});
        if (review) review.append(proof);
        const sync = () => {
            const timetable = type?.value === 'timetable';
            if (location) {
                location.hidden = timetable;
                location.disabled = timetable;
                date.required = !timetable && form.elements.placement.value === 'dated';
            }
            if (scope) {
                const categories = scope.querySelector('.waDocs-categories');
                if (categories) {
                    const active = form.elements.scope.value === 'categories';
                    categories.hidden = !active;
                    const boxes = [...categories.querySelectorAll('input[type=checkbox]')];
                    categories.querySelector('select').disabled = !active;
                    boxes.forEach(box => { box.disabled = !active; });
                    const selected = boxes.filter(box => box.checked);
                    if (boxes.length && !review) boxes[0].required = active && !selected.length;
                    if (review) {
                        const groups = selected.filter(box => box.name === 'categories[]').map(box => box.value);
                        const direct = new Set(selected.filter(box => box.name === 'individual[]').map(box => box.value));
                        const mode = form.elements.match.value === 'all' ? 'every' : 'some';
                        const who = people.filter(([id,person]) => !active || direct.has(id) ||
                            (groups.length && groups[mode](key => person.categories.includes(key))));
                        review.querySelector('output').textContent = ' · ' + who.length;
                        proof.value = who.map(([id]) => id).sort().join(',');
                        review.querySelector('ul').replaceChildren(...who.map(([,person]) =>
                            Object.assign(document.createElement('li'), {textContent:person.name})));
                        const first = scope.querySelector('input[type=radio]');
                        first.setCustomValidity(!active || who.length ? '' : (document.documentElement.lang === 'eu'
                            ? 'Hautatu sarbidea duen kontu bat.' : 'Elige al menos una cuenta con acceso.'));
                    }
                }
            }
            if (type && level && titles) {
                const general = level.querySelector('option[value="general"]');
                if (general) {
                    general.disabled = timetable;
                    if (timetable && level.value === 'general') level.value = '';
                    if (!timetable && !level.value) level.value = 'general';
                }
                titles.hidden = timetable;
                if (levelHint) levelHint.hidden = !timetable;
            }
            syncTitles();
        };
        titles?.addEventListener('input', syncTitles);
        form.addEventListener('change', sync);
        window.addEventListener('pageshow', sync);
        sync();
    });
})();

document.querySelectorAll('[data-doc-preview]').forEach(select => {
    const view = select.closest('.waDocs-preview');
    select.addEventListener('change', () => {
        for (const item of view.querySelectorAll('[data-doc-ids]')) {
            item.hidden = !select.value || !item.dataset.docIds.split(' ').includes(select.value);
        }
        for (const section of view.querySelectorAll('section')) section.hidden = !section.querySelector('li:not([hidden])');
        view.querySelector('p').hidden = !select.value || !!view.querySelector('li:not([hidden])');
    });
});
