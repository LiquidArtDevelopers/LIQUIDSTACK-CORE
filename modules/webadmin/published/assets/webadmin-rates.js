(() => {
    'use strict';
    const index = document.querySelector('[data-rates-index]');
    if (index) {
        const input = index.querySelector('[data-rates-search]');
        const normal = (value) => value.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase().trim();
        input.addEventListener('input', () => {
            const query = normal(input.value);
            let visible = 0;
            index.querySelectorAll('[data-rates-category]').forEach((section) => {
                const category = normal(section.querySelector('h2').textContent);
                section.querySelectorAll('li').forEach((card) => {
                    card.hidden = !normal(category + ' ' + card.textContent).includes(query);
                    if (!card.hidden) visible++;
                });
                section.hidden = !section.querySelector('li:not([hidden])');
            });
            index.querySelector('[data-rates-results]').textContent = query
                ? (visible ? visible + (visible === 1 ? ' grupo' : ' grupos') : 'No hay resultados. Prueba con otro nombre.')
                : '';
        });
    }

    const form = document.querySelector('[data-rates-editor]');
    const dialog = form?.querySelector('dialog');
    if (!dialog) return;
    const inputs = [...form.querySelectorAll('[data-rate]')];
    const amounts = new Map(inputs.map((input) => [input.dataset.rate, input]));
    const totals = JSON.parse(form.dataset.rateTotals || '[]');
    const review = form.querySelector('[type=submit]');
    const discard = form.querySelector('[type=reset]');
    const save = dialog.querySelector('[data-rate-save]');
    const cancel = dialog.querySelector('[data-rate-cancel]');
    const message = form.querySelector('[data-rates-message]');
    const failure = dialog.querySelector('[data-rate-failure]');
    const savedKey = 'rates.saved.' + location.pathname + '.' + form.elements.group.value;
    let saving = false;
    let dirty = false;
    let payload;
    try {
        const success = sessionStorage.getItem(savedKey);
        sessionStorage.removeItem(savedKey);
        if (success) {
            message.textContent = success;
            message.focus();
        }
    } catch { /* Storage is optional for the post-save announcement. */ }

    function parse(value) {
        const raw = value.trim();
        if (!/^[0-9]{1,6}(?:[.,][0-9]{1,2})?$/.test(raw)) return null;
        const [euros, cents = ''] = raw.split(/[.,]/);
        return Number(euros) + ',' + cents.padEnd(2, '0');
    }

    // Informative preview only. The server independently recomputes all totals in cents.
    function appendTotals(summary) {
        const format = (cents) => (cents / 100).toFixed(2).replace('.', ',') + ' €';
        for (const formula of totals) {
            const fields = Object.keys(formula);
            if (!fields.some((key) => Object.hasOwn(payload, key))) continue;
            let before = 0;
            let after = 0;
            const parts = [];
            for (const key of fields) {
                const input = amounts.get(key);
                const value = parse(input.value);
                if (!value) {
                    input.closest('[data-rate-row]').querySelector('[data-rate-error]').textContent = 'Este importe es necesario para calcular el total.';
                    input.setAttribute('aria-invalid', 'true');
                    input.focus();
                    return false;
                }
                const cents = Number(value.replace(',', ''));
                const units = formula[key];
                before += input.dataset.initial ? Number(input.dataset.initial.replace(',', '')) * units : NaN;
                after += cents * units;
                parts.push((units > 1 ? units + ' × ' : '') + format(cents));
            }
            if (after > 99999999) {
                const input = amounts.get(fields.find((key) => Object.hasOwn(payload, key)));
                input.closest('[data-rate-row]').querySelector('[data-rate-error]').textContent = 'El total calculado supera los 999.999,99 €.';
                input.setAttribute('aria-invalid', 'true');
                input.focus();
                return false;
            }
            const item = document.createElement('li');
            const title = document.createElement('strong');
            title.textContent = 'Total calculado · ' + parts.join(' + ');
            item.append(title, document.createTextNode((Number.isFinite(before) ? format(before) + ' → ' : '') + format(after)));
            summary.append(item);
        }
        return true;
    }

    function update(report = false) {
        const changes = {};
        let invalid = null;
        let count = 0;
        for (const input of inputs) {
            const row = input.closest('[data-rate-row]');
            const d = input.dataset;
            const restore = d.restore === '1';
            const amount = parse(input.value);
            const changed = restore || d.keep === '1' || (input.value !== d.initial && amount !== d.initial);
            let problem = '';
            if (changed) {
                count++;
                if (restore) changes[d.rate] = '';
                else if (amount === null) problem = 'Escribe un importe no negativo con hasta dos decimales.';
                else changes[d.rate] = amount;
            } else if ('previous' in d) {
                problem = 'Confirma si deseas conservar el importe anterior o usar el de origen.';
            }
            if (problem && !invalid) invalid = input;
            const showError = problem && (report || changed);
            input.setAttribute('aria-invalid', showError ? 'true' : 'false');
            row.querySelector('[data-rate-error]').textContent = showError ? problem : '';
            row.querySelector('[data-rate-undo]').hidden = !changed;
            row.classList.toggle('is-changed', changed);
        }
        dirty = count > 0;
        review.disabled = discard.disabled = !dirty || saving;
        form.querySelector('[data-rate-count]').textContent = count
            ? count + (count === 1 ? ' cambio pendiente' : ' cambios pendientes') : 'Sin cambios';
        if (report && invalid) invalid.focus();
        return invalid ? null : changes;
    }

    for (const input of inputs) {
        const row = input.closest('[data-rate-row]');
        const d = input.dataset;
        const clear = () => {
            delete d.restore;
            delete d.keep;
        };
        input.addEventListener('input', () => {
            clear();
            message.textContent = '';
            update();
        });
        row.querySelector('[data-rate-undo]').addEventListener('click', () => {
            clear();
            input.value = d.initial;
            input.focus();
            update();
        });
        row.querySelector('[data-rate-restore]')?.addEventListener('click', () => {
            clear();
            d.restore = '1';
            input.value = d.base;
            update();
        });
        row.querySelector('[data-rate-keep]')?.addEventListener('click', () => {
            clear();
            d.keep = '1';
            input.value = d.previous;
            update();
        });
    }

    form.addEventListener('reset', (event) => {
        event.preventDefault();
        if (!dirty || !window.confirm('¿Descartar todos los cambios de esta tarifa?')) return;
        for (const input of inputs) {
            input.value = input.dataset.initial;
            delete input.dataset.restore;
            delete input.dataset.keep;
        }
        update();
    });
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        if (saving || dialog.open || !dirty) return;
        payload = update(true);
        if (!payload) return;
        const summary = dialog.querySelector('[data-rate-summary]');
        summary.replaceChildren();
        for (const input of inputs) {
            const d = input.dataset;
            if (!(d.rate in payload)) continue;
            const line = document.createElement('li');
            const title = document.createElement('strong');
            title.textContent = input.labels[0].textContent;
            const before = d.initial ? d.initial + ' €' : d.origin;
            const after = payload[d.rate] ? payload[d.rate] + ' €' : d.origin;
            line.append(title, document.createTextNode(before + ' → ' + after));
            summary.append(line);
        }
        if (!appendTotals(summary)) return;
        failure.textContent = '';
        dialog.showModal();
        cancel.focus();
    });
    cancel.addEventListener('click', () => dialog.close());
    dialog.addEventListener('cancel', (event) => { if (saving) event.preventDefault(); });
    save.addEventListener('click', async () => {
        if (saving || !dialog.open || !payload) return;
        const data = new URLSearchParams(new FormData(form));
        data.set('changes', JSON.stringify(payload));
        saving = save.disabled = cancel.disabled = true;
        save.textContent = 'Publicando…';
        failure.textContent = '';
        try {
            const response = await fetch(form.action, {
                method: 'POST', credentials: 'same-origin', body: data, redirect: 'error',
                headers: { Accept: 'application/json' },
            });
            const result = await response.json();
            if (!response.ok || !result.ok) {
                failure.textContent = result.message || 'No se ha podido confirmar la publicación.';
                return;
            }
            dirty = false;
            const text = result.message + ' Versión ' + result.revision + '.';
            message.textContent = text;
            try { sessionStorage.setItem(savedKey, text); } catch { /* optional */ }
            dialog.close();
            location.reload();
        } catch {
            failure.textContent = 'Comprueba la conexión y la versión publicada antes de reintentar. Conservamos tus cambios.';
        } finally {
            saving = save.disabled = cancel.disabled = false;
            save.textContent = 'Publicar tarifas';
        }
    });
    window.addEventListener('beforeunload', (event) => {
        if (dirty) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
    update();
})();
