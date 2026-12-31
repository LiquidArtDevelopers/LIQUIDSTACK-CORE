const catalogs = {
    course_type: ['Tipologías', 'tipología', 90],
    category: ['Categorías', 'categoría', 90],
    venue: ['Instalaciones', 'instalación', 160],
    room: ['Salas', 'sala', 100]
};

export const optionErrors = [
    ['options_duplicate', 'El nombre ya existe. Usa la opción del catálogo o escribe otro nombre.'],
    ['options_room', 'Esta sala figura en otra instalación. Elige una sala de la instalación seleccionada o da de alta otra con ese nombre en Catálogos.'],
    ['options_venue', 'Elige una instalación para la sala.'],
    ['options_used', 'Esta opción está en uso. Revisa antes los grupos y las salas vinculadas.'],
    ['options_occupied', 'Hay plazas comprometidas. Para cambiar el lugar de las clases, propón un traslado.'],
    ['options_changed', 'Han cambiado los catálogos. Cierra y vuelve a abrir el formulario para revisar los datos.']
];

/** Reuse the planner's accessible dialog, pending state, validation and focus restoration. */
export function courseOptions(planner, { node, block, note, input, select, options, label, button, local, unique }) {
    const catalog = select('catalog', Object.entries(catalogs).map(([id, [title]]) => [id, title]));
    const facility = select('catalog_venue');
    const location = label('Instalación', facility);
    const search = input('catalog_search', '', { type: 'search', required: false, placeholder: 'Por nombre' });
    const notice = node('p', { role: 'status', class: 'scp-notice' });
    const list = node('ul', { class: 'scp-options-list' });
    const empty = node('p', { class: 'scp-empty' });
    const add = button('', () => edit(), { class: 'scp-main' });
    const panel = node('div', {
        id: planner.prefix + 'options', class: 'scp-options', hidden: true, role: 'region', 'aria-label': 'Catálogos'
    }, block('options-fields', label('Catálogo', catalog), location, label('Buscar en el catálogo', search), add),
    notice, empty, list);
    const toggle = button('Gestionar catálogos', () => {
        panel.hidden = !panel.hidden;
        toggle.setAttribute('aria-expanded', String(!panel.hidden));
        toggle.textContent = panel.hidden ? 'Gestionar catálogos' : 'Cerrar catálogos';
        if (!panel.hidden) {
            render();
            catalog.focus();
        }
    }, { hidden: true, 'aria-expanded': 'false', 'aria-controls': panel.id });
    const rows = kind => (planner.catalogs?.items ?? []).filter(row => row.kind === kind)
        .sort((a,b) => a.label.localeCompare(b.label, 'es', { numeric: true }));
    const venues = () => rows('venue').map(row => [row.id, row.label]);
    const usage = count => count === 1 ? '1 grupo' : count + ' grupos';
    const focusTarget = key => [...list.querySelectorAll('button')].find(btn => btn.dataset.optionAction === key) ?? add;

    function edit(row = null, remove = false) {
        const kind = catalog.value;
        const [, singular, limit] = catalogs[kind];
        const revision = planner.catalogs.revision;
        const name = input('option_label', row?.label, { maxlength: limit, autocomplete: 'off' });
        const parent = select('parent_id', venues(), row?.parent_id ?? facility.value);
        parent.disabled = !!row?.used;
        const used = row?.used ? block('summary', 'El cambio de nombre se aplicará a ' + usage(row.used) + '.') : null;
        const content = remove
            ? [block('summary', 'Se eliminará «' + row.label + '» del catálogo.')]
            : [kind === 'room' && label('Instalación', parent, true), label('Nombre', name, true), used];
        const title = (remove ? 'Eliminar ' : row ? 'Editar ' : 'Añadir ') + singular;
        const save = async () => {
            const data = { kind, revision, ...(row && { id: row.id }) };
            if (!remove) {
                if (!name.value.trim()) {
                    name.focus();
                    throw new Error('Escribe un nombre.');
                }
                data.label = name.value.trim();
                if (kind === 'room') data.parent_id = parent.value;
            }
            await planner.api(remove ? 'options.delete' : 'options.save', data);
            if (!remove) {
                search.value = '';
                if (kind === 'room') facility.value = parent.value;
            }
        };
        planner.open(null, title, remove ? 'Eliminar' : 'Guardar', content, save, {
            danger: remove, notice, optionsRevision: revision,
            success: remove ? 'Opción eliminada.' : 'Catálogo actualizado.',
            returnFocus: () => !remove && row ? focusTarget('edit-' + row.id) : add
        });
        if (!remove) name.focus();
    }

    function render() {
        const kind = catalog.value;
        const active = document.activeElement?.dataset.optionAction;
        location.hidden = kind !== 'room';
        options(facility, venues());
        const needsVenue = kind === 'room' && !facility.value;
        add.disabled = needsVenue;
        add.textContent = 'Añadir ' + catalogs[kind][1];
        const query = local(search.value.trim());
        const entries = rows(kind).filter(row => (kind !== 'room' || row.parent_id === facility.value)
            && local(row.label).includes(query));
        empty.hidden = !!entries.length;
        list.hidden = !entries.length;
        empty.textContent = needsVenue ? 'Crea primero una instalación en el catálogo de instalaciones.'
            : query ? 'No hay resultados para esta búsqueda.' : 'Todavía no hay opciones en este catálogo.';
        const rooms = new Map();
        if (kind === 'venue') for (const { parent_id: parent } of rows('room')) {
            rooms.set(parent, (rooms.get(parent) ?? 0) + 1);
        }
        list.replaceChildren(...entries.map(row => {
            const children = rooms.get(row.id) ?? 0;
            const used = row.used || children;
            const detail = [row.used && usage(row.used), children && (children === 1 ? '1 sala' : children + ' salas'),
                row.locked && 'Con plazas comprometidas']
                .filter(Boolean).join(' · ');
            return node('li', {},
                block('option-name', node('strong', {}, row.label), note(used ? detail : 'Sin uso')),
                block('tools',
                    button('Editar', () => edit(row), {
                        'aria-label': 'Editar ' + row.label, 'data-option-action': 'edit-' + row.id,
                        disabled: !!row.locked, title: row.locked ? 'Hay plazas comprometidas en este lugar.' : null
                    }),
                    button('Eliminar', () => edit(row, true), {
                        'aria-label': 'Eliminar ' + row.label, 'data-option-action': 'delete-' + row.id,
                        disabled: !!used, title: used ? 'En uso · ' + detail : null
                    })
                )
            );
        }));
        if (active) focusTarget(active).focus({ preventScroll: true });
    }

    catalog.addEventListener('change', () => { notice.textContent = ''; search.value = ''; render(); });
    facility.addEventListener('change', () => { notice.textContent = ''; search.value = ''; render(); });
    search.addEventListener('input', render);
    return {
        panel, toggle,
        update() {
            toggle.hidden = !planner.canPublish || !planner.catalogs;
            if (toggle.hidden) {
                panel.hidden = true;
                toggle.setAttribute('aria-expanded', 'false');
                toggle.textContent = 'Gestionar catálogos';
            }
            if (!panel.hidden) render();
        },
        labels(kind, venue = null) {
            // Older callers supply groups only. A complete catalog also includes unused labels.
            if (!planner.catalogs) return unique(planner.groups
                .filter(g => venue === null || g.venue === venue).map(g => g[kind]));
            const parent = venue !== null && rows('venue').find(row => row.label === venue);
            return unique(rows(kind).filter(row => venue === null || row.parent_id === parent?.id).map(row => row.label));
        }
    };
}
