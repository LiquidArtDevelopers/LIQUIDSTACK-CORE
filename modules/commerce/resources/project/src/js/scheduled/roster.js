// Operator-only view. Amounts and statuses always come from the server.
const views = new WeakMap();
const euro = new Intl.NumberFormat('es-ES', { style: 'currency', currency: 'EUR' });
const statuses = {
    paid: 'Inscrita', held: 'Plaza reservada', capturing: 'Procesando cobro',
    expired: 'Reserva caducada', cancelled: 'Reserva cancelada', withdrawn: 'Baja',
    refunding: 'Devolución en curso', late_refund: 'Pago tardío en devolución', refunded: 'Reembolsada'
};
// An enrolment can end without a refund. Keep its original payment in the totals.
const paymentStatus = row => row.payment_status ?? row.status;
const isCollected = row => ['paid','refunding','late_refund','refunded'].includes(paymentStatus(row));
const pendingRefund = row => ['refunding','late_refund'].includes(paymentStatus(row));
const active = row => row.status === 'paid' || row.status === 'refunding';
const retained = row => row.status === 'withdrawn' && row.seat_action === 'retain';
const seatLabel = row => row.seat_action === 'release' ? 'Plaza liberada' : retained(row) ? 'Plaza retenida' : 'Revisar plaza';
const canWithdraw = (row, config) => config.canPublish === true && row?.status === 'paid' && Number(row.move_id) > 0;
const canManage = (row, config) => config.settings === true && row?.status === 'paid'
    && paymentStatus(row) === 'paid' && row.refund_reason !== 'review';
const terms = value => String(value ?? '').toLocaleLowerCase('es').normalize('NFD').replace(/\p{M}/gu, '');
const personName = (who, id) => who?.name || who?.email || 'Cuenta ' + id;
const groupName = group => group ? [group.title,group.label,group.room].filter(Boolean).join(' · ') : 'Grupo no disponible';
const currency = cents => euro.format(Number(cents) / 100);
const sizes = 30;
let nextRoster = 0;
const payment = {
    paid: 'Pagado', refunded: 'Devuelto', refunding: 'En devolución', late_refund: 'En devolución',
    capturing: 'Procesando'
};
const gross = rows => rows.reduce((total,row) => total + (isCollected(row) ? Number(row.amount) : 0), 0);

// Keep groups of one product together, even across a page boundary. Two
// products with the same translated title must stay separate.
function coursesOf(rows, classes) {
    const courses = new Map();
    const courseFor = id => {
        const group = classes.get(id);
        const key = group?.product_id ? 'product-' + group.product_id : 'group-' + id;
        if (!courses.has(key)) courses.set(key, {
            key, title:group?.title || 'Curso no disponible', rows:[], groups:new Set()
        });
        return courses.get(key);
    };
    // A new booking arriving via WebSocket should not move the whole course.
    for (const id of classes.keys()) courseFor(id);
    for (const row of rows) {
        const course = courseFor(Number(row.group_id));
        course.groups.add(Number(row.group_id));
        course.rows.push(row);
    }
    return [...courses.values()].filter(course => course.rows.length > 0);
}

function node(tag, attrs, ...items) {
    const el = document.createElement(tag);
    for (const [k,v] of Object.entries(attrs)) {
        if (v !== undefined && v !== null && v !== false) el.setAttribute(k, v === true ? '' : String(v));
    }
    el.append(...items.flat().filter(x => x !== undefined && x !== null && x !== false));
    return el;
}
const block = (name, ...items) => node('div', {class:'scr-' + name}, ...items);
const note = text => node('small', {}, text);
const label = (name, input) => node('label', {}, name, input);
const button = (text, fn, attrs={}) => {
    const result = node('button', { type:'button', ...attrs }, text);
    result.addEventListener('click', fn);
    return result;
};
const link = (text, href) => node('a', { href, target:'_blank', rel:'noopener noreferrer' }, text);
const cell = (heading, ...fields) => node('td', { 'data-label':heading }, ...fields);
const select = entries => {
    const el = node('select', {});
    el.append(...entries.map(([key,title]) => new Option(title,key)));
    return el;
};
function badge(row, stale) {
    if (stale) return note('Actualiza la página para ver el estado.');
    if (row.status === 'withdrawn') return node('span', {class:'scr-badge','data-tone':'withdrawn'},
        paymentStatus(row) === 'paid' && row.refund_reason !== 'review' ? 'Baja sin reembolso' : 'Baja');
    const review = row.refund_reason === 'review';
    const title = review ? 'Revisar devolución' : row.move_id ? 'Traslado propuesto' : statuses[row.status] ?? 'Revisar estado';
    return node('span', { class:'scr-badge', 'data-tone':review ? 'review' : row.move_id ? 'move' : row.status },title);
}

class Roster {
    constructor(el) {
        this.el = el;
        this.el.classList.add('sc-roster');
        this.page = 0;
        this.prefix = 'scr-' + (++nextRoster) + '-';
        this.expanded = new Map();
        this.busy = new Set();
        this.awaitingRefresh = new Set();
        this.confirming = null;
        this.profileId = null;
        this.search = node('input', {type:'search',placeholder:'Nombre, teléfono o correo…'});
        this.groups = select([]);
        this.status = select([['','Todos'], ['current','Inscripciones activas'], ['review','Revisar devolución'],
            ['move','Traslado propuesto'], ...Object.entries(statuses),
            ['release','Baja · Plaza liberada'], ['retain','Baja · Plaza retenida']]);
        this.clear = button('Limpiar', () => {
            this.search.value = this.groups.value = this.status.value = '';
            this.expanded.clear();
            this.page = 0;
            this.list();
            this.search.focus();
        });
        this.totals = block('totals');
        this.alert = node('p', {class:'scr-notice',role:'status'});
        this.body = block('courses');
        this.body.addEventListener('keydown', event => {
            if (!event.target.matches('.scr-toggle') || event.altKey || event.metaKey || event.ctrlKey) return;
            const buttons = [...this.body.querySelectorAll('.scr-toggle')];
            const index = buttons.indexOf(event.target);
            const target = {Home:0,End:buttons.length-1,ArrowDown:index+1,ArrowUp:index-1}[event.key];
            if (typeof target !== 'number') return;
            event.preventDefault();
            buttons.at(target % buttons.length).focus();
        });
        this.empty = block('empty');
        this.pagination = block('pager');
        this.dialog = node('dialog', { class:'scr-dialog' });
        this.dialog.addEventListener('cancel', event => {
            if (this.busy.size > 0) event.preventDefault();
        });
        this.dialog.addEventListener('close', () => {
            if (this.dialog.open) return;
            this.confirming = null;
            this.profileId = null;
            this.dialog.replaceChildren();
            if (this.anchor) (this.action(this.anchor) ?? this.search).focus({ preventScroll:true });
        });
        [this.search,this.groups,this.status].forEach(field => field.addEventListener(field === this.search ? 'input' : 'change', () => {
            this.expanded.clear();
            this.page = 0;
            this.list();
        }));
        this.el.replaceChildren(node('h2',{},'Inscripciones y pagos'),
            block('filters',label('Buscar persona',this.search), label('Curso y grupo',this.groups), label('Estado',this.status), this.clear),
            this.totals,this.alert,this.body,this.empty,this.pagination,this.dialog);
    }

    action(key) {
        const buttons = [...this.body.querySelectorAll('button')];
        const action = buttons.find(el => el.dataset.key === key)
            ?? buttons.find(el => el.dataset.key === key.replace(/^(withdraw|cancel|refund)-/, 'profile-'));
        return action?.closest('[hidden]') ? action.closest('.scr-course').querySelector('.scr-toggle') : action;
    }

    update(config) {
        this.config = config;
        this.awaitingRefresh.clear();
        this.people = new Map(config.people.map(p => [Number(p.id), p]));
        this.classes = new Map(config.groups.map(g => [Number(g.id),g]));
        this.date = new Intl.DateTimeFormat('es-ES', {
            year:'numeric', month:'short', day:'numeric', hour:'2-digit', minute:'2-digit',
            timeZone:config.timeZone ?? 'Europe/Madrid'
        });
        const selected = this.groups.value;
        this.groups.replaceChildren(new Option('Todos',''), ...config.groups.map(g => new Option(groupName(g),g.id)));
        if (this.classes.has(Number(selected))) this.groups.value = selected;
        this.list();
        if (this.dialog.open && !this.busy.size) {
            if (this.confirming) {
                this.verifyAction();
            } else if (this.profileId != null) {
                const scroll = this.dialog.scrollTop;
                const current = this.dialog.contains(document.activeElement) ? document.activeElement.textContent : '';
                this.profile(this.profileId);
                if (current) {
                    const target = [...this.dialog.querySelectorAll('button,a')].find(el => el.textContent === current);
                    (target ?? this.dialog.querySelector('button')).focus({preventScroll:true});
                }
                this.dialog.scrollTop = scroll;
            }
        }
    }

    time(epoch) {
        return epoch && Number.isFinite(Number(epoch)) ? this.date.format(new Date(Number(epoch) * 1000)) : '—';
    }

    matches(row) {
        if (this.groups.value && Number(row.group_id) !== Number(this.groups.value)) return false;
        const person = this.people.get(Number(row.user_id));
        const query = terms(this.search.value.trim());
        const text = terms([personName(person,row.user_id),person?.email,person?.phone].join(' '));
        if (query && !text.includes(query) && (!/^\+?[\d ()-]+$/.test(query) ||
            !String(person?.phone || '').replace(/\D/g,'').includes(query.replace(/\D/g,'')))) return false;
        switch (this.status.value) {
            case '': return true;
            case 'current': return active(row);
            case 'release': case 'retain': return row.status === 'withdrawn' && row.seat_action === this.status.value;
            case 'refunding': case 'late_refund': case 'refunded': return paymentStatus(row) === this.status.value;
            case 'review': return row.refund_reason === 'review';
            case 'move': return !!row.move_id;
            default: return row.status === this.status.value;
        }
    }

    list() {
        const key = this.body.contains(document.activeElement) && document.activeElement.dataset.key;
        const rows = this.config.bookings.filter(row => this.matches(row));
        this.clear.disabled = !this.search.value && !this.groups.value && !this.status.value;
        const sum = predicate => currency(rows.reduce((total,row) => total + (predicate(row) ? Number(row.amount) : 0), 0));
        const metrics = [
            ['Personas', new Set(rows.map(row => Number(row.user_id))).size],
            ['Cobros brutos', currency(gross(rows))],
            ['Reembolsado', sum(row => paymentStatus(row) === 'refunded')],
            ['En devolución', sum(pendingRefund)]
        ];
        this.totals.replaceChildren(...metrics.map(([title,value]) => block('total', note(title), node('strong',{},value))));
        const last = Math.max(0, Math.ceil(rows.length / sizes) - 1);
        this.page = Math.min(this.page, last);
        const first = this.page * sizes;
        const courses = coursesOf(rows, this.classes);
        const panels = [];
        let offset = 0;
        for (const course of courses) {
            const begin = Math.max(0, first - offset);
            const end = Math.min(course.rows.length, first + sizes - offset);
            if (end > begin) panels.push(this.course(course, begin, end, panels.length));
            offset += course.rows.length;
            if (offset >= first + sizes) break;
        }
        this.body.replaceChildren(...panels);
        this.body.hidden = !rows.length;
        this.empty.hidden = !!rows.length;
        this.empty.textContent = this.config.bookings.length ? 'Sin resultados con estos filtros.' : 'Todavía no hay inscripciones ni pagos.';
        this.pagination.hidden = !last;
        const turn = step => {
            this.page += step;
            this.list();
            this.body.scrollIntoView({block:'start'});
            this.body.querySelector('.scr-toggle')?.focus({preventScroll:true});
        };
        this.pagination.replaceChildren(note((first+1) + '–' + Math.min(first + sizes, rows.length) + ' de ' + rows.length),
            button('Anterior', () => turn(-1), { disabled: this.page === 0 }),
            button('Siguiente', () => turn(1), { disabled: this.page === last }));
        if (key) (this.action(key) ?? this.search).focus({preventScroll:true});
    }

    course({key,title,groups,rows}, begin, end, index) {
        const closed = rows.filter(retained).length;
        const booked = rows.filter(active).length + closed;
        const count = groups.size + (groups.size === 1 ? ' grupo' : ' grupos');
        const range = (begin > 0 || end < rows.length) ? ' · ' + (begin+1) + '–' + end + ' de ' : ' · ';
        const summary = count + range + rows.length + (rows.length === 1 ? ' movimiento' : ' movimientos');
        const table = node('table', {}, node('caption', {}, 'Inscripciones, reservas y pagos de ' + title),
            node('thead',{},node('tr',{},['Persona','Grupo','Estado','Importe','Gestión'].map(t => node('th',{scope:'col'},t)))),
            node('tbody',{},rows.slice(begin,end).map(row => this.row(row))));
        const panel = block('panel',table);
        panel.id = this.prefix + index;
        const toggle = button([
            node('span',{class:'scr-title'},node('strong',{}, title),note(summary)),
            node('span',{class:'scr-spots'},booked + (booked === 1 ? ' plaza ocupada' : ' plazas ocupadas'),
                closed > 0 && note(closed + (closed === 1 ? ' retenida por baja' : ' retenidas por baja'))),
            node('span',{class:'scr-money'},note('Cobros brutos'),currency(gross(rows)))
        ], () => {
            panel.hidden = !panel.hidden;
            this.expanded.set(key, !panel.hidden);
            toggle.setAttribute('aria-expanded', String(!panel.hidden));
        }, {class:'scr-toggle','data-key':'course-' + key,'aria-controls':panel.id});
        if (!this.expanded.has(key)) this.expanded.set(key,index < 2 || !this.clear.disabled);
        panel.hidden = !this.expanded.get(key);
        toggle.setAttribute('aria-expanded', String(!panel.hidden));
        return block('course',node('h3',{},toggle),panel);
    }

    row(row) {
        const user = this.people.get(Number(row.user_id));
        const name = personName(user,row.user_id);
        const group = this.classes.get(Number(row.group_id));
        const start = () => {
            this.anchor = 'profile-' + row.id;
            this.profile(Number(row.user_id));
        };
        const stale = this.awaitingRefresh.has(row.id);
        const manage = !stale && canManage(row, this.config);
        return node('tr', {},
            node('th', {scope:'row'}, node('strong', {}, name), !this.config.stripeTest && user?.email && user.email !== name ? note(user.email) : null),
            cell('Grupo', group && node('span',{class:'scr-sr'},group.title + ' · '),
                group?.label || 'Grupo no disponible', note([group?.room,group?.venue].filter(Boolean).join(' · '))),
            cell('Estado', badge(row, stale), row.status === 'withdrawn' && note(seatLabel(row)),
                note(this.time(row.cancelled_at ?? row.refunded_at ?? row.paid_at ?? row.created_at))),
            cell('Importe', node('strong',{}, currency(row.amount)), note(row.refund_reason === 'review' ? 'En revisión' : payment[paymentStatus(row)] || 'Sin cobro')),
            cell('Gestión', block('actions',
                button('Ficha', start, {'data-key':'profile-' + row.id, 'aria-label':'Ficha de ' + name}),
                !stale && canWithdraw(row, this.config) && button('Retirar propuesta', () => {
                    this.anchor = 'withdraw-' + row.id;
                    this.withdraw(row);
                }, {'data-key':'withdraw-' + row.id, 'aria-label':'Retirar propuesta de traslado de ' + name}),
                manage && button('Dar de baja', () => {
                    this.anchor = 'cancel-' + row.id;
                    this.cancelEnrolment(row);
                }, {'data-key':'cancel-' + row.id, 'aria-label':'Dar de baja a ' + name + ' sin reembolso'}),
                manage && button('Reembolsar', () => {
                    this.anchor = 'refund-' + row.id;
                    this.refund(row);
                }, {'data-key':'refund-' + row.id, 'aria-label':'Reembolsar a ' + name})
            )));
    }

    profile(id) {
        this.profileId = id;
        const person = this.people.get(id);
        const history = this.config.bookings.filter(row => Number(row.user_id) === id);
        const name = personName(person,id);
        const close = button('Cerrar', () => this.dialog.close());
        const phone = person?.phone?.replace(/[\s().-]/g,'');
        const external = !this.config.simulation && !this.config.stripeTest;
        const guest = this.config.simulation && /^(alumno|socio)\.demo\.[a-f0-9]{24}@example\.test$/.test(person?.email);
        const contacts = guest ? [note('Perfil ficticio de la prueba pública. Sin datos de contacto ni mensajería.')] : person ? [
            this.config.stripeTest ? note('Perfil ficticio de Stripe TEST. Solo se puede usar el chat interno.') :
                node('p',{},[person.email,person.phone].filter(Boolean).join(' · ')),
            block('actions',
                typeof this.config.openChat === 'function' && button('Abrir chat', () => {
                    this.dialog.close();
                    this.anchor = null;
                    this.config.openChat(id);
                }, { class:'scr-primary' }),
                external && person.email && !/[\r\n]/.test(person.email) ? link('Correo','mailto:' + encodeURIComponent(person.email).replace('%40','@')) : null,
                external && /^\+?\d{7,15}$/.test(phone) ? link('Llamar','tel:' + phone) : null,
                external && /^https:\/\/wa\.me\/[1-9]\d{7,14}$/.test(person.whatsapp) ? link('WhatsApp',person.whatsapp) : null
            )
        ] : [note('El perfil no está activo. Se conserva el historial de operaciones.')];
        this.dialog.setAttribute('aria-label','Ficha de ' + name);
        this.dialog.replaceChildren(block('top',node('h3',{},name),close),...contacts,
            node('h4',{},'Historial completo'),
            history.length ? node('ul',{},history.map(row => node('li',{},
                block('top',node('strong',{},groupName(this.classes.get(Number(row.group_id)))),badge(row,this.awaitingRefresh.has(row.id))),
                note('Reserva · ' + this.time(row.created_at)),
                row.paid_at && note('Pago · ' + this.time(row.paid_at) + ' · ' + currency(row.amount)),
                row.status === 'withdrawn' && note('Baja · ' + this.time(row.cancelled_at) + ' · ' + seatLabel(row)),
                row.status === 'withdrawn' && row.refund_reason === 'review' && note('Revisar devolución'),
                row.status === 'withdrawn' && row.refund_reason !== 'review' && pendingRefund(row) && note('Devolución en curso'),
                row.refunded_at && note('Devolución · ' + this.time(row.refunded_at) + ' · ' + currency(row.amount)),
                row.destination && !this.awaitingRefresh.has(row.id) && note('Traslado propuesto · ' + groupName(this.classes.get(Number(row.destination))))
            ))) : note('Sin movimientos.'));
        if (!this.dialog.open) this.dialog.showModal();
    }

    verifyAction() {
        const prev = this.confirming;
        if (!prev) return false;
        const row = this.config.bookings.find(item => item.id === prev.id);
        const allowed = prev.withdraw ? canWithdraw(row, this.config) && row.destination === prev.destination
            : canManage(row, this.config);
        const ok = allowed
            && Number(row.user_id) === Number(prev.user_id) && Number(row.group_id) === Number(prev.group_id)
            && Number(row.amount) === Number(prev.amount) && row.currency === prev.currency && row.move_id === prev.move_id;
        if (!ok) {
            this.confirm.disabled = true;
            const choices = this.dialog.querySelector('fieldset');
            if (choices) choices.disabled = true;
            this.warning.textContent = 'La inscripción ha cambiado. Cierra la ventana y revisa su estado.';
        }
        return ok;
    }

    withdraw(row) {
        this.confirming = {...row, withdraw:true};
        const name = personName(this.people.get(Number(row.user_id)),row.user_id);
        const source = groupName(this.classes.get(Number(row.group_id)));
        const target = groupName(this.classes.get(Number(row.destination)));
        const cancel = button('Volver', () => this.dialog.close());
        this.warning = node('p', {role:'alert'});
        this.confirm = button('Retirar propuesta', async () => {
            if (this.busy.size || !this.verifyAction()) return;
            this.busy.add(row.id);
            cancel.disabled = this.confirm.disabled = true;
            this.confirm.textContent = 'Retirando…';
            this.warning.textContent = '';
            try {
                await this.config.api('withdraw',{id:row.move_id});
            } catch {
                this.warning.textContent = 'No se ha podido confirmar la retirada. Revisa la inscripción antes de volver a intentarlo.';
                try { await this.config.refresh(); } catch { /* Leave confirmation disabled until reopened. */ }
                cancel.disabled = false;
                this.confirm.textContent = 'Retirar propuesta';
                this.verifyAction();
                return;
            } finally {
                this.busy.delete(row.id);
            }
            this.dialog.close();
            this.alert.textContent = 'Propuesta retirada. Se mantiene la plaza original de ' + name + '.';
            try { await this.config.refresh(); }
            catch { this.alert.textContent = 'Propuesta retirada. Actualiza la página para comprobar el estado.'; }
        }, {class:'scr-primary'});
        this.dialog.setAttribute('aria-label','Retirar propuesta de traslado');
        this.dialog.replaceChildren(node('h3',{},'¿Retirar la propuesta de traslado?'),
            block('summary',node('strong',{},name),note('Plaza original'),source,note('Grupo propuesto'),target),
            node('p',{},'Se conserva la plaza original y se libera la plaza reservada en el grupo propuesto. El pago se mantiene sin cambios.'),
            this.warning,block('actions',cancel,this.confirm));
        this.dialog.showModal();
        cancel.focus();
    }

    // Keep cancellation and refund mutually exclusive until the new ledger arrives.
    async refreshBooking(id) {
        try {
            await this.config.refresh();
        } catch {
            this.awaitingRefresh.add(id);
            this.list();
        } finally {
            this.busy.delete(id);
        }
    }

    cancelEnrolment(row) {
        this.confirming = {...row};
        const name = personName(this.people.get(Number(row.user_id)),row.user_id);
        const group = groupName(this.classes.get(Number(row.group_id)));
        const amount = currency(row.amount);
        const back = button('Volver', () => this.dialog.close());
        const option = (value, title, detail) => node('label', {},
            node('input', {type:'radio', name:this.prefix + 'seat', value, required:true}),
            node('span', {}, node('strong',{},title), note(detail)));
        const choices = node('fieldset', {class:'scr-seat'},
            node('legend',{},'¿Qué quieres hacer con la plaza?'),
            option('release','Volver a ofrecer la plaza','Otra persona podrá reservarla si el plazo de inscripción sigue abierto.'),
            option('retain','Mantener la plaza ocupada','Seguirá contando en el aforo y nadie podrá reservarla.'));
        choices.addEventListener('change', () => {
            if (!choices.disabled && this.verifyAction()) this.confirm.disabled = false;
        });
        this.warning = node('p', {role:'alert'});
        this.confirm = button('Confirmar baja sin reembolso', async () => {
            const seat = choices.querySelector(':checked')?.value;
            if (!seat || choices.disabled || this.busy.size || !this.verifyAction()) return;
            this.busy.add(row.id);
            choices.disabled = back.disabled = this.confirm.disabled = true;
            this.confirm.textContent = 'Registrando baja…';
            this.alert.textContent = '';
            let confirmed = false;
            try {
                const result = await this.config.api('cancel-enrolment', {id:row.id, group_id:Number(row.group_id), seat_action:seat});
                confirmed = result?.status === 'withdrawn' && result.seat_action === seat;
            } catch { /* The response may have been lost after the change. Verify before another action. */ }
            await this.refreshBooking(row.id);
            if (!confirmed) {
                this.warning.textContent = 'No se ha podido confirmar la baja. Revisa la inscripción antes de volver a intentarlo.';
                this.confirm.textContent = 'Confirmar baja sin reembolso';
                back.disabled = false;
                back.focus();
                return;
            }
            this.dialog.close();
            this.alert.textContent = 'Baja sin reembolso de ' + name + '. Se mantiene el cobro de ' + amount + '. '
                + (seat === 'release' ? 'Plaza liberada.' : 'La plaza sigue ocupada.')
                + (this.awaitingRefresh.has(row.id) ? ' Actualiza la página para ver los cambios.' : '');
        }, {class:'scr-danger', disabled:true});
        this.dialog.setAttribute('aria-label','Dar de baja sin reembolso');
        this.dialog.replaceChildren(node('h3',{tabindex:'-1',autofocus:true},'Dar de baja sin reembolso'),
            block('summary',node('strong',{},name),group,
                note((this.config.simulation ? 'Pago simulado' : this.config.stripeTest ? 'Pago de prueba' : 'Pago') + ' · ' + amount + ' · ' + this.time(row.paid_at))),
            node('p',{},'La persona dejará de estar inscrita. Se mantiene el cobro de ',node('strong',{},amount),'. No se devolverá dinero.'),
            ...(row.move_id ? [note('También se retirará la propuesta de traslado y se liberará la plaza del grupo de destino.')] : []),
            choices,this.warning,block('actions',back,this.confirm));
        this.dialog.showModal();
    }

    refund(row) {
        this.confirming = {...row};
        const name = personName(this.people.get(Number(row.user_id)),row.user_id);
        const group = groupName(this.classes.get(Number(row.group_id)));
        const amount = currency(row.amount);
        const cancel = button('Cancelar', () => this.dialog.close());
        const checked = node('input', {type:'checkbox',required:true});
        this.warning = node('p', {role:'alert'});
        this.confirm = button('Devolver ' + amount, async () => {
            if (this.busy.size || !this.verifyAction() || !checked.reportValidity()) return;
            this.busy.add(row.id);
            cancel.disabled = this.confirm.disabled = checked.disabled = true;
            this.confirm.textContent = 'Solicitando…';
            this.warning.textContent = '';
            try {
                const result = await this.config.api('refund',{ id:row.id });
                this.alert.textContent = result?.status === 'refunded'
                    ? (this.config.simulation ? 'Reembolso simulado. ' : this.config.stripeTest ? 'Reembolso de prueba confirmado. ' : 'Reembolso confirmado. ') + 'Se ha liberado la plaza de ' + name + '.'
                    : 'Solicitud registrada. La plaza se liberará cuando se confirme la devolución.';
            } catch {
                await this.refreshBooking(row.id);
                this.warning.textContent = 'No se ha podido confirmar la devolución. Revisa la inscripción antes de volver a intentarlo.';
                cancel.disabled = false;
                this.confirm.textContent = 'Devolver ' + amount;
                cancel.focus();
                return;
            }
            await this.refreshBooking(row.id);
            this.dialog.close();
            if (this.awaitingRefresh.has(row.id)) this.alert.textContent += ' Actualiza la página para ver los cambios.';
        }, {class:'scr-danger'});
        this.dialog.setAttribute('aria-label','Reembolso completo');
        this.dialog.replaceChildren(node('h3',{},'Reembolso completo'),
            block('summary', node('strong',{},name),group,note(this.time(row.paid_at)),node('strong',{},amount)),
            node('p',{},this.config.stripeTest
                ? 'Se solicitará a Stripe un reembolso de prueba. La plaza se libera cuando se confirma la devolución.'
                : this.config.simulation
                ? 'Se simulará el reembolso íntegro sin mover dinero real. La plaza de prueba se libera al confirmar la devolución.'
                : 'Se devolverá el importe íntegro al método de pago original. La plaza se libera cuando se confirma la devolución.'),
            ...(row.move_id ? [note('Se retirará también la propuesta de traslado pendiente.')] : []),
            node('label',{class:'scr-check'}, checked, 'He comprobado la persona, el grupo y el importe.'),
            this.warning,block('actions',cancel,this.confirm));
        this.dialog.showModal();
        cancel.focus();
    }
}

export function renderRoster(el, config) {
    if (!views.has(el)) views.set(el, new Roster(el));
    views.get(el).update(config);
}

export const init = renderRoster;
