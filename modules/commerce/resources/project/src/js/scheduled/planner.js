import {availabilityLevel} from './availability.js';
import {courseOptions, optionErrors} from './courseOptions.js';

// The same host is updated by socket invalidations. Keep filters, focus and unsaved edits alive.
const instances = new WeakMap();
let sequence = 0;
const days = ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'];
const states = { draft: 'Borrador', open: 'Abierto', standby: 'En espera', closed: 'Cerrado' };
const money = new Intl.NumberFormat('es-ES', { style: 'currency', currency: 'EUR' });
const shortDate = new Intl.DateTimeFormat('es-ES', { day: 'numeric', month: 'short', timeZone: 'UTC' });
const local = value => String(value ?? '').toLocaleLowerCase('es').normalize('NFD').replace(/\p{M}/gu, '');
const date = value => shortDate.format(new Date(value + 'T12:00:00Z'));
const tally = g => Number(g.paid) + Number(g.held) + Number(g.offered) + Number(g.retained ?? 0);
const committedLabel = used => used + (used === 1 ? ' plaza comprometida' : ' plazas comprometidas');
const groupName = g => [g.title, g.label, g.room || g.venue].filter(Boolean).join(' · ');
// Keep the schedule name, but never silently propose a second group with the same label.
function nextGroupLabel(source, groups) {
    const siblings = groups.filter(g => g.product_id === source.product_id);
    const taken = new Set(siblings.map(g => local(g.label.trim())));
    const prefix = source.label.trim().replace(/(?:\s*·\s*|^)grupo\s+(?:\d+|[a-z])$/i, '').slice(0, 75).trim();
    let number = 2;
    let suggestion;
    do {
        suggestion = (prefix ? prefix + ' · ' : '') + 'Grupo ' + number++;
    } while (taken.has(local(suggestion)));
    return suggestion;
}
const slotLabel = g => g.slots.map(slot => days[slot.day - 1].slice(0, 3) + ' ' + slot.from + '–' + slot.to).join(', ');
// The native number field enforces a 0.01 step and can also return exponent notation.
const cents = value => Math.round(Number(value) * 100);
const displayPrice = value => value == null ? '' : (Number(value) / 100).toFixed(2);
const status = g => {
    if (g.state !== 'open') return states[g.state];
    if (!g.active) return Number(g.opens) > Date.now() / 1000 ? 'Programado' : 'Plazo cerrado';
    if (availabilityLevel(g) === 'low') return Number(g.free) === 1 ? 'Última plaza' : 'Últimas plazas';
    return Number(g.free) ? 'Abierto' : 'Completo';
};

function node(tag, attrs, ...items) {
    const el = document.createElement(tag);
    for (const [key, value] of Object.entries(attrs)) {
        if (value === undefined || value === null || value === false) continue;
        el.setAttribute(key, value === true ? '' : String(value));
    }
    el.append(...items.flat().filter(value => value != null && value !== false));
    return el;
}
const block = (name, ...items) => node('div', { class: 'scp-' + name }, ...items);
const note = text => node('small', {}, text);
const label = (title, field, wide = false) => node('label', { class: wide ? 'scp-wide' : '' }, node('span', {}, title), field);
const input = (name, value, options = {}) => node('input', { type: 'text', name, value, required: true, ...options });
const button = (text, fn, attrs = {}) => {
    const el = node('button', { type: 'button', ...attrs }, text);
    if (fn) el.addEventListener('click', fn);
    return el;
};
function options(field, list, selected = field.value) {
    if (field.options.length !== list.length
        || list.some(([id, title], index) => field.options[index].value !== String(id) || field.options[index].text !== title)) {
        field.replaceChildren(...list.map(([id, title]) => new Option(title, id)));
    }
    field.value = list.some(([id]) => String(id) === String(selected)) ? String(selected) : (list[0]?.[0] ?? '');
    return field;
}
const select = (name, list = [], selected = '') => options(node('select', { name }), list, selected);

const unique = values => [...new Set(values.filter(Boolean))].sort((a, b) => a.localeCompare(b, 'es', { numeric: true }));
const choices = values => unique(values).map(value => [value, value]);
// A class recurs on local calendar dates. UTC arithmetic here only advances
// the calendar, never the class times, including the weeks that change clocks.
function periodDays(period, value) {
    if (!value) return null;
    const cursor = new Date(value + (period === 'month' ? '-01' : '') + 'T12:00:00Z');
    const byDay = days.map(() => []);
    if (!Number.isFinite(+cursor)) return byDay;
    if (period === 'week') cursor.setUTCDate(cursor.getUTCDate() - ((cursor.getUTCDay() + 6) % 7));
    const count = period === 'week' ? 7 : period === 'month' ? 31 : 1;
    const month = cursor.getUTCMonth();
    for (let n = 0; n < count && (period !== 'month' || cursor.getUTCMonth() === month); n++) {
        byDay[(cursor.getUTCDay() + 6) % 7].push(cursor.toISOString().slice(0, 10));
        cursor.setUTCDate(cursor.getUTCDate() + 1);
    }
    return byDay;
}
function formatError(error) {
    const messages = new Map([
        ...optionErrors,
        ['field', 'Revisa los nombres y los datos obligatorios.'],
        ['slots', 'Revisa los horarios. Cada día debe existir dentro de las fechas del curso.'],
        ['overlap', 'Hay clases que se solapan en un mismo día.'],
        ['dates', 'Revisa la duración del curso y los plazos de inscripción.'],
        ['number', 'Revisa las plazas y los importes del grupo.'],
        ['date', 'Revisa las fechas y los horarios.'],
        ['mail_disabled', 'Activa el envío de avisos antes de proponer un traslado.'],
        ['messages_pending', 'El traslado se creó, pero faltan avisos. Revisa las inscripciones y contacta con las personas pendientes.'],
        ['product', 'El curso no está disponible. Revisa su ficha en Comercio.'],
        ['occupied', 'Hay plazas comprometidas. Puedes cerrar las inscripciones sin eliminar el grupo.'],
        ['not_removable', 'Solo puedes eliminar borradores sin reservas, traslados ni grupos vinculados.'],
        ['admin', 'La sesión ya no tiene permiso para realizar esta acción.'],
        ['capacity', 'La capacidad disponible ya no es suficiente. Revisa las plazas.'],
        ['target', 'El grupo de destino ya no está disponible.'],
        ['predecessor', 'Ese grupo ya tiene una continuación o no pertenece al mismo curso.'],
        ['busy', 'Hay reservas, inscripciones duplicadas o traslados en curso. Revisa las plazas.'],
        ['changed', 'El grupo ha cambiado. Cierra y vuelve a abrir el editor para ver su última versión.'],
        ['move_required', 'Hay plazas comprometidas. Para cambiar el horario o la sede, propón un traslado.']
    ]);
    return messages.get(error?.message) || error?.message || 'No se ha podido completar la operación. Revisa la conexión.';
}

class Planner {
    constructor(el) {
        this.el = el;
        this.prefix = 'scp-' + (++sequence) + '-';
        this.el.classList.add('sc-planner');
        this.search = input('filter', '', { type: 'search', placeholder: 'Curso, grupo, sala…', required: false });
        this.course = select('course');
        this.channel = select('channel');
        this.type = select('course_type');
        this.category = select('category');
        this.location = select('location');
        this.room = select('location_room');
        this.weekday = select('weekday', [['', 'Todos'], ...days.map((day, i) => [i+1, day])]);
        this.period = select('period', [['week', 'Semana'], ['day', 'Día'], ['month', 'Mes']]);
        this.week = input('week', '', { type: 'date', required: false, max: '9999-12-31' });
        this.month = input('month', '', { type: 'month', required: false, placeholder: 'AAAA-MM', max: '9999-12' });
        this.dateField = label('Semana de', this.week);
        this.monthField = label('Mes de clase', this.month);
        this.monthField.hidden = true;
        this.filters = [this.search, this.course, this.channel, this.type, this.category, this.location, this.room,
            this.weekday, this.week, this.month];
        this.reset = button('Limpiar', () => this.clear());
        const fields = block('fields', label('Curso', this.course), label('Programa', this.channel),
            label('Tipología', this.type), label('Categoría', this.category), label('Instalación', this.location), label('Sala', this.room),
            label('Día de la semana', this.weekday), label('Periodo', this.period), this.dateField, this.monthField, this.reset);
        fields.id = this.prefix + 'fields';
        this.toggle = button('Filtros', () => {
            const expanded = this.toggle.getAttribute('aria-expanded') === 'true';
            this.toggle.setAttribute('aria-expanded', String(!expanded));
        }, { class: 'scp-filter-toggle', 'aria-controls': fields.id, 'aria-expanded': 'false' });
        this.add = button('Nuevo curso', () => this.edit(), { class: 'scp-main' });
        this.manager = courseOptions(this, { node, block, note, input, select, options, label, button, local, unique });
        this.alert = node('p', { role: 'status', class: 'scp-notice' });
        this.stats = block('stats');
        this.head = node('tr', {});
        this.body = node('tbody', {});
        this.empty = block('empty');
        this.caption = node('caption', {});
        this.heading = node('h2', {});
        this.scroller = node('div', { class: 'scp-scroll', tabindex: '0', role: 'region', 'aria-label': 'Horarios y ocupación' },
            node('table', {}, this.caption, node('thead', {}, this.head), this.body));
        this.dialog = node('dialog', { class: 'scp-dialog' });
        this.el.replaceChildren(
            block('top', block('heading', this.heading, note('Horarios, plazas y periodos de inscripción')),
                block('tools', this.manager.toggle, this.add)),
            this.manager.panel,
            this.stats,
            block('filters', label('Buscar', this.search), this.toggle, fields),
            this.alert, this.scroller, this.empty, this.dialog
        );
        this.location.addEventListener('change', () => this.updateRooms());
        this.period.addEventListener('change', () => {
            if (this.period.value === 'month') {
                this.month.value = this.week.value.slice(0, 7);
                this.week.value = '';
            } else if (this.month.value) {
                this.week.value = '';
                this.month.value = '';
            }
            this.updatePeriod();
            this.table();
        });
        this.filters.forEach(field => field.addEventListener(field === this.search ? 'input' : 'change', () => this.table()));
        this.dialog.addEventListener('cancel', event => { event.preventDefault(); this.dismiss(); });
        this.dialog.addEventListener('close', () => {
            this.dialog.replaceChildren();
            if (this.session?.returnFocus) this.anchor = this.session.returnFocus();
            this.session = null;
            (this.anchor?.isConnected && this.canPublish ? this.anchor : this.canPublish ? this.add : this.search)
                .focus({ preventScroll: true });
        });
    }

    clear() {
        this.filters.forEach(field => { field.value = ''; });
        this.period.value = 'week';
        this.updatePeriod();
        this.updateRooms();
        this.table();
        this.search.focus();
    }

    updatePeriod() {
        this.dateField.hidden = this.period.value === 'month';
        this.monthField.hidden = !this.dateField.hidden;
        this.dateField.firstElementChild.textContent = this.period.value === 'day' ? 'Fecha de clase' : 'Semana de';
    }

    updateRooms() {
        options(this.room, [['', 'Todas'], ...choices(this.manager.labels('room', this.location.value || null))]);
        this.room.disabled = this.room.options.length === 1;
    }

    update({ groups, api, refresh, channels, options: catalogs, canPublish = true, mailEnabled, stripeTest }) {
        this.groups = groups;
        this.catalogs = catalogs;
        this.api = api;
        this.refresh = refresh;
        this.channels = channels;
        this.canPublish = canPublish === true;
        this.stripeTest = stripeTest === true;
        this.mailEnabled = !this.stripeTest && mailEnabled === true;
        this.add.hidden = !this.canPublish;
        this.manager.update();
        this.el.querySelector('.scp-heading small').textContent = this.canPublish
            ? 'Horarios, plazas y periodos de inscripción'
            : 'Solo lectura. Se requiere permiso de publicación para gestionar los grupos.';
        const courses = [...new Map(groups.map(g => [g.product_id, g.title]))].sort((a,b) => a[1].localeCompare(b[1], 'es'));
        options(this.course, [['', 'Todos'], ...courses]);
        options(this.channel, [['', 'Todos'], ...Object.entries(channels)]);
        options(this.type, [['', 'Todas'], ...choices(this.manager.labels('course_type'))]);
        options(this.category, [['', 'Todas'], ...choices(this.manager.labels('category'))]);
        options(this.location, [['', 'Todas'], ...choices(this.manager.labels('venue'))]);
        this.updateRooms();
        this.table();
        if (this.session && !this.session.busy) {
            const { source, real, copy, merge, warning } = this.session;
            const current = source && groups.find(g => Number(g.id) === Number(source.id));
            if (!this.canPublish) {
                warning.textContent = 'Ya no tienes permiso para modificar los grupos.';
                this.session.submit.disabled = true;
            } else if (this.session.optionsRevision && this.session.optionsRevision !== catalogs?.revision) {
                warning.textContent = formatError(new Error('options_changed'));
                this.session.submit.disabled = true;
            } else if (merge && !this.mailEnabled) {
                warning.textContent = 'Los avisos por correo se han desactivado. Cierra la propuesta antes de continuar.';
                this.session.submit.disabled = true;
            } else if ((real || copy) && (!current || Number(current.version) !== Number(source.version))) {
                warning.textContent = 'Este grupo acaba de cambiar. Conservamos tu edición, pero debes volver a abrirlo antes de guardar.';
                this.session.submit.disabled = true;
            } else if (merge && (!current || current.merge_revision !== source.merge_revision || Number(current.paid) !== Number(source.paid)
                || Number(current.version) !== Number(source.version) || Number(current.held) || Number(current.offered)
                || !this.session.destinationValid())) {
                warning.textContent = 'Han cambiado los grupos o las inscripciones. Vuelve a abrir la propuesta para revisar los datos.';
                this.session.submit.disabled = true;
            } else if (this.session.capacity) {
                const used = tally(current);
                this.session.capacity.min = String(Math.max(1, used));
                const message = used === tally(source) ? '' : 'La ocupación ha cambiado. Ahora hay ' + committedLabel(used) + '.';
                if (this.session.occupancy.textContent !== message) this.session.occupancy.textContent = message;
            }
        }
    }

    table() {
        const previous = document.activeElement;
        const key = this.body.contains(previous) ? previous.getAttribute('data-row-action') : null;
        const period = this.period.value;
        const dates = periodDays(period, period === 'month' ? this.month.value : this.week.value);
        this.heading.textContent = dates && period === 'day' ? 'Plan diario'
            : dates && period === 'month' ? 'Plan mensual' : 'Plan semanal';
        this.caption.textContent = this.heading.textContent + ' de los grupos';
        const columns = days.map((_, idx) => idx).filter(idx =>
            (!this.weekday.value || Number(this.weekday.value) === idx + 1) && (!dates || dates[idx].length));
        const query = local(this.search.value.trim());
        const visible = [];
        for (const g of this.groups) {
            if ((query && !local([groupName(g), g.title_alt, g.teacher, g.venue, g.course_type, g.category].join(' ')).includes(query))
                || (this.course.value && this.course.value !== g.product_id)
                || (this.channel.value && this.channel.value !== g.channel)
                || (this.type.value && this.type.value !== g.course_type)
                || (this.category.value && this.category.value !== g.category)
                || (this.location.value && this.location.value !== g.venue)
                || (this.room.value && this.room.value !== g.room)) continue;
            const cells = columns.map(idx => {
                const matches = dates?.[idx].filter(d => d >= g.starts && d <= g.ends);
                const slots = matches?.length === 0 ? [] : g.slots.filter(slot => Number(slot.day) === idx + 1);
                return { idx, slots, matches };
            });
            // Count each group once, regardless of how often the class meets.
            if (cells.some(cell => cell.slots.length)) visible.push({ group: g, cells });
        }
        const sum = name => visible.reduce((n, {group}) => n + Number(group[name]), 0);
        const counters = [
            ['Grupos', visible.length],
            ['Inscripciones', sum('paid')],
            ['En pago', sum('held')],
            ['Traslados pendientes', sum('offered')],
            ['Plazas disponibles', visible.reduce((n, {group}) => n + (group.active ? Number(group.free) : 0), 0)]
        ];
        this.stats.replaceChildren(...counters.map(([text, count]) => block('metric', note(text), node('strong', {}, count))));
        this.head.replaceChildren(node('th', { scope: 'col' }, 'Curso y grupo'),
            ...columns.map(i => node('th', { scope: 'col' }, days[i], dates && period !== 'month' && note(date(dates[i][0])))),
            node('th', { scope: 'col' }, 'Ocupación'));
        this.scroller.classList.toggle('scp-single-day', columns.length === 1);
        this.body.replaceChildren(...visible.map(({group, cells}) => this.row(group, cells)));
        if (key) {
            const same = [...this.body.querySelectorAll('button')].find(el => el.getAttribute('data-row-action') === key);
            (same ?? this.search).focus({ preventScroll: true });
        }
        this.scroller.hidden = !visible.length;
        this.empty.hidden = !!visible.length;
        this.empty.textContent = this.groups.length
            ? 'Ningún grupo coincide con los filtros.'
            : this.canPublish ? 'Crea el primer curso para asignarle días, horarios y plazas.' : 'No hay cursos programados.';
        const active = this.filters.filter(field => field !== this.search && field.value).length;
        this.toggle.textContent = active ? 'Filtros (' + active + ')' : 'Filtros';
        this.reset.disabled = period === 'week' && !active && !this.search.value;
    }

    row(g, cells) {
        const action = (name, title, fn, attrs = {}) => button(title, fn, {
            'data-row-action': name + '-' + g.id, 'aria-label': title + ' · ' + groupName(g), ...attrs
        });
        const canMerge = !this.stripeTest && !Number(g.held) && !Number(g.offered) && Number(g.paid) && this.targets(g).length;
        const next = g.state === 'standby' && this.groups.find(p => Number(p.id) === Number(g.predecessor));
        const first = node('th', { scope: 'row' },
            node('span', { class: 'scp-state', 'data-state': g.active ? availabilityLevel(g) : g.state }, status(g)),
            node('strong', {}, g.title), node('span', {}, g.label), note([g.venue, g.room].filter(Boolean).join(' · ')),
            note(date(g.starts) + ' – ' + date(g.ends) + ' · ' + money.format(g.amount / 100)),
            next ? note('Al completarse ' + next.label) : null,
            this.canPublish && block('actions',
                action('edit', 'Editar', () => this.edit(g)),
                action('copy', 'Duplicar', () => this.edit(g, true)),
                g.can_delete ? action('delete', 'Eliminar', () => this.removeDraft(g), {class:'scp-remove-draft'}) : null,
                canMerge ? action('merge', 'Unir', () => this.merge(g), this.mailEnabled ? {} : {
                    disabled: true, 'aria-describedby': 'scp-mail-' + g.id
                }) : null
            ),
            this.canPublish && canMerge && !this.mailEnabled
                ? node('small', {id:'scp-mail-' + g.id}, 'Activa los avisos por correo para proponer un traslado.')
                : null);
        const dayCells = cells.map(({ idx, slots, matches }) => {
            const byMonth = matches && this.period.value === 'month';
            const label = days[idx] + (matches?.length && !byMonth ? ' · ' + date(matches[0]) : '');
            return node('td', { class: slots.length ? 'scp-day' : 'scp-gap' },
                node('span', { class: 'scp-day-label' }, label),
                slots.length ? slots.map(slot => block('slot', slot.from, node('span', {}, '–' + slot.to))) : '—',
                slots.length && byMonth ? note((matches.length === 1 ? 'Día ' : 'Días ') + matches.map(d => Number(d.slice(-2))).join(', ')) : null);
        });
        const countLabel = Number(g.paid) === 1 ? '1 inscripción' : g.paid + ' inscripciones';
        const used = tally(g);
        const occupancy = node('td', { class: 'scp-count', 'data-availability': availabilityLevel(g) },
            node('strong', {}, used + ' / ' + g.capacity),
            node('progress', { max: g.capacity, value: used, 'aria-label': committedLabel(used) + ' de ' + g.capacity }),
            note(countLabel),
            Number(g.retained) ? note(g.retained + (Number(g.retained) === 1 ? ' plaza retenida' : ' plazas retenidas')) : null,
            Number(g.held) ? note(g.held + ' en pago') : null,
            Number(g.offered) ? note(g.offered + ' en traslado') : null,
            g.active && Number(g.free) ? note(g.free + (Number(g.free) === 1 ? ' libre' : ' libres')) : null);
        return node('tr', {}, first, dayCells, occupancy);
    }

    removeDraft(g) {
        const only = !this.groups.some(row => row.product_id === g.product_id && row.id !== g.id);
        const title = only ? 'Eliminar curso en borrador' : 'Eliminar grupo en borrador';
        this.open(g, title, only ? 'Eliminar curso' : 'Eliminar grupo', [
            node('strong', {}, groupName(g)),
            node('p', {}, only
                ? 'Es el único grupo de este curso. El curso dejará de aparecer en la planificación.'
                : 'Los demás grupos de este curso se conservarán.'),
            note('Esta acción no se puede deshacer.')
        ], () => this.api('delete-draft', {id:Number(g.id),version:Number(g.version)}),
        {real:true, danger:true, success:only ? 'Curso eliminado.' : 'Grupo eliminado.'});
    }

    targets(g) {
        return this.groups.filter(to => to.product_id === g.product_id && Number(to.id) !== Number(g.id)
            && to.state === 'open' && Number(to.closes) > Date.now() / 1000 && Number(to.free) >= Number(g.paid));
    }

    open(source, title, action, content, submitAction, flags = {}) {
        if (this.dialog.open) return;
        this.anchor = document.activeElement;
        this.dialog.setAttribute('aria-label', title);
        const warning = node('p', { role: 'alert', class: 'scp-warning' });
        const occupancy = flags.capacity && node('p', { role: 'status', class: 'scp-notice' });
        const submit = button(action, null, { type: 'submit', class: flags.danger ? 'scp-main scp-danger' : 'scp-main' });
        const cancel = button('Cancelar', () => this.dismiss());
        const discard = button('Descartar cambios', () => this.dialog.close());
        const resume = button('Seguir editando', () => { discardBox.hidden = true; cancel.focus(); });
        const discardBox = block('discard', node('strong', {}, 'Hay cambios sin guardar'), resume, discard);
        discardBox.hidden = true;
        // A fieldset can swallow touches that start on its own padding and grid gaps.
        // Keep native disabled semantics and let an ordinary box handle scrolling.
        const controls = node('fieldset', { class: 'scp-form-fields' }, content);
        const form = node('form', {},
            block('top', node('h3', {}, title), cancel), block('scroll-form', controls),
            block('bottom', occupancy, warning, discardBox, submit));
        this.session = { source, warning, occupancy, submit, resume, discardBox, dirty: false, busy: false, ...flags };
        form.addEventListener('input', () => {
            this.session.dirty = true;
            if (!submit.disabled && warning.dataset.validation === 'true') warning.textContent = '';
        });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            const ctx = this.session;
            if (ctx.busy || submit.disabled || !this.canPublish) return;
            const actionLabel = submit.textContent;
            warning.textContent = '';
            ctx.busy = true;
            submit.disabled = true;
            cancel.disabled = true;
            discardBox.hidden = true;
            form.setAttribute('aria-busy', 'true');
            try {
                const actionPromise = submitAction(form);
                controls.disabled = true;
                submit.textContent = 'Guardando…';
                await actionPromise;
            } catch (error) {
                if (error?.message === 'options_changed') {
                    warning.textContent = formatError(error);
                    try { await this.refresh(); }
                    catch { warning.textContent = 'Recarga la página para ver los catálogos actualizados.'; }
                    ctx.busy = cancel.disabled = false;
                    submit.textContent = actionLabel;
                    form.removeAttribute('aria-busy');
                    cancel.focus();
                    return;
                }
                if (ctx.merge && error?.message === 'changed') {
                    // A concurrent edit may arrive between the last socket refresh and the POST.
                    warning.textContent = 'Han cambiado los grupos o las inscripciones. Cierra y vuelve a abrir la propuesta para revisar los datos.';
                    try { await this.refresh(); }
                    catch { warning.textContent = 'Han cambiado los datos. Recarga la página para revisar los grupos.'; }
                    ctx.busy = cancel.disabled = false;
                    submit.textContent = actionLabel;
                    form.removeAttribute('aria-busy');
                    cancel.focus();
                    return;
                }
                if (ctx.merge && error?.message === 'messages_pending') {
                    // The transfer already committed. A second submission would be misleading.
                    this.dialog.close();
                    this.alert.textContent = formatError(error);
                    try { await this.refresh(); }
                    catch { this.alert.textContent += ' Vuelve a cargar para ver la planificación actualizada.'; }
                    return;
                }
                ctx.busy = false;
                controls.disabled = cancel.disabled = submit.disabled = false;
                submit.textContent = actionLabel;
                warning.dataset.validation = String(!['admin','changed','service','messages_pending'].includes(error?.message));
                warning.textContent = formatError(error);
                form.removeAttribute('aria-busy');
                return;
            }
            this.dialog.close();
            const notice = ctx.notice ?? this.alert;
            notice.textContent = ctx.success ?? (ctx.merge ? 'Propuesta de traslado registrada.' : 'Grupo guardado.');
            try { await this.refresh(); }
            catch { notice.textContent = 'Se guardó el cambio. Vuelve a cargar para ver la planificación actualizada.'; }
        });
        this.dialog.replaceChildren(form);
        this.dialog.showModal();
        controls.querySelector('input:not(:disabled), select:not(:disabled)')?.focus({ preventScroll: true });
    }

    dismiss() {
        const ctx = this.session;
        if (!ctx || ctx.busy) return;
        if (ctx.dirty && !ctx.merge) {
            ctx.discardBox.hidden = false;
            ctx.resume.focus();
        } else this.dialog.close();
    }

    merge(group) {
        // Keep the exact revisions shown on opening, never silently adopt a socket update.
        const g = { ...group };
        const targets = this.targets(g).map(t => ({ ...t }));
        const target = select('to', [['', 'Selecciona el grupo de destino'],
            ...targets.map(t => [t.id, groupName(t) + ' · ' + t.free + ' libres'])]);
        target.required = true;
        const details = block('summary');
        const consent = input('reviewed', 'yes', { type: 'checkbox' });
        const destinationValid = () => {
            if (!target.value) return true;
            const prev = targets.find(t => Number(t.id) === Number(target.value));
            const next = this.targets(g).find(t => Number(t.id) === Number(target.value));
            return !!prev?.merge_revision && prev.merge_revision === next?.merge_revision && Number(prev.version) === Number(next.version);
        };
        target.addEventListener('change', () => {
            const to = targets.find(t => Number(t.id) === Number(target.value));
            details.replaceChildren(...(to ? [node('strong', {}, groupName(to)), note(slotLabel(to)),
                note(to.venue + ' · ' + date(to.starts) + ' – ' + date(to.ends))] : []));
            consent.checked = false;
        });
        this.open(g, 'Proponer traslado', 'Enviar propuesta', [
            block('summary', node('strong', {}, groupName(g)), note(slotLabel(g)),
                note(g.paid + ' personas inscritas · ' + g.venue)),
            label('Grupo de destino', target, true), details,
            node('p', { class: 'scp-wide' }, 'Se cerrará el grupo de origen y se reservarán plazas en el de destino. Cada persona debe aceptar el cambio. Si lo rechaza, se tramitará la devolución.'),
            node('label', { class: 'scp-check' }, consent, 'He comprobado el nuevo horario y el lugar.')
        ], () => {
            const to = targets.find(t => Number(t.id) === Number(target.value));
            const current = this.groups.find(t => Number(t.id) === Number(g.id));
            if (!to || !g.merge_revision || g.merge_revision !== current?.merge_revision || !destinationValid()) throw new Error('changed');
            return this.api('merge', { from: Number(g.id), to: Number(to.id),
                from_revision: g.merge_revision, to_revision: to.merge_revision });
        }, { merge: true, destinationValid });
    }

    edit(source = null, copy = false) {
        const original = source && !copy;
        const requestId = original ? null : crypto.randomUUID();
        const g = source ?? {};
        const locked = original && tally(g) > 0;
        const id = original ? Number(g.id) : 0;
        const products = [...new Map(this.groups.map(row => [row.product_id, row])).values()];
        const product = select('product_id', copy
            ? [[g.product_id, 'Otro grupo de este curso'], ['', 'Un curso independiente']]
            : [['', 'Crear curso nuevo'], ...products.map(row => [row.product_id, row.title])], g.product_id ?? '');
        product.disabled = !!original;
        const title = input('title', g.title, { maxlength: 180 });
        const titleAlt = input('title_alt', g.title_alt, { maxlength: 180, required: false });
        const suggested = copy ? nextGroupLabel(g, this.groups) : '';
        const groupLabel = input('label', copy ? suggested : g.label, { placeholder: 'Ej. Mañanas · Grupo 1', maxlength: 100 });
        const channel = select('channel', Object.entries(this.channels), g.channel ?? this.channel.value);
        const optionsRevision = this.catalogs?.revision;
        const typeOptions = node('datalist', { id: this.prefix + 'types' },
            ...this.manager.labels('course_type').map(value => new Option(value, value)));
        const type = input('course_type', g.course_type ?? this.type.value,
            { required: false, maxlength: 90, list: typeOptions.id, autocomplete: 'off' });
        const categoryOptions = node('datalist', { id: this.prefix + 'categories' },
            ...this.manager.labels('category').map(value => new Option(value, value)));
        const category = input('category', g.category ?? this.category.value,
            { maxlength: 90, list: categoryOptions.id, autocomplete: 'off' });
        const venueOptions = node('datalist', { id: this.prefix + 'venues' });
        const roomOptions = node('datalist', { id: this.prefix + 'rooms' });
        const venue = input('venue', g.venue ?? this.location.value,
            { disabled: locked, maxlength: 160, list: venueOptions.id, autocomplete: 'off' });
        const room = input('room', g.room,
            { disabled: locked, required: false, maxlength: 100, list: roomOptions.id, autocomplete: 'off' });
        venueOptions.append(...this.manager.labels('venue').map(value => new Option(value, value)));
        const suggestRooms = () => {
            const rooms = this.manager.labels('room', venue.value.trim());
            roomOptions.replaceChildren(...rooms.map(value => new Option(value, value)));
        };
        venue.addEventListener('input', suggestRooms);
        // Never carry a room over unless it is also known at the new location.
        let lastVenue = venue.value.trim();
        venue.addEventListener('change', () => {
            if (lastVenue !== venue.value.trim() &&
                !Array.from(roomOptions.options).some(option => option.value === room.value)) room.value = '';
            lastVenue = venue.value.trim();
        });
        suggestRooms();
        const teacher = input('teacher', g.teacher, { required: false, maxlength: 120 });
        const capacity = input('capacity', g.capacity, { type: 'number', min: locked ? tally(g) : 1, max: 10000 });
        const priceAttrs = { type: 'number', inputmode: 'decimal', min: '0.50', max: '999999.99', step: '0.01' };
        const amount = input('amount', displayPrice(g.amount), priceAttrs);
        const member = input('member_price', g.member_price === g.amount ? '' : displayPrice(g.member_price),
            { ...priceAttrs, required: false, placeholder: 'Mismo importe' });
        const starts = input('starts', g.starts, { type: 'date', disabled: locked });
        const ends = input('ends', g.ends, { type: 'date', disabled: locked });
        const opens = input('opens', g.opens_local, { type: 'datetime-local' });
        const closes = input('closes', g.closes_local, { type: 'datetime-local' });
        const duplicationStates = {
            draft: 'Guardar como borrador', open: 'Abrir en paralelo', standby: 'Abrir al completarse otro grupo'
        };
        const editStates = { ...states, draft: 'Retirar de la web · Borrador', closed: 'Cerrar inscripciones' };
        const modes = copy ? duplicationStates : original ? editStates : states;
        const mode = select('state', Object.entries(modes).filter(([k]) => !locked || ['open', 'closed'].includes(k)),
            original ? g.state : 'draft');
        const prior = select('predecessor');
        const priorLabel = label('Abrir cuando se complete', prior, true);
        const modeHint = note('');
        const bindMode = () => {
            priorLabel.hidden = mode.value !== 'standby';
            prior.disabled = priorLabel.hidden;
            prior.required = !prior.disabled;
            modeHint.textContent = ({
                draft: 'Solo visible en administración. Conserva el historial y permite volver a publicarlo.',
                open: copy && product.value ? 'Podrán inscribirse durante el plazo indicado sin esperar a que se llene el grupo de origen.'
                    : 'Se pueden reservar plazas entre las dos fechas indicadas. Para reabrir, amplía el plazo y guarda en abierto.',
                standby: 'Se abrirá cuando se confirmen todas las plazas del grupo anterior. Se mantiene el plazo indicado.',
                closed: 'Sigue visible en la web. No admite nuevas inscripciones y conserva las reservas existentes.'
            })[mode.value];
        };
        // Switching the destination shouldn't discard the draft of either option.
        let sameGroupName = suggested;
        let independent = { title: g.title, alt: g.title_alt ?? '', label: g.label };
        const sharedTitle = copy
            ? block('summary', node('strong', {}, 'Grupo de origen · ' + groupName(g)),
                note('Se copian horarios, plazas y precios. Las inscripciones se quedan en el grupo de origen.'))
            : block('summary', 'El nombre del curso se comparte entre sus grupos. Puedes editarlo para todos los horarios desde el catálogo de Comercio.');
        const priorHint = block('hint', note('El grupo de origen ya tiene una continuación. Si quieres esperar, elige otro grupo anterior disponible.'));
        const bindProduct = event => {
            const selected = products.find(row => row.product_id === product.value);
            sharedTitle.hidden = !selected && !copy;
            title.readOnly = titleAlt.readOnly = !!selected;
            if (copy && event) {
                if (selected) {
                    independent = { title: title.value, alt: titleAlt.value, label: groupLabel.value };
                    title.value = g.title;
                    titleAlt.value = g.title_alt ?? '';
                    groupLabel.value = sameGroupName;
                } else {
                    sameGroupName = groupLabel.value;
                    title.value = independent.title;
                    titleAlt.value = independent.alt;
                    groupLabel.value = independent.label;
                }
                mode.querySelector('[value="open"]').textContent = selected ? duplicationStates.open : 'Abrir inscripciones';
                this.session.submit.textContent = selected ? 'Crear grupo' : 'Crear curso';
            }
            if (!source) {
                title.value = selected?.title ?? '';
                titleAlt.value = selected?.title_alt ?? '';
                if (selected) {
                    channel.value = selected.channel;
                    type.value = selected.course_type ?? '';
                    category.value = selected.category;
                }
            }
            const taken = new Set(this.groups.filter(row => Number(row.id) !== id).map(row => Number(row.predecessor)));
            const candidates = this.groups.filter(p => p.product_id === product.value && (!id || Number(p.id) < id)
                && !taken.has(Number(p.id)));
            const takenSource = copy && selected && taken.has(Number(g.id));
            options(prior, [['', 'Elige el grupo anterior'],
                ...candidates.map(p => [p.id, [p.label, p.venue, p.room].filter(Boolean).join(' · ')])], copy ? g.id : g.predecessor);
            priorHint.hidden = !takenSource;
            if (takenSource && !candidates.length) {
                priorHint.firstElementChild.textContent = 'El grupo de origen ya tiene una continuación. No quedan grupos anteriores disponibles.';
            }
            const standby = mode.querySelector('[value="standby"]');
            if (standby) {
                standby.disabled = !candidates.length;
                if (standby.disabled && mode.value === 'standby') mode.value = 'draft';
            }
            bindMode();
        };
        product.addEventListener('change', bindProduct);
        mode.addEventListener('change', bindMode);
        bindProduct();

        const rows = block('slots');
        const addTime = button('Añadir horario', () => {
            const last = rows.lastElementChild;
            addSlot({
                day: Number(last.querySelector('[name="day"]').value) % 7 + 1,
                from: last.querySelector('[name="from"]').value,
                to: last.querySelector('[name="to"]').value
            });
            rows.lastElementChild.querySelector('select').focus();
            this.session.dirty = true;
        });
        const adjust = () => {
            rows.querySelectorAll('button').forEach(el => { el.disabled = rows.childElementCount < 2; });
            addTime.disabled = rows.childElementCount >= 21;
        };
        const addSlot = slot => {
            const day = select('day', days.map((d, idx) => [idx + 1, d]), slot.day);
            day.disabled = locked;
            const from = input('from', slot.from, { type: 'time', disabled: locked });
            const to = input('to', slot.to, { type: 'time', disabled: locked });
            const remove = button('Quitar', () => {
                const survivor = row.previousElementSibling || row.nextElementSibling;
                row.remove();
                adjust();
                survivor?.querySelector('select').focus();
                this.session.dirty = true;
            });
            const row = block('time', label('Día', day), label('Desde', from), label('Hasta', to), !locked && remove);
            rows.append(row);
            adjust();
        };
        (g.slots ?? [{ day: 1 }]).forEach(addSlot);
        const section = text => node('h4', {}, text);
        const registration = [label(copy ? 'Apertura del nuevo grupo' : 'Estado del grupo', mode, true),
            priorLabel, block('hint', modeHint), copy && priorHint];
        const content = [
            !original && label(copy ? '¿Qué quieres crear?' : 'Curso', product, true),
            label('Título en castellano', title), label('Título en euskera (opcional)', titleAlt),
            sharedTitle,
            label(copy ? 'Nombre del nuevo grupo' : 'Nombre del grupo', groupLabel, true),
            ...(copy ? registration : []),
            label('Programa', channel, true),
            label('Tipología (opcional)', type), label('Categoría', category), typeOptions, categoryOptions,
            block('hint', note('Elige una opción o escribe un nombre nuevo. Se añadirá al catálogo al guardar el grupo.')),
            section('Lugar y duración'),
            locked && block('summary', 'Para cambiar las fechas, el horario o la sede con plazas comprometidas, añade un grupo y propón el traslado.'),
            label('Instalación', venue), label('Sala (opcional)', room), venueOptions, roomOptions,
            label('Primer día', starts), label('Último día', ends),
            rows, !locked && addTime,
            section('Plazas y precios'),
            label('Docente (opcional)', teacher), label('Plazas del grupo', capacity),
            label('Precio en euros', amount), label('Precio para socios (opcional)', member),
            section('Inscripción'),
            label('Apertura', opens), label('Cierre', closes),
            ...(!copy ? registration : [])
        ];
        const fail = (field, message) => {
            field.focus();
            throw new Error(message);
        };
        const save = () => {
            if (copy && !product.value && local(title.value.trim()) === local(g.title.trim())) {
                fail(title, 'Cambia el título para distinguir el nuevo curso del original.');
            }
            if (starts.value > ends.value) fail(ends, 'El último día debe ser igual o posterior al primero.');
            if (opens.value >= closes.value) fail(closes, 'El cierre debe ser posterior a la apertura.');
            const lastMidnight = new Date(ends.value + 'T00:00:00Z');
            lastMidnight.setUTCDate(lastMidnight.getUTCDate() + 1);
            if (closes.value > lastMidnight.toISOString().slice(0,16)) fail(closes, 'El cierre no puede ser posterior al último día del curso.');
            if (['open', 'standby'].includes(mode.value) && closes.value <= this.localNow()) fail(closes, 'Amplía el plazo de inscripción para abrir el grupo.');
            if (mode.value === 'standby' && this.groups.some(row => Number(row.id) !== id && Number(row.predecessor) === Number(prior.value))) {
                fail(prior, 'El grupo elegido ya tiene una continuación. Revisa el grupo anterior antes de guardar.');
            }
            const slots = [];
            for (const row of rows.children) {
                const day = Number(row.querySelector('[name="day"]').value);
                const from = row.querySelector('[name="from"]').value;
                const end = row.querySelector('[name="to"]');
                const to = end.value;
                if (from >= to) fail(end, 'Cada clase debe terminar después de empezar.');
                if (slots.some(s => s.day === day && s.from < to && s.to > from)) fail(end, 'Hay horarios que se solapan el ' + days[day - 1].toLowerCase() + '.');
                const first = new Date(starts.value + 'T12:00:00Z');
                first.setUTCDate(first.getUTCDate() + ((day - first.getUTCDay() + 7) % 7));
                if (first.toISOString().slice(0, 10) > ends.value) fail(end, 'No hay ningún ' + days[day - 1].toLowerCase() + ' entre las fechas elegidas.');
                slots.push({ day, from, to });
            }
            const group = {
                id, version: original ? Number(g.version) : 0,
                ...(!original && { request_id: requestId }),
                product_id: product.value, title: title.value.trim(), title_alt: titleAlt.value.trim(),
                label: groupLabel.value.trim(), category: category.value.trim(), channel: channel.value,
                course_type: type.value.trim(), ...(optionsRevision && { options_revision: optionsRevision }),
                venue: venue.value.trim(), room: room.value.trim(), teacher: teacher.value.trim(),
                starts: starts.value, ends: ends.value, opens: opens.value, closes: closes.value, slots,
                capacity: Number(capacity.value), amount: cents(amount.value),
                member_price: cents(member.value || amount.value), state: mode.value,
                predecessor: mode.value === 'standby' ? Number(prior.value) : null
            };
            return this.api('save', { group });
        };
        this.open(source, original ? 'Editar grupo' : copy ? 'Duplicar grupo o curso' : 'Nuevo curso y grupo',
            original ? 'Guardar cambios' : 'Crear grupo', content, save, { real: !!original, copy, capacity: original && capacity });
        if (copy) product.focus();
        else if (original) groupLabel.focus();
    }

    localNow() {
        const values = Object.fromEntries(new Intl.DateTimeFormat('sv-SE', {
            timeZone: this.timeZone ?? 'Europe/Madrid', year:'numeric', month:'2-digit',
            day:'2-digit', hour:'2-digit', minute:'2-digit', hourCycle:'h23'
        }).formatToParts(new Date()).map(t => [t.type,t.value]));
        return values.year + '-' + values.month + '-' + values.day + 'T' + values.hour + ':' + values.minute;
    }
}

export function renderPlanner(el, config) {
    if (!instances.has(el)) instances.set(el, new Planner(el));
    const planner = instances.get(el);
    planner.timeZone = config.timeZone;
    planner.update(config);
}

export const init = renderPlanner;
