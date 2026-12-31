window.proposalLibrary = (root, resume) => {
    'use strict';
    const one = selector => root.querySelector(selector);
    const create = (tag, text) => {
        const node = document.createElement(tag);
        node.textContent = text;
        return node;
    };
    const library = one('[data-library]');
    const entries = new Map(JSON.parse(library.dataset.library).reverse().map(item => [item.id,item]));
    library.dataset.library = '';
    const csrf = one('[name=csrf]').value;
    const list = one('[data-draft-list]');
    const filter = one('[data-draft-filter]');
    const error = one('[data-library-error]');
    const status = one('[data-save-status]');
    const saveButton = one('[data-save]');
    const format = new Intl.DateTimeFormat(commText('es-ES','eu-ES'),{dateStyle:'short',timeStyle:'short'});
    const title = ({versions,lang}) => versions[lang].subject || versions.eu.subject || versions.es.subject || commText('Sin asunto','Gairik gabe');
    const id = () => crypto.randomUUID().replaceAll('-','');
    let active;
    function fresh(source) {
        const versions = {eu:{subject:'',html:''}, es:{subject:'',html:''}};
        const files = source?.files || [];
        active = {id:id(),revision:0,files,data:{
            versions:source ? structuredClone(source.versions) : versions,
            origin:source?.versions.es.subject || source?.versions.eu.subject || '',step:0,lang:root.dataset.default,
            attachments:files.filter(file=>file.kind==='attachment').map(file=>file.id),audience:source ? {mode:2,manual:[...source.ids],external:[...source.external]} : null
        }};
        status.textContent = '';
        saveButton.textContent = commText('Guardar borrador','Gorde zirriborroa');
        return active;
    }
    async function request(entry,action) {
        const body = new FormData();
        for (const [key,value] of Object.entries({csrf,action,id:entry.id,revision:entry.revision})) body.set(key,value);
        if (action === 'save') body.set('payload',JSON.stringify(entry.data));
        const response = await fetch(location.pathname,{method:'POST',body, redirect:'error'});
        if (response.status === 401 || response.status === 403) {
            throw new Error(commText('La sesión ha caducado. Copia el texto antes de volver a entrar.','Saioa iraungi da. Kopiatu testua berriz sartu aurretik.'));
        }
        if (!response.headers.get('content-type')?.includes('application/json')) {
            throw new Error(commText('No se pudo comprobar el guardado. Conserva el texto y vuelve a intentarlo.','Ezin izan da egiaztatu mezua gordeta dagoen. Gorde testua eta saiatu berriro.'));
        }
        const result = await response.json();
        if (!response.ok) {
            const failure = new Error(result.error || commText('La sesión ha caducado. Vuelve a entrar.','Saioa iraungi da. Sartu berriro.'));
            failure.conflict = response.status === 409;
            throw failure;
        }
        return result;
    }
    const info = (entry, message) => {
        if (entry === active) status.textContent = message;
    };
    const savedStatus = entry => {
        const n = entry.data.audience?.missing;
        if (!n) return commText('Guardado','Gordeta');
        return commText(n === 1 ? 'Queda 1 dirección sin guardar' : 'Quedan ' + n + ' direcciones sin guardar',n+' helbide gorde gabe');
    };
    async function flush(entry = active) {
        if (!entry || !entry.dirty || entry.saving || entry.conflict) return;
        clearTimeout(entry.timer);
        entry.saving = true;
        entry.dirty = false;
        entry.error = '';
        info(entry,commText('Guardando…','Gordetzen…'));
        try {
            const result = await request(entry,'save');
            entry.updated = result.updated;
            entry.revision = result.revision;
            entry.files = result.files;
            entries.delete(entry.id);
            entries.set(entry.id,entry);
            if (![...entries.values()].some(item=>item.error)) error.hidden = true;
            info(entry,savedStatus(entry));
        } catch (e) {
            entry.conflict = e.conflict;
            entry.error = e.conflict ? commText('Otra pestaña ha cambiado este borrador. Puedes guardar tu versión por separado.','Beste fitxa batean aldatu dute zirriborroa. Zure bertsioa bereiz gorde dezakezu.') :
                e.message || commText('No se pudo guardar el borrador.','Ezin izan da zirriborroa gorde.');
            if (entry === active && entry.conflict) saveButton.textContent = commText('Guardar una copia','Gorde kopia bat');
            info(entry,entry.error);
            error.textContent = 'Sin guardar. ' + entry.error;
            error.hidden = false;
            entries.set(entry.id,entry);
        } finally {
            entry.saving = false;
            if (entry.dirty && !entry.error) flush(entry);
            else draw();
        }
    }
    function update(data, now = false) {
        if (!active) return;
        const entry = active;
        entry.data = data;
        if (entry.conflict) {
            if (!now) return;
            entries.delete(entry.id);
            entry.id = id();
            entry.revision = 0;
            entry.conflict = false;
            history.replaceState({...history.state,draft:entry.id},'',location.href);
            saveButton.textContent = commText('Guardar borrador','Gorde zirriborroa');
        }
        entry.dirty = true;
        info(entry,commText('Cambios pendientes','Gorde gabeko aldaketak'));
        clearTimeout(entry.timer);
        if (now) return flush(entry);
        entry.timer = setTimeout(()=>flush(entry),650);
    }
    function load(key) {
        active = entries.get(key);
        saveButton.textContent = active?.conflict ? commText('Guardar una copia','Gorde kopia bat') : commText('Guardar borrador','Gorde zirriborroa');
        if (active) info(active,active.error || savedStatus(active));
        return active;
    }
    function draw() {
        one('[data-draft-count]').textContent = entries.size;
        const query = filter.value.trim().toLowerCase();
        const rows = [...entries.values()].reverse().filter(({data}) =>
            !query || [title(data),data.versions.eu.subject,data.versions.es.subject].some(text=>text.toLowerCase().includes(query)));
        filter.hidden = !query && entries.size < 4;
        list.replaceChildren();
        if (!rows.length) list.append(create('p',query?commText('Ningún borrador coincide.','Ez dago bat datorren zirriborrorik.'):commText('Aún no tienes borradores.','Oraindik ez duzu zirriborrorik.')));
        for (const entry of rows) {
            const row = document.createElement('div');
            const name = title(entry.data);
            row.className = 'cx-saved';
            const open = create('button','');
            open.dataset.resume = entry.id;
            const meta = entry.error ? commText('Sin guardar','Gorde gabe') : format.format(new Date(entry.updated)) + ' · ' +
                [commText('Destinatarios','Hartzaileak'),commText('Redacción','Idazketa'),commText('Revisión','Berrikuspena')][entry.data.step] +
                (entry.data.attachments.length ? ' · ' + entry.data.attachments.length + ' adj.' : '');
            open.append(create('strong',name),create('span',meta));
            open.onclick = event => resume(load(entry.id),open,event);
            const remove = create('button',commText('Eliminar','Ezabatu'));
            remove.className = 'cx-delete';
            remove.setAttribute('aria-label',commText('Eliminar borrador ','Ezabatu zirriborroa ') + name);
            const confirmation = document.createElement('div');
            confirmation.hidden = true;
            const cancel = create('button',commText('Conservar','Mantendu'));
            const confirm = create('button',commText('Sí, eliminar','Bai, ezabatu'));
            confirm.className = 'cx-delete';
            cancel.onclick = () => {
                confirmation.hidden = true;
                remove.hidden = false;
                remove.focus();
            };
            remove.onclick = () => {
                confirmation.hidden = false;
                remove.hidden = true;
                cancel.focus();
            };
            confirm.onclick = async () => {
                if (entry.saving) return;
                confirm.disabled = cancel.disabled = open.disabled = true;
                try {
                    if (entry.revision) await request(entry,'delete');
                    entries.delete(entry.id);
                    if (active === entry) active = null;
                    error.hidden = true;
                    draw();
                    one('[aria-controls=cx-drafts]').focus();
                } catch (e) {
                    error.textContent = e.message;
                    error.hidden = false;
                    confirm.disabled = cancel.disabled = open.disabled = false;
                }
            };
            confirmation.append(create('span',commText('¿Eliminar este borrador?','Zirriborro hau ezabatu nahi duzu?')),cancel,confirm);
            row.append(open,remove,confirmation);
            list.append(row);
        }
    }
    filter.oninput = draw;
    draw();
    window.addEventListener('beforeunload',event=>{
        if (active?.dirty || active?.saving || active?.error) {
            event.preventDefault();
            event.returnValue = true;
        }
    });

    let record;
    let loading = 0;
    async function detail(index) {
        const generation = ++loading;
        const dialog = one('[data-layer=detalle]');
        const controls = one('[data-record-controls]');
        const content = one('[data-detail-content]');
        const files = one('[data-record-files]');
        const list = one('[data-original-list]');
        const state = one('[data-record-state]');
        const reuse = one('[data-reuse]');
        record = null;
        controls.replaceChildren();
        content.replaceChildren();
        files.replaceChildren();
        list.replaceChildren();
        one('[data-detail-count]').textContent = '';
        reuse.disabled = true;
        state.textContent = commText('Cargando…','Kargatzen…');
        try {
            const response = await fetch('?view=record&id='+Number(index), {redirect:'error'});
            if (!response.ok) throw new Error();
            const item = await response.json();
            if (generation !== loading) return;
            const mail = item.campaign;
            const langs = new Map(mail.audience?.external || []);
            record = {
                ids:item.recipients.filter(r=>!r.id.startsWith('outside:')).map(r=>r.id),
                external:item.recipients.filter(r=>r.id.startsWith('outside:')).map(r=>[r.email,langs.get(r.email)]),
                files:mail.files || [],
                versions: mail.versions || {eu:{subject:'',html:''},es:{subject:mail.subject,html:plain(mail.body)}}
            };
            const locale = record.versions[root.dataset.default].subject ? root.dataset.default :
                record.versions.eu.subject ? 'eu' : 'es';
            for (const button of dialog.querySelectorAll('[data-lang]')) {
                button.hidden = !record.versions[button.dataset.lang].subject;
                button.setAttribute('aria-pressed',String(locale===button.dataset.lang));
            }
            const names = {pending:commText('Pendiente','Zain'),sent:commText('Aceptado','Onartuta'),failed:commText('Fallido','Huts egin du'),uncertain:commText('Por comprobar','Egiaztatzeke'),
                skipped:commText('Omitido','Baztertuta'),cancelled:commText('Cancelado','Bertan behera'),sending:commText('En curso','Martxan'),paused:commText('En pausa','Pausatuta')};
            state.textContent = format.format(new Date(item.createdAt)) + ' · ' + commText(
                'El servidor ha aceptado '+item.sent+' de '+item.total,
                'Zerbitzariak onartutakoak: '+item.sent+' / '+item.total);
            one('[data-detail-count]').textContent = item.total === 1
                ? commText('1 destinatario','Hartzaile bat') : item.total+commText(' destinatarios',' hartzaile');
            for (const person of item.recipients) {
                const attempts = person.attempts === 1
                    ? commText('1 intento','Saiakera bat') : person.attempts+commText(' intentos',' saiakera');
                list.append(create('p',person.email+' · '+names[person.status]+' · '+attempts+(person.info ? ' · '+person.info : '')));
            }
            controls.innerHTML = item.controls;
            for (const file of record.files.filter(file=>file.kind==='attachment')) {
                const link = create('a',file.name+' · '+Math.ceil(file.size/1024)+' KB');
                link.href = '?view=file&id='+encodeURIComponent(file.id);
                link.download = file.name;
                files.append(link);
            }
            for (const [lang,copy] of Object.entries(record.versions)) {
                if (!copy.subject) continue;
                const article = document.createElement('article');
                article.dataset.version = article.lang = lang;
                article.className = 'cx-sheet cx-review';
                article.hidden = lang!==locale;
                const heading = create('h3',copy.subject);
                const body = document.createElement('div');
                body.innerHTML = copy.html;
                const footer = document.createElement('div');
                if (mail.signatureHtml) footer.innerHTML = mail.signatureHtml;
                else footer.textContent = mail.sender?.signature || '';
                article.append(heading,body,footer);
                for (const img of article.querySelectorAll('img[data-id]')) img.src = '?view=file&id='+encodeURIComponent(img.dataset.id);
                content.append(article);
            }
            reuse.disabled = !item.reusable;
            if (reuse.disabled) state.textContent += commText(' · Hay archivos no disponibles. Solo consulta.',' · Fitxategi batzuk ez daude eskuragarri. Irakurtzeko bakarrik.');
        } catch {
            if (generation===loading) state.textContent=commText('No se ha podido abrir el envío.','Ezin izan da bidalketa ireki.');
        }
    }
    function plain(text) {
        return text.split('\n').map(line=>create('p',line).outerHTML).join('');
    }
    async function markSent() {
        const entry = active;
        if (!entry) return;
        clearTimeout(entry.timer);
        for (let i=0;entry.saving && i<20;i++) await new Promise(resolve=>setTimeout(resolve,100));
        if (entry.dirty && !entry.saving) await flush(entry);
        if (!entry.error && entry.revision && !entry.saving) {
            try { await request(entry,'delete'); } catch { /* Keep a concurrent edit. */ }
        }
        active = null;
    }
    return {fresh,load,update,flush,detail,markSent,original:()=>record,current:()=>active};
};
