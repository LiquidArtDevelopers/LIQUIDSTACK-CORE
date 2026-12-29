// IDs belong to the whole page. Only items move, never section or article titles.
const MIN = 18;
const MAX_COLUMNS = 3;

function locate(state, id) {
    if (id == null || id === '') return null;
    for (const section of state.sections) {
        for (const owner of [section, ...(section.articles ?? [])]) {
            if (owner.id === id) return { owner };
            for (const row of owner.rows) {
                if (row.id === id) return { owner, row };
                const index = row.items.findIndex(item => item.id === id);
                if (index >= 0) return { owner, row, index };
            }
        }
    }
    return null;
}

function freshRowId(state, itemId) {
    const base = 'row-' + itemId;
    let id = base;
    for (let n = 2; locate(state, id); n++) id = base + '-' + n;
    return id;
}

function same(a, b) {
    return a.length === b.length && a.every((value, i) => value === b[i]);
}

// Copy only the affected rows and their ancestors, retaining all other fields.
function replaceRows(state, changes) {
    const update = owner => changes.has(owner) && !same(owner.rows, changes.get(owner))
        ? { ...owner, rows: changes.get(owner) }
        : owner;
    const sections = state.sections.map(section => {
        const next = update(section);
        if (!section.articles?.some(article => changes.has(article))) return next;
        const articles = section.articles.map(update);
        return same(articles, section.articles) ? next : { ...next, articles };
    });
    return same(sections, state.sections) ? state : { ...state, sections };
}

function replaceRow(state, { owner, row }, replacement) {
    const rows = owner.rows.map(current => current === row ? replacement : current);
    return replaceRows(state, new Map([[owner, rows]]));
}

// Preserve proportions among unconstrained columns. Do the final rounding in
// hundredths of a percent, with the largest column absorbing the remainder.
function normalize(weights) {
    const scale = Math.max(...weights);
    if (scale <= 0) return null;
    const shares = weights.map(weight => Math.max(0, weight) / scale);
    const open = shares.map((_, i) => i).sort((a, b) => shares[a] - shares[b]);
    const units = [];
    let left = 10000;
    while (open.length > 1) {
        const total = open.reduce((sum, i) => sum + shares[i], 0);
        const i = open.shift();
        units[i] = Math.max(MIN * 100, Math.round(left * shares[i] / total));
        left -= units[i];
    }
    units[open[0]] = left;
    return units.map(value => value / 100);
}

export function move(state, itemId, targetId, edge) {
    if (itemId === targetId) return state;
    const side = edge === 'left' || edge === 'right';
    const append = edge === 'append';
    if (!side && !append && edge !== 'top' && edge !== 'bottom') return state;
    const from = locate(state, itemId);
    const to = locate(state, targetId);
    if (from?.index == null || !to || (append ? to.row : to.index == null)) return state;

    const item = from.row.items[from.index];
    if (side && from.row === to.row) {
        // Column widths are positional, independent of the items occupying them.
        const items = from.row.items.slice();
        items.splice(from.index, 1);
        const index = items.indexOf(to.row.items[to.index]);
        items.splice(index + Number(edge === 'right'), 0, item);
        return same(items, from.row.items) ? state : replaceRow(state, from, { ...from.row, items });
    }
    if (side && to.row.items.length >= MAX_COLUMNS) return state;

    const source = from.owner.rows.slice();
    const destination = from.owner === to.owner ? source : to.owner.rows.slice();
    const remaining = from.row.items.filter((_, i) => i !== from.index);
    const reduced = remaining.length ? {
        ...from.row,
        items: remaining,
        widths: normalize(from.row.widths.filter((_, i) => i !== from.index))
    } : null;
    source.splice(source.indexOf(from.row), 1, ...(reduced ? [reduced] : []));

    if (side) {
        const items = to.row.items.slice();
        items.splice(to.index + Number(edge === 'right'), 0, item);
        destination[destination.indexOf(to.row)] = {
            ...to.row, items, widths: normalize(items.map(() => 1))
        };
    } else {
        const row = reduced ? { id: freshRowId(state, itemId), items: [item], widths: [100] } : from.row;
        const anchor = from.row === to.row ? reduced : to.row;
        const index = append ? destination.length : destination.indexOf(anchor) + Number(edge === 'bottom');
        destination.splice(index, 0, row);
    }
    return replaceRows(state, new Map([[from.owner, source], [to.owner, destination]]));
}

function findRow(state, rowId) {
    const match = locate(state, rowId);
    return match?.row && match.index == null ? match : null;
}

export function setWidths(state, rowId, widths) {
    const match = findRow(state, rowId);
    if (!match || !Array.isArray(widths) || widths.length !== match.row.items.length
        || !widths.length || widths.length > MAX_COLUMNS || !widths.every(Number.isFinite)) return state;
    const normalized = normalize(widths);
    return normalized && !same(normalized, match.row.widths)
        ? replaceRow(state, match, { ...match.row, widths: normalized })
        : state;
}

export function resize(state, rowId, index, deltaPercent) {
    const match = findRow(state, rowId);
    if (!match || !Number.isInteger(index) || index < 0 || index + 1 >= match.row.items.length
        || !Number.isFinite(deltaPercent) || deltaPercent === 0) return state;
    const widths = match.row.widths.slice();
    const pair = widths[index] + widths[index + 1];
    // Keep an existing fraction such as one third intact. Only the drag delta
    // is rounded to hundredths; the adjacent column gets the exact balance.
    const delta = Math.round(deltaPercent * 100) / 100;
    const first = Math.max(MIN, Math.min(pair - MIN, widths[index] + delta));
    if (Math.abs(first - widths[index]) < 1e-10) return state;
    widths[index] = Number(first.toFixed(12));
    widths[index + 1] = Number((pair - first).toFixed(12));
    return replaceRow(state, match, { ...match.row, widths });
}
