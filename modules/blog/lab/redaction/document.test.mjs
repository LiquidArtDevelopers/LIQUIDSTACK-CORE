import test from 'node:test';
import assert from 'node:assert/strict';
import { validateComposition } from './document.js';
import { move, resize } from './layout.js';
import { plainDoc, textOf } from './rich.js';

const imageId = '37460196-34da-45e8-90d7-0694a155e2e8';
function photo() {
    return { kind: 'media', id: imageId, width: 1280, alt: 'Paperezko zubia', title: 'Zubia', caption: 'A & B' };
}
function example() {
    const rich = plainDoc([
        { type: 'p', value: '  Testua <b>hitzez hitz</b> 🧪  ' },
        { type: 'h2', value: 'Nola egin?' }, { type: 'ol', value: 'Hasi\nBukatu' },
        { type: 'h3', value: 'Emaitzak' }, { type: 'ul', value: 'Bat\nBi' }
    ]);
    rich.content[0].content[0].marks = [
        { type: 'strong' }, { type: 'em' }, { type: 'underline' },
        { type: 'link', attrs: { href: '/albisteak/' } }
    ];
    rich.content[0].content.push({ type: 'br' }, { type: 'text', text: 'Beste lerro bat' });
    rich.content.push({ type: 'photo', attrs: { key: photo() } });
    return {
        title: '  Kazetariak  ', toc: true, width: 900, tocWidth: 275,
        sections: [{ id: 'owner', rows: [
            { id: 'row1', items: [{ id: 'text_1', type: 'rich', value: rich },
                { id: imageId, type: 'img', value: photo() }], widths: [54, 46] },
            { id: 'row2', items: [{ id: 'yt', type: 'video', value: {
                provider: 'youtube', video_id: 'aB7-cD_8910', title: 'Bideoa', start_seconds: 86400
            } }], widths: [100], gapBefore: 38 }
        ] }]
    };
}

function reject(change) {
    const doc = example(), [row, second] = doc.sections[0].rows;
    change(doc, row, row.items[0].value, row.items[1].value, second.items[0].value);
    assert.throws(() => validateComposition(doc), Error, String(change));
}

test('round trip preserves rich text, literal markup, layout, media and video without sharing the input', () => {
    const source = example();
    const result = validateComposition(source);
    assert.deepEqual(result, source);
    assert.deepEqual(validateComposition(result), source);
    assert.ok(textOf(result.sections[0].rows[0].items[0].value).includes('<b>hitzez hitz</b>'));
    result.sections[0].rows[0].items[1].value.title = 'New';
    assert.deepEqual(source, example());
});

test('one empty paragraph is a valid draft and optional settings remain unset', () => {
    const item = { id: 'body', type: 'rich', value: plainDoc([{ type: 'p', value: '' }]) };
    const source = { sections: [{ id: 'owner', rows: [{ id: 'row', widths: [100], items: [item] }] }] };
    assert.deepEqual(validateComposition(source), { title: '', toc: false, ...source });
});

test('drag and resize retain generated IDs, floating point fractions and preferred dimensions', () => {
    const doc = example();
    doc.sections[0].rows[1].id = 'row-' + imageId;
    const moved = move(doc, imageId, 'text_1', 'bottom');
    assert.equal(moved.sections[0].rows[1].id, 'row-' + imageId + '-2');
    assert.deepEqual(validateComposition(moved), moved);
    const three = move(example(), 'yt', 'text_1', 'left');
    three.sections[0].rows[0].widths = [100 / 3, 100 / 3, 100 / 3];
    for (const [width, tocWidth, gapBefore, delta] of [[680, 360, 16, -100], [1120, 164, 128, 100]]) {
        const adjusted = resize(three, 'row1', 0, delta);
        Object.assign(adjusted, { width, tocWidth });
        adjusted.sections[0].rows[0].gapBefore = gapBefore;
        assert.deepEqual(validateComposition(adjusted), adjusted);
    }
});

test('rejects unknown data, unsafe keys, sparse arrays, extra sections and duplicate IDs', () => {
    for (const mutate of [
        d => d.sections.push(structuredClone(d.sections[0])),
        d => d.sections[0].id = 'other', d => d.sections[0].articles = [],
        d => d.sections[0].rows = [], d => delete d.sections[0].rows[0],
        d => d.toc = 1, d => d.title = null, d => d.legacy = false,
        d => d.title = 'Bad\nTitle', d => d.title = 'á'.repeat(251),
        (d, r) => r.items[0].type = 'html', (d, r) => r.items[1].id = 'yt',
        (d, r) => r.items[0].id = 'owner', (d, r) => r.id = 'text_1',
        (d, r) => r.id = 'bad"]', (d, r) => r.id = '__proto__',
        (d, r) => Object.defineProperty(r, 'hidden', { value: true }),
        (d, r) => Object.defineProperty(r, 'id', { get() { return 'other'; } })
    ]) reject(mutate);
});

test('rejects unsupported measurements and malformed column arrangements instead of clamping', () => {
    for (const width of [679, 701, 1121, Infinity, '900']) reject(d => d.width = width);
    for (const n of [163, 361, null, 198.2]) reject(d => d.tocWidth = n);
    for (const n of [15, 129, 25.2, NaN]) reject((d, r) => r.gapBefore = n);
    for (const w of [[100], [50, '50'], [17, 83], [50, 49.99], [50, NaN], [20, 30, 50]]) {
        reject((d, r) => r.widths = w);
    }
    reject((d, r) => { r.items = []; r.widths = []; });
    reject((d, r) => {
        r.items.push(...['a', 'b'].map(id => ({ ...r.items[0], id })));
        r.widths = [25, 25, 25, 25];
    });
});

test('checks ProseMirror grammar and rejects fields its parser could strip', () => {
    for (const mutate of [
        rich => rich.type = 'p', rich => rich.content = [], rich => rich.content[0].type = 'li',
        rich => rich.content[0].html = '<h1>hidden</h1>', rich => rich.content[0].attrs = {},
        rich => rich.content[0].content[0].text = '', rich => rich.content.push({ type: 'iframe' }),
        rich => rich.content[0].content[0].marks.push({ type: 'strong' }),
        rich => rich.content[0].content[0].marks = [{ type: 'em' }, { type: 'em' }],
        rich => rich.content[0].content[0].marks = [{ type: 'color' }],
        rich => rich.content[0].content[0].marks[0].attrs = { style: 'bold' },
        rich => rich.content[0].content[0].marks[3].attrs.target = '_blank',
        rich => rich.content[0].content[0].marks[3].attrs.href = 'javascript:void(0)',
        rich => rich.content[0].content[0].marks[3].attrs.href = '//example.invalid',
        rich => rich.content.at(-1).attrs.key.id = 'external'
    ]) reject((d, r, rich) => mutate(rich));
});

test('only accepts real Media references and canonical YouTube data', () => {
    for (const mutate of [
        (d, r) => r.items[1].value = 'demo',
        (d, r, rich, img) => img.kind = 'example',
        (d, r, rich, img) => img.src = 'https://example.invalid/x',
        (d, r, rich, img) => img.alt = ' ', (d, r, rich, img) => img.width = 2561,
        (d, r, rich, img, video) => video.provider = 'other',
        (d, r, rich, img, video) => video.video_id = 'oops',
        (d, r, rich, img, video) => video.start_seconds = 86401,
        (d, r, rich, img, video) => video.html = '<iframe></iframe>'
    ]) reject(mutate);
});

test('limits rows, node counts and UTF-8 bytes before accepting a composition', () => {
    reject(d => d.sections[0].rows = Array.from({length: 201}, (_, n) => ({
        id: 'row-' + n, widths: [100], items: [{id: 'item-' + n, type: 'img', value: photo()}]
    })));
    reject((d, r, rich) => rich.content = Array(10001).fill({type: 'p'}));
    reject((d, r, rich) => rich.content[0].content[0].text = 'ñ'.repeat(150000));
});

test('WebAdmin keeps a single structured document across edits, columns, images, links and video', async () => {
    await import('../../published/assets/blog-redaction.js');
    const {codec,valid} = globalThis.BlogRedactionBridge;
    const source = example();
    const settings = {generateUuid:() => crypto.randomUUID(),media:[],
        defaultPresentation:() => ({width:'full',align:'start',text_align:'start'})};
    const adapter = codec(settings);
    const cover = {id:crypto.randomUUID(),type:'image',display:'cover',media_asset_public_id:imageId};
    const original = {schema:'liquidstack.blog.document',version:2,template:'article-cover-01',blocks:[cover]};
    const saved = adapter.write(original,{document:source});
    assert.equal(valid(saved,1),true);
    assert.deepEqual(original.blocks,[cover]);
    assert.deepEqual(saved.blocks[0],cover);
    assert.deepEqual(saved.redaction.photos,[{id:imageId,width:1280}]);
    const opened = codec(settings);
    const draft = opened.read(structuredClone(saved),source.title);
    const composition = validateComposition(draft.document);
    assert.deepEqual(composition.sections[0].rows.map(row => row.items.map(i => i.value)),
        source.sections[0].rows.map(row => row.items.map(i => i.value)));
    assert.deepEqual(opened.write(saved,draft),saved);
    assert.deepEqual(adapter.write(saved,{document:source}),saved);
    composition.toc = false;
    composition.sections[0].rows[0].widths = [66.66666666666667,33.33333333333333];
    const changed = opened.write(saved,{document:composition});
    assert.equal(changed.show_index,false);
    assert.deepEqual(changed.redaction.rows[0].widths,[6667,3333]);
    changed.redaction.rows[0].widths = [1700,8300];
    assert.equal(valid(changed,1),false);
});

test('WebAdmin declines advanced layouts instead of deleting unsupported content', async () => {
    await import('../../published/assets/blog-redaction.js');
    const {codec} = globalThis.BlogRedactionBridge;
    const adapter = codec({generateUuid:() => crypto.randomUUID(),media:[],defaultPresentation:() => ({})});
    const old = {blocks:[{type:'section',id:crypto.randomUUID(),children:[
        {type:'embed',id:crypto.randomUUID(),html:'<div>Keep this</div>'}
    ]}]};
    const before = structuredClone(old);
    assert.throws(() => adapter.read(old,'H1'));
    assert.deepEqual(old,before);
});

test('WebAdmin opens padded sections and previous centred widths without rewriting a copy edit', async () => {
    await import('../../published/assets/blog-redaction.js');
    const {codec,valid} = globalThis.BlogRedactionBridge;
    const generateUuid = () => crypto.randomUUID();
    const defaultPresentation = () => ({width:'full',align:'start',text_align:'start',spacing_after:'none'});
    const settings = {generateUuid,media:[],defaultPresentation};
    const text = value => ({type:'text',text:value,marks:[]});
    const line = (heading, width) => ({
        type:'paragraph',id:generateUuid(),presentation:{...defaultPresentation(),width,
            align:width === 'full' ? 'start' : 'center'},
        content:[{...(heading ? {type:'heading',level:2} : {type:'paragraph'}),content:[text('Testua')]}]
    });
    const section = width => ({id:generateUuid(),type:'section',children:[line(true,width),line(false,width)],
        ...(width === 'full' ? {presentation:{padding:'l'}} : {})});
    const cover = {id:generateUuid(),type:'image',display:'cover',media_asset_public_id:imageId};
    for (const width of ['full','60','40','80']) {
        const adapter = codec(settings);
        const old = {schema:'liquidstack.blog.document',version:2,template:'article-cover-01',
            blocks:[cover,section(width),section(width)]};
        const before = structuredClone(old);
        const draft = adapter.read(old,'H1');
        const doc = draft.document = validateComposition(draft.document);
        assert.equal(doc.width,{full:900,'40':680,'60':680,'80':720}[width]);
        if (width === 'full') assert.equal(doc.sections[0].rows[2].gapBefore,128);
        assert.deepEqual(adapter.write(old,draft),before);
        doc.sections[0].rows[1].items[0].value.content[0].content[0].text = 'Berria';
        const edited = adapter.write(old,draft);
        const expected = structuredClone(before);
        expected.blocks[1].children[1].content[0].content[0].text = 'Berria';
        assert.deepEqual(edited,expected);
        doc.width = 1000;
        const changed = adapter.write(edited,draft);
        assert.equal(valid(changed,1),true);
        assert.equal(changed.redaction.width,1000);
        const again = codec(settings).read(changed,'H1');
        assert.equal(again.document.sections[0].rows[1].items[0].value.content[0].content[0].text,'Berria');
        doc.width = width === 'full' ? 900 : width === '80' ? 720 : 680;
        assert.deepEqual(adapter.write(changed,draft),expected);
        doc.sections[0].rows[0].items[0].value.content[0] = {type:'p',content:[text('Testua')]};
        assert.equal(valid(adapter.write(edited,draft),1),true);
        assert.deepEqual(old,before);
    }
    const advanced = section('full');
    advanced.presentation.background = 'accent';
    assert.throws(() => codec(settings).read({blocks:[advanced]},'H1'));
    const mixed = section('60');
    mixed.children[0].presentation.width = '40';
    assert.throws(() => codec(settings).read({blocks:[mixed]},'H1'));
});

test('Redaction keeps article columns, credits and actions on text edits and layout changes', async () => {
    await import('../../published/assets/blog-redaction.js');
    const {codec,valid} = globalThis.BlogRedactionBridge;
    const generateUuid = () => crypto.randomUUID();
    const defaultPresentation = () => ({width:'full',align:'start',text_align:'start'});
    const settings = {generateUuid,media:[],defaultPresentation};
    const copy = text => [{type:'text',text,marks:[]}];
    const module = (...content) => ({id:generateUuid(),type:'paragraph',content,presentation:defaultPresentation()});
    const column = (...children) => ({id:generateUuid(),children});
    const heading = level => ({type:'heading',level,content:copy('Atala')});
    const cta = {id:generateUuid(),type:'cta',label:'Jarraitu',href:'/berriak/',target:'same',title:null,
        variant:'primary',presentation:defaultPresentation()};
    const quote = {type:'quote',preset:'accent',author:'Ane',source:null,content:copy('Gaur')};
    const article = {id:generateUuid(),type:'article',layout:{preset:'2-40-60',columns:[
        column(module(heading(3)),module(heading(4),quote)),
        column(cta,module({type:'callout',tone:'info',content:copy('Bihar')}))
    ]}};
    const old = {schema:'liquidstack.blog.document',version:2,template:'article-basic-01',
        blocks:[{id:generateUuid(),type:'section',children:[module(heading(2)),article]}]};
    const adapter = codec(settings);
    const draft = adapter.read(old,'Izenburua');
    const doc = draft.document = validateComposition(draft.document);
    const rows = doc.sections[0].rows;
    assert.deepEqual(rows[1].widths,[40,60]);
    assert.deepEqual(adapter.write(old,draft),old);
    rows[2].items[0].value.content[1].content[0].text = 'Gero';
    const amended = adapter.write(old,draft);
    assert.equal(amended.blocks[0].children[1].layout.columns[0].children[1].content[1].content[0].text,'Gero');
    assert.equal(quote.content[0].text,'Gaur');
    doc.width = 1000;
    const changed = adapter.write(amended,draft);
    assert.ok(valid(changed,0));
    const reopened = validateComposition(codec(settings).read(changed,'H1').document);
    assert.deepEqual(reopened.sections[0].rows[2].items[0].value.content[1].attrs,
        {author:'Ane',source:null,preset:'accent'});
    assert.deepEqual(changed.blocks[0].children[1].layout.columns[1].children[0],cta);
    const atom = rows[1].items[1].value.content[0];
    assert.equal(atom.type,'preserved');
    atom.attrs.id = generateUuid();
    assert.throws(() => adapter.write(amended,draft));
});
