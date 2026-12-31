// Un único diálogo de inserción y un único cargador para ambos editores.
window.proposalMedia = root => {
    const form = root.querySelector('[data-files-form]');
    let report;
    const tools = window.mailEditorTools(form, error => report(error));
    return {
        ask: tools.ask,
        async upload(file, kind, warn) {
            if (tools.busy()) return warn(commText('Espera a que termine la carga anterior.','Itxaron aurreko igoera amaitu arte.'));
            report = warn;
            return tools.upload(file, kind);
        },
        preview(box, lang) {
            const content = document.createElement('div');
            content.className = 'cx-review';
            content.lang = lang;
            for (const node of box.querySelector('.tiptap').childNodes) content.append(node.cloneNode(true));
            for (const link of content.querySelectorAll('a')) link.removeAttribute('href');
            return content;
        }
    };
};

window.proposalNews = (dialog, tools) => {
    const one = selector => dialog.querySelector(selector);
    const cover = one('[data-cover]');
    const thumb = cover.querySelector('img');
    const remove = one('[data-no-cover]');
    const status = one('.compose-upload');
    const error = one('[data-news-error]');
    const source = one('[data-rich-news]').content.firstElementChild;
    const currentLang = () => one('[data-lang][aria-pressed=true]').dataset.lang;
    let story;
    let pending = false;
    function warn(message = '') {
        error.hidden = !message;
        error.textContent = message;
        if (message) error.scrollIntoView({block:'nearest'});
    }
    function busy(value) {
        pending = value;
        for (const button of dialog.querySelectorAll('[data-entry],[data-choose-entry],[data-lang],[data-cover],[data-no-cover],[data-tool=image],[data-go=lectura],[data-save-post]')) {
            button.disabled = value;
        }
        status.textContent = value ? commText('Preparando imagen…','Irudia prestatzen…') : '';
    }
    async function upload(file) {
        if (pending) return;
        busy(true);
        try {
            const result = await tools.upload(file, 'image', warn);
            return dialog.open ? result : null;
        } finally {
            busy(false);
        }
    }
    function renderCover() {
        const src = story.cover;
        if (src) thumb.src = src;
        else thumb.removeAttribute('src');
        thumb.hidden = remove.hidden = !src;
        cover.querySelector('svg').toggleAttribute('hidden', !!src);
        cover.querySelector('span').textContent = src ? commText('Cambiar imagen','Aldatu irudia') : commText('Elegir imagen','Aukeratu irudia');
        for (const label of dialog.querySelectorAll('[data-cover-description]')) {
            const lang = label.closest('[data-version]').dataset.version;
            label.hidden = !src;
            const input = label.querySelector('input');
            input.value = story.alt[lang];
            input.oninput = () => story.alt[lang] = input.value;
        }
    }
    cover.onclick = async () => {
        const target = story;
        const lang = currentLang();
        const request = tools.ask('image');
        const picker = document.querySelector('.compose-dialog');
        picker.querySelector('h2').textContent = commText('Imagen destacada','Irudi nagusia');
        picker.querySelector('[data-dialog-label]').textContent = commText('Texto alternativo en '+(lang==='eu'?'euskera':'castellano'),'Testu alternatiboa '+(lang==='eu'?'euskaraz':'gaztelaniaz'));
        picker.querySelector('[type=submit]').textContent = commText('Usar como destacada','Erabili irudi nagusi gisa');
        const selection = await request;
        if (!selection || !dialog.open || target !== story) return;
        const image = await upload(selection.file);
        if (!image || target !== story) return;
        story.cover = '?view=file&id=' + encodeURIComponent(image.id);
        story.alt = {eu:'',es:'',[lang]:selection.detail};
        renderCover();
    };
    remove.onclick = () => {
        story.cover = '';
        story.alt = {eu:'',es:''};
        renderCover();
        warn();
        cover.focus();
    };
    function edit(entry) {
        story = entry;
        story.alt ??= {eu:'',es:''};
        story.boxes ??= {};
        story.editors ??= {};
        warn();
        renderCover();
        // El historial de deshacer se queda en su noticia y en su idioma.
        for (const host of dialog.querySelectorAll('[data-news-body]')) {
            const lang = host.closest('[data-version]').dataset.version;
            const existing = story.boxes[lang];
            if (existing) {
                host.replaceChildren(existing);
                continue;
            }
            const box = source.cloneNode(true);
            story.boxes[lang] = box;
            box.dataset.editor = lang;
            box.querySelector('textarea').value = entry[lang][1];
            host.replaceChildren(box);
            story.editors[lang] = window.createMailEditor(box, tools.ask, upload, {onChange: () => dialog.dispatchEvent(new Event('input'))});
            box.querySelector('.tiptap').setAttribute('aria-label',commText('Cuerpo de la noticia en '+(lang==='eu'?'euskera':'castellano'),'Albistearen testua '+(lang==='eu'?'euskaraz':'gaztelaniaz')));
        }
    }
    function preview(content, lang) {
        if (story.cover) {
            const image = document.createElement('img');
            image.className = 'cx-featured';
            image.src = story.cover;
            image.alt = story.alt[lang];
            content.append(image);
        }
        content.append(tools.preview(story.boxes[lang],lang));
    }
    function sync() {
        for (const lang of ['eu','es']) {
            story.editors[lang].sync();
            story[lang][1] = story.boxes[lang].querySelector('textarea').value;
        }
    }
    return {edit,preview,sync};
};

// Cada prueba tiene su propio historial de edición.
window.proposalComposer = (writer, changed, tools) => {
    const form = writer.querySelector('[data-files-form]');
    const attach = form.querySelector('[data-attach]');
    const picker = form.querySelector('#cx-files');
    const error = form.querySelector('[data-upload-error]');
    const list = form.querySelector('.compose-files ul');
    const summary = writer.querySelector('[data-file-summary]');
    const sizes = new Map();
    const drafts = [];
    const blank = [...form.querySelectorAll('[data-mode]')].map(node=>node.cloneNode(true));
    let draft;
    let pending = false;
    function warn(message = '') {
        error.textContent = message;
        error.hidden = !message;
        if (message) error.scrollIntoView({block:'nearest'});
    }
    form.addEventListener('submit', event => event.preventDefault());
    function setPending(value) {
        pending = value;
        attach.disabled = value;
        for (const button of form.querySelectorAll('[data-tool=image]')) button.disabled = value;
        changed();
    }
    function ensureDraft(index, entry) {
        let container = form.querySelector('[data-mode="' + index + '"]');
        if (drafts[index] && drafts[index].id !== entry.id) {
            const fresh = blank[index].cloneNode(true);
            container.replaceWith(fresh);
            container = fresh;
            drafts[index] = null;
        }
        if (draft?.container === container) return;
        if (draft) draft.container.hidden = true;
        container.hidden = false;
        warn();
        if (!drafts[index]) {
            const item = {id:entry.id, container, fields:{}, files:entry.files.filter(file => file.kind === 'attachment')};
            for (const file of entry.files) sizes.set(file.id,file.size);
            drafts[index] = item;
            for (const box of container.querySelectorAll('[data-editor]')) {
                const lang = box.dataset.editor;
                const subject = box.querySelector('input');
                subject.value = entry.data.versions[lang].subject;
                subject.addEventListener('input', changed);
                box.querySelector('textarea').value = entry.data.versions[lang].html;
                const editor = window.createMailEditor(box, tools.ask, async file => {
                    if (pending || item !== draft) return;
                    setPending(true);
                    try {
                        const image = await tools.upload(file,'image',warn);
                        if (image) sizes.set(image.id, image.size);
                        return image;
                    } finally {
                        setPending(false);
                    }
                }, {onChange:changed});
                item.fields[lang] = {box,subject,editor};
            }
        }
        draft = drafts[index];
        renderFiles();
    }
    const describe = file => file.name + ' · ' + Math.ceil(file.size/1024) + ' KB';
    function renderFiles() {
        list.replaceChildren(...draft.files.map(file => {
            const row = document.createElement('li');
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.textContent = commText('Quitar','Kendu');
            remove.setAttribute('aria-label',commText('Quitar ','Kendu ') + file.name);
            remove.addEventListener('click', () => {
                draft.files = draft.files.filter(item => item !== file);
                warn();
                renderFiles();
                changed();
                attach.focus();
            });
            row.append(describe(file), remove);
            return row;
        }));
        summary.hidden = !draft.files.length;
        summary.textContent = draft.files.length ? commText('Adjuntos · ','Eranskinak · ') + draft.files.map(describe).join(' · ') : '';
    }
    attach.onclick = () => { if (!pending) picker.click(); };
    picker.addEventListener('change', async () => {
        const files = Array.from(picker.files);
        picker.value = '';
        if (!files.length || pending) return;
        const target = draft;
        if (files.length + target.files.length > 8) return warn(commText('Se admiten hasta ocho adjuntos.','Gehienez zortzi eranskin onartzen dira.'));
        setPending(true);
        try {
            for (const file of files) {
                if (target !== draft) break;
                const uploaded = await tools.upload(file,'attachment',warn);
                if (!uploaded) break;
                target.files.push(uploaded);
                if (target === draft) renderFiles();
            }
        } finally {
            setPending(false);
        }
    });
    function problem(languages) {
        if (pending) return commText('Espera a que terminen de cargarse los archivos.','Itxaron fitxategiak igo arte.');
        if (!draft) return commText('No se ha podido abrir el editor.','Ezin izan da editorea ireki.');
        const common = draft.files.reduce((sum,file) => sum + file.size,0);
        for (const lang of languages) {
            const {box,subject,editor} = draft.fields[lang];
            const name = lang === 'eu' ? commText('euskera','euskara') : commText('castellano','gaztelania');
            if (!subject.value.trim() || editor.empty()) return commText('Completa el asunto y el mensaje en '+name+'.','Osatu gaia eta mezua '+(lang==='eu'?'euskaraz':'gaztelaniaz')+'.');
            const ids = [...box.querySelectorAll('img[data-id]')].map(img => img.dataset.id);
            const bytes = id => sizes.get(id) || 0;
            const unique = [...new Set(ids)];
            if (unique.length > 6 || unique.reduce((sum,id) => sum + bytes(id),common) > 10485760 ||
                ids.reduce((sum,id) => sum + bytes(id),0) > 16777216) {
                return commText('Revisa la versión en '+name+'. Se admiten seis imágenes y 10 MiB con los adjuntos.','Berrikusi '+(lang==='eu'?'euskarazko':'gaztelaniazko')+' bertsioa. Gehienez sei irudi eta 10 MiB onartzen dira eranskinak barne.');
            }
            if (box.querySelector('.tiptap').textContent.length > 15000) return commText('El mensaje en '+name+' supera los 15.000 caracteres.',(lang==='eu'?'Euskarazko':'Gaztelaniazko')+' mezuak 15.000 karaktere baino gehiago ditu.');
        }
        return '';
    }
    function review(lang, footer) {
        const {box,subject} = draft.fields[lang];
        const sheet = document.createElement('article');
        sheet.className = 'cx-sheet';
        const label = document.createElement('small');
        label.textContent = lang==='eu'?commText('Euskera','Euskara'):commText('Castellano','Gaztelania');
        const heading = document.createElement('h3');
        heading.textContent = subject.value;
        // Réplica visual del documento construido por Tiptap. Sin edición, enlaces activos ni HTML del portapapeles.
        const content = tools.preview(box,lang);
        const signature = document.createElement('p');
        signature.textContent = footer;
        sheet.append(label,heading,content,signature);
        return sheet;
    }
    function snapshot() {
        const versions = {};
        for (const [lang,{box,subject,editor}] of Object.entries(draft.fields)) {
            editor.sync();
            versions[lang] = {subject:subject.value, html:box.querySelector('textarea').value};
        }
        return {versions, attachments:draft.files.map(file=>file.id)};
    }
    return {ensureDraft,problem,review,snapshot,busy:()=>pending,rename:id=>{draft.id=id;}};
};
