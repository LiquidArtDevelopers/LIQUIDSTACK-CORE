// Progressive enhancement only. Addresses and search terms stay on this page.
(() => {
    'use strict';

    const eu = document.documentElement.lang === 'eu';
    const language = eu ? 'eu' : 'es';
    const normalise = text => text.normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase(language).trim();

    function bindList(list) {
        const filters = list.querySelector('[data-wc-filters]');
        const search = filters.querySelector('[data-wc-search]');
        const selects = [...filters.querySelectorAll('select')];
        const counter = list.querySelector('[data-wc-counter]');
        const empty = list.querySelector('[data-wc-empty]');
        const more = list.querySelector('[data-wc-more]');
        const rows = [...list.querySelectorAll('[data-wc-row]')].map(node => ({
            node,
            text: normalise(node.textContent),
            issues: node.dataset.issues?.split(' ') || []
        }));
        const pageSize = more ? 10 : Infinity;
        let limit = pageSize;

        function update() {
            const query = normalise(search.value);
            let count = 0;
            for (const {node, text, issues} of rows) {
                const matches = text.includes(query) && selects.every(select => {
                    const key = select.dataset.wcFilter;
                    if (!select.value || node.dataset[key] === select.value) return true;
                    if (key === 'kind') return select.value === 'incident' && issues.length > 0;
                    return issues.includes(select.value);
                });
                if (matches) count++;
                node.hidden = !matches || count > limit;
            }
            empty.hidden = count > 0;
            if (counter) {
                counter.hidden = false;
                counter.textContent = Math.min(count, limit) + (eu ? ' / ' : ' de ') + count;
            }
            if (more) more.hidden = limit >= count;
        }

        filters.addEventListener('delivery', () => {
            for (const row of rows) row.text = normalise(row.node.textContent);
            update();
        });
        filters.hidden = false;
        filters.addEventListener('input', () => {
            limit = pageSize;
            update();
        });
        search.addEventListener('keydown', event => {
            if (event.key === 'Enter' && !event.isComposing) event.preventDefault();
        });
        more?.addEventListener('click', () => {
            const visible = new Set(rows.filter(row => !row.node.hidden));
            limit += pageSize;
            update();
            const next = rows.find(row => !row.node.hidden && !visible.has(row));
            if (next) {
                next.node.tabIndex = -1;
                next.node.focus();
            }
        });
        update();
    }

    function bindCompose(form) {
        const selection = form.querySelector('[data-wc-selection]');
        const total = form.querySelector('[data-wc-total]');
        const length = form.querySelector('[data-wc-length]');
        const error = form.querySelector('[data-wc-error]');
        const categories = [...selection.querySelectorAll('[name="categories[]"]')];
        const people = [...selection.querySelectorAll('[data-wc-row]')].map(row => ({
            input: row.querySelector('input'),
            groups: JSON.parse(row.dataset.groups).map(String),
            email: row.querySelector('[data-wc-email]').textContent.toLowerCase()
        }));
        const fields = form.elements;

        function refreshLength() {
            length.textContent = fields.body.value.length.toLocaleString(language) + ' / 10.000';
        }

        function refresh() {
            const all = fields.scope.value === 'all';
            selection.hidden = all;
            for (const fieldset of selection.querySelectorAll('fieldset')) fieldset.disabled = all;

            const groups = new Set(categories.filter(input => input.checked).map(input => input.value));
            const addresses = new Set();
            let individuals = 0;
            for (const person of people) {
                if (person.input.checked) individuals++;
                if (all || person.input.checked || person.groups.some(group => groups.has(group))) {
                    addresses.add(person.email);
                }
            }

            total.hidden = false;
            total.textContent = addresses.size + (eu ? ' hartzaile' : addresses.size === 1 ? ' destinatario' : ' destinatarios');
            let problem = '';
            if (!all && (individuals > 400 || groups.size > 100)) {
                problem = eu ? 'Gehienez 100 kategoria eta 400 banakako kontu hauta ditzakezu.'
                    : 'Puedes elegir hasta 100 categorías y 400 cuentas individuales.';
            } else if (addresses.size === 0) {
                problem = eu ? 'Hautatu gutxienez kontu bat edo hartzaileak dituen kategoria bat.'
                    : 'Elige al menos una cuenta o una categoría con destinatarios.';
            } else if (new TextEncoder().encode(fields.subject.value.trim()).length > 255) {
                problem = eu ? 'Laburtu gaia. Ikur batzuek leku gehiago hartzen dute.'
                    : 'Acorta el asunto. Algunos símbolos ocupan más espacio.';
            }
            error.textContent = problem;
            return !problem;
        }

        form.addEventListener('input', event => {
            if (event.target.type === 'search') return;
            error.hidden = true;
            if (event.target === fields.body) refreshLength();
            else if (event.target !== fields.subject) refresh();
        });
        form.addEventListener('submit', event => {
            if (refresh()) return;
            event.preventDefault();
            error.hidden = false;
            error.tabIndex = -1;
            error.focus();
        });
        refreshLength();
        refresh();
    }

    // Keep filters, focus and in-progress confirmations intact while the worker runs.
    function trackDelivery(root, local) {
        const status = root.querySelector('[data-wc-delivery][data-wc-poll]');
        if (!status || !window.fetch) return;
        const target = status.querySelector('a[href]')?.href;
        if (!target || new URL(target).origin !== location.origin) return;
        const end = Date.now() + 8 * 60 * 1000;
        const busy = () => document.hidden || !root.isConnected ||
            status.contains(document.activeElement) || status.querySelector('details[open], input:checked');
        const refresh = async () => {
            if (!root.isConnected || Date.now() >= end) return;
            if (!busy()) {
                try {
                    const response = await fetch(target, { cache: 'no-store', mode: 'same-origin', redirect: 'error' });
                    if (!response.ok) return;
                    const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
                    const next = doc.querySelector('[data-wc-delivery]');
                    const list = root.querySelector('[data-wc-list]');
                    const rows = [...list.querySelectorAll('[data-wc-row]')];
                    const updates = [...doc.querySelectorAll('.waComms [data-wc-list] [data-wc-row]')];
                    if (next?.dataset.wcDelivery !== status.dataset.wcDelivery ||
                        rows.length !== updates.length || doc.documentElement.lang !== document.documentElement.lang) return;
                    if (!busy()) {
                        for (const time of doc.querySelectorAll('.waComms time[datetime]')) {
                            time.title = time.textContent;
                            time.textContent = local.format(new Date(time.dateTime));
                        }
                        status.replaceChildren(...next.childNodes);
                        rows.forEach((row, i) => {
                            row.dataset.status = updates[i].dataset.status;
                            row.replaceChildren(...updates[i].childNodes);
                        });
                        list.querySelector('[data-wc-filters]').dispatchEvent(new Event('delivery'));
                        if (!next.hasAttribute('data-wc-poll')) {
                            status.removeAttribute('data-wc-poll');
                            return;
                        }
                    }
                } catch {
                    // The ordinary refresh link also works after a network error or expired session.
                    return;
                }
            }
            setTimeout(refresh, 15000);
        };
        setTimeout(refresh, 15000);
    }

    function init() {
        for (const root of document.querySelectorAll('.waComms:not([data-wc-ready])')) {
            root.dataset.wcReady = '1';
            const local = new Intl.DateTimeFormat(language, { dateStyle: 'short', timeStyle: 'short' });
            for (const time of root.querySelectorAll('time[datetime]')) {
                time.title = time.textContent;
                time.textContent = local.format(new Date(time.dateTime));
            }
            root.querySelectorAll('[data-wc-list]').forEach(bindList);
            root.querySelectorAll('[data-wc-compose]').forEach(bindCompose);
            trackDelivery(root, local);
        }
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
    else init();
})();
