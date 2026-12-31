window.proposalAudience = (writer, changed) => {
    'use strict';
    const root = writer.querySelector('[data-recipients]');
    const one = selector => root.querySelector(selector);
    const {categories,accounts} = JSON.parse(root.dataset.recipients);
    const names = new Map(categories.map(item => [item.id,item.name]));
    const scopes = [...root.querySelectorAll('input[name=cx-audience]')];
    const field = key => one('[data-' + key + ']');
    const normalize = value => value.normalize('NFD').replace(/[\u0300-\u036f]/g,'').trim().toLowerCase();
    const mailbox = account => account.email.trim().toLowerCase();
    const directory = new Map(accounts.map(item => [mailbox(item),item]));
    const count = (n,singular,plural) => n + ' ' + (n === 1 ? singular : plural);
    const tagNames = account => account.categories.map(id => names.get(id)).filter(Boolean).join(' · ');
    const create = (tag,text) => {
        const node = document.createElement(tag);
        if (text !== undefined) node.textContent = text;
        return node;
    };
    const state = (mode = 0) => ({
        mode, tags: new Set(), match: 'any', manual: new Set(), additions: new Set(),
        excluded: new Set(), external: new Map(), pending: '', language:writer.closest('[data-proposal]').dataset.default, warning:'',
        editing:null, duplicates:0, missing:0, error:''
    });
    const drafts = [state(), state(3)];
    let active;
    let resolved = [];
    let recipients = [];
    let omitted = [];
    const direct = () => active.mode === 1 ? active.additions : active.manual;
    const counts = () => ['eu','es'].map(lang => recipients.filter(account => account.language === lang).length);
    const languages = () => ['eu','es'].filter(lang => recipients.some(account => account.language === lang));
    function summary() {
        const [eu, es] = counts();
        return [count(recipients.length,commText('destinatario','hartzaile'),commText('destinatarios','hartzaile')),eu + commText(' en euskera · ',' euskaraz · ') + es + commText(' en castellano',' gaztelaniaz')];
    }
    function problem() {
        if (active.error) return active.error;
        if (active.editing) return commText('Aplica la corrección o cancélala antes de continuar.','Aplikatu zuzenketa edo utzi bertan behera jarraitu aurretik.');
        if (active.pending.trim()) return commText('Pulsa Intro o «Añadir» para incluir la dirección.','Sakatu Sartu edo «Gehitu» helbidea gehitzeko.');
        if (active.missing) return commText('Revisa las direcciones que no se guardaron en el borrador.','Berrikusi zirriborroan gorde ez diren helbideak.');
        const issues = [...active.external.values()].map(item => item.issue);
        if (issues.includes('invalid')) return commText('Corrige o quita las direcciones marcadas en rojo.','Zuzendu edo kendu gorriz markatutako helbideak.');
        if (issues.includes('directory')) return commText('Quita las direcciones del directorio y elige esas cuentas en la lista.','Kendu direktorioko helbideak eta hautatu kontuak zerrendan.');
        if (recipients.length > 250) return commText('El máximo es de 250 destinatarios por comunicado.','Jakinarazpen bakoitzak 250 hartzaile izan ditzake gehienez.');
        if (recipients.length) return '';
        if (resolved.length) return commText('Has excluido a todo el mundo. Recupera al menos un destinatario.','Denak baztertu dituzu. Berreskuratu gutxienez hartzaile bat.');
        return [
            commText('No hay cuentas disponibles. Puedes añadir una dirección externa.','Ez dago kontu erabilgarririk. Kanpoko helbide bat gehitu dezakezu.'),
            commText('Elige una categoría con destinatarios o añade una cuenta.','Hautatu hartzaileak dituen kategoria bat edo gehitu kontu bat.'),
            commText('Elige al menos una cuenta.','Hautatu gutxienez kontu bat.'),
            commText('Añade una dirección externa para continuar.','Gehitu kanpoko helbide bat jarraitzeko.')
        ][active.mode];
    }
    function matches(account) {
        if (active.mode === 0) return true;
        if (active.mode === 3) return false;
        if (direct().has(account.id)) return true;
        if (active.mode === 2 || !active.tags.size) return false;
        const has = id => account.categories.includes(id);
        return active.match === 'every' ? [...active.tags].every(has) : [...active.tags].some(has);
    }
    function resolve() {
        const unique = new Map();
        for (const account of accounts) {
            if (matches(account) && !unique.has(mailbox(account))) unique.set(mailbox(account),account);
        }
        for (const [email,entry] of active.external) if (!entry.issue) unique.set(email,entry);
        resolved = [...unique.values()];
        recipients = resolved.filter(item => !active.excluded.has(mailbox(item)));
        omitted = resolved.filter(item => active.excluded.has(mailbox(item)));
    }
    function choice(item, description, selection, select) {
        const label = create('label');
        const box = create('input');
        box.type = 'checkbox';
        box.value = item.id;
        box.checked = selection.has(item.id);
        box.onchange = () => {
            if (box.checked) selection.add(item.id);
            else selection.delete(item.id);
            select();
        };
        label.append(box,create('span',item.name),create('small',description));
        return label;
    }
    function renderTags() {
        const query = normalize(field('tag-search').value);
        const items = categories.filter(tag => normalize(tag.name).includes(query));
        field('tags').replaceChildren(...items.map(tag => {
            const n = accounts.filter(account => account.categories.includes(tag.id)).length;
            const label = choice(tag, n, active.tags, update);
            label.querySelector('small').setAttribute('aria-label',count(n,'cuenta','cuentas'));
            return label;
        }));
        field('no-tags').hidden = !!items.length;
        field('no-tags').textContent = categories.length ? commText('No hay categorías que coincidan.','Ez dago bat datorren kategoriarik.') : commText('Todavía no se han creado categorías en Usuarios web.','Ez da kategoriarik sortu webguneko erabiltzaileen atalean.');
    }
    function renderAccounts() {
        const query = normalize(field('account-search').value);
        const items = accounts.filter(account => normalize(account.name + ' ' + tagNames(account)).includes(query));
        field('accounts').replaceChildren(...items.map(item => {
            const label = choice(item,item.language.toUpperCase(),direct(),update);
            label.title = tagNames(item);
            return label;
        }));
        field('no-accounts').hidden = !!items.length;
    }
    function renderExclusions() {
        const query = normalize(field('person-search').value);
        const items = resolved.filter(item => normalize(item.name).includes(query));
        field('resolved').replaceChildren(...items.map(item => {
            const row = create('div');
            const toggle = create('button');
            const key = mailbox(item);
            toggle.type = 'button';
            toggle.dataset.exclude = '';
            const refresh = () => {
                const excluded = active.excluded.has(key);
                row.classList.toggle('cx-omitted',excluded);
                toggle.textContent = excluded ? commText('Incluir','Sartu') : commText('Excluir','Baztertu');
                toggle.setAttribute('aria-label',toggle.textContent + ' · ' + item.name);
            };
            toggle.onclick = () => {
                if (active.excluded.has(key)) active.excluded.delete(key);
                else active.excluded.add(key);
                refresh();
                update(false);
            };
            refresh();
            row.append(create('span',item.name),create('small',item.language.toUpperCase()),toggle);
            return row;
        }));
        field('no-resolved').hidden = !!items.length;
    }
    const input = field('other-email');
    const separators = /[\s,;]+/;
    const issues = {invalid:commText('Revisar','Berrikusi'),directory:commText('En el directorio','Direktorioan')};
    function issueFor(email) {
        const [local,domain,...extra] = email.split('@');
        if (email.length > 254 || !domain || extra.length || local.length > 64 ||
            !/^[a-z0-9!#$%&'*+/=?^_{|}~\x60-]+(?:\.[a-z0-9!#$%&'*+/=?^_{|}~\x60-]+)*$/.test(local) ||
            !domain.includes('.') || domain.split('.').some(label => !/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/.test(label))) {
            return 'invalid';
        }
        if (directory.has(email)) return 'directory';
        return '';
    }
    function finishEdit() {
        if (active.editing) active.language = active.editing.previousLanguage;
        active.pending = active.error = input.value = '';
        active.editing = null;
        field('other-language').value = active.language;
    }
    function refreshOthers() {
        renderOthers();
        update();
        input.focus();
    }
    function editExternal(key) {
        if (active.editing || active.pending.trim()) {
            input.focus();
            return;
        }
        active.editing = {key,previousLanguage:active.language};
        field('other-language').value = active.language = active.external.get(key).language;
        input.value = active.pending = key;
        active.duplicates = 0;
        refreshOthers();
        input.select();
    }
    function renderOthers() {
        const editing = !!active.editing;
        field('editing-panel').hidden = !editing;
        field('add-external').querySelector('span').textContent = editing ? commText('Aplicar','Aplikatu') : commText('Añadir','Gehitu');
        field('add-external').querySelector('svg')?.toggleAttribute('hidden',editing);
        field('missing-panel').hidden = !active.missing;
        field('missing-text').textContent = commText('Por privacidad, el borrador dejó fuera ','Pribatutasunagatik, zirriborroan kanpoan geratu dira ') +
            count(active.missing,commText('dirección sin confirmar','berretsi gabeko helbide'),commText('direcciones sin confirmar','berretsi gabeko helbide')) + commText('. Revisa la lista antes de continuar.','. Berrikusi zerrenda jarraitu aurretik.');
        field('duplicates').textContent = active.duplicates ?
            commText(count(active.duplicates,'repetida','repetidas') + '. Se conserva la primera selección.',active.duplicates+' helbide errepikatuta. Lehen hautapena mantentzen da.') : '';
        field('others').replaceChildren(...[...active.external].map(([key,item]) => {
            const row = create('div');
            row.dataset.issue = item.issue || '';
            const edit = create('button');
            edit.type = 'button';
            edit.dataset.editExternal = '';
            const label = item.issue ? issues[item.issue] : item.language === 'eu' ? commText('Euskera','Euskara') : commText('Castellano','Gaztelania');
            edit.setAttribute('aria-label',commText('Editar ','Editatu ') + key + ' · ' + label);
            edit.title = commText('Editar dirección e idioma','Editatu helbidea eta hizkuntza');
            edit.append(create('span',key),create('small',item.issue ? label : item.language.toUpperCase()));
            edit.onclick = () => editExternal(key);
            const remove = create('button','×');
            remove.type = 'button';
            remove.dataset.removeExternal = '';
            remove.setAttribute('aria-label',commText('Quitar ','Kendu ') + key);
            remove.title = commText('Quitar dirección','Kendu helbidea');
            remove.onclick = () => {
                if (active.editing?.key === key) finishEdit();
                active.external.delete(key);
                if (!item.issue) active.excluded.delete(key);
                active.duplicates = 0;
                refreshOthers();
            };
            row.append(edit,remove);
            return row;
        }));
    }
    function addExternal() {
        const tokens = input.value.toLowerCase().split(separators).filter(Boolean);
        if (!tokens.length) {
            input.focus();
            return;
        }
        const original = active.editing?.key;
        const edited = new Map(active.external);
        const keepExcluded = original && !edited.get(original).issue && active.excluded.has(original);
        const excluded = new Set(active.excluded);
        if (keepExcluded) excluded.delete(original);
        if (original) edited.delete(original);
        let duplicates = 0;
        for (const email of tokens) {
            if (edited.has(email) || (directory.has(email) && matches(directory.get(email)))) {
                duplicates++;
                continue;
            }
            if (edited.size >= 250) {
                active.error = commText('Puedes añadir hasta 250 direcciones externas. Acorta la lista y vuelve a intentarlo.','Kanpoko 250 helbide gehitu ditzakezu gehienez. Laburtu zerrenda eta saiatu berriro.');
                active.pending = input.value;
                update(false);
                field('audience-problem').scrollIntoView({block:'nearest'});
                return;
            }
            const issue = issueFor(email);
            if (keepExcluded && !issue) excluded.add(email);
            edited.set(email,{name:email,email,language:active.language,issue});
        }
        active.excluded = excluded;
        active.external = edited;
        active.duplicates = duplicates;
        finishEdit();
        refreshOthers();
        const list = field('others');
        const problem = list.querySelector('[data-issue=invalid]') || list.querySelector('[data-issue]:not([data-issue=""])');
        if (problem) list.scrollTop = Math.max(0,list.scrollTop + problem.getBoundingClientRect().bottom - list.getBoundingClientRect().bottom + 4);
        else list.scrollTop = list.scrollHeight;
        if (list.childElementCount) list.scrollIntoView({block:'nearest'});
    }
    field('cancel-external').onclick = () => { finishEdit(); refreshOthers(); };
    field('dismiss-missing').onclick = () => { active.missing = 0; refreshOthers(); };
    function review() {
        const details = create('details');
        details.dataset.recipientReview = '';
        details.append(create('summary',commText('Ver ','Ikusi ') + count(recipients.length,commText('destinatario','hartzaile'),commText('destinatarios','hartzaile')) + commText(' y ',' eta ') + count(omitted.length,commText('exclusión','bazterketa'),commText('exclusiones','bazterketa'))));
        const scope = scopes[active.mode].parentElement.textContent.trim();
        const tags = [...active.tags].map(id => names.get(id));
        let label = scope;
        if (active.mode === 1 && tags.length) {
            label += (active.match === 'every' ? commText(' · Todas',' · Guztiak') : commText(' · Cualquiera',' · Edozein')) + ' · ' + tags.join(', ');
        }
        if (active.mode === 1 && active.additions.size) label += ' · ' + count(active.additions.size,commText('cuenta añadida','gehitutako kontu'),commText('cuentas añadidas','gehitutako kontu'));
        if (active.mode !== 3 && active.external.size) label += ' · ' + count(active.external.size,commText('dirección externa','kanpoko helbide'),commText('direcciones externas','kanpoko helbide'));
        details.append(create('p',label));
        const list = create('ul');
        for (const item of [...recipients,...omitted]) {
            const omittedHere = active.excluded.has(mailbox(item));
            const row = create('li');
            row.classList.toggle('cx-omitted',omittedHere);
            row.append(create('span',item.name),create('small',omittedHere ? commText('Excluido','Baztertuta') : item.language === 'eu' ? commText('Euskera','Euskara') : commText('Castellano','Gaztelania')));
            list.append(row);
        }
        details.append(list);
        return details;
    }
    function paint(rebuild = true) {
        resolve();
        const [total,locales] = summary();
        field('total').textContent = total;
        field('locales').textContent = locales;
        field('audience-problem').textContent = active.pending && !active.error ? '' : problem();
        field('audience-warning').hidden = !active.warning;
        field('audience-warning').textContent = active.warning;
        const tagCount = active.tags.size + commText(' de ',' / ') + categories.length + commText(' categorías',' kategoria');
        const selected = [...active.tags].map(id => names.get(id)).join(' · ');
        field('picked-tags').textContent = selected && active.tags.size <= 3 ? tagCount + ' · ' + selected : tagCount;
        field('picked-tags').title = selected;
        field('clear-tags').hidden = !active.tags.size;
        field('extra-count').textContent = active.additions.size;
        field('picked-accounts').textContent = direct().size + commText(' de ',' / ') + accounts.length + commText(' cuentas',' kontu');
        field('clear-accounts').hidden = !direct().size;
        field('others-count').textContent = active.external.size;
        field('extra-count').hidden = !active.additions.size;
        field('others-count').hidden = !active.external.size;
        field('exclusions').hidden = !resolved.length;
        field('excluded-count').hidden = !omitted.length;
        field('excluded-count').textContent = count(omitted.length,commText('exclusión','bazterketa'),commText('exclusiones','bazterketa'));
        if (rebuild) renderExclusions();
    }
    function update(rebuild = true) {
        paint(rebuild);
        changed();
    }
    function renderScope() {
        const groups = active.mode === 1;
        const individual = active.mode === 2;
        const external = active.mode === 3;
        scopes[active.mode].checked = true;
        field('category-mode').hidden = !groups;
        field('match').value = active.match;
        field('individuals').hidden = !groups;
        field('people-panel').hidden = !groups && !individual;
        if (groups) field('individuals').append(field('people-panel'));
        else field('individuals').after(field('people-panel'));
        field('extra-panel').hidden = external;
        if (external) field('extra-panel').after(field('other-panel'));
        else field('extra-panel').append(field('other-panel'));
        field('other-panel').hidden = false;
        field('other-email').value = active.pending;
        field('other-language').value = active.language;
        if (groups) renderTags();
        if (groups || individual) renderAccounts();
        renderOthers();
    }
    function show(index, restartTrial = false) {
        // Una prueba nueva nunca hereda el directorio ni los contactos de otra prueba.
        if (index === 1 && restartTrial) drafts[1] = state(3);
        if (active === drafts[index]) return;
        active = drafts[index];
        for (const search of root.querySelectorAll('input[type=search]')) search.value = '';
        field('tags').replaceChildren();
        field('accounts').replaceChildren();
        field('individuals').open = !!active.additions.size;
        field('extra-panel').open = !!(active.pending || active.missing || active.external.size);
        field('exclusions').open = false;
        renderScope();
        paint();
    }
    // Los borradores conservan los criterios. El histórico recupera cuentas concretas.
    function save() {
        const external = [...active.external].filter(([,item]) => !item.issue);
        const missing = active.missing + active.external.size - external.length +
            (!active.editing && active.pending.trim() ? 1 : 0);
        return {
            mode:active.mode, match:active.match, tags:[...active.tags], manual:[...active.manual],
            additions:[...active.additions], excluded:[...active.excluded], language:active.language,
            external:external.map(([email,item]) => [email,item.language]),
            ...(missing ? {missing} : {})
        };
    }
    function restore(snapshot) {
        const index = drafts.indexOf(active);
        const next = state();
        if (snapshot) {
            next.mode = [0,1,2,3].includes(snapshot.mode) ? snapshot.mode : 2;
            if (snapshot.match === 'every') next.match = 'every';
            if (['eu','es'].includes(snapshot.language)) next.language = snapshot.language;
            if (Number.isSafeInteger(snapshot.missing) && snapshot.missing > 0) next.missing = snapshot.missing;
            const stale = () => next.warning = commText('Algunas cuentas o categorías ya no están disponibles. Revisa la lista actual antes de continuar.','Kontu edo kategoria batzuk ez daude jada erabilgarri. Berrikusi zerrenda jarraitu aurretik.');
            const ids = new Set(accounts.map(item => item.id));
            const list = key => Array.isArray(snapshot[key]) ? snapshot[key] : [];
            for (const key of ['tags','manual','additions']) {
                for (const id of list(key)) {
                    if ((key === 'tags' ? names : ids).has(id)) next[key].add(id);
                    else stale();
                }
            }
            for (const item of list('external')) {
                if (!Array.isArray(item)) continue;
                const [email, language] = item;
                if (typeof email === 'string' && !issueFor(email) && ['eu','es'].includes(language)) {
                    next.external.set(email,{name:email,email,language,issue:''});
                } else stale();
            }
            const emails = new Set([...accounts.map(mailbox),...next.external.keys()]);
            for (const email of list('excluded')) {
                if (emails.has(email)) next.excluded.add(email);
            }
        }
        drafts[index] = next;
        show(index);
    }
    for (const radio of scopes) radio.onchange = () => {
        active.mode = Number(radio.value);
        if (active.pending || active.external.size || active.missing) field('extra-panel').open = true;
        field('person-search').value = '';
        renderScope();
        update();
    };
    field('tag-search').oninput = renderTags;
    field('account-search').oninput = renderAccounts;
    field('person-search').oninput = renderExclusions;
    field('clear-tags').onclick = () => {
        active.tags.clear();
        renderTags();
        update();
        field('tag-search').focus();
    };
    field('clear-accounts').onclick = () => {
        direct().clear();
        renderAccounts();
        update();
        field('account-search').focus();
    };
    field('match').onchange = e => { active.match = e.target.value; update(); };
    field('other-language').onchange = e => { active.language = e.target.value; };
    input.oninput = e => {
        if (e.isComposing) return;
        const previous = active.pending;
        active.pending = input.value;
        active.error = '';
        if (!active.pending.trim() && !active.editing) active.pending = input.value = '';
        if (active.pending.trim() && separators.test(active.pending.trimStart())) return addExternal();
        if (!!previous.trim() !== !!active.pending.trim()) update(false);
        else field('audience-problem').textContent = '';
    };
    input.onpaste = e => {
        const text = e.clipboardData?.getData('text/plain');
        if (!text?.trim()) return;
        e.preventDefault();
        input.setRangeText(text,input.selectionStart,input.selectionEnd,'end');
        addExternal();
    };
    input.onkeydown = e => {
        if (e.key === 'Escape' && active.editing) {
            e.preventDefault();
            e.stopPropagation();
            field('cancel-external').click();
        }
        if (e.key === 'Enter' && !e.isComposing) {
            e.preventDefault();
            addExternal();
        }
    };
    field('add-external').onclick = addExternal;
    return {
        show,summary,languages,problem,review,save,restore,addresses:()=>recipients.map(item=>[mailbox(item),item.language]),
        recipients: () => recipients.filter(item => item.id).map(item => item.id),
        restoreRecipients: ids => restore({mode:2,manual:ids})
    };
};
