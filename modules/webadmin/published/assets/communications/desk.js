(() => {
    'use strict';
    const root = document.querySelector('[data-proposal]');
    if (!root || root.dataset.ready) return;
    root.dataset.ready = '1';
    const one = (selector, scope = root) => scope.querySelector(selector);
    const all = (selector, scope = root) => [...scope.querySelectorAll(selector)];
    const dialogs = Object.fromEntries(all('dialog[data-layer]').map(d => [d.dataset.layer, d]));
    // Los mensajes largos admiten Av Pág/Re Pág al recibir el foco. Los que
    // caben enteros no añaden una parada al recorrido con Tab.
    const scrollAreas = new ResizeObserver(entries => {
        for (const { target } of entries) {
            if (target.scrollHeight > target.clientHeight + 1) target.tabIndex = 0;
            else target.removeAttribute('tabindex');
        }
    });
    for (const body of all('dialog .cx-body')) scrollAreas.observe(body);
    const writer = dialogs.redactor;
    const motion = window.createDialogMotion(window.gsap);
    const channels = ['avisos','noticias','correo'];
    const channelLink = () => channels.find(name => location.hash === '#' + name);
    // Los pasos del asistente comparten diálogo. La lectura siempre parte de un editor.
    const nextLayers = new Map([
        [undefined, channels],
        ['avisos',['lectura']], ['noticias',['lectura']], ['lectura',['pieza']],
        ['correo',['detalle','registro','ajustes','a']], ['detalle',['a']],
        ['ajustes',['remitente','firma','a']], ['a',['b']], ['b',['c']]
    ]);
    function validPath(steps) {
        if (!Array.isArray(steps)) return false;
        let parent;
        for (const step of steps) {
            if (!nextLayers.get(parent)?.includes(step)) return false;
            parent = step;
        }
        return true;
    }
    function historyPath(steps) {
        if (validPath(steps)) return steps;
        // Repara también la entrada guardada para que Recargar y Adelante sean seguros.
        history.replaceState({commPreview:[]}, '', location.pathname + location.search);
        return [];
    }
    const reduce = matchMedia('(prefers-reduced-motion: reduce)');
    const show = (element, backwards = false) => {
        if (!reduce.matches) element.animate([
            { opacity: .55, transform: 'translateY(' + (backwards ? '-4' : '5') + 'px)' },
            { opacity: 1, transform: 'none' }
        ], { duration: 155, easing: 'ease-out' });
    };

    // Una sola superficie activa. Cada ficha recuerda el control que la abrió.
    let path = [];
    let moving = false;
    let returnPoint;
    let campaignId = 0;
    const triggers = [];
    const current = () => path.at(-1);
    const isWizard = id => ['a','b','c'].includes(id);
    const screen = () => one('[data-screen=inicio]');
    const active = () => isWizard(current()) ? writer : dialogs[current()];
    const isTest = () => path.includes('ajustes');
    const skipped = () => {
        const n = history.state?.skippedTestSteps;
        return Number.isSafeInteger(n) && n > 0 && n < history.length ? n : 0;
    };
    const state = () => ({ commPreview:path, campaignId,
        ...(isTest() ? {skippedTestSteps:skipped()} : {draft:library.current()?.id}) });
    const restore = (d, opener) => {
        const heading = one(d.tagName === 'DIALOG' ? 'h2' : 'h1', d);
        heading.tabIndex = -1;
        if (opener?.isConnected && d.contains(opener) && opener.getClientRects().length) opener.focus({preventScroll:true});
        else heading.focus({preventScroll:true});
    };
    // Solo un clic o toque aporta coordenadas. Con teclado se conserva la transición.
    function contact(event) {
        if (event?.detail || event?.pointerType) return { x: event.clientX, y: event.clientY };
    }
    function render(previous = [], point) {
        const backwards = previous.length > path.length;
        const dialog = active();
        const open = one('dialog[data-layer][open]');
        const origin = open !== dialog ? motion.capture(open) : null;
        if (open === writer && dialog !== writer) library.flush();
        if (open && open !== dialog) open.close();
        document.querySelector('.compose-dialog[open]')?.close('cancel');
        if (current()!=='c') {ticket=null; generation++;}
        if (dialog === writer) refreshWizard(open === writer && previous.includes('ajustes') === isTest());
        if (dialog === dialogs.detalle) library.detail(campaignId);
        if (dialog === dialogs.registro) activity();
        if (dialog === dialogs.lectura || dialog === dialogs.pieza) previewReader();
        const surface = dialog || screen();
        if (dialog && open !== dialog) dialog.showModal();
        if (previous.length || path.length) {
            restore(surface, backwards ? triggers[path.length] : null);
            if (dialog === writer && open === writer) {
                one('.cx-body', writer).scrollTop = 0;
                one('[aria-current=step]', writer).focus({preventScroll:true});
                show(one('[data-part]:not([hidden])', writer), backwards);
            } else if (dialog) motion.play(dialog, origin, { backwards, point });
        }
    }
    async function activity() {
        const list=one('[data-events]');
        const status=one('[data-events-status]');
        const filter=one('[data-event-filter]');
        const date=new Intl.DateTimeFormat(root.dataset.ui,{dateStyle:'short',timeStyle:'short'});
        status.textContent=commText('Cargando…','Kargatzen…');
        list.replaceChildren();
        filter.oninput=()=>{
            const term=filter.value.trim().toLowerCase();
            let visible=0;
            for (const row of list.children) {
                row.hidden=!row.textContent.toLowerCase().includes(term);
                if (!row.hidden) visible++;
            }
            status.textContent=visible ? '' : commText('Sin resultados.','Ez dago emaitzarik.');
        };
        try {
            const response=await fetch('?view=activity',{redirect:'error'});
            if (!response.ok) throw new Error();
            const fragment=document.createDocumentFragment();
            for (const row of await response.json()) {
                const item=document.createElement('li');
                const title=document.createElement('strong');
                const result=document.createElement('span');
                title.textContent=row.kind+' · '+row.status;
                result.textContent=date.format(new Date(row.time))+' · '+row.address;
                item.append(title,result);
                fragment.append(item);
            }
            list.replaceChildren(fragment);
            filter.oninput();
        } catch { status.textContent=commText('No se pudo consultar el registro.','Ezin izan da erregistroa kontsultatu.'); }
    }
    function enter(id, trigger, event) {
        const old = path;
        const next = [...path, id];
        if (!validPath(next)) return;
        triggers[path.length] = trigger;
        path = next;
        const url = id === 'lectura' || id === 'pieza' ? location.href : '#' + path.join('/');
        history.pushState(state(), '', url);
        render(old, contact(event));
    }
    function rewind(levels) {
        // Al salir de la prueba saltar también los pasos invalidados por una recarga.
        const extra = isTest() && isWizard(current()) && levels > stepNumber() ? skipped() : 0;
        history.go(-(levels + extra));
    }
    function back(levels = 1, event) {
        if (!path.length || moving) return;
        if (isWizard(current()) && composer.busy()) return;
        moving = true;
        returnPoint = contact(event);
        rewind(Math.min(levels, path.length));
    }
    function close(event) {
        back(isWizard(current()) ? path.length - path.indexOf('a') : 1, event);
    }
    let waitingForFile, queuedId;
    window.addEventListener('popstate', e => {
        if (queuedId) {
            history.replaceState({queuedId},'',location.pathname);
            return location.reload();
        }
        if (isWizard(current()) && composer.busy()) {
            // El historial del navegador también puede cambiar durante una subida.
            moving = true;
            waitingForFile = e;
            return;
        }
        restoreHistory(e);
    });
    function restoreHistory(e) {
        const old = path;
        const point = returnPoint;
        returnPoint = undefined;
        moving = false;
        const channel = channelLink();
        path = historyPath(e.state?.commPreview ?? (channel ? [channel] : []));
        campaignId = e.state?.campaignId ?? 0;
        if (isWizard(current()) && !isTest() && e.state?.draft && e.state.draft !== library.current()?.id) {
            if (!library.load(e.state.draft)) path = path.slice(0, path.indexOf('a') + 1);
        }
        if (!e.state?.commPreview && path.length) {
            triggers[0] = one('[data-go='+channel+']');
            history.replaceState(state(), '', location.href);
        }
        render(old, point);
    }
    for (const dialog of Object.values(dialogs)) {
        dialog.addEventListener('cancel', e => { e.preventDefault(); close(); });
    }

    const trial = {id:'trial', files:[], data:{lang:root.dataset.default,versions:{
        eu:{subject:'Posta-proba',html:'Hau posta elektronikoko proba bat da.'},
        es:{subject:'Prueba de correo',html:'Este es un mensaje de prueba.'}
    }}};
    const media = window.proposalMedia(root);
    const news = window.proposalNews(dialogs.noticias,media);
    function populate(dialog, copy) {
        for (const block of all('[data-version]',dialog)) {
            const values = copy[block.dataset.version];
            const fields = dialog === dialogs.avisos ? ['input','textarea'] : ['input'];
            fields.forEach((tag, i) => {
                const field = one(tag,block);
                field.value = values[i];
                field.oninput = () => { values[i] = field.value; };
            });
        }
        if (dialog === dialogs.noticias) news.edit(copy);
    }
    function noticeIcon(entry) {
        for (const option of all('[data-notice-icon]')) {
            const active = option.dataset.noticeIcon === entry.icon;
            option.setAttribute('aria-pressed',String(active));
            if (active) one('[data-icon-name]').textContent = option.title;
        }
    }
    function version(dialog, lang) {
        for (const button of all('[data-lang]', dialog)) button.setAttribute('aria-pressed',String(button.dataset.lang === lang));
        for (const block of all('[data-version]', dialog)) block.hidden = block.dataset.version !== lang;
    }
    const savedPosts = JSON.parse(root.dataset.posts);
    delete root.dataset.posts;
    for (const kind of ['avisos','noticias']) {
        const dialog = dialogs[kind];
        const picker = one('[data-audience]',dialog);
        const select = one('[data-choose-entry]',dialog);
        const create = one('[data-entry=new]',dialog);
        const submit = one('[data-save-post]',dialog);
        const remove=one('[data-remove-post]',dialog);
        remove.onclick=async ()=>{
            if (!current.id || !confirm(commText('¿Retirar este contenido de la zona privada?','Eduki hau eremu pribatutik kendu nahi duzu?'))) return;
            body.inert=submit.disabled=remove.disabled=true;
            try {
                const response=await fetch(location.pathname,{method:'POST',redirect:'error',body:new URLSearchParams({
                    action:'delete-post',csrf:one('[data-files-form] [name=csrf]').value,id:current.id,revision:current.revision,confirm:'1'
                })});
                if (!response.ok) throw new Error();
                entries.splice(entries.indexOf(current),1);
                historyList();
                choose(entries[0]);
                status(commText('Contenido retirado.','Edukia kenduta.'));
            } catch {status(commText('No se pudo retirar. Recarga y revisa la versión actual.','Ezin izan da kendu. Kargatu berriro eta berrikusi uneko bertsioa.'),true);}
            finally {body.inert=submit.disabled=remove.disabled=false;}
        };
        const preview = one('[data-go=lectura]',dialog);
        const feedback = one('[data-post-status]',dialog);
        const body = one('.cx-body',dialog);
        const blank = () => ({kind,id:'',revision:0,icon:kind,audience:'',cover:'',alt:{eu:'',es:''},eu:['',''],es:['','']});
        const saved = savedPosts.filter(post => post.kind === kind);
        const entries = [blank(),...saved];
        let current;
        function status(message = '',error = false) {
            feedback.classList.toggle('cx-error',error);
            feedback.textContent = message;
        }
        function highlight() {
            remove.hidden=!current.id;
            select.selectedIndex = entries.indexOf(current);
            all('[data-entry]',dialog).forEach((item,i) => item.setAttribute('aria-pressed',String(entries[i] === current)));
        }
        function choose(entry) {
            status();
            current = entry;
            highlight();
            populate(dialog,entry);
            if (kind === 'avisos') noticeIcon(entry);
            picker.querySelector('[data-missing]')?.remove();
            picker.value = entry.audience;
            if (picker.selectedIndex < 0) {
                const missing = new Option(commText('Categoría retirada · elige otra','Kategoria kenduta · aukeratu beste bat'),entry.audience);
                missing.dataset.missing = '';
                missing.disabled = missing.selected = true;
                picker.add(missing);
            }
            if (dialog.open) {
                body.scrollTop = 0;
                if (!entry.id) one('[data-version]:not([hidden]) input',dialog).focus({preventScroll:true});
            }
        }
        function historyList() {
            for (const button of all('[data-entry]:not([data-entry=new])',dialog)) button.remove();
            select.replaceChildren(new Option(commText('Abrir histórico…','Ireki historia…'),''));
            for (const entry of entries.slice(1)) {
                const title = entry.es[0] || entry.eu[0];
                const button = document.createElement('button');
                button.dataset.entry = entry.id;
                const shape = kind === 'avisos' ? one('[data-notice-icon="'+entry.icon+'"] svg',dialog) : one('h2 svg',dialog);
                const label = document.createElement('span');
                label.textContent = title;
                button.append(shape.cloneNode(true),label);
                button.onclick = () => choose(entry);
                select.before(button);
                select.add(new Option(title,entry.id));
            }
        }
        select.onchange = () => choose(entries[select.selectedIndex]);
        create.onclick = () => choose(entries[0]);
        picker.onchange = () => {current.audience = picker.value; status();};
        for (const icon of all('[data-notice-icon]',dialog)) icon.onclick = () => {
            current.icon = icon.dataset.noticeIcon;
            noticeIcon(current);
            status();
        };
        dialog.addEventListener('input', () => status());
        for (const tool of all('[data-cover],[data-no-cover]',dialog)) tool.addEventListener('click', () => status());
        submit.onclick = async () => {
            if (submit.disabled) return;
            if (kind === 'noticias') news.sync();
            const {id,revision,icon,audience,cover,alt,eu,es} = current;
            const payload = JSON.stringify({kind,id,revision,icon,audience,cover,alt,eu,es});
            body.inert = submit.disabled = preview.disabled = true;
            status(commText('Guardando…','Gordetzen…'));
            try {
                const response = await fetch(location.pathname,{
                    method:'POST',redirect:'error',
                    body:new URLSearchParams({csrf:one('[name=csrf]').value,action:'save-post',payload})
                });
                if (response.status === 401 || response.status === 403) throw new Error(commText('La sesión ha caducado. Copia el texto antes de volver a entrar.','Saioa iraungi da. Kopiatu testua berriz sartu aurretik.'));
                if (!response.headers.get('content-type')?.includes('application/json')) throw new Error(commText('No se pudo comprobar el guardado. Conserva el texto y vuelve a intentarlo.','Ezin izan da egiaztatu mezua gordeta dagoen. Gorde testua eta saiatu berriro.'));
                const result = await response.json();
                if (!response.ok) throw new Error(result.error || commText('No se pudo guardar.','Ezin izan da gorde.'));
                if (!id) entries[0] = blank();
                else entries.splice(entries.indexOf(current),1);
                // Conserva los editores y su historial de deshacer al actualizar la revisión.
                current.id = result.id;
                current.revision = result.revision;
                entries.splice(1,0,current);
                historyList();
                highlight();
                status(kind === 'avisos' ? commText('Aviso guardado.','Oharra gordeta.') : commText('Noticia guardada.','Berria gordeta.'));
            } catch (error) {
                status(error instanceof TypeError ? commText('No se pudo guardar. Comprueba la conexión e inténtalo de nuevo.','Ezin izan da gorde. Egiaztatu konexioa eta saiatu berriro.') : error.message,true);
            } finally {
                body.inert = submit.disabled = preview.disabled = false;
                if (dialog.open) submit.focus({preventScroll:true});
            }
        };
        historyList();
        choose(entries[0]);
        version(dialog,root.dataset.default);
    }
    function canRead(option,group) {
        return !!option && !option.hasAttribute('data-denied-user') && (!group || JSON.parse(option.dataset.tags).includes(group));
    }
    function previewReader() {
        const dialog = dialogs[path[0]];
        const group = one('[data-audience]',dialog).value;
        const allowed = canRead(one('[data-reader]').selectedOptions[0],group);
        const article = one('[data-private]');
        const selected = one('[data-version]:not([hidden])',dialog);
        const other = one('[data-version][hidden]',dialog);
        // Si solo existe una traducción, se lee esa versión, igual que en Familias.
        const block = !one('input',selected).value.trim() && one('input',other).value.trim() ? other : selected;
        article.hidden = !allowed;
        one('[data-go=pieza]').hidden = !allowed;
        one('[data-reading-title]').replaceChildren();
        one('[data-denied]').hidden = allowed;
        const label = one('small',article);
        const title = one('h3',article);
        const content = one('[data-private-content]',article);
        for (const node of [label,title,content]) node.replaceChildren();
        if (!allowed) return;
        title.lang = content.lang = block.dataset.version;
        title.textContent = one('input',block).value || commText('Sin título','Izenbururik gabe');
        one('[data-reading-title]').textContent = title.textContent;
        one('[data-reading-title]').lang = block.dataset.version;
        if (dialog === dialogs.avisos) {
            const icon = one('[data-notice-icon][aria-pressed=true]',dialog);
            one('[data-reading-title]').prepend(one('svg',icon).cloneNode(true),' ');
            label.append(one('svg',icon).cloneNode(true),icon.title);
            const text = document.createElement('p');
            text.textContent = one('textarea',block).value || commText('El contenido aparecerá aquí.','Edukia hemen agertuko da.');
            content.append(text);
        } else {
            label.textContent = commText('Noticia interna','Barneko berria');
            news.preview(content,block.dataset.version);
        }
    }
    one('[data-reader]').onchange = () => {
        if (current() === 'lectura') previewReader();
    };
    const header = {Accept:'application/json'};
    async function submit(data) {
        const params = new URLSearchParams(data);
        params.set('csrf',one('[data-files-form] [name=csrf]').value);
        const response = await fetch(location.pathname,{method:'POST',headers:header,body:params,redirect:'error'});
        if (!response.headers.get('content-type')?.includes('application/json')) throw new Error(commText('Vuelve a entrar en el panel.','Sartu berriro panelean.'));
        const result = await response.json();
        if (!response.ok) throw new Error(result.error || commText('No se pudo completar la operación.','Ezin izan da eragiketa burutu.'));
        return result;
    }
    const signature = one('[data-signature]');
    const signatureText = one('textarea',signature);
    const signatureInfo = one('[data-signature-copy]');
    let signing = false;
    signatureText.value = signature.dataset.value;
    const signatureEditor = window.createMailEditor(signature,media.ask, async file => {
        signing = true;
        try { return await media.upload(file,'image', message=>signatureInfo.textContent=message); }
        finally { signing = false; }
    },{signature:true});
    for (const button of all('[data-contact]')) button.onclick = ()=>signatureEditor.addContact(button.dataset.contact);
    one('[data-save-signature]').onclick = async function () {
        if (signing || this.disabled) return;
        this.disabled = true;
        signatureEditor.sync();
        try {
            const result = await submit({action:'signature',revision:signature.dataset.revision,
                enabled:one('[data-use-signature]').checked?'1':'0',payload:signatureText.value});
            signature.dataset.revision = result.revision;
            signatureInfo.textContent = commText('Firma guardada.','Sinadura gordeta.');
        } catch (error) { signatureInfo.textContent=error.message; }
        finally { this.disabled=false; }
    };
    root.addEventListener('submit',async e=>{
        e.preventDefault();
        const form=e.target;
        const sender=form.closest('[data-sender]');
        if (!sender && !form.closest('[data-record-controls]')) return;
        const info=one(sender?'[data-sender-result]':'[data-record-state]');
        const button=one('button:not([type=button])',form);
        if (button) button.disabled=true;
        try {
            const result=await submit(new URLSearchParams(new FormData(form)));
            if (sender) {
                sender.innerHTML=result.form;
                info.textContent=commText('Cuenta guardada.','Kontua gordeta.');
            } else await library.detail(campaignId);
        } catch (error) { info.textContent=error.message; }
        finally { if (button) button.disabled=false; }
    });
    one('[data-history-filter]').oninput=function () {
        const value=this.value.trim().toLowerCase();
        for (const row of all('#cx-list [data-campaign]')) row.hidden=!row.textContent.toLowerCase().includes(value);
    };
    let ticket, generation=0, sending=false;
    const confirmed=one('[data-accept]');
    const checkInfo=one('[data-check-status]');
    const sendButton=one('[data-continue]');
    function confirmState() {
        if (current()==='c') sendButton.disabled=!ticket || !confirmed.checked || sending;
    }
    confirmed.onchange=confirmState;
    async function checkMail(languages) {
        const run=++generation;
        ticket=null;
        confirmed.checked=false;
        confirmState();
        checkInfo.textContent=commText('Comprobando los destinatarios y el contenido…','Hartzaileak eta edukia egiaztatzen…');
        one('[data-review]').replaceChildren();
        const item=isTest()?trial:library.current();
        const payload=JSON.stringify({...composer.snapshot(),audience:audience.save(),
            origin:item.data.origin || '',step:2,lang:selectedLang()});
        const test=isTest()?'1':'0';
        try {
            const result=await submit({action:'check-mail',payload,test});
            if (run!==generation || current()!=='c') return;
            const ordered=list=>JSON.stringify(list.map(([email,lang])=>[email.toLowerCase(),lang]).sort());
            if (ordered(result.addresses)!==ordered(audience.addresses())) throw new Error(commText('Ha cambiado la audiencia. Recarga para revisarla.','Hartzaileak aldatu dira. Kargatu berriro zerrenda berrikusteko.'));
            const previews=languages.map(lang=>composer.review(lang,result.sender?.signature || ''));
            if (result.footer) for (const preview of previews) {
                const footer=document.createElement('div');
                footer.innerHTML=result.footer;
                for (const image of footer.querySelectorAll('img[data-id]')) image.src='?view=file&id='+encodeURIComponent(image.dataset.id);
                preview.lastElementChild.replaceWith(footer);
            }
            one('[data-review]').replaceChildren(...previews);
            checkInfo.textContent=(result.sender ? result.sender.name+' · '+result.sender.from+' · ' : '') +
                (result.quota ? 'La cola podrá continuar a partir de '+new Date(result.quota).toLocaleString()+'.' :
                    isTest()?commText('La prueba se enviará a las direcciones seleccionadas.','Proba hautatutako helbideetara bidaliko da.'):commText('El envío se añadirá a la cola.','Bidalketa ilaran jarriko da.'));
            ticket={payload,test,id:result.signature};
        } catch(error) {
            if (run===generation) checkInfo.textContent=error.message;
        }
    }
    async function queueMail() {
        if (!ticket || !confirmed.checked || sending) return;
        sending=true;
        const proof=ticket;
        writer.inert=true;
        confirmState();
        checkInfo.textContent=commText('Añadiendo el envío a la cola…','Bidalketa ilaran jartzen…');
        try {
            const result=await submit({...proof,action:'queue-mail',confirm:'1'});
            if (proof.test==='0') await library.markSent();
            queuedId=result.queued;
            rewind(path.length);
        } catch (error) {
            checkInfo.textContent=error.message+' Comprueba el histórico antes de repetir.';
            sending=false;
            writer.inert=false;
            confirmed.checked=false;
            confirmState();
        }
    }
    const testIndex = () => Number(isTest());
    const library = window.proposalLibrary(root,resume);
    const audience = window.proposalAudience(writer,changed);
    const composer = window.proposalComposer(writer,changed,media);
    const stepNumber = () => ['a','b','c'].indexOf(current());
    const selectedLang = () => one('[data-lang][aria-pressed=true]',writer).dataset.lang;
    const saveButton = one('[data-save]');
    let edited = false;
    function save(now = false) {
        if (isTest() || !isWizard(current()) || composer.busy()) return;
        edited = true;
        const data = library.current().data;
        const previousId = library.current().id;
        library.update({...composer.snapshot(),audience:audience.save(),origin:data.origin,step:stepNumber(),lang:selectedLang()},now);
        if (previousId !== library.current().id) composer.rename(library.current().id);
    }
    function changed() {
        if (!isWizard(current())) return;
        edited = true;
        validate();
        save();
        if (waitingForFile && !composer.busy()) {
            const event = waitingForFile;
            waitingForFile = null;
            // Dejar que el editor termine de insertar la imagen antes de guardar y salir.
            setTimeout(() => restoreHistory(event), 0);
        }
    }
    function resume(entry,trigger,event) {
        const step = entry.data.step;
        enter('a',trigger,event);
        if (step && !audience.problem()) moveTo(step === 2 && !validate() ? 1 : step,trigger);
    }
    function validate() {
        const invalid = audience.problem();
        const problem = invalid || composer.problem(audience.languages());
        const canReview = !problem;
        for (const button of all('[data-previous],[data-close],[data-step="0"]', writer)) button.disabled = composer.busy();
        one('[data-step="1"]').disabled = !!invalid || composer.busy();
        one('[data-step="2"]').disabled = !canReview;
        one('[data-continue]').disabled = current()==='a' ? !!invalid : !canReview;
        saveButton.disabled = composer.busy();
        one('[data-needed]').hidden = canReview;
        one('[data-needed]').textContent = problem;
        return canReview;
    }
    function refreshWizard(inside) {
        if (!inside) edited = false;
        const entry = isTest() ? trial : library.current() || library.fresh();
        const data = entry.data;
        audience.show(testIndex(), !inside);
        if (!inside && !isTest()) audience.restore(data.audience);
        // La selección de prueba solo existe en memoria. Nunca restaurar B/C sin ella.
        if (isTest() && stepNumber() > 0 && audience.problem()) {
            const skippedTestSteps = skipped() + stepNumber();
            path = path.slice(0, path.indexOf('a') + 1);
            history.replaceState({...state(), skippedTestSteps}, '', '#' + path.join('/'));
            ticket = null;
            generation++;
        }
        const step = stepNumber();
        composer.ensureDraft(testIndex(),entry);
        one('.cx-store').hidden = isTest();
        one('#cx-redactor').textContent = isTest() ? commText('Prueba de envío','Bidalketa-proba') : data.origin ? commText('Copia del comunicado','Jakinarazpenaren kopia') : commText('Comunicado','Jakinarazpena');
        one('[data-copied]').hidden = !data.origin;
        one('[data-copied]').textContent = data.origin ? commText('Copia editable de «'+data.origin+'». Revisa la selección antes de continuar.','«'+data.origin+'» mezuaren kopia editagarria. Berrikusi hautapena jarraitu aurretik.') : '';
        for (const el of all('[data-part]')) el.hidden = Number(el.dataset.part) !== step;
        for (const button of all('[data-step]')) {
            if (Number(button.dataset.step) === step) button.setAttribute('aria-current','step');
            else button.removeAttribute('aria-current');
        }
        const previous = isTest()?commText('configuración','konfiguraziora'):path.includes('detalle')?commText('detalle','xehetasunetara'):commText('correos','postara');
        one('[data-previous]').textContent = [commText('Volver a ','Itzuli ') + previous,commText('Destinatarios','Hartzaileak'),commText('Volver a redactar','Itzuli idazketara')][step];
        one('[data-continue]').textContent = [commText('Continuar a redactar','Jarraitu idazten'),commText('Revisar','Berrikusi'),isTest()?commText('Enviar prueba','Bidali proba'):commText('Confirmar envío','Berretsi bidalketa')][step];
        const languages = audience.languages();
        for (const button of all('[data-lang]',writer)) button.hidden = !languages.includes(button.dataset.lang);
        const lang = inside ? selectedLang() : data.lang;
        version(writer, languages.includes(lang) ? lang : languages[0] || 'eu');
        validate();
        if (edited) save();
        if (step === 2) {
            one('[data-addressing]').textContent = audience.summary().join(' · ');
            one('[data-address-list]').replaceChildren(audience.review());
            checkMail(languages);
        }
    }
    function moveTo(step, trigger, event) {
        const from = ['a','b','c'].indexOf(current());
        if (step < from) return back(from-step, event);
        if (step === 2 && !validate()) return;
        if (step === 3) return queueMail();
        for (let n=from+1;n<=step;n++) enter(['a','b','c'][n],trigger);
    }
    root.addEventListener('click', e => {
        const button = e.target.closest('button');
        if (!button || moving) return;
        const data = button.dataset;
        if (data.go && (!(active() || screen()).contains(button) || !button.getClientRects().length)) return;
        if ('close' in data) return close(e);
        if ('back' in data || 'previous' in data) return back(1, e);
        if ('lang' in data) {
            version(active(),data.lang);
            if (isWizard(current())) {
                if (isTest()) trial.data.lang = data.lang;
                else if (edited) save();
            }
            return;
        }
        if ('save' in data) return save(true);
        if ('step' in data) return moveTo(Number(data.step),button,e);
        if ('continue' in data) return moveTo(['a','b','c'].indexOf(current())+1,button,e);
        if ('expand' in data) {
            const point = contact(e);
            const origin = motion.capture(active());
            const wide = active().classList.toggle('cx-wide');
            button.setAttribute('aria-pressed',String(wide));
            one('span',button).textContent = wide?commText('Restaurar','Leheneratu'):commText('Ampliar','Handitu');
            motion.play(active(), origin, { resize: true, backwards: !wide, point });
        }
        if ('fold' in data) {
            const point = contact(e);
            const origin = motion.capture(active());
            const list = one('#'+button.getAttribute('aria-controls'));
            list.hidden = !list.hidden;
            button.setAttribute('aria-expanded',String(!list.hidden));
            motion.play(active(), origin, { resize: true, backwards: list.hidden, point });
            if (!list.hidden) show(list);
        }
        if ('reuse' in data) {
            const copy = library.fresh(library.original(campaignId));
            copy.data.lang = one('[data-lang][aria-pressed=true]',dialogs.detalle).dataset.lang;
            resume(copy,button,e);
            return save(true);
        }
        if (data.go === 'detalle') campaignId = Number(data.campaign || 0);
        if (data.go === 'redactor') return resume(library.fresh(),button,e);
        if (data.go) {
            const id = data.go === 'prueba' ? 'a' : data.go;
            if (id==='lectura') {
                const group = one('[data-audience]',active()).value;
                const reader = one('[data-reader]');
                reader.selectedIndex = Math.max(0,[...reader.options].findIndex(option => canRead(option,group)));
            }
            enter(id, button, e);
        }
    });
    if (history.state?.queuedId) {
        campaignId=history.state.queuedId;
        history.replaceState(state(),'',location.pathname);
        enter('correo',one('[data-go=correo]'));
        enter('detalle',one('[data-go=detalle]'));
    } else if (history.state?.commPreview) {
        path = historyPath(history.state.commPreview);
        campaignId = history.state.campaignId ?? 0;
        if (isWizard(current()) && !isTest() && !library.load(history.state.draft)) {
            path = path.slice(0,path.indexOf('a')+1);
        }
        render();
    } else {
        const channel = channelLink();
        history.replaceState(state(), '', location.pathname + location.search);
        if (channel) enter(channel,one('[data-go='+channel+']'));
    }
})();
