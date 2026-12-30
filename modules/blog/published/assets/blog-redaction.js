/* WebAdmin bridge. Blog document v2 is the only persisted source of truth. */
(function (root) {
    'use strict';
    const types = ['rich', 'img', 'video'];
    const marks = ['strong','em','underline'];
    const uuid = /^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i;
    const between = (n, min, max) => Number.isInteger(n) && n >= min && n <= max;
    const keys = (value, names) => value && typeof value === 'object'
        && Object.keys(value).length === names.length && names.every(k => Object.hasOwn(value,k));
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
                    if (cell === 'rich') return children.every(child => ['paragraph','image'].includes(child?.type));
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
        if (line.type === 'list') {
            check(!line.marker || line.marker === (line.ordered ? 'decimal' : 'disc'));
            return {type:line.ordered ? 'ol' : 'ul',content:line.items.map(li =>
                ({type:'li',content:li.content.map(readInline)}))};
        }
        if (line.type === 'break') return {type:'p'};
        check(line.type === 'paragraph' || (line.type === 'heading' && [2,3].includes(line.level)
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
        if (['ol','ul'].includes(line.type)) return {type:'list',ordered:line.type === 'ol',
            items:content.map(li => ({content:(li.content || []).map(writeInline)}))};
        const inline = content.map(writeInline);
        return line.type === 'p' ? {type:'paragraph',content:inline}
            : {type:'heading',level:Number(line.type.slice(1)),content:inline};
    }

    function codec({generateUuid, defaultPresentation, media}) {
        // Keep identifiers stable during typing, sorting, undo and repeated saves.
        const ids = new Map();
        function id(key, original) {
            if (!ids.has(key)) ids.set(key, uuid.test(original) ? original : generateUuid());
            return ids.get(key);
        }
        function read(doc,title) {
            const meta = doc.redaction;
            const photos = new Map((meta?.photos || []).map(p => [p.id,p.width]));
            function photo(image) {
                check(!image.decorative && image.display === 'content');
                const asset = image.media_asset_public_id;
                const src = media.find(entry => entry.publicId === asset)?.thumbnailUrl;
                const width = photos.get(asset) || Number(src && new URL(src,location.origin).searchParams.get('width'));
                check(between(width,1,2560));
                return {kind:'media',id:asset,width,alt:image.alt,title:image.title || '',caption:image.caption || ''};
            }
            function cell(column,kind) {
                const modules = column.children;
                const single = modules.length === 1 && modules[0];
                const type = kind || (single?.type === 'image' ? 'img' : single?.type === 'video' ? 'video' : 'rich');
                const key = id('column:'+column.id,column.id);
                modules.forEach((module,i) => {
                    id('child:'+key+':'+i,module.id);
                    const defaults = defaultPresentation(module.type);
                    check(Object.entries(module.presentation || {}).every(([k,v]) =>
                        defaults[k] === v || (k === 'size' && v === 'default')));
                });
                let value;
                if (type === 'img') value = photo(single);
                else if (type === 'video') {
                    const {provider,video_id,title,start_seconds} = single;
                    value = {provider,video_id,title,start_seconds};
                } else {
                    const content = modules.flatMap(module => {
                        if (module.type === 'image') return [{type:'photo',attrs:{key:photo(module)}}];
                        check(module.type === 'paragraph');
                        return module.content.map(readLine);
                    });
                    value = {type:'doc',content:content.length ? content : [{type:'p'}]};
                }
                return {id:key,type,value};
            }
            const rows = [];
            for (const section of doc.blocks) {
                if (section.type === 'image' && section.display === 'cover') continue;
                check(section.type === 'section' && !section.presentation);
                id('section',section.id);
                for (const module of section.children) {
                    const layout = meta?.rows[rows.length];
                    const div = module.type === 'div';
                    if (div) check(!module.presentation);
                    const columns = div ? module.layout.columns : [{id:generateUuid(),children:[module]}];
                    const items = columns.map((col,i) => cell(col,layout?.cells[i]));
                    if (div && !layout) check(module.layout.preset === presets[items.length]);
                    const widths = layout ? layout.widths.map(n => n / 100) : items.map(() => 100/items.length);
                    rows.push({id:div ? module.id : generateUuid(),items,widths,
                        ...(layout?.gap ? {gapBefore:layout.gap} : {})});
                }
            }
            if (!rows.length) rows.push({id:generateUuid(),widths:[100],
                items:[cell({id:generateUuid(),children:[]},'rich')]});
            return {schema:'liquidstack.blog.redaction',version:1,document:{title,toc:doc.show_index !== false,
                width:meta?.width ?? 900,tocWidth:meta?.toc_width ?? 225,sections:[{id:'owner',rows}]}};
        }
        function write(doc,snapshot) {
            const input = snapshot.document;
            const photos = new Map(), rows = [];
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
                        else flow.push(writeLine(line));
                    }
                    flush();
                    if (!children.length) add('paragraph',{content:[{type:'paragraph',content:[]}]});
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
            if (input.toc) delete output.show_index;
            else output.show_index = false;
            return output;
        }
        return {read,write};
    }

    root.BlogRedactionBridge = Object.freeze({codec,valid,version:'09adcc080a6b6ba8'});
})(globalThis);
