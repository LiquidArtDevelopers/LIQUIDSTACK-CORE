// Progressive enhancement of Commerce forms. The server owns every transition.
(() => {
    'use strict';
    const root = document.querySelector('.webadminShell-main');
    if (!root) return;
    const product = '[data-commerce-product]';
    const flashKey = 'commerce:after-save';
    const notices = {
        create: 'Borrador guardado. El producto aún no está publicado.',
        save: 'Producto guardado.',
        archived: 'Producto archivado. Ya no aparece en el catálogo.',
        active: 'Producto guardado y activo.',
        inactive: 'Producto guardado y retirado del catálogo.',
        category: 'Clasificación guardada.',
        photos: 'Imágenes guardadas.',
        attribute: 'Característica guardada.',
        taxonomy: 'Cambios guardados.'
    };
    const errors = {
        invalid: 'Revisa los campos obligatorios y el formato de los datos.',
        sku: 'Esa referencia ya está en uso. Elige otra o déjala en blanco.',
        category: 'Guarda primero la categoría principal en Clasificación.',
        availability: 'Para publicarlo, elige Disponible o Reservado. Si ya no está en venta, retíralo del catálogo.',
        media: 'Revisa la portada y el texto alternativo de cada imagen en los idiomas de la ficha.',
        duplicate: 'Esa dirección web ya está en uso. Cambia la última parte para distinguirla.',
        code: 'Ese código ya existe. Escribe otro diferente.',
        cycle: 'Una categoría no puede depender de sí misma ni de una de sus subcategorías.',
        taxonomy: 'Ya existe otro elemento con estos datos. Revisa el nombre, la dirección o el código.',
        stale: 'Esta ficha ha cambiado en otra sesión. Copia lo que quieras conservar y vuelve a abrirla antes de guardar.',
        missing: 'Este elemento ya no está disponible. Comprueba el catálogo antes de continuar.',
        forbidden: 'Comprueba tu sesión y tus permisos. Puedes copiar los cambios antes de volver a entrar.',
        unavailable: 'No se pudo confirmar el guardado. Comprueba el listado antes de volver a intentarlo.'
    };

    function action(text, tone = '') {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'webadminAction' + (tone ? ' webadminAction--' + tone : '');
        button.textContent = text;
        return button;
    }

    function confirmAction(owner, message, accept, callback) {
        if (owner.querySelector('dialog.commerceConfirm[open]')) return;
        if (typeof HTMLDialogElement !== 'function' || !HTMLDialogElement.prototype.showModal) {
            if (window.confirm(message)) callback();
            return;
        }
        const dialog = document.createElement('dialog');
        dialog.className = 'webadminDialog commerceConfirm';
        dialog.setAttribute('aria-label', message);
        const title = document.createElement('h2');
        title.textContent = message;
        const buttons = document.createElement('div');
        buttons.className = 'webadminCommerce-actions';
        const keep = action('Seguir editando');
        const ok = action(accept, 'danger');
        buttons.append(keep, ok);
        dialog.append(title, buttons);
        owner.append(dialog);
        keep.onclick = () => dialog.close();
        ok.onclick = () => dialog.close('ok');
        dialog.addEventListener('close', () => {
            dialog.remove();
            if (dialog.returnValue === 'ok') callback();
        }, {once: true});
        dialog.showModal();
    }

    function notice(area, message, error = false) {
        const box = document.createElement('p');
        box.className = 'commerceNotice';
        box.setAttribute('role', error ? 'alert' : 'status');
        box.tabIndex = -1;
        box.textContent = message;
        area.querySelector(':scope > .commerceNotice')?.remove();
        area.prepend(box);
        if (error) box.focus();
    }

    // Only a receipt code and destination are retained, never form data or tokens.
    function showReceipt() {
        let saved;
        try {
            saved = JSON.parse(sessionStorage.getItem(flashKey));
            sessionStorage.removeItem(flashKey);
        } catch { return; }
        if (!saved || saved.to !== location.pathname + location.search ||
            !Object.hasOwn(notices, saved.code) || Date.now() - saved.at > 60000) return;
        const editor = root.querySelector(product);
        const area = editor || root.querySelector('.webadminCommerce');
        if (!area) return;
        if (editor) {
            const panel = saved.code === 'create' ? (editor.querySelector('[data-webadmin-panel="Clasificación"]') ? 'Clasificación' : 'Venta')
                : saved.code === 'photos' ? 'Imágenes' : 'Clasificación';
            goTo(editor, panel);
        }
        notice(area, notices[saved.code]);
    }

    function goTo(editor, panel) {
        const buttons = editor.querySelectorAll(':scope > .webadminSwitch button');
        Array.from(buttons).find(b => b.textContent === panel)?.click();
    }

    function reveal(field, message) {
        for (let parent = field.parentElement; parent; parent = parent.parentElement) {
            if (parent instanceof HTMLDetailsElement) parent.open = true;
        }
        field.setCustomValidity(message);
        field.reportValidity();
        field.addEventListener('input', () => field.setCustomValidity(''), {once: true});
    }

    function priceValue(value) {
        const price = value.trim();
        // Only accept grouped thousands when the decimal comma is explicit.
        // Treat ambiguous input such as 12.345 as an error, never round it.
        if (/^[1-9]\d{0,2}(?:\.\d{3})+,\d{1,2}$/.test(price)) {
            return price.replace(/\./g, '').replace(',', '.');
        }
        return price.replace(',', '.');
    }

    function formatted(field) {
        if (!field.form || !field.closest('.webadminCommerce')) return;
        if (field.name === 'currency') field.value = field.value.toUpperCase();
        const code = field.form.elements.namedItem('code');
        if (!(code instanceof HTMLInputElement) || code.defaultValue !== '') return;
        if (field === code) code.dataset.manual = code.value ? 'true' : '';
        const base = field.form.querySelector('input[name=name],input[name=title],input[name^="labels["]');
        if (field !== base || code.dataset.manual) return;
        const value = field.value.normalize('NFD').replace(/[\u0300-\u036f]/g, '')
            .toLowerCase().replace(/[^a-z0-9]+/g, '-').slice(0, 180).replace(/^-|-$/g, '');
        code.value = value.replace(/-/g, '_').replace(/^(\d)/, 'op_$1').slice(0, 64);
        code.setCustomValidity('');
    }
    root.addEventListener('input', event => formatted(event.target));

    function validText(form, panel = form) {
        const limits = { title: 240, name: 180, sku: 100, slug: 180, summary: 2000, description: 200000,
            alts: 500, alt_text: 500, caption: 2000, captions: 2000 };
        for (const field of panel.querySelectorAll('input:not([type=hidden]), textarea, select')) {
            if (!field.willValidate) continue;
            const key = field.name.split('[')[0];
            if (key === 'price') field.value = priceValue(field.value);
            if (field.validity.patternMismatch) {
                const suggestion = {
                    price: 'Escribe un precio como 12500,50, sin símbolo de moneda y con un máximo de dos decimales.',
                    slug: 'Usa letras minúsculas sin tildes, números y guiones entre palabras.',
                    code: 'Empieza por una letra. Usa hasta 64 minúsculas, números o guiones bajos.',
                    currency: 'Escribe tres letras, por ejemplo EUR para euros.'
                };
                if (Object.hasOwn(suggestion, key)) {
                    reveal(field, suggestion[key]);
                    return false;
                }
            }
            // Validate one control at a time. Native validation of the whole
            // form can try to focus several collapsed panels simultaneously.
            if (!field.validity.valid) {
                for (let parent = field.parentElement; parent; parent = parent.parentElement) {
                    if (parent instanceof HTMLDetailsElement) parent.open = true;
                }
                field.reportValidity();
                return false;
            }
            if (field.required && !field.value.trim()) {
                reveal(field, 'Escribe un valor para este campo.');
                return false;
            }
            if (Object.hasOwn(limits, key) && new TextEncoder().encode(field.value).length > limits[key]) {
                reveal(field, 'El texto es demasiado largo. Acórtalo un poco para poder guardarlo.');
                return false;
            }
        }
        return true;
    }

    function prepareMedia(photos) {
        const library = photos.querySelector('[data-commerce-library]');
        const choices = Array.from(library?.querySelectorAll('.commercePhoto') || []);
        if (choices.length > 6) {
            const filter = document.createElement('input');
            filter.type = 'search';
            filter.placeholder = 'Buscar imagen por nombre';
            filter.setAttribute('aria-label', filter.placeholder);
            const count = document.createElement('small');
            count.setAttribute('role', 'status');
            library.querySelector('summary').after(filter, count);
            const fold = text => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
            const apply = () => {
                const query = fold(filter.value.trim());
                let shown = 0;
                for (const row of choices) {
                    row.hidden = row.querySelector('select').value === 'none'
                        && !fold(row.querySelector('summary span').textContent).includes(query);
                    if (!row.hidden) shown++;
                }
                count.textContent = shown ? shown + ' de ' + choices.length : 'Sin coincidencias';
            };
            filter.addEventListener('keydown', event => {
                if (event.key === 'Enter') event.preventDefault();
            });
            filter.addEventListener('input', apply);
            filter.form.addEventListener('reset', () => { filter.value = ''; apply(); });
            apply();
        }
        const roles = Array.from(photos.querySelectorAll('select[name^="roles["]'));
        function update(select) {
            const row = select.closest('details');
            const alt = row.querySelector('input[name^="alts["]');
            alt.required = select.value !== 'none';
            // Keep the input names in the payload. The server verifies all keys.
            for (const field of [alt, row.querySelector('textarea')]) {
                field.closest('p').hidden = !alt.required;
                field.readOnly = !alt.required;
            }
            alt.setCustomValidity('');
            const summary = row.querySelector('summary');
            let badge = summary.querySelector('.webadminCommerce-badge');
            if (!badge) {
                badge = document.createElement('span');
                badge.className = 'webadminCommerce-badge webadminCommerce-badge--success';
                summary.append(badge);
            }
            badge.hidden = select.value === 'none';
            badge.textContent = select.selectedOptions[0].textContent;
        }
        roles.forEach(role => {
            update(role);
            role.addEventListener('change', () => {
                roles.forEach(other => other.setCustomValidity(''));
                update(role);
            });
        });
        return () => {
            const covers = roles.filter(r => r.value === 'cover');
            const gallery = roles.filter(r => r.value === 'gallery');
            if (covers.length > 1) {
                reveal(covers[1], 'Ya hay una portada. Cambia el uso de una de las dos imágenes.');
                return false;
            }
            const max = Number(photos.dataset.commerceImages);
            if (gallery.length > max) {
                reveal(gallery[max], 'La galería admite hasta ' + max + ' imágenes.');
                return false;
            }
            return true;
        };
    }

    function prepareCreation(editor, form) {
        const bar = editor.querySelector(':scope > .webadminSwitch');
        if (!bar) return;
        const [first, second] = bar.querySelectorAll('button');
        const save = form.querySelector('button[type=submit]');
        const cancel = form.querySelector('[data-webadmin-dialog-close]');
        const next = action('Siguiente', 'primary');
        const previous = action('Atrás');
        save.before(previous);
        cancel.after(next);
        const step = document.createElement('p');
        step.className = 'commerceProgress';
        step.setAttribute('role', 'status');
        bar.replaceWith(step);
        function show(firstPage) {
            (firstPage ? first : second).click();
            step.textContent = firstPage ? 'Paso 1 de 2 · Ficha' : 'Paso 2 de 2 · Venta';
            save.hidden = previous.hidden = firstPage;
            next.hidden = cancel.hidden = !firstPage;
        }
        function advance() {
            if (!validText(form, form.querySelector('[data-webadmin-panel="Ficha"]'))) return;
            show(false);
            form.elements.price.focus();
        }
        next.onclick = advance;
        previous.onclick = () => { show(true); form.elements.title.focus(); };
        form.addEventListener('submit', event => {
            if (!save.hidden) return;
            event.preventDefault();
            advance();
        });
        form.addEventListener('invalid', event => {
            show(event.target.closest('[data-webadmin-panel]')?.dataset.webadminPanel === 'Ficha');
        }, true);
        show(true);
    }

    function prepareSale(editor, form) {
        const status = form.elements.status;
        const availability = form.elements.availability;
        const save = form.querySelector('button[type=submit]');
        const caption = editor.querySelector('[data-commerce-visibility]');
        const labels = {
            draft: 'El borrador no aparece en el catálogo.',
            inactive: 'Se ocultará hasta que vuelvas a activarlo.',
            archived: 'Se retirará del catálogo y conservará sus datos.',
            active: caption.hasAttribute('data-store-closed')
                ? 'Producto activo. El catálogo público está desactivado.' : 'Visible en el catálogo.'
        };
        const restricted = form.querySelector('[data-commerce-restricted]');
        let autoRetired = false;
        function update() {
            const active = status.value === 'active';
            const missing = editor.querySelector('select[name=canonical]')?.value === '';
            const unavailable = ['sold', 'unavailable'].includes(availability.value);
            caption.textContent = active && unavailable ? errors.availability
                : active && missing ? errors.category : labels[status.value];
            save.disabled = status.value === caption.dataset.restricted;
            if (restricted) restricted.hidden = !save.disabled;
            save.textContent = status.value === 'archived' && status.value !== status.dataset.initial
                ? 'Archivar producto' : active && status.dataset.initial !== 'active'
                    ? 'Activar producto' : !active && status.dataset.initial === 'active'
                        ? 'Retirar del catálogo' : 'Guardar producto';
        }
        status.dataset.initial = status.value;
        status.addEventListener('change', () => { autoRetired = false; update(); });
        availability.addEventListener('change', () => {
            const unavailable = ['sold', 'unavailable'].includes(availability.value);
            if (status.value === 'active' && unavailable && caption.dataset.restricted !== 'active') {
                status.value = 'inactive';
                autoRetired = true;
            } else if (autoRetired && !unavailable) {
                status.value = 'active';
                autoRetired = false;
            }
            update();
        });
        update();
    }

    function prepareCategory(form, editor) {
        const primary = form.elements.canonical;
        const extras = form.querySelector('[data-commerce-extras]');
        function update() {
            if (!extras) return;
            extras.hidden = primary.options.length <= 2;
            extras.querySelectorAll('input').forEach(input => {
                input.disabled = input.value === primary.value;
                input.closest('label').hidden = input.disabled;
            });
        }
        primary.addEventListener('change', update);
        update();

        const add = form.querySelector('[data-commerce-add-category]');
        const dialog = editor.querySelector('dialog.commerceQuickCategory');
        if (!add || !dialog?.showModal) return;
        const quick = dialog.querySelector('form');
        quick.querySelector('details').open = false;
        add.hidden = false;
        add.onclick = () => {
            dialog.showModal();
            if (!matchMedia('(pointer:coarse)').matches) quick.elements.namedItem('name').focus();
        };
        function close() {
            quick.reset();
            for (const field of quick.elements) field.setCustomValidity('');
            quick.querySelector('details').open = false;
            quick.querySelector('.commerceNotice')?.remove();
            dialog.close();
        }
        quick.querySelector('[data-commerce-cancel-category]').onclick = close;
        dialog.addEventListener('cancel', event => {
            event.preventDefault();
            if (!dialog.inert) close();
        });
        quick.addEventListener('submit', async event => {
            event.preventDefault();
            if (dialog.inert || !validText(quick)) return;
            const name = quick.elements.namedItem('name').value.trim();
            const id = await persist(quick, editor, true);
            if (!id) return;
            primary.add(new Option(name, id));
            if (extras) {
                const label = document.createElement('label');
                const input = document.createElement('input');
                input.type = 'checkbox';
                input.name = 'categories[]';
                input.value = id;
                label.append(input, name);
                extras.querySelector('.commerceChoices').append(label);
            }
            primary.value = id;
            primary.dispatchEvent(new Event('change', {bubbles: true}));
            close();
            primary.focus();
            notice(form, 'Categoría creada. ' + (extras
                ? 'Guarda la clasificación para asignarla al producto.' : 'Se asignará al guardar el borrador.'));
        });
    }

    function bindProduct(editor) {
        if (editor.dataset.commerceReady) return;
        editor.dataset.commerceReady = '1';
        const form = editor.querySelector('form[data-webadmin-panel-group]');
        editor.querySelectorAll('form').forEach(item => { item.noValidate = true; });
        const category = editor.querySelector('select[name=canonical]')?.form;
        const photos = editor.querySelector('[data-commerce-images]');
        const checkPhotos = photos ? prepareMedia(photos) : () => true;
        const creating = editor.dataset.commerceProduct === 'new';
        editor.querySelector('[data-commerce-address]').open = false;
        if (creating) prepareCreation(editor, form);
        else prepareSale(editor, form);
        if (category) prepareCategory(category, editor);

        // Compare the entire form with its initial state, including auto-filled
        // controls, checkboxes and selects whose first option was implicit.
        const initial = new Map(Array.from(editor.querySelectorAll('form'), f => [f, serialize(f)]));
        const dirty = except => Array.from(initial).find(([f, state]) => f !== except && state !== serialize(f));
        function sectionName(item) {
            return item === form ? 'Ficha y Venta' : item.closest('[data-webadmin-panel]')?.dataset.webadminPanel;
        }
        // Ficha and Venta share one form. Other panels are saved independently.
        // Never allow two dirty forms to block one another or silently lose data.
        editor.querySelector(':scope > .webadminSwitch')?.addEventListener('click', event => {
            const button = event.target.closest('button');
            const pending = dirty();
            if (!button || !pending || button.getAttribute('aria-pressed') === 'true') return;
            const target = Array.from(editor.querySelectorAll('[data-webadmin-panel]'))
                .find(panel => panel.dataset.webadminPanel === button.textContent);
            if (!target || target.closest('form') === pending[0]) return;
            event.stopImmediatePropagation();
            confirmAction(editor, 'Hay cambios sin guardar en ' + sectionName(pending[0]) + '. ¿Quieres descartarlos?',
                'Descartar y continuar', () => {
                    for (const item of initial.keys()) {
                        item.reset();
                        for (const field of item.elements) {
                            if (field.willValidate) field.setCustomValidity('');
                            if (field.tagName === 'SELECT') field.dispatchEvent(new Event('change'));
                        }
                        item.querySelector('.commerceNotice')?.remove();
                    }
                    button.click();
                });
        }, true);
        let busy = false;
        let leaving = false;
        function beforeUnload(event) {
            if (!leaving && editor.isConnected && (busy || dirty())) {
                event.preventDefault();
                event.returnValue = '';
            }
        }
        window.addEventListener('beforeunload', beforeUnload);
        function restore() { leaving = false; }
        window.addEventListener('pageshow', restore);
        const outer = editor.closest('dialog');
        outer?.addEventListener('close', () => {
            window.removeEventListener('beforeunload', beforeUnload);
            window.removeEventListener('pageshow', restore);
        }, {once:true});
        editor.addEventListener('webadmin:dialog-before-close', event => {
            if (event.target !== editor || (!busy && !dirty())) return;
            event.preventDefault();
            if (!busy) confirmAction(editor, '¿Descartar los cambios sin guardar?', 'Descartar cambios', () => outer.close());
        });
        editor.addEventListener('click', event => {
            const link = event.target.closest('a');
            if (!link || event.defaultPrevented || (outer && link.hasAttribute('data-webadmin-dialog-close'))
                || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || link.target === '_blank') return;
            if (busy) { event.preventDefault(); return; }
            if (dirty()) {
                event.preventDefault();
                confirmAction(editor, '¿Salir sin guardar los cambios?', 'Descartar y salir', () => {
                    leaving = true;
                    location.assign(link.href);
                });
            }
        });
        const status = form.elements.status;
        editor.addEventListener('submit', event => {
            if (event.defaultPrevented) return;
            event.preventDefault();
            const sending = event.target;
            if (busy || !validText(sending) || (photos?.contains(sending) && !checkPhotos())) return;
            if (sending === form && sending.querySelector('[type=submit]').disabled) return;
            if (sending === form && status?.value === 'active') {
                if (['sold', 'unavailable'].includes(form.elements.availability.value)) {
                    goTo(editor, 'Venta');
                    notice(sending, errors.availability, true);
                    return;
                }
                if (category && !category.elements.canonical.value) {
                    goTo(editor, 'Venta');
                    status.value = status.dataset.initial;
                    status.dispatchEvent(new Event('change'));
                    notice(sending, errors.category, true);
                    return;
                }
            }
            const save = () => {
                if (busy) return;
                busy = true;
                persist(sending, editor).then(destination => {
                    busy = false;
                    if (destination) {
                        leaving = true;
                        location.assign(destination);
                    }
                });
            };
            const pending = dirty(sending);
            if (pending) {
                confirmAction(editor, 'Si guardas este apartado se perderán los cambios de los demás. ¿Quieres continuar?',
                    'Guardar solo este apartado', save);
            } else if (sending === form && status?.value === 'archived' && status.dataset.initial !== 'archived') {
                confirmAction(editor, '¿Archivar este producto y retirarlo del catálogo?', 'Archivar producto', save);
            } else if (sending === form && status?.dataset.initial === 'active' && status.value !== 'active') {
                confirmAction(editor, '¿Retirar este producto del catálogo público?', 'Retirar del catálogo', save);
            } else save();
        });
    }

    function serialize(form) {
        return new URLSearchParams(new FormData(form)).toString();
    }

    function receipt(form) {
        const path = new URL(form.action).pathname;
        if (path.includes('/taxonomies/') && !path.includes('/products/')) return 'taxonomy';
        if (path.endsWith('/products/create')) return 'create';
        if (path.endsWith('/taxonomies/save')) return 'category';
        if (path.endsWith('/attributes/save')) return 'attribute';
        if (path.includes('/media/')) return 'photos';
        return {active:'active', archived:'archived', inactive:'inactive'}[form.elements.status?.value] || 'save';
    }

    async function persist(form, owner, quickCategory = false) {
        const data = new URLSearchParams(new FormData(form));
        const url = new URL(form.action);
        const code = receipt(form);
        const submit = form.querySelector('[type=submit]');
        const label = submit?.textContent;
        const abort = new AbortController();
        const timeout = setTimeout(() => abort.abort(), 20000);
        const holder = form.closest('dialog') || owner;
        holder.inert = true;
        owner.setAttribute('aria-busy', 'true');
        if (submit) submit.textContent = 'Guardando…';
        let error = 'unavailable';
        try {
            const res = await fetch(url, {method: 'POST', mode: 'same-origin', cache: 'no-store',
                headers: quickCategory ? {Accept: 'application/json'} : {},
                body: data, signal: abort.signal});
            if (quickCategory && res.status === 201 && !res.redirected) {
                const item = await res.json();
                if (typeof item.id !== 'string' || !/^[a-f0-9-]{36}$/i.test(item.id)) throw new Error();
                return item.id;
            }
            const dest = new URL(res.url);
            const base = url.pathname.substring(0, url.pathname.lastIndexOf('/commerce/') + 9);
            const expected = code === 'taxonomy' ? base + '/taxonomies'
                : ['create','category','attribute','photos'].includes(code) ? base + '/products/edit' : base;
            if (!quickCategory && res.ok && res.redirected && dest.origin === location.origin && dest.pathname === expected) {
                // Editing in the list dialog should keep the search and page.
                if (expected === base && location.pathname === base) dest.search = location.search;
                try {
                    sessionStorage.setItem(flashKey, JSON.stringify({
                        code, to: dest.pathname + dest.search, at: Date.now()
                    }));
                } catch { /* Optional, the redirect still works. */ }
                return dest.href;
            }
            error = res.headers.get('X-Commerce-Error') ||
                (res.redirected || [401,403].includes(res.status) ? 'forbidden' :
                    res.status === 409 ? (code === 'taxonomy' ? 'taxonomy' : 'stale')
                        : [400,422].includes(res.status) ? 'invalid' : 'unavailable');
        } catch { /* A lost response isn't proof that the server rolled back. */ }
        finally {
            clearTimeout(timeout);
            holder.inert = false;
            owner.removeAttribute('aria-busy');
            if (submit) submit.textContent = label;
        }
        if (!Object.hasOwn(errors, error)) error = 'unavailable';
        const field = error === 'sku' ? form.elements.sku : error === 'duplicate' ? form.elements.slug
            : error === 'code' ? form.elements.code : null;
        if (field && field.willValidate) reveal(field, errors[error]);
        else notice(form, errors[error], true);
        return false;
    }

    function bindInquiry(detail) {
        const form = detail.querySelector('form[data-commerce-reply]');
        if (!form || form.dataset.ready) return;
        form.dataset.ready = 'true';
        const dialog = detail.closest('dialog');
        const panel = form.closest('details');
        const subject = form.elements.subject;
        const message = form.elements.message;
        const submit = form.querySelector('button[type=submit]');
        const cancel = form.querySelector('[data-commerce-reply-cancel]');
        const receipt = detail.querySelector('#reply-queued');
        let busy = false;
        let done = false;
        const dirty = () => !done && (subject.value !== subject.defaultValue || message.value !== '');
        function beforeUnload(event) {
            if (busy || dirty()) {
                event.preventDefault();
                event.returnValue = '';
            }
        }
        window.addEventListener('beforeunload', beforeUnload);
        dialog?.addEventListener('close', () => window.removeEventListener('beforeunload', beforeUnload), {once:true});
        detail.addEventListener('webadmin:dialog-before-close', event => {
            if (event.target !== detail || (!busy && !dirty())) return;
            event.preventDefault();
            if (!busy) confirmAction(detail, '¿Descartar la respuesta sin enviar?', 'Descartar respuesta', () => dialog.close());
        });
        cancel.hidden = false;
        cancel.onclick = () => {
            const discard = () => {
                form.reset();
                subject.setCustomValidity('');
                message.setCustomValidity('');
                form.querySelector('.commerceNotice')?.remove();
                panel.open = false;
                panel.querySelector('summary').focus();
            };
            if (dirty()) confirmAction(detail, '¿Descartar la respuesta sin enviar?', 'Descartar respuesta', discard);
            else discard();
        };
        panel.addEventListener('toggle', () => {
            if (panel.open && !busy && !matchMedia('(pointer:coarse)').matches) message.focus();
        });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (busy || done) return;
            if (!subject.value.trim()) return reveal(subject, 'Escribe un asunto.');
            if (new TextEncoder().encode(subject.value.trim()).length > 255) {
                return reveal(subject, 'Acorta el asunto para poder enviarlo.');
            }
            if (!message.value.trim()) return reveal(message, 'Escribe la respuesta.');
            const body = new URLSearchParams(new FormData(form));
            const abort = new AbortController();
            const timeout = setTimeout(() => abort.abort(), 20000);
            busy = true;
            form.inert = true;
            form.setAttribute('aria-busy', 'true');
            submit.textContent = 'Encolando…';
            let error = 'No se pudo confirmar el envío. Reintenta desde este formulario para evitar duplicados.';
            try {
                const res = await fetch(form.action, {method: 'POST', mode: 'same-origin', cache: 'no-store',
                    headers: {Accept: 'application/json'}, body, signal: abort.signal});
                if (!res.redirected && res.status === 202 && (await res.json()).queued === true) {
                    done = true;
                } else if (res.redirected || [401,403].includes(res.status)) {
                    error = errors.forbidden;
                } else if (res.status === 409) {
                    error = res.headers.get('X-Commerce-Error') === 'reply_failed'
                        ? 'El envío de la respuesta falló. Vuelve a abrir la solicitud para redactar otra respuesta.'
                        : 'Ya se tramitó otra respuesta desde este formulario. Vuelve a abrir la solicitud.';
                } else if (res.status === 404) {
                    error = errors.missing;
                } else if ([400,422].includes(res.status)) {
                    error = 'Revisa el asunto y el mensaje. Mantén el asunto en una sola línea.';
                }
            } catch { /* Retry with the same operation ID, including after a timeout. */ }
            finally {
                clearTimeout(timeout);
                busy = false;
                form.inert = false;
                form.removeAttribute('aria-busy');
                submit.textContent = 'Enviar respuesta';
            }
            if (!done) return notice(form, error, true);
            form.reset();
            panel.hidden = true;
            receipt.textContent = receipt.dataset.confirmation;
            receipt.tabIndex = -1;
            receipt.focus();
        });
    }

    root.querySelectorAll('.commerceInquiry').forEach(bindInquiry);
    root.addEventListener('webadmin:dialog-open', event => {
        if (event.target.matches('.commerceInquiry')) bindInquiry(event.target);
        if (event.target.matches(product)) bindProduct(event.target);
    });
    // Chrome can issue a non-cancelable dialog cancel after repeated Escape
    // presses. Use the same guarded exit as the close button for editors.
    root.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || event.defaultPrevented || event.isComposing) return;
        const dialog = event.target.closest('dialog[open]');
        if (!dialog || dialog.classList.contains('commerceConfirm') ||
            !dialog.querySelector(':scope > [data-commerce-product], :scope > .commerceInquiry, :scope > [data-webadmin-dialog-body] form')) return;
        if (!dialog.closest('.webadminCommerce--taxonomy') && !dialog.querySelector(product + ',.commerceInquiry')) return;
        event.preventDefault();
        if (!event.repeat) dialog.querySelector(':scope > .webadminDialog-close')?.click();
    });
    root.querySelectorAll(product).forEach(bindProduct);
    const taxonomy = root.querySelector('.webadminCommerce--taxonomy');
    const originals = new Map();
    const changed = f => originals.has(f) && originals.get(f) !== serialize(f);
    taxonomy?.querySelectorAll('form[method=post]').forEach(form => {
        form.noValidate = true;
        originals.set(form, serialize(form));
        form.querySelectorAll('[data-commerce-auto]').forEach(details => { details.open = false; });
    });
    taxonomy?.addEventListener('webadmin:dialog-before-close', event => {
        if (taxonomy.hasAttribute('aria-busy')) {
            event.preventDefault();
            return;
        }
        const forms = Array.from(event.target.querySelectorAll('form'));
        if (!forms.some(changed)) return;
        event.preventDefault();
        confirmAction(event.target, '¿Descartar los cambios sin guardar?', 'Descartar cambios', () => {
            for (const form of forms) {
                form.reset();
                for (const field of form.elements) {
                    field.setCustomValidity?.('');
                    delete field.dataset.manual;
                }
                form.querySelector('.commerceNotice')?.remove();
            }
            event.target.closest('dialog').close();
        });
    });
    root.addEventListener('submit', event => {
        const form = event.target;
        const scope = form.closest('.webadminCommerce--taxonomy');
        if (!scope || event.defaultPrevented || form.method !== 'post') return;
        event.preventDefault();
        if (scope.hasAttribute('aria-busy') || !validText(form)) return;
        const save = () => persist(form, scope).then(dest => { if (dest) location.assign(dest); });
        if (Array.from(originals.keys()).some(other => other !== form && changed(other))) {
            confirmAction(form, 'Si guardas este apartado se perderán los cambios de los demás. ¿Quieres continuar?',
                'Guardar solo este apartado', save);
        } else save();
    });
    showReceipt();
})();
