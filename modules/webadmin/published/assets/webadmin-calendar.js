(function () {
    'use strict';

    if (window.__liquidStackCalendarAdmin) window.__liquidStackCalendarAdmin.destroy();
    var basque = document.documentElement && document.documentElement.lang === 'eu';
    function word(es, eu) { return basque ? eu : es; }
    var runtime = new AbortController();
    var requests = new Set();
    var roots = Array.from(document.querySelectorAll('[data-calendar-admin]'));
    var dirty = false;
    var submitting = false;
    var allowNavigation = false;

    function announce(node, message) {
        if (node) node.textContent = message;
    }

    function sameOriginUrl(raw) {
        try {
            var url = new URL(raw, location.href);
            return url.origin === location.origin && !url.username && !url.password ? url : null;
        } catch (_) { return null; }
    }

    function clearSavedNotice(root) {
        root.querySelectorAll('[data-calendar-saved-notice]').forEach(function (notice) { notice.remove(); });
        try {
            var url = new URL(location.href);
            if (url.searchParams.get('saved') === '1' && window.history && typeof window.history.replaceState === 'function') {
                url.searchParams.delete('saved');
                window.history.replaceState(window.history.state, '', url.href);
            }
        } catch (_) { /* A cosmetic URL marker must never prevent a save. */ }
    }

    function openDialog(dialog) {
        if (!dialog) return;
        if (typeof dialog.showModal === 'function') {
            if (!dialog.open) dialog.showModal();
        } else dialog.setAttribute('open', '');
    }

    function closeDialog(dialog) {
        if (!dialog) return;
        if (typeof dialog.close === 'function') dialog.close();
        else dialog.removeAttribute('open');
    }

    function revealField(input) {
        var panel = input && input.parentElement;
        while (panel) {
            if (panel.tagName === 'DETAILS') panel.open = true;
            panel = panel.parentElement;
        }
    }

    function markFieldErrors(form, errors, status) {
        Object.keys(errors || {}).forEach(function (key) {
            var name = key.replace(/\.([^.]+)/g, '[$1]');
            var field = form.elements.namedItem(name) || form.elements.namedItem(name + '[]');
            var fields = field instanceof RadioNodeList ? Array.from(field) : [field];
            fields.forEach(function (input) {
                if (!(input instanceof HTMLElement)) return;
                revealField(input);
                input.setAttribute('aria-invalid', 'true');
                if (status.id) {
                    var described = (input.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
                    if (described.indexOf(status.id) === -1) described.push(status.id);
                    input.setAttribute('aria-describedby', described.join(' '));
                }
                if (input.getAttribute('data-calendar-category-select') !== null) {
                    var choices = input.parentElement.querySelector('[data-calendar-category-choices]');
                    if (choices) {
                        choices.setAttribute('aria-invalid', 'true');
                        if (status.id) choices.setAttribute('aria-describedby', status.id);
                    }
                }
            });
        });
    }

    function setDirectorySelection(form, kind, item) {
        var name = {categories: 'category_ids[]', organizers: 'organizer_id', venues: 'venue_id'}[kind];
        var select = form.querySelector('select[name="' + name + '"]');
        if (!select) return;
        var option = Array.from(select.options).find(function (entry) { return entry.value === item.public_id; });
        if (!option) {
            option = document.createElement('option');
            option.value = item.public_id;
            select.appendChild(option);
        }
        option.textContent = item.name;
        if (/^#[0-9a-f]{6}$/i.test(item.color || '')) option.dataset.calendarColor = item.color;
        option.selected = true;
        select.dispatchEvent(new Event('change', {bubbles: true}));
    }

    function initializeCategoryChoices(form) {
        var select = form.querySelector('select[data-calendar-category-select]');
        if (!select) return;
        var previous = select.parentElement.querySelector('[data-calendar-category-choices]');
        if (previous) previous.remove();
        var choices = document.createElement('div');
        choices.className = 'calendarAdmin-categoryChoices';
        choices.dataset.calendarCategoryChoices = '';
        choices.setAttribute('role', 'group');
        choices.setAttribute('aria-labelledby', select.id + '-label');
        var identity = '';
        function sync() {
            var options = Array.from(select.options).filter(function (option) { return option.value !== ''; });
            var nextIdentity = options.map(function (option) { return option.value; }).join('|');
            if (nextIdentity !== identity || !choices.childNodes.length) {
                choices.replaceChildren();
                options.forEach(function (option) {
                    var label = document.createElement('label');
                    var check = document.createElement('input');
                    check.type = 'checkbox';
                    check.dataset.calendarCategoryValue = option.value;
                    var icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                    icon.setAttribute('viewBox', '0 0 16 16'); icon.setAttribute('aria-hidden', 'true');
                    var circle = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
                    circle.setAttribute('cx', '8'); circle.setAttribute('cy', '8'); circle.setAttribute('r', '7');
                    circle.setAttribute('fill', /^#[0-9a-f]{6}$/i.test(option.dataset.calendarColor || '') ? option.dataset.calendarColor : '#7c8ca3');
                    icon.appendChild(circle);
                    var text = document.createElement('span'); text.textContent = option.textContent;
                    check.addEventListener('change', function () {
                        option.selected = check.checked;
                        select.dispatchEvent(new Event('change', {bubbles: true}));
                    }, {signal: runtime.signal});
                    label.append(check, icon, text); choices.appendChild(label);
                });
                if (!options.length) {
                    var empty = document.createElement('p');
                    empty.className = 'calendarAdmin-help'; empty.textContent = word('Aún no hay categorías. Puedes añadir una desde aquí.', 'Oraindik ez dago kategoriarik. Hemen bat gehi dezakezu.');
                    choices.appendChild(empty);
                }
                identity = nextIdentity;
            }
            choices.querySelectorAll('input[type="checkbox"]').forEach(function (check) {
                var option = options.find(function (item) { return item.value === check.dataset.calendarCategoryValue; });
                check.checked = !!option && option.selected;
                check.disabled = select.disabled || (!!option && option.disabled);
            });
            if (select.getAttribute('aria-invalid') === 'true') choices.setAttribute('aria-invalid', 'true');
            if (select.getAttribute('aria-describedby')) choices.setAttribute('aria-describedby', select.getAttribute('aria-describedby'));
        }
        sync();
        select.after(choices);
        select.hidden = true;
        select.addEventListener('change', sync, {signal: runtime.signal});
    }

    // Calendar stores half-open ranges in the event's local civil time.
    // The editor asks for the last day INCLUDED, even across a DST change.
    function civilDay(date, offset) {
        if (!/^\d{4}-\d\d-\d\d$/.test(date)) return '';
        var day = new Date(date + 'T00:00:00Z');
        if (Number.isNaN(day.getTime()) || day.toISOString().slice(0, 10) !== date) return '';
        day.setUTCDate(day.getUTCDate() + offset);
        return day.toISOString().slice(0, 10);
    }

    function scheduleControls(mode) {
        var form = mode.closest('form');
        var start = form.elements.namedItem('starts_local');
        var end = form.elements.namedItem('ends_local');
        var all = form.elements.namedItem('all_day');
        var action = form.elements.namedItem('action');
        var original = form.elements.namedItem('occurrence_key');
        if (!start || !end) return;
        var unknown = mode.querySelector('option[value="unknown"]');
        var duration = document.createElement('p');
        var modeBox = mode.closest('.calendarAdmin-field');
        var endBox = end.closest('.calendarAdmin-field');
        var startBox = start.closest('.calendarAdmin-field');
        var clockHelp = form.querySelector('.calendarAdmin-schedule > .calendarAdmin-help');
        var help = form.querySelector('.calendarAdmin-schedule .calendarAdmin-editorGrid + p');
        var previousMode = mode.value;
        var before = null;
        var previousStart = '';
        var dateOnly = false;
        var dateSupported = typeof window.FormDataEvent === 'function';
        var signal = runtime.signal;
        var schedule = form.querySelector('.calendarAdmin-schedule');
        duration.className = 'calendarAdmin-help';
        duration.hidden = true;
        duration.textContent = word('Para un solo día basta con elegir la fecha de inicio. Si dura varios días, indica el último día incluido.', 'Egun bakarra bada, aukeratu hasiera-data. Hainbat egun badira, adierazi azken eguna ere.');
        if (help && help.after) help.after(duration);
        else if (schedule) schedule.append(duration);
        function changeType(input, type, value, caption) {
            var label = input.labels && input.labels[0];
            if (label && caption) {
                if (!label.dataset.calendarOriginal) label.dataset.calendarOriginal = label.textContent;
                label.textContent = type === 'date' ? caption : label.dataset.calendarOriginal;
            }
            input.type = type;
            input.value = value;
        }
        function showDays(active) {
            if (dateOnly === active) return;
            dateOnly = active;
            if (active) {
                before = {start:start.value, end:end.value, mode:mode.value};
                var first = start.value.slice(0, 10);
                var last = end.value.slice(0, 10);
                if (end.value && end.value.slice(11) === '00:00' && last > first) last = civilDay(last, -1);
                changeType(start, 'date', first, word('Primer día', 'Lehen eguna'));
                changeType(end, 'date', before.mode === 'unknown' || !last || last < first ? first : last, word('Último día incluido', 'Azken eguna, barne'));
                if (original) changeType(original, 'date', original.value.slice(0, 10), word('Fecha original', 'Jatorrizko data'));
            } else {
                var oldStart = before.start.slice(0, 10);
                var oldEnd = before.end.slice(0, 10);
                var exclusive = before.end.slice(11) === '00:00' && oldEnd > oldStart;
                var startText = start.value ? start.value + (before.start.slice(10) || 'T00:00') : '';
                var endText = end.value ? (exclusive ? civilDay(end.value, 1) : end.value) + (before.end.slice(10) || 'T00:00') : '';
                if (startText === before.start && !before.end && end.value === oldStart) endText = '';
                changeType(start, 'datetime-local', startText, word('Primer día', 'Lehen eguna'));
                changeType(end, 'datetime-local', endText, word('Último día incluido', 'Azken eguna, barne'));
                if (original) changeType(original, 'datetime-local', original.value ? original.value + 'T00:00' : '', word('Fecha original', 'Jatorrizko data'));
                mode.value = previousMode;
            }
        }
        function validateTimes() {
            if (dateOnly && document.activeElement === start && (!end.value || end.value === previousStart)) end.value = start.value;
            previousStart = start.value;
            var earlier = !end.disabled && start.value && end.value && end.value < start.value;
            end.setCustomValidity(earlier ? word('El final no puede ser anterior al inicio.', 'Amaiera ezin da hasiera baino lehenagokoa izan.') : '');
        }
        function update() {
            var moving = !action || action.value === 'move';
            var fullDay = all ? Boolean(all.checked) : form.hasAttribute('data-calendar-all-day');
            if (fullDay && !dateOnly) previousMode = mode.value;
            showDays(fullDay && dateSupported);
            if (unknown) unknown.disabled = fullDay;
            if (fullDay) mode.value = 'known';
            mode.disabled = !moving;
            start.required = moving;
            start.disabled = !moving;
            end.disabled = !moving || mode.value === 'unknown';
            end.required = !end.disabled;
            if (modeBox) modeBox.hidden = !moving || fullDay;
            if (startBox) startBox.hidden = !moving;
            if (endBox) endBox.hidden = end.disabled;
            if (clockHelp) clockHelp.hidden = dateOnly;
            if (help) help.hidden = dateOnly;
            duration.hidden = !dateOnly || !moving;
            validateTimes();
        }
        form.addEventListener('formdata', function (event) {
            if (!dateOnly) return;
            var data = event.formData;
            if (original && original.value) data.set('occurrence_key', original.value + 'T00:00');
            if (start.disabled) return;
            if (start.value) data.set('starts_local', start.value + 'T00:00');
            if (end.value) data.set('ends_local', civilDay(end.value, 1) + 'T00:00');
        }, {signal:signal});
        [mode, all, action].forEach(function (field) {
            if (field) field.addEventListener('change', update, {signal:signal});
        });
        start.addEventListener('input', validateTimes, {signal:signal});
        end.addEventListener('input', validateTimes, {signal:signal});
        signal.addEventListener('abort', function () {
            if (dateOnly) {
                var first = start.value, last = end.value;
                showDays(false);
                start.value = first ? first + 'T00:00' : '';
                end.value = last ? civilDay(last, 1) + 'T00:00' : '';
                mode.value = 'known';
            }
            end.setCustomValidity('');
            duration.remove();
            [startBox, endBox, modeBox, help, clockHelp].forEach(function (node) { if (node) node.hidden = false; });
        }, {once:true});
        update();
    }

    const dayDate = iso => new Date(iso + 'T00:00:00Z');
    const dayIso = date => date.toISOString().slice(0, 10);
    const dayNumber = date => date.getUTCDay() || 7;
    const daySpan = range => [range.start, ...(range.end === range.start ? [] : [range.end])]
        .map(date => date.split('-').reverse().join('/')).join(' – ');
    const dayHours = type => type.hours.map(pair => pair.join('–')).join(' · ');
    const blankLabel = () => word('Sin color', 'Kolorerik gabe');

    function firstMatchingDay(range) {
        const date = dayDate(range.start);
        const offset = Math.min(...range.weekdays.map(day => (day - dayNumber(date) + 7) % 7));
        date.setUTCDate(date.getUTCDate() + offset);
        return dayIso(date);
    }

    function weekdaysText(item) {
        if (item.start !== item.end) {
            if (item.weekdays.length === 7) return word('Todos los días', 'Egunero');
            if (item.weekdays.join() === '1,2,3,4,5') return word('De lunes a viernes', 'Astelehenetik ostiralera');
            if (item.weekdays.join() === '6,7') return word('Sábado y domingo', 'Larunbata eta igandea');
        }
        const names = basque ? ['Astelehena', 'Asteartea', 'Asteazkena', 'Osteguna', 'Ostirala', 'Larunbata', 'Igandea']
            : ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'];
        const days = item.start === item.end ? [dayNumber(dayDate(item.start))] : item.weekdays;
        return days.map(day => names[day - 1]).join(' · ');
    }

    function dayMark(svg, type) {
        const color = type && /^#[0-9a-f]{6}$/i.test(type.color) ? type.color : 'none';
        svg.dataset.calendarDaySymbol = type ? type.symbol : '';
        svg.querySelector('rect').setAttribute('fill', color);
        if (svg.parentElement) svg.parentElement.style.setProperty('--day-ink', color === 'none' ? '#fff' : color);
        return svg;
    }

    // Mirrors CalendarDayPlan::project on the unsaved draft, including blank overrides.
    // A drag and two discrete presses share the same range editor and draft.
    function datePicker(panel, grid, assign, options) {
        const toggle = panel.querySelector('[data-pick-dates]');
        const status = panel.querySelector('[data-pick-status]');
        const idle = toggle.textContent;
        const range = (a, b) => a < b ? {start:a, end:b} : {start:b, end:a};
        let anchor = null; // null: inspect, empty: waiting for the first day
        let drag = null;

        function paint() {
            const span = drag ? range(drag.first, drag.last) : anchor && range(anchor, anchor);
            for (const cell of grid.querySelectorAll('button[data-day]')) {
                const day = cell.dataset.day;
                if (!span || day < span.start || day > span.end) cell.removeAttribute('data-in-range');
                else cell.dataset.inRange = day === span.start || day === span.end ? 'edge' : 'middle';
            }
            status.textContent = toggle.disabled ? word('Se ha alcanzado el límite de reglas.', 'Arau kopuruaren mugara iritsi zara.')
                : drag ? daySpan(span)
                : anchor ? daySpan(span) + word(' · Elige el último día', ' · Aukeratu azken eguna')
                : anchor === '' ? word('Elige el primer día', 'Aukeratu lehen eguna') : '';
        }
        function mode(value) {
            drag = null;
            anchor = value;
            grid.toggleAttribute('data-picking', value !== null);
            toggle.setAttribute('aria-pressed', String(value !== null));
            toggle.textContent = value === null ? idle : word('Cancelar selección', 'Utzi hautaketa');
            paint();
        }
        function complete(start, end) {
            mode(null);
            if (!submitting && !toggle.disabled) assign(range(start, end));
        }
        toggle.addEventListener('click', () => {
            mode(anchor === null ? '' : null);
            grid.querySelector('[aria-pressed=true]').focus({preventScroll:true});
        }, options);
        panel.addEventListener('keydown', event => {
            if (event.key === 'Escape' && (drag || anchor !== null)) {
                event.preventDefault();
                mode(null);
            }
        }, options);
        function hit(event) {
            const cell = document.elementFromPoint(event.clientX, event.clientY)?.closest('button[data-day]');
            return cell && grid.contains(cell) ? cell.dataset.day : null;
        }
        grid.addEventListener('pointerdown', event => {
            const cell = event.target.closest('button[data-day]');
            if (!cell || toggle.disabled || submitting || event.button !== 0 || !event.isPrimary || drag) return;
            cell.setPointerCapture(event.pointerId);
            drag = {id:event.pointerId, first:cell.dataset.day, last:cell.dataset.day};
        }, options);
        grid.addEventListener('pointermove', event => {
            if (drag?.id !== event.pointerId) return;
            const day = hit(event);
            if (day && day !== drag.last) {
                drag.last = day;
                paint();
            }
        }, options);
        grid.addEventListener('pointerup', event => {
            if (drag?.id !== event.pointerId) return;
            const first = drag.first;
            const last = hit(event);
            drag = null;
            if (last && last !== first) complete(first, last);
            else paint();
        }, options);
        function cancelDrag(event) {
            if (drag && (event.type === 'blur' || drag.id === event.pointerId)) {
                drag = null;
                paint();
            }
        }
        grid.addEventListener('lostpointercapture', cancelDrag, options);
        grid.addEventListener('pointercancel', cancelDrag, options);
        window.addEventListener('blur', cancelDrag, options);
        return {
            reset: () => mode(null),
            refresh(disabled) {
                toggle.disabled = disabled;
                grid.toggleAttribute('data-pickable', !disabled);
                if (disabled) mode(null);
                else paint();
            },
            press(day) {
                if (anchor === null) return false;
                if (anchor) complete(anchor, day);
                else mode(day);
                return true;
            },
        };
    }

    function daysPreview(root, initial, assign) {
        const panel = root.querySelector('[data-days-preview]');
        const grid = panel.querySelector('[data-preview-grid]');
        const language = panel.querySelector('[data-preview-language]');
        const detail = panel.querySelector('[data-days-inspect]');
        const legend = panel.querySelector('[data-preview-legend]');
        const options = {signal: runtime.signal};
        const elem = (tag, text) => {
            const node = document.createElement(tag);
            if (text) node.textContent = text;
            return node;
        };
        const picker = assign && datePicker(panel, grid, assign, options);
        let plan = initial;
        let selected = plan.ranges.length ? firstMatchingDay(plan.ranges[0]) : dayIso(new Date());
        const focusDay = () => grid.querySelector('[aria-pressed=true]').focus();
        const matches = iso => {
            const day = dayNumber(dayDate(iso));
            return plan.ranges.filter(r => r.start <= iso && r.end >= iso && r.weekdays.includes(day));
        };
        const typeOf = range => range && plan.types.find(t => t.id === range.type);
        const labelLanguage = type => type.labels[language.value] ? language.value
            : type.labels[panel.dataset.fallback] ? panel.dataset.fallback : Object.keys(type.labels)[0];
        const name = type => type ? type.labels[labelLanguage(type)] : blankLabel();
        function tint(node, type) {
            if (!type) return;
            const svg = panel.querySelector('template').content.firstElementChild.cloneNode(true);
            node.prepend(svg);
            dayMark(svg, type);
            node.dataset.calendarDayKind = type.id;
        }
        function inspect(rules, date) {
            detail.replaceChildren(elem('h3', date));
            if (!rules.length) {
                detail.append(elem('p', word('Sin jornada asignada', 'Ez dago jardunaldirik esleituta')));
                return;
            }
            const winner = rules[rules.length - 1];
            const type = typeOf(winner);
            const title = elem('strong', name(type));
            tint(title, type);
            detail.append(title);
            if (type) {
                const note = type.notes[language.value] || type.notes[labelLanguage(type)];
                if (type.hours.length) detail.append(elem('b', dayHours(type)));
                if (note) detail.append(elem('p', note));
            }
            const link = elem('a', daySpan(winner));
            link.href = '#calendar-rule-' + plan.ranges.indexOf(winner);
            detail.append(link);
            if (rules.length > 1) {
                detail.append(elem('p', word('La última regla tiene prioridad sobre las demás.',
                    'Azken arauak lehentasuna du gainerakoen aurretik.')));
                for (const other of rules.slice(0, -1).reverse()) {
                    detail.append(elem('small', name(typeOf(other)) + ' · ' + daySpan(other)));
                }
            }
        }
        function render(updated = plan) {
            plan = updated;
            const languageTag = (language.value || document.documentElement.lang || 'es').replaceAll('_', '-');
            let locale;
            try { locale = Intl.getCanonicalLocales(languageTag)[0]; } catch { locale = word('es', 'eu'); }
            const date = dayDate(selected);
            const selectedDay = date.getUTCDate();
            const fmt = opts => new Intl.DateTimeFormat(locale, {...opts, timeZone: 'UTC', calendar: 'gregory'});
            // Some browsers omit Basque from ICU. Prefer the public calendar's vocabulary.
            const copy = language.selectedOptions[0].dataset;
            const publicDays = copy.days.split('|');
            const publicMonth = copy.months.split('|')[date.getUTCMonth()];
            const eu = locale.split('-')[0] === 'eu';
            const local = eu || locale.split('-')[0] === 'es' || !Intl.DateTimeFormat.supportedLocalesOf(locale).length;
            const long = fmt({dateStyle: 'full'});
            const short = fmt({weekday: 'short'});
            const fullDate = day => eu ? publicMonth + 'k ' + day.getUTCDate() + ' · ' + day.getUTCFullYear()
                : long.format(day);
            panel.querySelector('[data-preview-month]').textContent = local ? publicMonth + ' · ' + date.getUTCFullYear()
                : fmt({year: 'numeric', month: 'long'}).format(date);
            const cells = [];
            for (let i = 0; i < 7; i++) cells.push(elem('span', local ? publicDays[i] : short.format(Date.UTC(2024, 0, 1 + i))));
            date.setUTCDate(1);
            for (let i = 1; i < dayNumber(date); i++) cells.push(elem('span'));
            const month = date.getUTCMonth();
            const used = new Set();
            while (date.getUTCMonth() === month) {
                const iso = dayIso(date);
                const rules = matches(iso);
                const type = typeOf(rules[rules.length - 1]);
                if (type) used.add(type.id);
                const button = elem('button', date.getUTCDate());
                const active = date.getUTCDate() === selectedDay;
                button.type = 'button';
                button.dataset.day = iso;
                button.tabIndex = active ? 0 : -1;
                button.setAttribute('aria-pressed', String(active));
                button.setAttribute('aria-label', fullDate(date) + (rules.length ? ' · ' + name(type) : ''));
                tint(button, type);
                if (active) inspect(rules, fullDate(date));
                cells.push(button);
                date.setUTCDate(date.getUTCDate() + 1);
            }
            grid.replaceChildren(...cells);
            picker?.refresh(plan.ranges.length >= Number(root.querySelector('[data-days-add=ranges]').dataset.max));
            legend.replaceChildren();
            for (const type of plan.types.filter(t => used.has(t.id))) {
                const key = elem('span', [name(type), dayHours(type)].filter(Boolean).join(' · '));
                tint(key, type);
                legend.append(key);
            }
            panel.hidden = false;
        }
        function select(iso) {
            if (!/^\d{4}-\d\d-\d\d$/.test(iso) || iso.startsWith('0000')) return;
            selected = iso;
            render();
            focusDay();
        }
        function jump() {
            panel.scrollIntoView({block: 'start'});
            focusDay();
        }
        grid.addEventListener('keydown', event => {
            const delta = {ArrowLeft:-1, ArrowRight:1, ArrowUp:-7, ArrowDown:7}[event.key];
            if (!delta || !event.target.dataset.day) return;
            event.preventDefault();
            const date = dayDate(event.target.dataset.day);
            date.setUTCDate(date.getUTCDate() + delta);
            select(dayIso(date));
        }, options);
        panel.addEventListener('click', event => {
            const button = event.target.closest('button');
            if (!button) return;
            if (button.dataset.day) {
                if (!root.querySelector('dialog[open]') && !picker?.press(button.dataset.day)) select(button.dataset.day);
                return;
            }
            if (!button.dataset.monthStep) return;
            const date = dayDate(selected);
            date.setUTCMonth(date.getUTCMonth() + Number(button.dataset.monthStep), 1);
            if (date.getUTCFullYear() < 1 || date.getUTCFullYear() > 9999) return;
            selected = dayIso(date);
            render();
        }, options);
        language.addEventListener('change', () => render(), options);
        root.querySelector('[data-days-jump]')?.addEventListener('click', event => {
            event.preventDefault();
            jump();
        }, options);
        return {render, jump, focusDay, reset: () => picker?.reset(), show: range => { selected = firstMatchingDay(range); }};
    }

    function initializeDays(root) {
        const save = root.querySelector('[data-days-save]');
        if (!save) {
            const plan = JSON.parse(root.querySelector('[data-days-preview]').dataset.readPlan);
            daysPreview(root, plan).render();
            root.querySelectorAll('[data-days-list=ranges] li').forEach((li, index) => {
                li.id = 'calendar-rule-' + index;
                li.tabIndex = -1;
            });
            return;
        }
        if (!window.fetch || !window.HTMLDialogElement) return;
        const endpoint = sameOriginUrl(save.action);
        if (!endpoint) return;
        const options = {signal: runtime.signal};
        const status = save.querySelector('[role=status]');
        const submit = save.querySelector('button');
        const compare = save.querySelector('[data-days-compare]');
        const template = root.querySelector('[data-days-template]');
        const pendingTemplate = () => template && !template.hidden;
        const canSave = () => compare.hidden && (dirty || pendingTemplate());
        const add = kind => root.querySelector('[data-days-add="' + kind + '"]');
        const list = kind => root.querySelector('[data-days-list="' + kind + '"]');
        const editor = kind => root.querySelector('[data-days-editor="' + kind + '"]');
        const types = editor('types');
        const ranges = editor('ranges');
        const hours = types.querySelector('[data-days-hours]');
        const addHour = types.querySelector('[data-days-hour-add]');
        const inputs = types.querySelector('form').elements;
        const labels = Array.from(types.querySelectorAll('[data-days-label]'));
        const dates = ranges.querySelector('form').elements;
        const days = Array.from(ranges.querySelectorAll('[name=weekday]'));
        let plan = JSON.parse(save.elements.plan.value);
        let baseline = JSON.stringify(plan);
        let current = null;

        const calendar = daysPreview(root, plan, span => {
            if (!current && !add('ranges').disabled) open('ranges', plan.ranges.length, span);
        });
        function name(type) {
            return type ? type.labels[basque ? 'eu' : 'es'] || Object.values(type.labels)[0] : blankLabel();
        }

        function action(label, command, context) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'webadminAction webadminAction--compact';
            button.textContent = label;
            button.dataset.daysAction = command;
            if (command === 'up' || command === 'down') {
                button.title = command === 'up' ? word('Mover una posición hacia arriba', 'Eraman leku bat gora')
                    : word('Mover una posición hacia abajo', 'Eraman leku bat behera');
            }
            button.setAttribute('aria-label', label + ' ' + context);
            if (command === 'edit') button.setAttribute('aria-haspopup', 'dialog');
            return button;
        }

        function row(kind, item, index) {
            const isType = kind === 'types';
            const type = isType ? item : plan.types.find(t => t.id === item.type);
            const li = document.createElement('li');
            const icon = types.querySelector('svg').cloneNode(true);
            const buttons = document.createElement('div');
            buttons.className = 'calendarAdmin-actions';
            const title = document.createElement('strong');
            title.textContent = name(type);
            const text = document.createElement('div');
            if (isType) {
                const detail = document.createElement('small');
                detail.textContent = [dayHours(type), type.notes[basque ? 'eu' : 'es']].filter(Boolean).join(' · ');
                text.append(title, detail);
                li.append(icon, text);
            } else {
                li.id = 'calendar-rule-' + index;
                li.tabIndex = -1;
                const date = document.createElement('button');
                date.type = 'button';
                date.dataset.daysDate = index;
                date.textContent = daySpan(item);
                date.setAttribute('aria-label', word('Ver en el calendario', 'Ikusi egutegian') + ' · ' + date.textContent);
                const weekdays = document.createElement('span');
                weekdays.textContent = weekdaysText(item);
                text.append(icon, title);
                li.append(date, text, weekdays);
                const rule = word('regla ' + (index + 1), (index + 1) + '. araua') + ' · ' + date.textContent;
                const lower = word('Menos prioridad', 'Lehentasun txikiagoa');
                const higher = word('Más prioridad', 'Lehentasun handiagoa');
                if (index) buttons.append(action(lower, 'up', rule));
                if (index < plan.ranges.length - 1) buttons.append(action(higher, 'down', rule));
            }
            dayMark(icon, type);
            buttons.append(action(word('Editar', 'Editatu'), 'edit', (isType ? '' : daySpan(item) + ' · ') + name(type)));
            li.append(buttons);
            return li;
        }

        function refresh(message) {
            for (const kind of ['types', 'ranges']) {
                const button = add(kind);
                const count = plan[kind].length;
                button.hidden = false;
                button.disabled = count >= Number(button.dataset.max);
                button.title = button.disabled ? word('Máximo de ', 'Gehienez ') + count + word(' elementos', ' elementu') : '';
                root.querySelector('[data-days-empty="' + kind + '"]').hidden = Boolean(count);
                list(kind).replaceChildren(...plan[kind].map((item, index) => row(kind, item, index)));
            }
            calendar.render(plan);
            dirty = JSON.stringify(plan) !== baseline;
            submit.disabled = !canSave();
            status.toggleAttribute('data-error', !compare.hidden);
            announce(status, message || (!compare.hidden ? word('Hay una versión más reciente. Revisa los cambios.', 'Bertsio berriagoa dago. Berrikusi aldaketak.')
                : dirty ? word('Cambios sin guardar', 'Gorde gabeko aldaketak') : pendingTemplate() ? word('Plantilla pendiente de revisión', 'Txantiloia berrikusteko zain') : word('Sin cambios pendientes', 'Ez dago gorde gabeko aldaketarik')));
        }

        function appendHour(pair) {
            const block = types.querySelector('[data-days-hour]').content.firstElementChild.cloneNode(true);
            const fields = block.querySelectorAll('input');
            if (pair) [fields[0].value, fields[1].value] = pair;
            hours.append(block);
            addHour.disabled = hours.childElementCount >= Number(addHour.dataset.max);
            if (!pair) fields[0].focus();
        }

        function preview() {
            dayMark(types.querySelector('svg'), {symbol: inputs.symbol.value, color: inputs.color.value});
        }

        function snapshot() {
            return JSON.stringify(Array.from(new FormData(current.form)));
        }

        function open(kind, index, span) {
            calendar.reset();
            const dialog = editor(kind);
            const item = plan[kind][index];
            const form = dialog.querySelector('form');
            form.reset();
            clearInvalid(dialog);
            form.querySelector('[data-days-remove]').hidden = !item;
            current = {kind, index, item, dialog, form, span};
            if (kind === 'types') {
                hours.replaceChildren();
                addHour.disabled = false;
                if (item) {
                    for (const input of labels) {
                        const locale = input.dataset.daysLabel;
                        input.value = item.labels[locale] || '';
                        inputs.namedItem('notes[' + locale + ']').value = item.notes[locale] || '';
                    }
                    inputs.color.value = item.color;
                    inputs.symbol.value = item.symbol;
                    item.hours.forEach(appendHour);
                }
                preview();
            } else {
                dates.type.replaceChildren(...plan.types.map(t => new Option(name(t), t.id)), new Option(word('Sin color (excepción)', 'Kolorerik gabe (salbuespena)'), ''));
                form.querySelector('[data-range-hint]').hidden = Boolean(item);
                if (span) {
                    dates.start.value = span.start;
                    dates.end.value = span.end === span.start ? '' : span.end;
                }
                if (item) {
                    dates.type.value = item.type;
                    dates.start.value = item.start;
                    dates.end.value = item.start === item.end ? '' : item.end;
                    days.forEach(day => { day.checked = item.weekdays.includes(Number(day.value)); });
                }
            }
            current.before = snapshot();
            openDialog(dialog);
        }

        function close(discard) {
            const {kind, index, dialog, span} = current;
            if (discard && snapshot() !== current.before && !window.confirm(word('¿Descartar los cambios de esta ficha?', 'Fitxa honetako aldaketak baztertu nahi dituzu?'))) return;
            closeDialog(dialog);
            current = null;
            refresh();
            if (span) return calendar.focusDay();
            const entry = list(kind).children[index];
            (entry ? entry.querySelector('[data-days-action=edit]') : add(kind)).focus();
        }

        function clearInvalid(dialog) {
            dialog.querySelector('[role=alert]').hidden = true;
            dialog.querySelectorAll('[aria-invalid]').forEach(node => {
                node.removeAttribute('aria-invalid');
                node.removeAttribute('aria-describedby');
            });
        }

        function invalid(message, field) {
            const alert = current.form.querySelector('[role=alert]');
            alert.id = 'calendar-days-error-' + current.kind;
            if (field) {
                field.setAttribute('aria-invalid', 'true');
                field.setAttribute('aria-describedby', alert.id);
            }
            alert.hidden = false;
            announce(alert, message);
            (field || alert).focus();
        }

        function newId(label) {
            const slug = label.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '')
                .replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 56);
            const base = /^[a-z]/.test(slug) ? slug : 'dia-' + (slug || 'tipo');
            let id = base;
            for (let i = 2; plan.types.some(type => type.id === id); i++) id = base + '-' + i;
            return id;
        }

        function readType() {
            const values = {}, notes = {}, slots = [];
            for (const input of labels) {
                const locale = input.dataset.daysLabel;
                const note = inputs.namedItem('notes[' + locale + ']').value.trim();
                if (input.value.trim()) values[locale] = input.value.trim();
                if (note) notes[locale] = note;
            }
            const first = Object.values(values)[0];
            if (!first) return invalid(word('Escribe el nombre en al menos un idioma.', 'Idatzi izena gutxienez hizkuntza batean.'), labels[0]);
            for (const block of hours.children) {
                const [from, until] = block.querySelectorAll('input');
                if (from.value >= until.value) return invalid(word('La hora de fin debe ser posterior al inicio.', 'Amaiera-orduak hasiera-ordua baino geroagokoa izan behar du.'), until);
                if (slots.length && from.value < slots[slots.length - 1][1]) {
                    return invalid(word('Ordena las franjas de más temprano a más tarde, sin solaparlas.', 'Ordenatu ordu-tarteak goiztiarrenetik berantiarrenera, gainjarri gabe.'), from);
                }
                slots.push([from.value, until.value]);
            }
            return {id: current.item ? current.item.id : newId(first), labels: values,
                color: inputs.color.value.toUpperCase(), symbol: inputs.symbol.value, hours: slots, notes};
        }

        function readRange() {
            const start = dates.start.value, end = dates.end.value || start;
            if (end < start) return invalid(word('El final no puede ser anterior al inicio.', 'Amaiera ezin da hasiera baino lehenagokoa izan.'), dates.end);
            const weekdays = days.filter(day => day.checked).map(day => Number(day.value));
            if (!weekdays.length) return invalid(word('Selecciona al menos un día de la semana.', 'Hautatu asteko egun bat gutxienez.'), days[0]);
            const day = new Date(start + 'T00:00:00Z').getUTCDay() || 7;
            const span = (Date.parse(end) - Date.parse(start)) / 86400000;
            if (!weekdays.some(value => (value - day + 7) % 7 <= span)) {
                return invalid(word('Los días marcados no coinciden con las fechas elegidas.', 'Markatutako egunak ez datoz bat hautatutako datekin.'), days[day-1]);
            }
            return {start, end, weekdays, type: dates.type.value};
        }

        root.addEventListener('click', event => {
            const button = event.target.closest('button');
            if (!button || submitting) return;
            if (button.dataset.daysAdd) {
                const kind = button.dataset.daysAdd;
                open(kind, plan[kind].length);
            } else if (button.hasAttribute('data-days-date')) {
                calendar.reset();
                calendar.show(plan.ranges[Number(button.dataset.daysDate)]);
                calendar.render();
                calendar.jump();
            } else if (button.dataset.daysAction) {
                const parent = button.closest('[data-days-list]');
                const kind = parent.dataset.daysList;
                const index = Array.from(parent.children).indexOf(button.closest('li'));
                const command = button.dataset.daysAction;
                if (command === 'edit') return open(kind, index);
                const to = index + (command === 'up' ? -1 : 1);
                const items = plan[kind];
                [items[index], items[to]] = [items[to], items[index]];
                refresh();
                const moved = list(kind).children[to];
                (moved.querySelector('[data-days-action="' + command + '"]') || moved.querySelector('[data-days-action=edit]')).focus();
            } else if (button === addHour) {
                appendHour();
            } else if (button.hasAttribute('data-days-hour-remove')) {
                button.parentElement.remove();
                clearInvalid(types);
                addHour.disabled = false;
                addHour.focus();
            } else if (button.hasAttribute('data-days-cancel')) {
                close(true);
            } else if (button.hasAttribute('data-days-remove')) {
                if (current.kind === 'types' && plan.ranges.some(rule => rule.type === current.item.id)) {
                    return invalid(word('Hay fechas con este tipo. Cambia o elimina primero esas reglas.', 'Mota hau duten datak daude. Aldatu edo ezabatu arau horiek lehenik.'));
                }
                if (!window.confirm(current.kind === 'types' ? word('¿Eliminar este tipo de jornada?', 'Jardunaldi mota hau ezabatu nahi duzu?') : word('¿Eliminar esta regla de fechas?', 'Daten arau hau ezabatu nahi duzu?'))) return;
                plan[current.kind].splice(current.index, 1);
                close(false);
            }
        }, options);

        for (const dialog of [types, ranges]) {
            dialog.addEventListener('cancel', event => { event.preventDefault(); close(true); }, options);
            dialog.addEventListener('input', () => {
                clearInvalid(dialog);
                if (dialog === types) preview();
                dirty = snapshot() !== current.before || JSON.stringify(plan) !== baseline;
            }, options);
            dialog.addEventListener('submit', event => {
                event.preventDefault();
                if (current.item && snapshot() === current.before) return close(false);
                const entry = dialog === types ? readType() : readRange();
                if (!entry) return;
                plan[current.kind][current.index] = entry;
                if (dialog === ranges) calendar.show(entry);
                close(false);
            }, options);
        }

        save.addEventListener('submit', async event => {
            event.preventDefault();
            if (submitting || current || !canSave()) return;
            calendar.reset();
            const controller = new AbortController();
            requests.add(controller);
            submitting = true;
            submit.disabled = true;
            const timeout = window.setTimeout(() => controller.abort(), 30000);
            save.setAttribute('aria-busy', 'true');
            const controls = Array.from(root.querySelectorAll('button:enabled, select:enabled')).filter(n => !n.closest('dialog'));
            controls.forEach(n => { n.disabled = true; });
            status.removeAttribute('data-error');
            announce(status, word('Guardando jornadas…', 'Jardunaldiak gordetzen…'));
            try {
                const body = new URLSearchParams({csrf: save.elements.csrf.value, plan: JSON.stringify(plan)});
                const response = await fetch(endpoint.href, {method: 'POST', credentials: 'same-origin',
                    headers: {'Accept': 'application/json', 'X-LiquidStack-Calendar': 'async'},
                    body, signal: controller.signal});
                const payload = (response.headers.get('content-type') || '').includes('application/json') ? await response.json() : {};
                if (runtime.signal.aborted) return;
                if (response.status === 409) {
                    compare.hidden = false;
                    announce(status, word('Otra persona ha guardado cambios. Compara las versiones antes de recargar. Tus cambios siguen aquí.', 'Beste norbaitek aldaketak gorde ditu. Konparatu bertsioak berriro kargatu aurretik. Zure aldaketak hemen daude oraindik.'));
                    return;
                }
                if (!response.ok || payload.ok !== true) {
                    const key = Object.keys(payload.field_errors || {})[0] || '';
                    const match = /^(types|ranges)\.(\d+)/.exec(key);
                    const hint = match ? (match[1] === 'types' ? word('Tipo ', 'Mota ') : word('Regla ', 'Araua ')) + (Number(match[2]) + 1) + '. ' : '';
                    const message = response.status === 401 || response.status === 403
                        ? word('Revisa tu sesión y tus permisos. Los cambios siguen aquí.', 'Egiaztatu saioa eta baimenak. Aldaketak hemen daude oraindik.')
                        : word('No se pudo confirmar el guardado. Conservamos los cambios para que puedas reintentarlo.', 'Ezin izan da gordetzea baieztatu. Aldaketak mantendu ditugu berriro saia zaitezen.');
                    announce(status, hint + (payload.message || message));
                    return;
                }
                const saved = payload.plan;
                if (!saved || saved.scope !== plan.scope || !Number.isInteger(saved.lock_version) ||
                    saved.lock_version <= plan.lock_version || !Array.isArray(saved.types) || !Array.isArray(saved.ranges)) {
                    throw new Error('invalid_plan');
                }
                plan = saved;
                baseline = save.elements.plan.value = JSON.stringify(saved);
                if (template) template.hidden = true;
                refresh(payload.message || word('Jornadas guardadas.', 'Jardunaldiak gorde dira.'));
            } catch (error) {
                if (!runtime.signal.aborted) announce(status, error.name === 'AbortError'
                    ? word('La petición ha tardado demasiado. Conservamos los cambios para que puedas reintentarlo.', 'Eskaerak denbora gehiegi behar izan du. Aldaketak mantendu ditugu berriro saia zaitezen.')
                    : word('No se pudo confirmar el guardado. Revisa la conexión y vuelve a intentarlo.', 'Ezin izan da gordetzea baieztatu. Egiaztatu konexioa eta saiatu berriro.'));
            } finally {
                window.clearTimeout(timeout);
                requests.delete(controller);
                submitting = false;
                controls.forEach(n => { n.disabled = false; });
                submit.disabled = !canSave();
                status.toggleAttribute('data-error', Boolean(dirty || pendingTemplate()));
                save.removeAttribute('aria-busy');
                if (!runtime.signal.aborted) status.focus();
            }
        }, options);
        refresh();
        root.querySelector('[data-days-fallback]').hidden = true;
        save.hidden = false;
    }

    function initialize(root) {
        root.querySelectorAll('.calendarAdmin-thumbnail > img').forEach(function (image) {
            if (image.complete && !image.naturalWidth) image.remove();
            else image.addEventListener('error', function () { image.remove(); }, {signal: runtime.signal});
        });
        root.querySelectorAll('[data-calendar-days]').forEach(initializeDays);
        root.querySelectorAll('[aria-invalid="true"]').forEach(revealField);
        root.addEventListener('invalid', function (event) { revealField(event.target); }, {capture: true, signal: runtime.signal});
        // Capture before progressive submit handlers. Retire only the previous
        // SSR success, preserving all current errors and the in-flight status.
        root.addEventListener('submit', function (event) {
            if (event.target instanceof HTMLFormElement && event.target.method.toLowerCase() === 'post') clearSavedNotice(root);
        }, {capture: true, signal: runtime.signal});
        root.querySelectorAll('select[data-calendar-end-mode]').forEach(scheduleControls);
        var newDate = root.querySelector('.calendarAdmin-exception > form [name="occurrence_key"]');
        if (newDate) {
            var exceptionForm = newDate.closest('form');
            var duplicate = document.createElement('p');
            duplicate.setAttribute('role', 'status');
            duplicate.hidden = true;
            duplicate.textContent = word('Ya existe una excepción para esa fecha. Puedes editarla en la lista anterior.', 'Data horretarako salbuespen bat dago jada. Aurreko zerrendan edita dezakezu.');
            newDate.closest('.calendarAdmin-field').append(duplicate);
            function existingRow() {
                if (!newDate.value) return null;
                return Array.from(root.querySelectorAll('.calendarAdmin-exception details [name="occurrence_key"]'))
                    .find(function (date) { return date.value === newDate.value; });
            }
            newDate.addEventListener('input', function () { duplicate.hidden = !existingRow(); }, {signal: runtime.signal});
            exceptionForm.addEventListener('submit', function (event) {
                var match = existingRow();
                if (!match) return;
                event.preventDefault();
                var row = match.closest('details');
                row.open = true;
                row.querySelector('summary').focus();
                duplicate.hidden = false;
            }, {signal: runtime.signal});
            runtime.signal.addEventListener('abort', function () { duplicate.remove(); }, {once: true});
        }
        var eventForm = root.querySelector('form[data-calendar-event-form]');
        if (eventForm) {
            initializeCategoryChoices(eventForm);
            var lockVersion = eventForm.elements.namedItem('lock_version');
            if (lockVersion && lockVersion.value === '0') {
                eventForm.querySelectorAll('input[name$="[title]"]').forEach(function (title) {
                    var slug = eventForm.elements.namedItem(title.name.replace(/\[title\]$/, '[slug]'));
                    if (!slug) return;
                    slug.addEventListener('input', function () { slug.dataset.calendarSuggested = 'false'; }, {signal: runtime.signal});
                    title.addEventListener('input', function () {
                        if (slug.value !== '' && slug.dataset.calendarSuggested !== 'true') return;
                        slug.value = title.value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()
                            .replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 180).replace(/-+$/g, '');
                        slug.dataset.calendarSuggested = 'true';
                    }, {signal: runtime.signal});
                });
            }
            var frequency = eventForm.elements.namedItem('recurrence[frequency]');
            var until = eventForm.elements.namedItem('recurrence[until]');
            var count = eventForm.elements.namedItem('recurrence[count]');
            var interval = eventForm.elements.namedItem('recurrence[interval]');
            var starts = eventForm.elements.namedItem('starts_local');
            function recurrenceVisibility() {
                if (!frequency) return;
                var active = frequency.value !== 'none';
                var weekly = frequency.value === 'weekly';
                var options = eventForm.querySelector('[data-calendar-recurrence-options]');
                var weekdays = eventForm.querySelector('[data-calendar-weekdays]');
                if (options) {
                    options.hidden = !active;
                    options.querySelectorAll('input').forEach(function (field) {
                        field.disabled = !active || (field.type === 'checkbox' && !weekly);
                    });
                }
                if (weekdays) weekdays.hidden = !weekly;
                if (until && count) {
                    until.setCustomValidity(!active ? '' : until.value && count.value
                        ? word('Elige una fecha límite o un número de repeticiones. Deja el otro campo vacío.', 'Aukeratu amaiera-data edo errepikapen kopurua. Utzi beste eremua hutsik.')
                        : until.value && starts && until.value < starts.value.slice(0, 10)
                            ? word('La fecha límite no puede ser anterior al inicio.', 'Amaiera-data ezin da hasiera baino lehenagokoa izan.') : '');
                }
                var unit = {daily:word('días', 'egunetan'),weekly:word('semanas', 'asteetan'),monthly:word('meses', 'hilabeteetan'),yearly:word('años', 'urteetan')}[frequency.value];
                if (unit && interval && interval.labels.length) interval.labels[0].textContent = word('Intervalo en ', 'Tartea ') + unit;
                var summary = eventForm.querySelector('.calendarAdmin-recurrencePanel summary small');
                announce(summary, active ? word('Frecuencia ', 'Maiztasuna · ') + frequency.selectedOptions[0].textContent.toLowerCase()
                    : word('Evento puntual. Abre esta opción si se repite.', 'Ekitaldi bakarra. Ireki aukera hau errepikatzen bada.'));
            }
            if (frequency) frequency.addEventListener('change', recurrenceVisibility, {signal:runtime.signal});
            [until, count, starts].forEach(function (field) {
                if (field) field.addEventListener('input', recurrenceVisibility, {signal: runtime.signal});
            });
            recurrenceVisibility();

            var panels = Array.from(eventForm.querySelectorAll('[data-calendar-locale-panel]'));
            function contentSummary() {
                var hasTitle = panels.some(function (panel) {
                    return panel.querySelector('input[name$="[title]"]').value.trim() !== '';
                });
                panels.forEach(function (panel, index) {
                    var title = panel.querySelector('input[name$="[title]"]');
                    var hasCopy = panel.querySelector('textarea').value.trim() ||
                        panel.querySelector('input[name$="[slug]"]').value.trim();
                    var empty = !title.value.trim();
                    title.setCustomValidity(empty && (hasCopy || (!hasTitle && index === 0))
                        ? word('Escribe un título para este idioma o deja la traducción en blanco. Hace falta un título en al menos un idioma.', 'Idatzi izenburua hizkuntza honetan edo utzi itzulpena hutsik. Gutxienez hizkuntza batean behar da izenburua.') : '');
                    announce(panel.querySelector('summary small'), !empty ? title.value.trim()
                        : hasCopy ? word('Falta el título', 'Izenburua falta da') : word('Sin contenido todavía', 'Oraindik edukirik gabe'));
                });
            }
            panels.forEach(function (panel) { panel.addEventListener('input', contentSummary, {signal:runtime.signal}); });
            contentSummary();
            var clearCover = eventForm.querySelector('[data-calendar-media-clear]');
            var cover = eventForm.elements.namedItem('featured_media_id');
            var emptyCover = eventForm.querySelector('[data-calendar-media-empty]');
            var openCover = eventForm.querySelector('[data-calendar-media-open]');
            function updateCoverAction() {
                if (!cover) return;
                if (clearCover) clearCover.hidden = !cover.value;
                if (emptyCover) emptyCover.hidden = !!cover.value;
                if (openCover) openCover.textContent = cover.value
                    ? word('Cambiar imagen', 'Irudia aldatu')
                    : word('Elegir imagen de la biblioteca', 'Liburutegiko irudia aukeratu');
            }
            if (cover) cover.addEventListener('change', updateCoverAction, {signal:runtime.signal});
            updateCoverAction();

            var timezone = eventForm.elements.namedItem('timezone');
            if (timezone && timezone.value === '') {
                try {
                    var proposed = Intl.DateTimeFormat().resolvedOptions().timeZone;
                    if (typeof proposed === 'string' && proposed.length < 100) {
                        if (timezone instanceof HTMLSelectElement && !Array.from(timezone.options).some(function (option) { return option.value === proposed; })) {
                            timezone.add(new Option(proposed, proposed));
                        }
                        timezone.value = proposed;
                    }
                } catch (_) { /* The server keeps its explicit UTC fallback. */ }
            }
            var dirtyLabel = eventForm.querySelector('[data-calendar-dirty-status]');
            var cleanLabel = dirtyLabel ? dirtyLabel.textContent : '';
            function eventValues() {
                // Compare the values that would actually be submitted, including
                // repeated categories and the canonical end date of all-day events.
                return JSON.stringify(Array.from(new FormData(eventForm).entries()).filter(function (pair) {
                    return pair[0] !== 'csrf';
                }));
            }
            var initialValues = window.FormData ? eventValues() : null;
            function markDirty() {
                dirty = initialValues === null || eventValues() !== initialValues;
                announce(dirtyLabel, dirty ? word('Cambios sin guardar', 'Gorde gabeko aldaketak') : cleanLabel);
            }
            eventForm.addEventListener('input', markDirty, {signal: runtime.signal});
            eventForm.addEventListener('change', markDirty, {signal: runtime.signal});
            eventForm.addEventListener('submit', async function (event) {
                if (submitting) { event.preventDefault(); return; }
                if (!eventForm.checkValidity()) return;
                if (!window.fetch || !window.FormData || !window.URLSearchParams) {
                    submitting = true; dirty = false; allowNavigation = true;
                    return;
                }
                event.preventDefault();
                var endpoint = sameOriginUrl(eventForm.action);
                if (!endpoint) return;
                submitting = true;
                eventForm.setAttribute('aria-busy', 'true');
                var status = eventForm.querySelector('[data-calendar-event-status]');
                if (!status) {
                    status = document.createElement('p');
                    status.id = eventForm.id + '-status';
                    status.dataset.calendarEventStatus = '';
                    status.setAttribute('aria-live', 'polite');
                    status.tabIndex = -1;
                    eventForm.prepend(status);
                }
                status.setAttribute('role', 'status');
                announce(status, word('Guardando evento…', 'Ekitaldia gordetzen…'));
                announce(eventForm.querySelector('[data-calendar-dirty-status]'), word('Guardando evento…', 'Ekitaldia gordetzen…'));
                eventForm.querySelectorAll('[aria-invalid="true"]').forEach(function (input) { input.removeAttribute('aria-invalid'); });
                var data = new FormData(eventForm);
                var editor = eventForm.querySelector(':scope > fieldset');
                if (editor) editor.inert = true;
                if (event.submitter && event.submitter.name) data.append(event.submitter.name, event.submitter.value);
                var buttons = Array.from(eventForm.querySelectorAll('button[type="submit"], input[type="submit"]'));
                var wasDisabled = buttons.map(function (button) { return button.disabled; });
                buttons.forEach(function (button) { button.disabled = true; });
                var controller = new AbortController();
                requests.add(controller);
                var timeout = window.setTimeout(function () { controller.abort(); }, 45000);
                try {
                    var response = await fetch(endpoint.href, {
                        method: 'POST', credentials: 'same-origin',
                        headers: {'Accept': 'application/json', 'X-LiquidStack-Calendar': 'async'},
                        body: new URLSearchParams(data), signal: controller.signal
                    });
                    if (editor) editor.inert = false;
                    if (response.status === 401 || response.status === 403 || response.redirected) {
                        status.setAttribute('role', 'alert');
                        announce(status, word('Revisa tu sesión y permisos. Conservamos los datos en esta pestaña; no se ha confirmado el guardado.', 'Egiaztatu saioa eta baimenak. Datuak fitxa honetan mantendu ditugu. Ezin izan da gordetzea baieztatu.'));
                        status.focus(); return;
                    }
                    if ((response.headers.get('content-type') || '').indexOf('application/json') === -1) throw new Error('unexpected_response');
                    var payload = await response.json();
                    if (!response.ok || payload.ok !== true) {
                        status.setAttribute('role', 'alert');
                        announce(status, typeof payload.message === 'string' ? payload.message : word('No se pudo guardar. Conservamos los datos; revisa los campos.', 'Ezin izan da gorde. Datuak mantendu ditugu. Berrikusi eremuak.'));
                        markFieldErrors(eventForm, payload.field_errors, status);
                        var invalid = eventForm.querySelector('[aria-invalid="true"]:not([hidden]):not([type=hidden])');
                        (invalid || status).focus();
                        return;
                    }
                    var redirect = sameOriginUrl(payload.redirect_url);
                    var expected = endpoint.pathname.replace(/\/events\/save$/, '/events/edit');
                    if (!redirect || redirect.pathname !== expected) throw new Error('invalid_redirect');
                    dirty = false; allowNavigation = true;
                    location.assign(redirect.href);
                } catch (error) {
                    status.setAttribute('role', 'alert');
                    announce(status, error.name === 'AbortError'
                        ? word('El guardado ha tardado demasiado. Conservamos los datos; puedes reintentar.', 'Denbora gehiegi behar izan da gordetzeko. Datuak mantendu ditugu. Saiatu berriro.')
                        : word('No se pudo confirmar el guardado. Conservamos los datos; revisa la conexión y reintenta.', 'Ezin izan da gordetzea baieztatu. Datuak mantendu ditugu. Egiaztatu konexioa eta saiatu berriro.'));
                    status.focus();
                } finally {
                    window.clearTimeout(timeout);
                    requests.delete(controller);
                    if (editor) editor.inert = false;
                    submitting = false;
                    if (!allowNavigation) markDirty();
                    eventForm.removeAttribute('aria-busy');
                    buttons.forEach(function (button, index) { button.disabled = wasDisabled[index]; });
                }
            }, {signal: runtime.signal});
        }

        root.addEventListener('click', function (event) {
            var target = event.target instanceof Element ? event.target : null;
            var opener = target && target.closest('[data-calendar-directory-open]');
            if (opener) {
                var kind = opener.getAttribute('data-calendar-directory-open');
                if (['categories', 'organizers', 'venues'].indexOf(kind) === -1) return;
                var dialog = root.querySelector('[data-calendar-directory-dialog="' + kind + '"]');
                if (dialog) { event.preventDefault(); openDialog(dialog); }
            }
            var closer = target && target.closest('[data-calendar-dialog-close], [data-calendar-directory-close]');
            if (closer) {
                event.preventDefault();
                var closingDialog = closer.closest('dialog');
                if (!closingDialog || !closingDialog.querySelector('form[aria-busy="true"]')) closeDialog(closingDialog);
            }
            if (target && target.closest('[data-calendar-media-open]') && eventForm) {
                var picker = document.querySelector('[data-webadmin-media-picker-owner="' + eventForm.id + '"]');
                if (picker) { event.preventDefault(); openDialog(picker); }
            }
            if (target && target.closest('[data-calendar-media-clear]') && eventForm) {
                event.preventDefault();
                var mediaField = eventForm.elements.namedItem('featured_media_id');
                if (mediaField) {
                    mediaField.value = '';
                    mediaField.dispatchEvent(new Event('change', {bubbles: true}));
                }
                var currentPreview = eventForm.querySelector('[data-calendar-media-preview]');
                if (currentPreview) {
                    if (currentPreview instanceof HTMLImageElement) currentPreview.removeAttribute('src');
                    else currentPreview.replaceChildren();
                    currentPreview.hidden = true;
                }
            }
        }, {signal: runtime.signal});

        root.querySelectorAll('form[data-calendar-directory-form]').forEach(function (form) {
            var activeRequest = null;
            var owningDialog = form.closest('dialog');
            if (owningDialog) owningDialog.addEventListener('cancel', function (event) {
                if (activeRequest) {
                    event.preventDefault();
                    announce(form.querySelector('[data-calendar-directory-status]'), word('Estamos guardando. Espera a la confirmación.', 'Gordetzen ari gara. Itxaron berrespena jaso arte.'));
                }
            }, {signal: runtime.signal});
            form.addEventListener('submit', async function (event) {
                if (!eventForm || !window.fetch || !window.FormData) return;
                event.preventDefault();
                if (activeRequest || !form.reportValidity()) return;
                var endpoint = sameOriginUrl(form.action);
                var status = form.querySelector('[data-calendar-directory-status]');
                if (!endpoint) { announce(status, word('No se puede guardar desde esta dirección.', 'Ezin da helbide honetatik gorde.')); return; }
                var controller = new AbortController();
                activeRequest = controller;
                requests.add(controller);
                var timeout = window.setTimeout(function () { controller.abort(); }, 30000);
                var buttons = Array.from(form.querySelectorAll('button[type="submit"], input[type="submit"]'));
                var wasDisabled = buttons.map(function (button) { return button.disabled; });
                buttons.forEach(function (button) { button.disabled = true; });
                form.setAttribute('aria-busy', 'true');
                announce(status, word('Guardando…', 'Gordetzen…'));
                form.querySelectorAll('[aria-invalid="true"]').forEach(function (node) { node.removeAttribute('aria-invalid'); });
                try {
                    var response = await fetch(endpoint.href, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {'Accept': 'application/json', 'X-LiquidStack-Calendar': 'async'},
                        body: new URLSearchParams(new FormData(form)),
                        signal: controller.signal
                    });
                    var contentType = response.headers.get('content-type') || '';
                    if (contentType.indexOf('application/json') === -1) throw new Error('unexpected_response');
                    var payload = await response.json();
                    if (!response.ok || payload.ok !== true) {
                        announce(status, typeof payload.message === 'string' ? payload.message : word('No se ha podido guardar. Revisa los datos.', 'Ezin izan da gorde. Berrikusi datuak.'));
                        markFieldErrors(form, payload.field_errors, status);
                        var invalid = form.querySelector('[aria-invalid="true"]');
                        if (invalid) invalid.focus();
                        return;
                    }
                    var kind = payload.kind;
                    var item = payload.directory;
                    if (['categories', 'organizers', 'venues'].indexOf(kind) === -1 || !item ||
                        !/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/.test(item.public_id || '') ||
                        typeof item.name !== 'string' || item.name.length > 255) throw new Error('invalid_directory');
                    setDirectorySelection(eventForm, kind, item);
                    announce(status, word('Guardado y seleccionado.', 'Gorde eta hautatu da.'));
                    closeDialog(form.closest('dialog'));
                    // Confirmed directory values stay selected on the event. The
                    // next opening creates another directory, rather than editing
                    // the just-created organizer with the previous create key.
                    if (form.getAttribute('data-calendar-directory-mode') === 'edit') {
                        var editedVersion = form.elements.namedItem('lock_version');
                        if (editedVersion && Number.isInteger(item.lock_version) && item.lock_version > 0) {
                            editedVersion.value = String(item.lock_version);
                            editedVersion.defaultValue = editedVersion.value;
                        }
                    } else if (window.crypto && typeof window.crypto.randomUUID === 'function') {
                        form.reset();
                        var publicId = form.elements.namedItem('public_id');
                        var version = form.elements.namedItem('lock_version');
                        if (publicId) {
                            publicId.value = window.crypto.randomUUID();
                            publicId.defaultValue = publicId.value;
                        }
                        if (version) { version.value = '0'; version.defaultValue = '0'; }
                    }
                } catch (error) {
                    announce(status, error.name === 'AbortError'
                        ? word('La petición ha tardado demasiado. Conservamos los datos; puedes reintentar.', 'Eskaerak denbora gehiegi behar izan du. Datuak mantendu ditugu. Saiatu berriro.')
                        : word('No se pudo confirmar el guardado. Conservamos los datos; revisa la conexión y reintenta.', 'Ezin izan da gordetzea baieztatu. Datuak mantendu ditugu. Egiaztatu konexioa eta saiatu berriro.'));
                } finally {
                    window.clearTimeout(timeout);
                    requests.delete(controller);
                    activeRequest = null;
                    buttons.forEach(function (button, index) { button.disabled = wasDisabled[index]; });
                    form.removeAttribute('aria-busy');
                }
            }, {signal: runtime.signal});
        });
    }

    document.addEventListener('liquidstack:webadmin-media-picker:selected', function (event) {
        var dialog = event.target instanceof Element ? event.target.closest('[data-webadmin-media-picker]') : null;
        if (!dialog) return;
        var form = document.getElementById(dialog.getAttribute('data-webadmin-media-picker-owner'));
        if (!form || !form.matches('[data-calendar-event-form]')) return;
        var detail = event.detail;
        var field = form.elements.namedItem('featured_media_id');
        if (!field || !detail || !/^[0-9a-f-]{36}$/.test(detail.public_id || '')) {
            event.preventDefault(); return;
        }
        field.value = detail.public_id;
        field.dispatchEvent(new Event('change', {bubbles: true}));
        var preview = form.querySelector('[data-calendar-media-preview]');
        var imageUrl = detail.thumbnail_url && sameOriginUrl(detail.thumbnail_url);
        if (preview instanceof HTMLImageElement) {
            if (imageUrl) preview.src = imageUrl.href;
            else preview.removeAttribute('src');
            preview.hidden = !imageUrl;
        } else if (preview) {
            var message = document.createElement('p');
            message.textContent = imageUrl ? word('Imagen seleccionada', 'Hautatutako irudia')
                : word('Imagen seleccionada. Vista previa no disponible.', 'Irudia hautatu da. Aurrebista ez dago erabilgarri.');
            preview.replaceChildren(message);
            if (imageUrl) {
                var image = document.createElement('img');
                image.src = imageUrl.href;
                image.alt = '';
                preview.prepend(image);
            }
            preview.hidden = false;
        }
    }, {signal: runtime.signal});

    window.addEventListener('beforeunload', function (event) {
        if (allowNavigation || (!dirty && !submitting)) return;
        event.preventDefault();
        event.returnValue = '';
    }, {signal: runtime.signal});
    window.addEventListener('pageshow', function () {
        submitting = false;
        allowNavigation = false;
        roots.forEach(function (root) {
            root.querySelectorAll('form[data-calendar-event-form]').forEach(function (form) { form.removeAttribute('aria-busy'); });
        });
    }, {signal: runtime.signal});
    roots.forEach(initialize);
    window.__liquidStackCalendarAdmin = {
        destroy: function () {
            runtime.abort();
            requests.forEach(function (request) { request.abort(); });
            requests.clear();
            roots.forEach(function (root) {
                root.querySelectorAll('select[data-calendar-category-select]').forEach(function (select) {
                    var choices = select.parentElement.querySelector('[data-calendar-category-choices]');
                    if (choices) choices.remove();
                    select.hidden = false;
                });
            });
        }
    };
}());
