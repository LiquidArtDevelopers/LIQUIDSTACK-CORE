/* WebAdmin bridge. Blog document v2 is the only persisted source of truth. */
(function (root) {
    'use strict';
    const types = ['rich', 'img', 'video'];
    const marks = ['strong','em','underline'];
    const uuid = /^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i;
    const between = (n, min, max) => Number.isInteger(n) && n >= min && n <= max;
    const keys = (value, names) => value && typeof value === 'object'
        && Object.keys(value).length === names.length && names.every(k => Object.hasOwn(value,k));
    const preservedTypes = ['link','cta','separator'];
    const richTypes = ['paragraph','image', ...preservedTypes];
    const presets = [null,'1','2-50-50','3'];
    const check = ok => { if (!ok) throw new Error('Unsupported article structure'); };

    function valid(document, offset) {
        const meta = document.redaction;
        if (!keys(meta, ['width','toc_width','rows'].concat(meta?.photos ? ['photos'] : []))
            || !between(meta.width,680,1120) || meta.width % 20 || !between(meta.toc_width,164,360)
            || !Array.isArray(meta.rows) || !meta.rows.length || meta.rows.length > 200
            || document.blocks.length !== offset + 1) return false;
        const section = document.blocks[offset];
        if (!keys(section,['id','type','children']) || section.type !== 'section'
            || !Array.isArray(section.children) || section.children.length !== meta.rows.length) return false;
        const photos = meta.photos ?? [];
        if (!Array.isArray(photos) || photos.length > 200 || !photos.every(photo =>
            keys(photo,['id','width']) && uuid.test(photo.id) && between(photo.width,1,2560))
            || new Set(photos.map(photo => photo.id)).size !== photos.length) return false;
        return meta.rows.every((row,i) => {
            const div = section.children[i];
            const columns = div?.layout?.columns;
            return keys(row,['widths','gap','cells']) && (row.gap === null || between(row.gap,16,128))
                && div?.type === 'div' && Array.isArray(columns) && between(columns.length,1,3)
                && div.layout.preset === presets[columns.length]
                && Array.isArray(row.widths) && Array.isArray(row.cells)
                && columns.length === row.cells.length && columns.length === row.widths.length
                && row.widths.every(n => between(n,1800,10000))
                && row.widths.reduce((sum,n) => sum+n,0) === 10000
                && columns.every((column,j) => {
                    const cell = row.cells[j], children = column?.children;
                    if (!types.includes(cell) || !Array.isArray(children) || !children.length) return false;
                    if (cell === 'rich') return children.every(child => richTypes.includes(child?.type));
                    return children.length === 1 && children[0]?.type === (cell === 'img' ? 'image' : 'video');
                });
        });
    }

    function readInline(node) {
        if (node.type === 'break') return {type:'br'};
        check(['text','link'].includes(node.type) && node.marks.every(mark => marks.includes(mark)));
        const formats = node.marks.map(type => ({type}));
        if (node.type === 'link') {
            check(!node.title && node.target === 'same');
            formats.push({type:'link',attrs:{href:node.href}});
        }
        return {type:'text',text:node.text,...(formats.length ? {marks:formats} : {})};
    }
    function readLine(line) {
        if (line.type === 'quote' || line.type === 'callout') {
            const quote = line.type === 'quote';
            check(quote ? !line.preset || ['default','accent'].includes(line.preset) : ['neutral','info'].includes(line.tone));
            const attrs = quote ? {author:line.author ?? null,source:line.source ?? null,preset:line.preset ?? 'default'}
                : {tone:line.tone};
            return {type:line.type,attrs,content:line.content.map(readInline)};
        }
        if (line.type === 'list') {
            check(!line.marker || line.marker === (line.ordered ? 'decimal' : 'disc'));
            return {type:line.ordered ? 'ol' : 'ul',content:line.items.map(li =>
                ({type:'li',content:li.content.map(readInline)}))};
        }
        if (line.type === 'break') return {type:'p'};
        check(line.type === 'paragraph' || (line.type === 'heading' && [2,3,4,5,6].includes(line.level)
            && (!line.preset || ['base','default'].includes(line.preset))));
        return {type:line.type === 'heading' ? 'h'+line.level : 'p',
            content:line.content.filter(n => n.text !== '').map(readInline)};
    }
    function writeInline(node) {
        if (node.type === 'br') return {type:'break'};
        const active = node.marks || [];
        const link = active.find(m => m.type === 'link');
        const text = {type:'text',text:node.text,marks:marks.filter(type => active.some(m => m.type === type))};
        return link ? {...text,type:'link',href:link.attrs.href,title:null,target:'same'} : text;
    }
    function writeLine(line) {
        const content = line.content || [];
        if (line.type === 'quote' || line.type === 'callout') {
            return {type:line.type,content:content.map(writeInline),...line.attrs};
        }
        if (['ol','ul'].includes(line.type)) return {type:'list',ordered:line.type === 'ol',
            items:content.map(li => ({content:(li.content || []).map(writeInline)}))};
        const inline = content.map(writeInline);
        return line.type === 'p' ? {type:'paragraph',content:inline}
            : {type:'heading',level:Number(line.type.slice(1)),content:inline};
    }

    // Only project a closed, strictly balanced subset of older advanced text.
    // Reject attributes, URLs in markup and unknown tags *before* DOMParser.
    // Do not pass HTML to the iframe, or infer a new document on a no-op save.
    function simpleText(module, parseTextFlow) {
        check(keys(module,['id','type','html','css','presentation']) && module.css === ''
            && typeof module.html === 'string' && typeof parseTextFlow === 'function');
        const source = module.html;
        const tokens = /[^<]+|<blockquote(?: class="wp-block-quote")?>[ \t\r\n]*<p>|<\/p>[ \t\r\n]*<\/blockquote>|<br ?\/?>|<\/?(?:p|h[2-6]|strong|em|u)>/uy;
        const stack = [], parts = [];
        while (tokens.lastIndex < source.length) {
            const match = tokens.exec(source);
            check(match);
            const tag = match[0];
            if (tag[0] !== '<') {
                check(stack.length || !/[^ \t\r\n]/u.test(tag));
                // In HTML a line break in a text node is whitespace, not a br.
                if (stack.length) parts.push(tag.replace(/[ \t\r\n]+/gu,' '));
                continue;
            }
            if (tag.startsWith('<br')) {
                check(stack.length);
                parts.push('<br>');
                continue;
            }
            const closing = tag[1] === '/';
            const name = tag.includes('blockquote') ? 'blockquote' : tag.slice(closing ? 2 : 1,-1);
            if (closing) {
                check(stack.pop() === name);
            } else {
                const inline = ['strong','em','u'].includes(name);
                check(inline === (stack.length > 0) && stack.length < 32);
                stack.push(name);
            }
            parts.push(closing ? '</'+name+'>' : '<'+name+'>');
        }
        check(!stack.length && parts.length);
        return parseTextFlow(parts.join('')).map(readLine);
    }

    function codec({generateUuid, defaultPresentation, media, parseTextFlow}) {
        // Keep identifiers stable during typing, sorting, undo and repeated saves.
        const ids = new Map();
        let originalFlow;
        const originals = new Map(), protectedModules = new Map();
        const textOf = node => (node.content || []).map(n => n.text || textOf(n)).join(' ');
        function preserved(module) {
            check(uuid.test(module.id));
            protectedModules.set(module.id,module);
            const eu = root.document?.documentElement?.lang === 'eu';
            const name = ({
                separator:eu ? 'Bereizlea' : 'Separador',cta:eu ? 'Botoia' : 'Botón',
                link:eu ? 'Esteka' : 'Enlace', image:eu ? 'Irudia' : 'Imagen',
                paragraph:eu ? 'Testu aurreratua' : 'Texto avanzado'
            })[module.type];
            check(name);
            const text = module.label || module.alt || textOf(module).trim();
            const label = Array.from(text ? name+' · '+text : name).slice(0,175).join('');
            return {type:'preserved',attrs:{id:module.id,label}};
        }
        // The previous editor created centred text at 60% and optional section
        // padding. Keep these exact styles for copy edits. Only a layout change
        // should convert the article to Redaction's single responsive column.
        function shape(input) {
            return JSON.stringify([input.width,input.tocWidth,input.sections[0].rows.map(row =>
                [row.id,row.gapBefore,row.widths,row.items.map(item => [item.id,item.type])])]);
        }
        function id(key, original) {
            if (!ids.has(key)) ids.set(key, uuid.test(original) ? original : generateUuid());
            return ids.get(key);
        }
        function read(doc,title) {
            const meta = doc.redaction;
            originalFlow = null;
            const sections = doc.blocks.filter(b => b.type === 'section');
            originals.clear();
            protectedModules.clear();
            const legacy = !meta && sections.length > 0;
            let hasAdvancedText = false;
            const hasLayout = sections.some(s => s.children.some(m => m.layout));
            const sectionNodes = sections.flatMap(s => s.children);
            // Inline media may be narrower than the surrounding reading column.
            // Preserve their own presentation when the user edits only text.
            const mediaBlock = m => m.type === 'image' || m.type === 'video';
            const flow = sectionNodes.filter(m => !mediaBlock(m));
            const measure = flow.length ? flow : sectionNodes;
            const widths = new Set(measure.map(m => m.presentation?.width ?? 'full'));
            const uniform = legacy && widths.size === 1 && measure.every(m =>
                (m.presentation?.width ?? 'full') === 'full' || m.presentation?.align === 'center');
            const oldWidth = uniform && ({'40':680,'60':680,'80':720})[measure[0]?.presentation?.width];
            const photos = new Map((meta?.photos || []).map(p => [p.id,p.width]));
            function photo(image) {
                check(!image.decorative && image.display === 'content' && image.alt?.trim()
                    && !/[<>]/u.test(image.alt + (image.title || ''))
                    && !/[\p{Zl}\p{Zp}]/u.test(image.alt + (image.title || '') + (image.caption || '')));
                const asset = image.media_asset_public_id;
                const src = media.find(entry => entry.publicId === asset)?.thumbnailUrl;
                const width = photos.get(asset) || Number(src && new URL(src,location.origin).searchParams.get('width'));
                check(between(width,1,2560));
                return {kind:'media',id:asset,width,alt:image.alt,title:image.title || '',caption:image.caption || ''};
            }
            function cell(column,kind) {
                const modules = column.children;
                const single = modules.length === 1 && modules[0];
                let type = kind || (single?.type === 'image' ? 'img' : single?.type === 'video' ? 'video' : 'rich');
                const key = id('column:'+column.id,column.id);
                modules.forEach((module,i) => {
                    id('child:'+key+':'+i,module.id);
                    const defaults = defaultPresentation(module.type);
                    check(Object.entries(module.presentation || {}).every(([k,v]) =>
                        defaults[k] === v || (k === 'size' && v === 'default')
                        || (k === 'align' && v === 'center')
                        || (k === 'width' && ['40','60','80'].includes(v)
                            && (oldWidth || (legacy && mediaBlock(module))
                                || (meta && module.presentation.align === 'center')))
                        || (hasLayout && ['spacing_before','spacing_after'].includes(k))
                        || preservedTypes.includes(module.type)));
                });
                let value;
                if (type === 'img') {
                    try { value = photo(single); }
                    catch (error) {
                        // The host keeps the original module (including decorative
                        // flags and imported alternative text) out of the editable HTML.
                        if (!hasLayout && (!legacy || single.display !== 'content'
                            || !media.some(entry => entry.publicId === single.media_asset_public_id))) throw error;
                        type='rich'; value={type:'doc',content:[preserved(single)]};
                    }
                } else if (type === 'video') {
                    const {provider,video_id,title,start_seconds} = single;
                    value = {provider,video_id,title,start_seconds};
                } else {
                    const content = modules.flatMap(module => {
                        check(richTypes.includes(module.type));
                        if (module.type === 'image') {
                            try { return [{type:'photo',attrs:{key:photo(module)}}]; }
                            catch { return [preserved(module)]; }
                        }
                        if (legacy && single && module.type === 'paragraph' && Object.hasOwn(module,'html')) {
                            hasAdvancedText = true;
                            try { return simpleText(module,parseTextFlow); }
                            catch { return [preserved(module)]; }
                        }
                        if (module.type !== 'paragraph' || !Array.isArray(module.content)) return [preserved(module)];
                        try { return module.content.map(readLine); }
                        catch { return [preserved(module)]; }
                    });
                    value = {type:'doc',content:content.length ? content : [{type:'p'}]};
                }
                if (legacy && single) originals.set(key,{module:single,value:JSON.stringify(value)});
                return {id:key,type,value};
            }
            const rows = [];
            let bottom = 0;
            function append(rowId,columns,gap,split) {
                const layout = meta?.rows[rows.length];
                const items = columns.map((col,i) => cell(col,layout?.cells[i]));
                const widths = layout ? layout.widths.map(n => n / 100) : split || items.map(() => 100/items.length);
                const gapBefore = layout?.gap ?? gap;
                rows.push({id:rowId,items,widths,...(gapBefore ? {gapBefore} : {})});
            }
            for (const section of doc.blocks) {
                if (section.type === 'image' && section.display === 'cover') continue;
                check(section.type === 'section');
                const padding = {none:0,s:20,m:32,l:64}[section.presentation?.padding ?? 'none'];
                if (section.presentation) {
                    check(legacy && keys(section.presentation,['padding']) && Number.isInteger(padding));
                }
                const sectionGap = rows.length && (padding + bottom);
                bottom = padding;
                id('section',section.id);
                for (const module of section.children) {
                    const gap = module === section.children[0] ? sectionGap : 0;
                    if (!module.layout) {
                        append(generateUuid(),[{id:generateUuid(),children:[module]}],gap);
                        continue;
                    }
                    check(['div','article'].includes(module.type));
                    if (module.presentation) {
                        const {width,align} = module.presentation;
                        check(keys(module.presentation,['width','align'])
                            && (width === 'full' || oldWidth) && ['start','center'].includes(align));
                    }
                    const columns = module.layout.columns;
                    if (!legacy) { append(module.id,columns,gap); continue; }
                    const preset = module.layout.preset;
                    const split = columns.length === 2 && /^2-(?:30-70|40-60|60-40|70-30)$/.test(preset)
                        ? preset.split('-').slice(1).map(Number) : null;
                    check(split || preset === presets[columns.length]);
                    // A legacy column can contain several independently movable
                    // modules. Zip their vertical positions into native rows.
                    const count = Math.max(...columns.map(c => c.children.length));
                    for (let i=0;i<count;i++) {
                        const cells = columns.filter(c => c.children[i]).map(c =>
                            ({id:i === 0 ? c.id : generateUuid(),children:[c.children[i]]}));
                        append(i === 0 ? module.id : generateUuid(),cells,i === 0 ? gap : 0,
                            cells.length === columns.length ? split : null);
                    }
                }
            }
            if (!rows.length) rows.push({id:generateUuid(),widths:[100],
                items:[cell({id:generateUuid(),children:[]},'rich')]});
            const document = {title,toc:doc.show_index !== false,
                width:meta?.width ?? (oldWidth || 900),tocWidth:meta?.toc_width ?? 225,sections:[{id:'owner',rows}]};
            if (legacy && (hasAdvancedText || hasLayout || sections.some(s => s.presentation
                || s.children.some(m => m.presentation?.align === 'center'
                    || (mediaBlock(m) && m.presentation?.width && m.presentation.width !== 'full'))))) {
                originalFlow = {shape:shape(document),sections,showIndex:doc.show_index};
            }
            return {schema:'liquidstack.blog.redaction',version:1,document};
        }
        function write(doc,snapshot) {
            const input = snapshot.document;
            const photos = new Map(), rows = [];
            const updated = new Map();
            function column(item) {
                const key = id('column:'+item.id,item.id);
                const children = [];
                function add(type,fields) {
                    children.push({id:id('child:'+key+':'+children.length),type,...fields,
                        presentation:defaultPresentation(type)});
                }
                function image(ref) {
                    photos.set(ref.id,ref.width);
                    add('image',{media_asset_public_id:ref.id,alt:ref.alt,decorative:false,
                        title:ref.title || null,caption:ref.caption || null,display:'content'});
                }
                if (item.type === 'img') image(item.value);
                else if (item.type === 'video') add('video',item.value);
                else {
                    let flow = [];
                    const flush = () => { if (flow.length) add('paragraph',{content:flow}); flow=[]; };
                    for (const line of item.value.content || []) {
                        if (line.type === 'photo') { flush(); image(line.attrs.key); }
                        else if (line.type === 'preserved') {
                            flush();
                            const saved = protectedModules.get(line.attrs.id);
                            check(saved);
                            children.push({...saved,id:id('child:'+key+':'+children.length)});
                        } else flow.push(writeLine(line));
                    }
                    flush();
                    if (!children.length) add('paragraph',{content:[{type:'paragraph',content:[]}]});
                }
                const original = originals.get(key);
                if (original && children.length === 1 && children[0].type === original.module.type) {
                    const before = original.module, after = children[0];
                    if (JSON.stringify(item.value) === original.value) updated.set(before.id,before);
                    else if (before.type === 'paragraph' && Array.isArray(before.content)) {
                        const content = after.content.map((line,i) => {
                            const prev = before.content[i];
                            if (!prev || prev.type !== line.type) return line;
                            if (line.type === 'list' && prev.items.length === line.items.length
                                && prev.ordered === line.ordered) {
                                return {...prev,items:line.items.map((li,j) => ({...prev.items[j],...li}))};
                            }
                            return {...prev,...line};
                        });
                        updated.set(before.id,{...before,content});
                    } else updated.set(before.id,{...after,id:before.id,presentation:before.presentation});
                }
                return {id:key,children};
            }
            const children = input.sections[0].rows.map(row => {
                const widths = row.widths.map(n => Math.round(n*100));
                widths[widths.indexOf(Math.max(...widths))] += 10000 - widths.reduce((a,b) => a+b,0);
                rows.push({widths,gap:row.gapBefore ?? null,cells:row.items.map(i => i.type)});
                return {id:id('row:'+row.id,row.id),type:'div',
                    layout:{preset:presets[row.items.length],columns:row.items.map(column)}};
            });
            const cover = doc.blocks[0]?.display === 'cover' ? [doc.blocks[0]] : [];
            const output = {...doc,blocks:[...cover,{id:id('section'),type:'section',children}],
                redaction:{width:input.width ?? 900,toc_width:input.tocWidth ?? 225,rows,
                    photos:Array.from(photos,([id,width]) => ({id,width}))}};
            if (originalFlow && shape(input) === originalFlow.shape) {
                let compatible = updated.size === originals.size;
                const restore = module => {
                    if (module.layout) return {...module,layout:{...module.layout,columns:
                        module.layout.columns.map(col => ({...col,children:col.children.map(restore)}))}};
                    const saved = updated.get(module.id);
                    if (module.content?.[0]?.type === 'heading' &&
                        (saved?.content?.[0]?.type !== 'heading'
                         || saved.content[0].level !== module.content[0].level)) compatible = false;
                    return saved;
                };
                const sections = originalFlow.sections.map(s => ({...s,children:s.children.map(restore)}));
                if (compatible) {
                    output.blocks = [...cover,...sections];
                    delete output.redaction;
                }
            }
            if (!input.toc) output.show_index = false;
            else if (originalFlow?.showIndex === true) output.show_index = true;
            else delete output.show_index;
            return output;
        }
        return {read,write};
    }

    root.BlogRedactionBridge = Object.freeze({codec,valid,version:'5b8c76c1621c0efc'});
})(globalThis);
