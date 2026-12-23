(function () {
    'use strict';

    if (window.__liquidStackCalendarAdmin) window.__liquidStackCalendarAdmin.destroy();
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
                    empty.className = 'calendarAdmin-help'; empty.textContent = 'Aún no hay categorías. Puedes añadir una desde aquí.';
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

    function initialize(root) {
        root.querySelectorAll('[aria-invalid="true"]').forEach(revealField);
        root.addEventListener('invalid', function (event) { revealField(event.target); }, {capture: true, signal: runtime.signal});
        // Capture before progressive submit handlers. Retire only the previous
        // SSR success, preserving all current errors and the in-flight status.
        root.addEventListener('submit', function (event) {
            if (event.target instanceof HTMLFormElement && event.target.method.toLowerCase() === 'post') clearSavedNotice(root);
        }, {capture: true, signal: runtime.signal});
        root.querySelectorAll('select[data-calendar-end-mode]').forEach(function (mode) {
            var form = mode.closest('form');
            var ending = form && form.elements.namedItem('ends_local');
            var allDay = form && form.elements.namedItem('all_day');
            var action = form && form.elements.namedItem('action');
            function updateEnding() {
                var unknown = mode.querySelector('option[value="unknown"]');
                if (unknown && allDay) unknown.disabled = allDay.checked;
                if (allDay && allDay.checked && mode.value === 'unknown') mode.value = 'known';
                var moving = !action || action.value === 'move';
                mode.disabled = !moving;
                if (ending) { ending.disabled = !moving || mode.value === 'unknown'; ending.required = moving && mode.value === 'known'; }
            }
            mode.addEventListener('change', updateEnding, {signal: runtime.signal});
            if (allDay) allDay.addEventListener('change', updateEnding, {signal: runtime.signal});
            if (action) action.addEventListener('change', updateEnding, {signal: runtime.signal});
            updateEnding();
        });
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
            function recurrenceVisibility() {
                var options = root.querySelector('[data-calendar-recurrence-options]');
                var weekdays = root.querySelector('[data-calendar-weekdays]');
                if (options && frequency) options.hidden = frequency.value === 'none';
                if (weekdays && frequency) weekdays.hidden = frequency.value !== 'weekly';
            }
            if (frequency) frequency.addEventListener('change', recurrenceVisibility, {signal: runtime.signal});
            recurrenceVisibility();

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
            function markDirty() {
                dirty = true;
                announce(eventForm.querySelector('[data-calendar-dirty-status]'), 'Cambios sin guardar');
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
                announce(status, 'Guardando evento…');
                eventForm.querySelectorAll('[aria-invalid="true"]').forEach(function (input) { input.removeAttribute('aria-invalid'); });
                var data = new FormData(eventForm);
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
                    if (response.status === 401 || response.status === 403 || response.redirected) {
                        status.setAttribute('role', 'alert');
                        announce(status, 'Revisa tu sesión y permisos. Conservamos los datos en esta pestaña; no se ha confirmado el guardado.');
                        status.focus(); return;
                    }
                    if ((response.headers.get('content-type') || '').indexOf('application/json') === -1) throw new Error('unexpected_response');
                    var payload = await response.json();
                    if (!response.ok || payload.ok !== true) {
                        status.setAttribute('role', 'alert');
                        announce(status, typeof payload.message === 'string' ? payload.message : 'No se pudo guardar. Conservamos los datos; revisa los campos.');
                        markFieldErrors(eventForm, payload.field_errors, status);
                        status.focus(); return;
                    }
                    var redirect = sameOriginUrl(payload.redirect_url);
                    var expected = endpoint.pathname.replace(/\/events\/save$/, '/events/edit');
                    if (!redirect || redirect.pathname !== expected) throw new Error('invalid_redirect');
                    dirty = false; allowNavigation = true;
                    location.assign(redirect.href);
                } catch (error) {
                    status.setAttribute('role', 'alert');
                    announce(status, error.name === 'AbortError'
                        ? 'El guardado ha tardado demasiado. Conservamos los datos; puedes reintentar.'
                        : 'No se pudo confirmar el guardado. Conservamos los datos; revisa la conexión y reintenta.');
                    status.focus();
                } finally {
                    window.clearTimeout(timeout);
                    requests.delete(controller);
                    submitting = false;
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
                    announce(form.querySelector('[data-calendar-directory-status]'), 'Estamos guardando. Espera a la confirmación.');
                }
            }, {signal: runtime.signal});
            form.addEventListener('submit', async function (event) {
                if (!eventForm || !window.fetch || !window.FormData) return;
                event.preventDefault();
                if (activeRequest || !form.reportValidity()) return;
                var endpoint = sameOriginUrl(form.action);
                var status = form.querySelector('[data-calendar-directory-status]');
                if (!endpoint) { announce(status, 'No se puede guardar desde esta dirección.'); return; }
                var controller = new AbortController();
                activeRequest = controller;
                requests.add(controller);
                var timeout = window.setTimeout(function () { controller.abort(); }, 30000);
                var buttons = Array.from(form.querySelectorAll('button[type="submit"], input[type="submit"]'));
                var wasDisabled = buttons.map(function (button) { return button.disabled; });
                buttons.forEach(function (button) { button.disabled = true; });
                form.setAttribute('aria-busy', 'true');
                announce(status, 'Guardando…');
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
                        announce(status, typeof payload.message === 'string' ? payload.message : 'No se ha podido guardar. Revisa los datos.');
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
                    announce(status, 'Guardado y seleccionado.');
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
                        ? 'La petición ha tardado demasiado. Conservamos los datos; puedes reintentar.'
                        : 'No se pudo confirmar el guardado. Conservamos los datos; revisa la conexión y reintenta.');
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
        var imageUrl = sameOriginUrl(detail.thumbnail_url);
        if (preview && imageUrl) {
            var image = preview instanceof HTMLImageElement ? preview : preview.querySelector('img');
            if (!image) { image = document.createElement('img'); preview.replaceChildren(image); }
            image.src = imageUrl.href;
            image.alt = '';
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
