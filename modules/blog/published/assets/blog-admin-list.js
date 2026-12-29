(() => {
    'use strict';

    const eu = document.documentElement?.lang === 'eu';
    const ui = (es, basque) => eu ? basque : es;

    const stateKey = Symbol.for('liquidstack.blog.admin-list');
    const previous = window[stateKey];
    if (previous && typeof previous.dispose === 'function') {
        previous.dispose();
    }

    const controller = new AbortController();
    const confirmFormSelector = '[data-blog-confirm-form]';
    const previewSelector = '[data-blog-private-preview]';
    const filterFormSelector = '[data-blog-admin-filter-form]';
    const resultsSelector = '[data-blog-admin-results]';
    const filterStatusSelector = '[data-blog-admin-filter-status]';
    const paginationSelector = '[data-blog-admin-pagination] a[href]';
    const sortSelector = '[data-blog-admin-sort][href]';
    const resetSelector = '[data-blog-admin-filter-reset]';
    const liveSearchSelector = '[data-blog-admin-live-search]';
    const languageFlowSelector = '[data-blog-language-flow]';
    const languagePanelSelector = '[data-blog-language-panel]';
    const bulkFormSelector = '[data-blog-bulk-form]';
    const bulkItemSelector = '[data-blog-bulk-item]';
    const previewLoadTimeoutMs = 12000;
    let previewState = null;
    let catalogForm = null;
    let catalogPath = '';
    let catalogRequestController = null;
    let catalogGeneration = 0;
    let liveSearchTimer = null;
    let liveSearchCommitted = false;
    let committedCatalogValues = null;
    let confirmationState = null;
    const approvedConfirmationForms = new WeakSet();
    const languageFlowStates = new Set();
    const bulkStates = new Set();

    const element = (tag, className, text = '') => {
        const node = document.createElement(tag);
        if (className !== '') {
            node.className = className;
        }
        if (text !== '') {
            node.textContent = text;
        }
        return node;
    };

    const closeConfirmation = (state) => {
        if (state.dialog.open && typeof state.dialog.close === 'function') {
            state.dialog.close();
            return;
        }
        state.dialog.removeAttribute('open');
    };

    const confirmationCopy = (form) => {
        const title = form.dataset.blogTitle?.trim() || ui('este art\u00edculo', 'artikulu hau');
        if (form.dataset.blogConfirmAction === 'quick-publish') {
            return {
                title: ui('Confirmar publicación', 'Berretsi argitalpena'),
                message: ui(`¿Quieres publicar los cambios de «${title}»? Serán visibles en la web.`, `«${title}» artikuluaren aldaketak argitaratu? Webgunean ikusiko dira.`)
                    + (form.dataset.blogSlugChanged === 'true'
                        ? ui(' La dirección anterior dejará de funcionar. Si ya la has compartido, configura una redirección en el gestor de URL.',
                            ' Aurreko helbideak ez du funtzionatuko. Dagoeneko partekatu baduzu, ezarri birbideratze bat URLen kudeatzailean.')
                        : ''),
                confirm: ui('Guardar y publicar', 'Gorde eta argitaratu'),
                variant: 'warning',
            };
        }
        if (form.dataset.blogConfirmAction === 'unpublish') {
            return {
                title: ui('Retirar publicaci\u00f3n', 'Kendu argitalpena'),
                message: ui(`\u00bfRetirar \u201c${title}\u201d? Dejar\u00e1 de mostrarse en la web, los feeds y el sitemap. El contenido y las revisiones se conservar\u00e1n para poder republicarlo; su URL responder\u00e1 temporalmente con 404 hasta que se republique o se defina expresamente un 301 o 410.`, `«${title}» argitalpena kendu? Webgunean, jarioetan eta gunearen mapan ez da agertuko. Edukia eta berrikuspenak gordeko dira. URLak 404 erantzuna emango du berriro argitaratu edo 301 edo 410 egoera ezarri arte.`),
                confirm: ui('Retirar publicaci\u00f3n', 'Kendu argitalpena'),
                variant: 'warning',
            };
        }
        if (form.dataset.blogConfirmAction === 'category-delete') {
            return eu ? {
                title: 'Ezabatu kategoriaren itzulpena',
                message: `«${title}» kategoriaren itzulpena hizkuntza honetan ezabatu? Ekintza ezin da desegin. Beste itzulpenak mantenduko dira. Azkena bada, kategoria ere ezabatuko da.`,
                confirm: 'Ezabatu itzulpena',
                variant: 'danger',
            } : {
                title: 'Eliminar traducci\u00f3n de la categor\u00eda',
                message: `\u00bfEliminar la traducci\u00f3n de \u201c${title}\u201d en este idioma? Esta acci\u00f3n no se puede deshacer. Las dem\u00e1s traducciones se conservar\u00e1n; si es la \u00faltima, desaparecer\u00e1 tambi\u00e9n la categor\u00eda.`,
                confirm: 'Eliminar traducci\u00f3n',
                variant: 'danger',
            };
        }
        if (form.dataset.blogConfirmAction === 'gone') {
            return {
                title: ui('Confirmar retirada definitiva', 'Berretsi behin betiko kentzea'),
                message: ui(`\u00bfMarcar la URL de \u201c${title}\u201d como retirada definitivamente? Responder\u00e1 410. Conserva el 404 temporal si todav\u00eda existe la posibilidad de republicarla.`, `«${title}» artikuluaren URLa behin betiko kendu nahi duzu? 410 erantzuna emango du. Berriro argitara badaiteke, mantendu behin-behineko 404 erantzuna.`),
                confirm: ui('Confirmar 410', 'Berretsi 410'),
                variant: 'danger',
            };
        }
        if (form.dataset.blogConfirmAction === 'redirect') {
            return {
                title: ui('Confirmar redirecci\u00f3n permanente', 'Berretsi behin betiko birbideratzea'),
                message: ui(`\u00bfCrear una redirecci\u00f3n 301 para \u201c${title}\u201d? Confirma que la publicaci\u00f3n seleccionada responde realmente a la misma intenci\u00f3n y sustituye su contenido.`, `«${title}» artikuluarentzako 301 birbideratzea sortu nahi duzu? Egiaztatu hautatutako argitalpenak helburu bera duela eta edukia ordezten duela.`),
                confirm: ui('Confirmar 301', 'Berretsi 301'),
                variant: 'warning',
            };
        }

        return {
            title: ui('Mover a la papelera', 'Eraman zakarrontzira'),
            message: ui(`\u00bfMover \u201c${title}\u201d a la papelera? El borrador dejar\u00e1 de aparecer en la gesti\u00f3n habitual, pero podr\u00e1s recuperarlo despu\u00e9s.`, `«${title}» zakarrontzira eraman? Zirriborroa zerrendatik desagertuko da, baina gero berreskuratu ahal izango duzu.`),
            confirm: ui('Mover a la papelera', 'Eraman zakarrontzira'),
            variant: 'danger',
        };
    };

    const createConfirmation = () => {
        const dialog = document.createElement('dialog');
        dialog.className = 'blogEditor__confirmDialog';
        dialog.setAttribute('aria-labelledby', 'blog-admin-confirm-title');
        dialog.setAttribute(
            'aria-describedby',
            'blog-admin-confirm-message'
        );
        const shell = element('div', 'blogEditor__confirmDialogShell');
        const title = element('h2', 'blogEditor__confirmDialogTitle');
        title.id = 'blog-admin-confirm-title';
        const message = element('p', 'blogEditor__confirmDialogMessage');
        message.id = 'blog-admin-confirm-message';
        const actions = element('div', 'blogEditor__confirmDialogActions');
        const cancel = element('button', '', ui('Cancelar', 'Utzi'));
        cancel.type = 'button';
        const confirm = element('button', 'blogEditor__confirmDialogConfirm');
        confirm.type = 'button';
        actions.append(cancel, confirm);
        shell.append(title, message, actions);
        dialog.append(shell);
        (document.querySelector('.webadmin') || document.body).append(dialog);
        const state = {
            dialog,
            title,
            message,
            cancel,
            confirm,
            form: null,
            submitter: null,
        };
        cancel.addEventListener('click', () => {
            closeConfirmation(state);
        }, { signal: controller.signal });
        confirm.addEventListener('click', () => {
            const form = state.form;
            const submitter = state.submitter;
            if (!(form instanceof HTMLFormElement)) {
                closeConfirmation(state);
                return;
            }
            approvedConfirmationForms.add(form);
            closeConfirmation(state);
            form.requestSubmit(
                submitter instanceof HTMLElement ? submitter : undefined
            );
        }, { signal: controller.signal });
        dialog.addEventListener('cancel', (event) => {
            event.preventDefault();
            closeConfirmation(state);
        }, { signal: controller.signal });
        dialog.addEventListener('close', () => {
            state.submitter?.focus();
            state.form = null;
            state.submitter = null;
        }, { signal: controller.signal });

        return state;
    };

    const openConfirmation = (form, submitter) => {
        confirmationState ||= createConfirmation();
        const copy = confirmationCopy(form);
        confirmationState.form = form;
        confirmationState.submitter = submitter;
        confirmationState.title.textContent = copy.title;
        confirmationState.message.textContent = copy.message;
        confirmationState.confirm.textContent = copy.confirm;
        confirmationState.confirm.dataset.variant = copy.variant;
        confirmationState.dialog.showModal();
        window.requestAnimationFrame(() => {
            confirmationState.cancel.focus();
        });
    };

    const closeLanguageFlow = (state) => {
        if (state.dialog.open && typeof state.dialog.close === 'function') {
            state.dialog.close();
            return;
        }
        state.dialog.removeAttribute('open');
    };

    const syncLanguageFlow = (state) => {
        const selected = state.form.querySelector(
            'input[name="destination_locale"]:checked'
        );
        if (!(selected instanceof HTMLInputElement)) {
            state.operation.value = state.fallbackOperationId;
            state.outcome.textContent =
                ui('Selecciona un idioma para confirmar el destino.', 'Hautatu hizkuntza bat helburua berresteko.');
            state.submit.textContent = ui('Crear borrador', 'Sortu zirriborroa');
            state.submit.disabled = true;
            return;
        }
        state.operation.value = selected.dataset.blogLanguageOperationId
            || state.fallbackOperationId;
        state.outcome.textContent = selected.dataset.blogLanguageOutcome
            || ui('Se crear\u00e1 un borrador privado.', 'Zirriborro pribatu bat sortuko da.');
        state.submit.textContent = selected.dataset.blogLanguageSubmitLabel
            || ui('Crear borrador', 'Sortu zirriborroa');
        state.submit.disabled = Boolean(state.submitting);
    };

    const restoreLanguageSubmission = (state) => {
        state.submitting = false;
        state.form.removeAttribute('aria-busy');
        state.submit.removeAttribute('aria-busy');
        state.dialog.removeAttribute('tabindex');
        state.submissionDestination?.remove();
        state.submissionDestination = null;
        state.radios.forEach(({ radio, disabled }) => {
            radio.disabled = disabled;
            radio.removeAttribute('aria-disabled');
        });
        state.close.disabled = false;
        syncLanguageFlow(state);
    };

    const submitLanguageFlow = (state, event) => {
        if (state.submitting) {
            event.preventDefault();
            return;
        }
        const selected = state.form.querySelector(
            'input[name="destination_locale"]:checked:not(:disabled)'
        );
        if (!(selected instanceof HTMLInputElement)) {
            return;
        }

        state.submitting = true;
        state.submit.setAttribute('aria-busy', 'true');
        if (eu) state.outcome.textContent = 'Zirriborro pribatua sortzen…';
        else state.outcome.textContent = 'Creando el borrador privado\u2026';
        state.submit.textContent = ui('Creando borrador\u2026', 'Zirriborroa sortzen…');
        state.submit.disabled = true;
        state.close.disabled = true;
        state.dialog.setAttribute('tabindex', '-1');

        const destination = document.createElement('input');
        destination.type = 'hidden';
        destination.name = 'destination_locale';
        destination.value = selected.value;
        destination.dataset.blogLanguageSubmissionDestination = 'true';
        state.form.append(destination);
        state.submissionDestination = destination;
        state.radios.forEach(({ radio }) => {
            radio.disabled = true;
            radio.setAttribute('aria-disabled', 'true');
        });
        window.requestAnimationFrame(() => {
            if (state.submitting && state.dialog.open) {
                state.dialog.focus({ preventScroll: true });
            }
        });
    };

    const restoreLanguageFlow = (state) => {
        if (!languageFlowStates.has(state)) {
            return;
        }
        restoreLanguageSubmission(state);
        closeLanguageFlow(state);
        state.close.hidden = true;
        state.details.append(state.panel);
        state.details.hidden = false;
        delete state.details.dataset.blogLanguageEnhanced;
        state.trigger.remove();
        state.dialog.remove();
        languageFlowStates.delete(state);
    };

    const destroyLanguageFlows = (root = null) => {
        [...languageFlowStates].forEach((state) => {
            if (
                root === null
                || root === state.details
                || (typeof root.contains === 'function'
                    && root.contains(state.details))
            ) {
                restoreLanguageFlow(state);
            }
        });
    };

    const initializeLanguageFlows = (root = document) => {
        if (
            typeof HTMLDialogElement !== 'function'
            || typeof HTMLInputElement !== 'function'
            || typeof root.querySelectorAll !== 'function'
        ) {
            return;
        }
        root.querySelectorAll(languageFlowSelector).forEach((details) => {
            if (details.dataset.blogLanguageEnhanced === 'true') {
                return;
            }
            const summary = details.querySelector('summary');
            const panel = details.querySelector(languagePanelSelector);
            const heading = panel?.querySelector('h2[id]');
            const form = panel?.querySelector('[data-blog-language-form]');
            const outcome = panel?.querySelector(
                '[data-blog-language-outcome-status]'
            );
            const submit = panel?.querySelector(
                '[data-blog-language-submit]'
            );
            const close = panel?.querySelector('[data-blog-language-close]');
            const operation = form?.querySelector(
                '[data-blog-language-operation]'
            );
            if (
                !(summary instanceof Element)
                || !(panel instanceof Element)
                || !(heading instanceof Element)
                || !(form instanceof HTMLFormElement)
                || !(outcome instanceof Element)
                || !(submit instanceof HTMLButtonElement)
                || !(close instanceof HTMLButtonElement)
                || !(operation instanceof HTMLInputElement)
                || typeof details.before !== 'function'
                || typeof details.after !== 'function'
            ) {
                return;
            }

            const trigger = element('button', summary.className);
            const triggerLabel = summary.getAttribute('aria-label')?.trim()
                || ui('Duplicar / A\u00f1adir idioma', 'Bikoiztu edo gehitu hizkuntza');
            const triggerContent = Array.from(summary.childNodes);
            if (triggerContent.length === 0) {
                trigger.textContent = triggerLabel;
            } else {
                trigger.append(...triggerContent.map(
                    (node) => node.cloneNode(true)
                ));
            }
            trigger.type = 'button';
            trigger.title = summary.getAttribute('title') || triggerLabel;
            trigger.setAttribute('aria-label', triggerLabel);
            const describedBy = summary.getAttribute('aria-describedby');
            if (describedBy) {
                trigger.setAttribute('aria-describedby', describedBy);
            }
            trigger.setAttribute('aria-haspopup', 'dialog');
            const dialog = document.createElement('dialog');
            dialog.className = 'blogAdminPage__languageDialog';
            dialog.id = `${heading.id}-dialog`;
            dialog.setAttribute('aria-labelledby', heading.id);
            const description = panel.querySelector(':scope > p[id]');
            const dialogDescribedBy = [
                description instanceof Element ? description.id : '',
                outcome.id,
            ].filter((id) => id !== '').join(' ');
            if (dialogDescribedBy !== '') {
                dialog.setAttribute('aria-describedby', dialogDescribedBy);
            }
            trigger.setAttribute('aria-controls', dialog.id);

            details.before(trigger);
            details.after(dialog);
            dialog.append(panel);
            details.hidden = true;
            details.dataset.blogLanguageEnhanced = 'true';
            close.hidden = false;

            const state = {
                details,
                panel,
                form,
                outcome,
                submit,
                close,
                operation,
                fallbackOperationId: operation.value,
                trigger,
                dialog,
                submitting: false,
                submissionDestination: null,
                radios: Array.from(form.querySelectorAll(
                    'input[name="destination_locale"]'
                )).filter((radio) => radio instanceof HTMLInputElement)
                    .map((radio) => ({ radio, disabled: radio.disabled })),
            };
            languageFlowStates.add(state);
            syncLanguageFlow(state);

            trigger.addEventListener('click', () => {
                cancelCatalogInteraction();
                syncLanguageFlow(state);
                if (typeof dialog.showModal === 'function') {
                    dialog.showModal();
                } else {
                    dialog.setAttribute('open', '');
                }
                window.requestAnimationFrame(() => {
                    const selected = form.querySelector(
                        'input[name="destination_locale"]:checked'
                    );
                    const first = form.querySelector(
                        'input[name="destination_locale"]:not(:disabled)'
                    );
                    (selected || first || close).focus();
                });
            }, { signal: controller.signal });
            close.addEventListener('click', () => {
                closeLanguageFlow(state);
            }, { signal: controller.signal });
            dialog.addEventListener('cancel', (event) => {
                event.preventDefault();
                if (state.submitting) {
                    return;
                }
                closeLanguageFlow(state);
            }, { signal: controller.signal });
            dialog.addEventListener('close', () => {
                trigger.focus();
            }, { signal: controller.signal });
            form.addEventListener('change', (event) => {
                if (
                    event.target instanceof HTMLInputElement
                    && event.target.name === 'destination_locale'
                ) {
                    syncLanguageFlow(state);
                }
            }, { signal: controller.signal });
            form.addEventListener('submit', (event) => {
                submitLanguageFlow(state, event);
            }, { signal: controller.signal });
        });
    };

    const syncBulkState = (state) => {
        const selected = state.items.filter((item) => item.checked).length;
        state.count.textContent = String(selected);
        state.submit.disabled = selected === 0;
        state.selectAll.checked = selected > 0
            && selected === state.items.length;
        state.selectAll.indeterminate = selected > 0
            && selected < state.items.length;
        const action = state.action.value;
        state.locale.hidden = action !== 'add_locale';
        state.robots.hidden = action !== 'robots';
        if (action === 'trash' || action === 'unpublish') {
            state.form.dataset.blogConfirmForm = '';
            state.form.dataset.blogConfirmAction = action;
            state.form.dataset.blogTitle = ui('los art\u00edculos seleccionados', 'hautatutako artikuluak');
        } else {
            delete state.form.dataset.blogConfirmForm;
            delete state.form.dataset.blogConfirmAction;
            delete state.form.dataset.blogTitle;
        }
    };

    const destroyBulkStates = (root = null) => {
        [...bulkStates].forEach((state) => {
            if (
                root === null
                || root === state.form
                || (typeof root.contains === 'function'
                    && root.contains(state.form))
            ) {
                delete state.form.dataset.blogBulkEnhanced;
                bulkStates.delete(state);
            }
        });
    };

    const initializeBulk = (root = document) => {
        if (
            typeof root.querySelector !== 'function'
            || typeof root.querySelectorAll !== 'function'
        ) {
            return;
        }
        const form = root.querySelector(bulkFormSelector);
        if (form === null) {
            return;
        }
        const selectAll = root.querySelector('[data-blog-bulk-select-all]');
        const action = form?.querySelector('[data-blog-bulk-action]');
        const locale = form?.querySelector('[data-blog-bulk-locale]');
        const robots = form?.querySelector('[data-blog-bulk-robots]');
        const count = root.querySelector('[data-blog-bulk-count]');
        const submit = form?.querySelector('[data-blog-bulk-submit]');
        const items = Array.from(root.querySelectorAll(bulkItemSelector))
            .filter((item) => item instanceof HTMLInputElement);
        if (
            !(form instanceof HTMLFormElement)
            || form.dataset.blogBulkEnhanced === 'true'
            || !(selectAll instanceof HTMLInputElement)
            || !(action instanceof HTMLSelectElement)
            || !(locale instanceof Element)
            || !(robots instanceof Element)
            || !(count instanceof Element)
            || !(submit instanceof HTMLButtonElement)
            || items.length === 0
        ) {
            return;
        }
        const state = {
            form,
            selectAll,
            action,
            locale,
            robots,
            count,
            submit,
            items,
        };
        form.dataset.blogBulkEnhanced = 'true';
        bulkStates.add(state);
        selectAll.addEventListener('change', () => {
            items.forEach((item) => {
                item.checked = selectAll.checked;
            });
            syncBulkState(state);
        }, { signal: controller.signal });
        items.forEach((item) => {
            item.addEventListener('change', () => {
                syncBulkState(state);
            }, { signal: controller.signal });
        });
        action.addEventListener('change', () => {
            syncBulkState(state);
        }, { signal: controller.signal });
        syncBulkState(state);
    };

    const previewDeviceStatus = (device) => ({
        desktop: ui('Vista de escritorio.', 'Ordenagailuko ikuspegia.'),
        tablet: ui('Vista de tablet.', 'Tabletako ikuspegia.'),
        mobile: ui('Vista m\u00f3vil.', 'Mugikorreko ikuspegia.'),
    })[device] || ui('Vista de escritorio.', 'Ordenagailuko ikuspegia.');

    const clearPreviewLoadTimeout = (state) => {
        if (state.loadTimeoutId === null) {
            return;
        }
        window.clearTimeout(state.loadTimeoutId);
        state.loadTimeoutId = null;
    };

    const setPreviewDeviceAvailability = (state, enabled) => {
        state.deviceButtons.forEach((button) => {
            button.disabled = !enabled;
        });
    };

    const failPreviewLoad = (state, generation, expectedUrl) => {
        if (
            state.loadGeneration !== generation
            || state.url !== expectedUrl
        ) {
            return;
        }
        clearPreviewLoadTimeout(state);
        state.url = '';
        state.frame.hidden = true;
        state.frame.src = 'about:blank';
        state.status.textContent = ui('No se pudo cargar una vista previa completa y con estilos.', 'Ezin izan da aurrebista osoa bere estiloekin kargatu.');

        state.status.dataset.state = 'error';
        setPreviewDeviceAvailability(state, false);
    };

    const resetPreviewLoad = (state) => {
        clearPreviewLoadTimeout(state);
        state.loadGeneration += 1;
        state.url = '';
        state.frame.hidden = true;
        state.frame.src = 'about:blank';
        state.status.textContent = ui('Vista previa cerrada.', 'Aurrebista itxi da.');
        state.status.dataset.state = 'idle';
        setPreviewDeviceAvailability(state, false);
    };

    const beginPreviewLoad = (state, expectedUrl) => {
        clearPreviewLoadTimeout(state);
        const generation = ++state.loadGeneration;
        state.url = expectedUrl;
        state.status.textContent = ui('Cargando vista previa SSR\u2026', 'Aurrebista kargatzen…');
        state.status.dataset.state = 'loading';
        setPreviewDeviceAvailability(state, false);
        state.frame.hidden = false;
        state.loadTimeoutId = window.setTimeout(() => {
            failPreviewLoad(state, generation, expectedUrl);
        }, previewLoadTimeoutMs);
        state.frame.src = expectedUrl;
    };

    const setPreviewDevice = (state, device) => {
        if (
            state.status.dataset.state !== 'ready'
            || !['desktop', 'tablet', 'mobile'].includes(device)
        ) {
            return;
        }
        state.stage.dataset.device = device;
        state.deviceButtons.forEach((button) => {
            button.setAttribute(
                'aria-pressed',
                button.dataset.blogPreviewDevice === device
                    ? 'true'
                    : 'false'
            );
        });
        state.status.textContent = previewDeviceStatus(device);
        state.status.dataset.state = 'ready';
    };

    const closePreview = (state) => {
        if (state.dialog.open && typeof state.dialog.close === 'function') {
            state.dialog.close();
            return;
        }
        state.dialog.removeAttribute('open');
    };

    const createPreview = () => {
        const dialog = document.createElement('dialog');
        dialog.className = 'blogEditor__immersivePreview';
        dialog.setAttribute('aria-labelledby', 'blog-admin-preview-title');

        const stage = element('div', 'blogEditor__immersivePreviewStage');
        stage.dataset.device = 'desktop';
        const viewport = element(
            'div',
            'blogEditor__immersivePreviewViewport'
        );
        const frame = document.createElement('iframe');
        frame.className = 'blogEditor__immersivePreviewFrame';
        frame.title = ui('Vista previa SSR guardada del art\u00edculo', 'Gordetako artikuluaren aurrebista');
        frame.referrerPolicy = 'no-referrer';
        viewport.append(frame);
        stage.append(viewport);

        const toolbar = element(
            'div',
            'blogEditor__immersivePreviewToolbar'
        );
        const title = element(
            'h2',
            'blogEditor__immersivePreviewTitle',
            ui('Vista previa del art\u00edculo', 'Artikuluaren aurrebista')
        );
        title.id = 'blog-admin-preview-title';
        const devices = element(
            'div',
            'blogEditor__immersivePreviewDevices'
        );
        devices.setAttribute('role', 'group');
        devices.setAttribute('aria-label', ui('Tama\u00f1o de la vista previa', 'Aurrebistaren tamaina'));
        const deviceButtons = ['desktop', 'tablet', 'mobile'].map((device) => {
            const label = {
                desktop: ui('Desktop', 'Ordenagailua'),
                tablet: ui('Tablet', 'Tableta'),
                mobile: ui('M\u00f3vil', 'Mugikorra'),
            }[device];
            const button = element('button', '', label);
            button.type = 'button';
            button.dataset.blogPreviewDevice = device;
            button.setAttribute(
                'aria-pressed',
                device === 'desktop' ? 'true' : 'false'
            );
            devices.append(button);
            return button;
        });
        const status = element(
            'p',
            'blogEditor__immersivePreviewStatus',
            ui('Vista de escritorio.', 'Ordenagailuko ikuspegia.')
        );
        status.setAttribute('role', 'status');
        status.setAttribute('aria-live', 'polite');
        status.dataset.state = 'idle';
        const actions = element(
            'div',
            'blogEditor__immersivePreviewActions'
        );
        const close = element('button', '', ui('Volver a gesti\u00f3n', 'Itzuli kudeaketara'));
        close.type = 'button';
        close.dataset.blogPreviewClose = 'true';
        actions.append(close);
        toolbar.append(title, devices, status, actions);
        deviceButtons.forEach((button) => {
            button.disabled = true;
        });
        dialog.append(stage, toolbar);

        const host = document.querySelector('.webadmin') || document.body;
        host.append(dialog);
        const state = {
            dialog,
            stage,
            frame,
            title,
            status,
            deviceButtons,
            close,
            trigger: null,
            url: '',
            loadGeneration: 0,
            loadTimeoutId: null,
        };
        frame.addEventListener('load', () => {
            if (state.url === '') {
                return;
            }
            const generation = state.loadGeneration;
            const expectedUrl = state.url;
            let ready = false;
            try {
                const actual = new URL(
                    state.frame.contentWindow.location.href,
                    window.location.href
                );
                // A superseded iframe navigation may still dispatch its load
                // after a newer preview has started. It belongs to the old
                // document and must not fail (or complete) the current
                // generation; the current navigation keeps its own timeout.
                if (actual.href !== expectedUrl) {
                    return;
                }
                const previewDocument = state.frame.contentDocument;
                const stylesheets = previewDocument === null
                    ? []
                    : Array.from(previewDocument.querySelectorAll(
                        'link[rel~="stylesheet"]'
                    ));
                ready = previewDocument?.documentElement.dataset
                        .blogPreviewReady === 'true'
                    && stylesheets.length > 0
                    && stylesheets.every((stylesheet) => stylesheet.sheet !== null);
            } catch (error) {
                ready = false;
            }
            if (ready) {
                clearPreviewLoadTimeout(state);
                state.status.textContent = previewDeviceStatus(
                    state.stage.dataset.device || 'desktop'
                );
                state.status.dataset.state = 'ready';
                setPreviewDeviceAvailability(state, true);
                return;
            }
            failPreviewLoad(state, generation, expectedUrl);
        }, { signal: controller.signal });
        deviceButtons.forEach((button) => {
            button.addEventListener('click', () => {
                setPreviewDevice(
                    state,
                    button.dataset.blogPreviewDevice || 'desktop'
                );
            }, { signal: controller.signal });
        });
        close.addEventListener('click', () => {
            closePreview(state);
        }, { signal: controller.signal });
        dialog.addEventListener('cancel', (event) => {
            event.preventDefault();
            closePreview(state);
        }, { signal: controller.signal });
        dialog.addEventListener('close', () => {
            resetPreviewLoad(state);
            state.trigger?.focus();
        }, { signal: controller.signal });

        return state;
    };

    const catalogStatus = (message, state) => {
        if (typeof document.querySelector !== 'function') {
            return;
        }
        const status = document.querySelector(filterStatusSelector);
        if (!status) {
            return;
        }
        status.hidden = message === '';
        status.dataset.state = state;
        status.textContent = message;
    };

    const setCatalogBusy = (busy) => {
        if (typeof document.querySelector !== 'function') {
            return;
        }
        const results = document.querySelector(resultsSelector);
        if (!results) {
            return;
        }
        if (busy) {
            results.setAttribute('aria-busy', 'true');
            if (eu) catalogStatus('Artikuluak eguneratzen…', 'busy');
            else catalogStatus('Actualizando art\u00edculos\u2026', 'busy');
            return;
        }
        results.removeAttribute('aria-busy');
    };

    const clearLiveSearchTimer = () => {
        if (liveSearchTimer !== null) {
            window.clearTimeout(liveSearchTimer);
            liveSearchTimer = null;
        }
    };

    const cancelCatalogRequest = () => {
        catalogGeneration += 1;
        catalogRequestController?.abort();
        catalogRequestController = null;
        setCatalogBusy(false);
        catalogStatus('', 'neutral');
    };

    const rememberCatalogValues = () => {
        if (!(catalogForm instanceof HTMLFormElement)) {
            return;
        }
        committedCatalogValues = {};
        ['q', 'status', 'locale', 'period', 'per_page', 'sort', 'dir']
            .forEach((name) => {
                const field = catalogForm.elements.namedItem(name);
                if (field && typeof field.value === 'string') {
                    committedCatalogValues[name] = field.value;
                }
            });
    };

    const restoreCommittedCatalogValues = () => {
        if (
            !(catalogForm instanceof HTMLFormElement)
            || committedCatalogValues === null
        ) {
            return;
        }
        Object.entries(committedCatalogValues).forEach(([name, value]) => {
            const field = catalogForm.elements.namedItem(name);
            if (field && typeof field.value === 'string') {
                field.value = value;
            }
        });
    };

    const cancelCatalogInteraction = () => {
        clearLiveSearchTimer();
        cancelCatalogRequest();
        restoreCommittedCatalogValues();
    };

    const catalogUrlFromForm = () => {
        if (!(catalogForm instanceof HTMLFormElement)) {
            return null;
        }
        if (
            typeof catalogForm.checkValidity === 'function'
            && !catalogForm.checkValidity()
        ) {
            return null;
        }
        const destination = new URL(
            catalogForm.action,
            window.location.href
        );
        destination.search = new URLSearchParams(
            new FormData(catalogForm)
        ).toString();
        destination.hash = '';

        return destination;
    };

    const syncCatalogForm = (incomingForm) => {
        if (!(catalogForm instanceof HTMLFormElement)) {
            return;
        }
        ['q', 'status', 'locale', 'period', 'per_page', 'sort', 'dir']
            .forEach((name) => {
                const current = catalogForm.elements.namedItem(name);
                const incoming = incomingForm.elements.namedItem(name);
                if (
                    current
                    && incoming
                    && typeof current.value === 'string'
                    && typeof incoming.value === 'string'
                ) {
                    current.value = incoming.value;
                }
            });
    };

    // Quick edit has its own versioned endpoint. Never copy or resubmit the
    // article body, media, tag list or private drafts from the full editor.
    const quickSelector = 'button[data-blog-quick-edit]';
    const versionFields = ['lock_version', 'category_workspace_version', 'category_assignment_version', 'tag_workspace_version'];
    let quick = null;

    const quickError = (code) => ({
        pending_draft: ui('Hay cambios privados pendientes. Revísalos en el editor antes de publicar.', 'Berrikusteko aldaketa pribatuak daude. Berrikusi editorean argitaratu aurretik.'),
        editor_required: ui('Abre el editor completo para modificar este artículo.', 'Ireki editore osoa artikulu hau aldatzeko.'),
        conflict: ui('Otra persona ha hecho cambios. Vuelve a abrir la edición rápida para ver la última versión.', 'Beste norbaitek aldaketak egin ditu. Ireki berriro edizio azkarra azken bertsioa ikusteko.'),
        forbidden: ui('No tienes permiso para hacer este cambio.', 'Ez duzu aldaketa hau egiteko baimenik.'),
        session_expired: ui('La sesión ha caducado. Vuelve a iniciar sesión.', 'Saioa iraungi da. Hasi saioa berriro.'),
        invalid: ui('Revisa el título, la dirección y las categorías.', 'Berrikusi izenburua, helbidea eta kategoriak.'),
        publish_incomplete: ui('Faltan datos para publicar. Revisa el artículo en el editor.', 'Argitaratzeko datuak falta dira. Berrikusi artikulua editorean.'),
        slug_conflict: ui('Esta dirección ya está en uso. Escribe otra.', 'Helbide hau erabilita dago. Idatzi beste bat.'),
    }[code] || ui('No se pudo completar la operación. Comprueba el artículo antes de reintentar.', 'Ezin izan da eragiketa amaitu. Egiaztatu artikulua berriro saiatu aurretik.'));

    const quickMessage = (state, message, error = false) => {
        state.notice.dataset.state = error ? 'error' : 'neutral';
        state.notice.textContent = message;
    };

    const animateQuick = (panel, expanding, startHeight = 0) => {
        panel.getAnimations?.().forEach(animation => animation.cancel());
        const finish = () => {
            if (!expanding && quick?.panel !== panel) {
                panel.hidden = true;
                panel.replaceChildren();
            }
        };
        if (!panel.animate || window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
            finish();
            return;
        }
        const animation = panel.animate(
            [{ height: startHeight + 'px', opacity: startHeight ? 1 : .2 }, { height: panel.scrollHeight + 'px', opacity: 1 }],
            { duration: expanding ? 220 : 160, easing: 'ease-out', direction: expanding ? 'normal' : 'reverse' }
        );
        animation.onfinish = finish;
    };

    const closeQuick = (state, focus = true) => {
        if (state !== quick) return;
        quick = null;
        state.request.abort();
        state.trigger.setAttribute('aria-expanded', 'false');
        state.panel.inert = true;
        if (focus) state.trigger.focus({ preventScroll: true });
        animateQuick(state.panel, false);
    };

    const canLeaveQuick = () => {
        if (!quick) return true;
        if (!quick.busy && !quick.dirty) return true;
        if (!quick.busy) quickMessage(quick, ui(
            'Guarda o cancela los cambios antes de continuar.',
            'Jarraitu aurretik, gorde edo bertan behera utzi aldaketak.'
        ), true);
        quick.notice.focus();
        return false;
    };

    const quickRequest = async (state, body = null) => {
        const response = await window.fetch(body ? state.url.pathname : state.url.href, {
            method: body ? 'POST' : 'GET',
            credentials: 'same-origin',
            redirect: 'manual',
            cache: 'no-store',
            headers: { Accept: 'application/json', 'X-LiquidStack-Editor': 'async' },
            body,
            signal: state.request.signal,
        });
        if (response.type === 'opaqueredirect' || response.status === 401) throw new Error('session_expired');
        if (!response.headers.get('Content-Type')?.includes('application/json')) throw new Error('unavailable');
        const result = await response.json();
        if (!response.ok || result?.ok !== true) throw new Error(result?.error || 'unavailable');
        return result;
    };

    const saveQuick = async (state, body) => {
        state.busy = true;
        state.form.setAttribute('aria-busy', 'true');
        state.fields.disabled = true;
        quickMessage(state, ui('Guardando cambios…', 'Aldaketak gordetzen…'));
        try {
            const result = await quickRequest(state, body);
            if (state !== quick) return;
            if (result.status !== body.get('status') || !Number.isInteger(result.lock_version)) {
                throw new Error('unavailable');
            }
        } catch (error) {
            if (state !== quick) return;
            state.busy = false;
            state.fields.disabled = false;
            state.form.removeAttribute('aria-busy');
            quickMessage(state, quickError(error.message), true);
            state.notice.focus();
            return;
        }
        const id = state.panel.id;
        closeQuick(state, false);
        const refreshed = await loadCatalog(new URL(window.location.href), 'none', false);
        if (!refreshed) {
            catalogStatus(ui('Cambios guardados. Recarga el listado para verlos.', 'Aldaketak gorde dira. Kargatu zerrenda berriro ikusteko.'), 'success');
            return;
        }
        catalogStatus(ui('Cambios guardados.', 'Aldaketak gorde dira.'), 'success');
        const panel = document.getElementById(id);
        const trigger = panel?.closest('.blogAdminPage__post')?.querySelector(quickSelector);
        (trigger || document.querySelector(resultsSelector + ' [role="region"]'))?.focus({ preventScroll: true });
    };

    const buildQuickForm = (state, data) => {
        if (data.post !== state.url.searchParams.get('post') || data.locale !== state.url.searchParams.get('locale')
            || !data.csrf || typeof data.h1 !== 'string' || (data.slug != null && typeof data.slug !== 'string')
            || !['draft', 'published'].includes(data.status) || typeof data.robots_index !== 'boolean'
            || typeof data.can_publish !== 'boolean' || typeof data.can_assign_categories !== 'boolean'
            || versionFields.some(key => !Number.isInteger(data[key]) || data[key] < 0)
            || !Array.isArray(data.categories) || data.categories.some(category => !category.id
                || typeof category.label !== 'string' || typeof category.selected !== 'boolean')) {
            throw new Error('unavailable');
        }
        if (data.status === 'published' && !data.can_publish) throw new Error('editor_required');

        const form = element('form', 'blogAdminPage__quickForm');
        const fields = element('fieldset', 'blogAdminPage__quickFields');
        fields.append(element('legend', 'webadmin-srOnly', state.trigger.title));
        const textField = (label, name, value) => {
            const wrapper = element('label', 'blogAdminPage__quickField', label);
            const input = element('input', '');
            input.type = 'text';
            input.name = name;
            input.value = value ?? '';
            wrapper.append(input);
            fields.append(wrapper);
            return input;
        };
        const h1 = textField(ui('Título (H1)', 'Izenburua (H1)'), 'h1', data.h1);
        h1.required = true;
        h1.maxLength = 255;
        const slug = textField(ui('Dirección (slug)', 'Helbidea (slug)'), 'slug', data.slug);
        slug.pattern = '[a-z0-9]+(?:-[a-z0-9]+)*';
        slug.maxLength = 190;
        slug.autocapitalize = 'none';
        slug.spellcheck = false;
        slug.title = ui('Usa minúsculas sin acentos, números y guiones.', 'Erabili azenturik gabeko letra xeheak, zenbakiak eta marratxoak.');
        const publication = element('label', 'blogAdminPage__quickField', ui('Estado', 'Egoera'));
        const status = element('select', '');
        status.name = 'status';
        status.append(new Option(ui('Borrador', 'Zirriborroa'), 'draft'), new Option(ui('Publicado', 'Argitaratuta'), 'published'));
        status.value = data.status;
        status.disabled = !data.can_publish;
        publication.append(status);
        fields.append(publication);
        const checkbox = (container, name, value, checked, text) => {
            const label = element('label', 'blogAdminPage__quickCheck');
            const input = element('input', '');
            input.type = 'checkbox';
            input.name = name;
            input.value = value;
            input.checked = checked;
            label.append(input, element('span', '', text));
            container.append(label);
            return input;
        };
        const seo = checkbox(fields, 'robots_index', '1', data.robots_index, ui(
            'Permitir indexación (SEO)', 'Baimendu indexazioa (SEO)'
        ));
        seo.disabled = data.robots_index_locked === true;
        if (data.can_assign_categories) {
            const categories = element('fieldset', 'blogAdminPage__quickCategories');
            categories.append(element('legend', '', ui('Categorías', 'Kategoriak')));
            for (const option of data.categories) checkbox(categories, 'categories[]', option.id, option.selected, option.label);
            if (!data.categories.length) categories.append(element('span', '', ui('Sin categorías en este idioma.', 'Ez dago kategoriarik hizkuntza honetan.')));
            fields.append(categories);
        }

        const controls = element('div', 'blogAdminPage__quickControls');
        const cancel = element('button', 'webadminAction webadminAction--secondary', ui('Cancelar', 'Utzi'));
        cancel.type = 'button';
        cancel.addEventListener('click', () => closeQuick(state));
        const save = element('button', 'webadminAction webadminAction--primary', ui('Guardar', 'Gorde'));
        save.type = 'submit';
        controls.append(cancel, save);
        fields.append(controls);
        form.method = 'post';
        form.action = state.url.pathname;
        form.append(fields);
        const values = () => {
            const body = new URLSearchParams();
            for (const key of ['post', 'locale', 'csrf', ...versionFields]) body.set(key, data[key]);
            body.set('h1', h1.value.trim());
            body.set('slug', slug.value.trim());
            body.set('status', status.value);
            body.set('robots_index', seo.checked ? '1' : '0');
            if (data.can_assign_categories) {
                body.set('assign_categories', '1');
                fields.querySelectorAll('[name="categories[]"]:checked').forEach(input => body.append('categories[]', input.value));
            }
            return body;
        };
        const initial = values().toString();
        const validate = () => {
            h1.setCustomValidity(!h1.value.trim() ? ui('Escribe un título.', 'Idatzi izenburua.')
                : new TextEncoder().encode(h1.value.trim()).length > 255
                    ? ui('Acorta el título a 255 bytes como máximo.', 'Laburtu izenburua, 255 byte gehienez.') : '');
            slug.required = status.value === 'published';
            state.dirty = values().toString() !== initial;
            save.disabled = !state.dirty;
        };
        form.addEventListener('input', validate);
        form.addEventListener('change', validate);
        form.addEventListener('submit', event => {
            event.preventDefault();
            if (state !== quick || state.busy) return;
            validate();
            if (!state.dirty || !form.reportValidity()) return;
            if ((status.value === 'published' || data.status === 'published') && !approvedConfirmationForms.delete(form)) {
                form.dataset.blogConfirmAction = status.value === 'published' ? 'quick-publish' : 'unpublish';
                form.dataset.blogTitle = h1.value.trim();
                form.dataset.blogSlugChanged = String(data.status === 'published' && slug.value.trim() !== data.slug);
                openConfirmation(form, save);
                return;
            }
            void saveQuick(state, values());
        });
        validate();
        state.form = form;
        state.fields = fields;
        const height = state.panel.getBoundingClientRect().height;
        quickMessage(state, '');
        state.shell.append(form);
        animateQuick(state.panel, true, height);
        if (document.activeElement === state.trigger) h1.focus({ preventScroll: true });
    };

    const openQuick = async trigger => {
        if (!canLeaveQuick()) return;
        if (quick) {
            const toggle = quick.trigger === trigger;
            closeQuick(quick, toggle);
            if (toggle) return;
        }
        cancelCatalogInteraction();
        const url = new URL(trigger.dataset.blogQuickEdit, window.location.href);
        if (url.origin !== window.location.origin || url.pathname !== catalogPath.replace(/\/$/, '') + '/posts/quick-edit') return;
        const panel = document.getElementById(trigger.getAttribute('aria-controls'));
        const row = trigger.closest('.blogAdminPage__post');
        const editor = row?.querySelector('.blogAdminPage__action--edit');
        if (!panel || !editor || !row.contains(panel)) return;
        const shell = element('div', 'blogAdminPage__quickShell');
        const header = element('div', 'blogAdminPage__quickHeader');
        const full = element('a', 'webadminAction webadminAction--secondary webadminAction--compact', ui('Abrir editor completo', 'Ireki editore osoa'));
        full.href = editor.href;
        header.append(element('h3', '', trigger.title), full);
        const notice = element('p', 'blogAdminPage__quickNotice');
        notice.tabIndex = -1;
        notice.setAttribute('role', 'status');
        shell.append(header, notice);
        const state = { trigger, panel, notice, shell, url, request: new AbortController() };
        quick = state;
        trigger.setAttribute('aria-expanded', 'true');
        panel.inert = false;
        panel.hidden = false;
        panel.replaceChildren(shell);
        quickMessage(state, ui('Cargando el artículo…', 'Artikulua kargatzen…'));
        animateQuick(panel, true);
        panel.addEventListener('keydown', event => {
            if (event.key === 'Escape' && !state.busy && !event.defaultPrevented) {
                event.preventDefault();
                if (canLeaveQuick()) closeQuick(state);
            }
        }, { signal: state.request.signal });
        try {
            const data = await quickRequest(state);
            if (state === quick) buildQuickForm(state, data);
        } catch (error) {
            if (state === quick) quickMessage(state, quickError(error.message), true);
        }
    };

    const initializeQuickEdits = root => {
        if (!catalogForm || !root.querySelectorAll || typeof HTMLDialogElement !== 'function') return;
        root.querySelectorAll(quickSelector).forEach(trigger => {
            trigger.hidden = false;
            trigger.addEventListener('click', () => void openQuick(trigger), { signal: controller.signal });
        });
    };

    const fallbackCatalogNavigation = (destination) => {
        window.location.assign(destination.href);
    };

    const loadCatalog = async (
        destination,
        historyMode,
        fallbackOnFailure,
        focusResults = false
    ) => {
        if (!canLeaveQuick()) {
            restoreCommittedCatalogValues();
            return false;
        }
        if (quick) closeQuick(quick, false);
        cancelCatalogRequest();
        const requestController = new AbortController();
        catalogRequestController = requestController;
        const generation = ++catalogGeneration;
        setCatalogBusy(true);

        try {
            const response = await window.fetch(destination.href, {
                method: 'GET',
                credentials: 'same-origin',
                headers: { Accept: 'text/html' },
                signal: requestController.signal,
            });
            if (generation !== catalogGeneration) {
                return false;
            }
            const responseUrl = new URL(
                response.url || destination.href,
                destination.href
            );
            if (
                responseUrl.origin !== destination.origin
                || responseUrl.pathname !== catalogPath
            ) {
                fallbackCatalogNavigation(responseUrl);
                return false;
            }
            const contentType = response.headers.get('Content-Type') || '';
            if (!response.ok || !contentType.includes('text/html')) {
                if (fallbackOnFailure) {
                    fallbackCatalogNavigation(destination);
                } else {
                    catalogStatus(
                        ui('No se pudo actualizar el listado.', 'Ezin izan da zerrenda eguneratu.'),
                        'error'
                    );
                }
                return false;
            }

            const source = await response.text();
            if (generation !== catalogGeneration) {
                return false;
            }
            const parsed = new window.DOMParser().parseFromString(
                source,
                'text/html'
            );
            const incomingResults = parsed.querySelector(resultsSelector);
            const incomingForm = parsed.querySelector(filterFormSelector);
            const currentResults = document.querySelector(resultsSelector);
            if (!incomingResults || !incomingForm || !currentResults) {
                if (fallbackOnFailure) {
                    fallbackCatalogNavigation(destination);
                } else {
                    catalogStatus(
                        ui('No se pudo actualizar el listado.', 'Ezin izan da zerrenda eguneratu.'),
                        'error'
                    );
                }
                return false;
            }

            const importedResults = document.importNode(
                incomingResults,
                true
            );
            destroyLanguageFlows(currentResults);
            destroyBulkStates(currentResults);
            currentResults.replaceWith(importedResults);
            initializeLanguageFlows(importedResults);
            initializeBulk(importedResults);
            initializeQuickEdits(importedResults);
            syncCatalogForm(incomingForm);
            rememberCatalogValues();
            if (typeof parsed.title === 'string' && parsed.title !== '') {
                document.title = parsed.title;
            }
            if (historyMode === 'push') {
                window.history.pushState({}, '', destination.href);
            } else if (historyMode === 'replace') {
                window.history.replaceState({}, '', destination.href);
            }

            const count = Number.parseInt(
                importedResults.dataset.blogAdminResultCount || '',
                10
            );
            catalogStatus(
                Number.isInteger(count) && count >= 0
                    ? ui(`${count} art\u00edculos mostrados.`, `${count} artikulu ikusgai.`)
                    : ui('Listado actualizado.', 'Zerrenda eguneratu da.'),
                'success'
            );
            if (focusResults) {
                importedResults.querySelector('[role="region"]')?.focus();
            }

            return true;
        } catch (error) {
            if (
                requestController.signal.aborted
                || generation !== catalogGeneration
                || (error && error.name === 'AbortError')
            ) {
                return false;
            }
            if (fallbackOnFailure) {
                fallbackCatalogNavigation(destination);
            } else {
                catalogStatus(
                    ui('No se pudo actualizar el listado.', 'Ezin izan da zerrenda eguneratu.'),
                    'error'
                );
            }

            return false;
        } finally {
            if (generation === catalogGeneration) {
                catalogRequestController = null;
                setCatalogBusy(false);
            }
        }
    };

    const initializeCatalog = () => {
        if (
            typeof document.querySelector !== 'function'
            || typeof window.fetch !== 'function'
            || typeof window.DOMParser !== 'function'
            || typeof window.history?.pushState !== 'function'
            || typeof window.history?.replaceState !== 'function'
            || typeof window.addEventListener !== 'function'
            || typeof FormData !== 'function'
            || typeof URLSearchParams !== 'function'
        ) {
            return;
        }
        const form = document.querySelector(filterFormSelector);
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        const action = new URL(form.action, window.location.href);
        if (action.origin !== window.location.origin) {
            return;
        }
        catalogForm = form;
        catalogPath = action.pathname;
        rememberCatalogValues();
        catalogStatus('', 'neutral');

        document.addEventListener('input', (event) => {
            const input = event.target instanceof Element
                ? event.target.closest(liveSearchSelector)
                : null;
            if (!input || !catalogForm.contains(input)) {
                return;
            }
            clearLiveSearchTimer();
            cancelCatalogRequest();
            liveSearchTimer = window.setTimeout(async () => {
                liveSearchTimer = null;
                const destination = catalogUrlFromForm();
                if (destination === null) {
                    catalogStatus(
                        ui('Escribe al menos dos caracteres para buscar.', 'Idatzi gutxienez bi karaktere bilatzeko.'),
                        'neutral'
                    );
                    return;
                }
                const historyMode = liveSearchCommitted
                    ? 'replace'
                    : 'push';
                if (await loadCatalog(
                    destination,
                    historyMode,
                    false
                )) {
                    liveSearchCommitted = true;
                }
            }, 350);
        }, { signal: controller.signal });

        document.addEventListener('change', (event) => {
            const field = event.target instanceof Element
                ? event.target.closest('select, [data-blog-locale-filter]')
                : null;
            if (!field || !catalogForm.contains(field)) {
                return;
            }
            clearLiveSearchTimer();
            cancelCatalogRequest();
            liveSearchCommitted = false;
            const destination = catalogUrlFromForm();
            if (destination !== null) {
                void loadCatalog(destination, 'push', false);
            }
        }, { signal: controller.signal });

        document.addEventListener('submit', (event) => {
            if (event.target !== catalogForm) {
                return;
            }
            const destination = catalogUrlFromForm();
            if (destination === null) {
                return;
            }
            event.preventDefault();
            clearLiveSearchTimer();
            liveSearchCommitted = false;
            void loadCatalog(destination, 'push', true, true);
        }, { signal: controller.signal });

        document.addEventListener('click', (event) => {
            if (
                event.button !== 0
                || event.ctrlKey
                || event.metaKey
                || event.shiftKey
                || event.altKey
            ) {
                return;
            }
            const link = event.target instanceof Element
                ? event.target.closest(
                    `${paginationSelector}, ${sortSelector}, ${resetSelector}`
                )
                : null;
            if (
                !(link instanceof HTMLAnchorElement)
                || link.target !== ''
                || link.hasAttribute('download')
            ) {
                return;
            }
            const destination = new URL(link.href, window.location.href);
            if (
                destination.origin !== window.location.origin
                || destination.pathname !== catalogPath
            ) {
                return;
            }
            event.preventDefault();
            clearLiveSearchTimer();
            liveSearchCommitted = false;
            void loadCatalog(destination, 'push', true, true);
        }, { signal: controller.signal });

        window.addEventListener('popstate', () => {
            clearLiveSearchTimer();
            liveSearchCommitted = false;
            const destination = new URL(window.location.href);
            void loadCatalog(destination, 'none', true, true);
        }, { signal: controller.signal });
    };

    initializeCatalog();
    initializeLanguageFlows();
    initializeBulk();
    initializeQuickEdits(document);

    if (typeof window.addEventListener === 'function') {
        window.addEventListener('beforeunload', event => {
            if (!quick?.dirty && !quick?.busy) return;
            event.preventDefault();
            event.returnValue = true;
        }, { signal: controller.signal });
        window.addEventListener('pageshow', () => {
            languageFlowStates.forEach((state) => {
                if (state.submitting) {
                    restoreLanguageSubmission(state);
                }
            });
            bulkStates.forEach((state) => syncBulkState(state));
        }, { signal: controller.signal });
    }

    document.addEventListener(
        'submit',
        (event) => {
            const form = event.target;
            if (
                !(form instanceof HTMLFormElement)
                || !form.matches(confirmFormSelector)
            ) {
                return;
            }
            if (approvedConfirmationForms.has(form)) {
                approvedConfirmationForms.delete(form);
                return;
            }
            if (
                typeof HTMLDialogElement !== 'function'
                || typeof form.requestSubmit !== 'function'
            ) {
                return;
            }
            event.preventDefault();
            openConfirmation(form, event.submitter);
        },
        { signal: controller.signal }
    );

    document.addEventListener(
        'click',
        (event) => {
            if (
                event.button !== 0
                || event.ctrlKey
                || event.metaKey
                || event.shiftKey
                || event.altKey
            ) {
                return;
            }
            const trigger = event.target instanceof Element
                ? event.target.closest(previewSelector)
                : null;
            if (!(trigger instanceof HTMLAnchorElement)) {
                return;
            }
            let destination;
            try {
                destination = new URL(trigger.href, window.location.href);
            } catch (error) {
                return;
            }
            if (destination.origin !== window.location.origin) {
                return;
            }
            if (!destination.pathname.endsWith('/editor/preview')) {
                return;
            }
            if (typeof HTMLDialogElement !== 'function') {
                return;
            }

            event.preventDefault();
            cancelCatalogInteraction();
            previewState ||= createPreview();
            resetPreviewLoad(previewState);
            previewState.trigger = trigger;
            previewState.title.textContent = trigger.dataset.blogPreviewTitle
                || ui('Vista previa del art\u00edculo', 'Artikuluaren aurrebista.');
            beginPreviewLoad(previewState, destination.href);
            if (typeof previewState.dialog.showModal === 'function') {
                previewState.dialog.showModal();
            } else {
                previewState.dialog.setAttribute('open', '');
            }
            window.requestAnimationFrame(() => {
                const active = previewState.deviceButtons.find(
                    (button) => button.getAttribute('aria-pressed') === 'true'
                );
                (active && !active.disabled
                    ? active
                    : previewState.close).focus();
            });
        },
        { signal: controller.signal }
    );

    window[stateKey] = {
        dispose() {
            if (quick) closeQuick(quick, false);
            clearLiveSearchTimer();
            cancelCatalogRequest();
            controller.abort();
            destroyLanguageFlows();
            destroyBulkStates();
            if (previewState !== null) {
                resetPreviewLoad(previewState);
            }
            previewState?.dialog.remove();
            confirmationState?.dialog.remove();
            previewState = null;
            confirmationState = null;
            catalogForm = null;
            delete window[stateKey];
        },
    };
})();
