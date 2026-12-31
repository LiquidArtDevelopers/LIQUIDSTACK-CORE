import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { randomUUID, webcrypto } from 'node:crypto';
import { test } from 'node:test';
import { validateComposition } from './document.js';

const asset = name => readFileSync(new URL('../../published/assets/' + name, import.meta.url), 'utf8');
const sandbox = {};
const location = { origin: 'https://editor.example.test' };
Function('globalThis', 'location', asset('blog-redaction.js'))(sandbox, location);
const hooks = ['legacyDocumentToV2', 'legacyIntroToRedaction', 'validLegacyDocument',
    'validV2Document', 'validV2DraftDocument', 'sync', 'generateUuid', 'defaultPresentation',
    'normalizeUnifiedTextModules', 'normalizeV2Presentations'];
const source = asset('blog-editor.js').replace(/\}\(\)\);\s*$/u,
    'globalThis.hooks = {' + hooks.join(',') + '};}());');
Function('globalThis', 'window', 'document', source)(sandbox, { crypto: webcrypto },
    { readyState: 'loading', addEventListener() {} });
const editor = sandbox.hooks;
const photoId = randomUUID();
const media = [{ publicId: photoId, thumbnailUrl: '/admin/media/file?asset=' + photoId + '&width=480' }];
const codec = () => sandbox.BlogRedactionBridge.codec({ ...editor, media });
const documentV1 = (...blocks) => ({ schema: 'liquidstack.blog.document', version: 1,
    template: blocks[0]?.display === 'cover' ? 'article-cover-01' : 'article-basic-01', blocks });
const paragraph = () => ({ id: randomUUID(), type: 'paragraph',
    content: [{ type: 'text', text: 'Atzo ', marks: ['strong'] },
        { type: 'link', text: 'eskolan', href: '/albisteak/', title: null, target: 'same', marks: ['em'] }] });
const image = display => ({ id: randomUUID(), type: 'image', display, media_asset_public_id: photoId,
    alt: 'Irudia', decorative: false, title: 'Argazkia', caption: 'Eskola' });
const heading = () => ({ id: randomUUID(), type: 'heading', level: 2,
    content: [{ type: 'text', text: 'Argazkiak', marks: [] }] });
const video = () => ({ id: randomUUID(), type: 'video', provider: 'youtube', video_id: 'aB7-cD_8910',
    title: 'Bideoa', start_seconds: 42 });

test('an intro without H2 opens without changing or serializing over the original v1 article', () => {
    const source = documentV1(paragraph());
    const original = JSON.stringify(source, null, 2);
    assert.equal(editor.legacyDocumentToV2(source), null);
    const projected = editor.legacyIntroToRedaction(source, media);
    assert.ok(editor.validV2Document(projected));
    assert.equal(editor.normalizeUnifiedTextModules(projected), false);
    assert.equal(editor.normalizeV2Presentations(projected), false);
    const bridge = codec();
    const snapshot = bridge.read(projected, 'H1');
    snapshot.document = validateComposition(snapshot.document);
    const [row] = snapshot.document.sections[0].rows;
    assert.deepEqual(row.items[0].value.content.map(line => line.type), ['p']);
    assert.deepEqual(bridge.write(projected, snapshot), projected);
    const context = { documentValue: projected, initialLegacyProjection: JSON.stringify(projected),
        documentInput: { value: original } };
    assert.ok(editor.sync(context));
    assert.ok(editor.sync(context));
    assert.equal(context.documentInput.value, original);
    assert.equal(JSON.stringify(source, null, 2), original);
    const saved = structuredClone(context);
    assert.ok(editor.sync(saved, true));
    assert.deepEqual(JSON.parse(saved.documentInput.value), projected);

    row.items[0].value.content[0].content[0].text = 'Gaur ';
    context.documentValue = bridge.write(projected, snapshot);
    assert.ok(editor.sync(context));
    assert.ok(editor.validV2DraftDocument(context.documentValue));
    const updated = JSON.parse(context.documentInput.value).blocks[0].children[0].layout.columns[0].children[0];
    assert.equal(updated.id, source.blocks[0].id);
    assert.equal(updated.content[0].content[0].text, 'Gaur ');
    assert.deepEqual(updated.content[0].content[1], source.blocks[0].content[1]);
});

test('intro with cover, later heading, image and video preserves IDs, captions and links', () => {
    const source = documentV1(image('cover'), paragraph(), heading(), image('content'), video());
    source.blocks[1].content.splice(1, 0, { type: 'break' });
    const projected = editor.legacyIntroToRedaction(source, media);
    assert.ok(editor.validV2Document(projected));
    const bridge = codec();
    const snapshot = bridge.read(projected, 'H1');
    const rows = validateComposition(snapshot.document).sections[0].rows;
    assert.deepEqual(rows.map(row => row.items[0].type), ['rich', 'rich', 'img', 'video']);
    assert.deepEqual(bridge.write(projected, snapshot), projected);
    assert.deepEqual(projected.redaction.photos, [{ id: photoId, width: 480 }]);
    const [cover, section] = projected.blocks;
    const blocks = [cover, ...section.children.map(row => row.layout.columns[0].children[0])];
    assert.deepEqual(blocks.map(({ presentation, ...block }) =>
        block.type === 'paragraph' ? { id: block.id, ...block.content[0] } : block), source.blocks);
});

test('unsupported material stays in the original editor without losing attributes', () => {
    const linked = changes => {
        const block = paragraph();
        Object.assign(block.content[1], changes);
        return block;
    };
    for (const block of [linked({ title: 'Help' }), linked({ target: 'new' }),
        linked({ href: 'tel:+34900123456' }), image('wide'), { ...image('content'), decorative: true, alt: '' },
        { id: randomUUID(), type: 'list', ordered: false, items: [{ id: randomUUID(), content: paragraph().content }] },
        { id: randomUUID(), type: 'callout', tone: 'info', content: paragraph().content }]) {
        const source = documentV1(paragraph(), block);
        const original = structuredClone(source);
        assert.ok(editor.validLegacyDocument(source));
        assert.equal(editor.legacyIntroToRedaction(source, media), null);
        assert.deepEqual(source, original);
    }
    assert.equal(editor.legacyIntroToRedaction(documentV1(image('content')), []), null);
    const withHeading = documentV1(heading(), paragraph());
    assert.ok(editor.legacyDocumentToV2(withHeading));
    assert.equal(editor.legacyIntroToRedaction(withHeading, media), null);
});

test('mixed centred copy, images and videos keep the original widths on a text edit', () => {
    const doc = editor.legacyDocumentToV2(documentV1(heading(),paragraph(),image('content'),video()));
    const modules = doc.blocks[0].children;
    for (const m of modules) {
        m.presentation.align = 'center';
        m.presentation.width = m.type === 'image' ? '40' : '60';
    }
    const adapter = codec();
    const draft = adapter.read(doc,'Title');
    draft.document = validateComposition(draft.document);
    assert.equal(draft.document.width,680);
    assert.deepEqual(adapter.write(doc,draft),doc);
    const expected = structuredClone(doc);
    draft.document.sections[0].rows[1].items[0].value.content[0].content[0].text = 'Gaur ';
    expected.blocks[0].children[1].content[0].content[0].text = 'Gaur ';
    assert.deepEqual(adapter.write(doc,draft),expected);
});

test('legacy image metadata outside editor grammar is preserved without interpreting HTML', () => {
    for (const fields of [{decorative:true,alt:''},{alt:'Race<br />'}]) {
        const original = editor.legacyDocumentToV2(documentV1(heading(),{...image('content'), ...fields}));
        const adapter = codec();
        const draft = adapter.read(original,'Title');
        draft.document = validateComposition(draft.document);
        const row = draft.document.sections[0].rows[1];
        assert.equal(row.items[0].value.content[0].type,'preserved');
        const saved = adapter.write(original,draft);
        assert.ok(editor.validV2Document(saved));
        const restored = saved.blocks[0].children[1].layout.columns[0].children[0];
        assert.deepEqual(restored,original.blocks[0].children[1]);
    }
});

test('intro with a later heading and external target keeps the link and cannot lose the destination', () => {
    const copy = paragraph();
    copy.content[1].target = 'new';
    const result = editor.legacyIntroToRedaction(documentV1(image('content'),heading(),copy), media);
    assert.ok(editor.validV2Document(result));
    const adapter = codec();
    const draft = adapter.read(result,'Intro');
    draft.document = validateComposition(draft.document);
    const saved = adapter.write(result,draft);
    assert.deepEqual(saved,result);
    assert.equal(saved.blocks[0].children[2].layout.columns[0].children[0].content[0].content[1].target,'new');
});

const advancedDocument = (html,css='') => {
    const doc = editor.legacyDocumentToV2(documentV1(image('cover'),heading(),image('content')));
    const [module,photo] = doc.blocks[1].children;
    delete module.content;
    Object.assign(module,{html,css});
    Object.assign(module.presentation,{align:'center',width:'60'});
    Object.assign(photo.presentation,{align:'center',width:'40'});
    return doc;
};
const readAdvanced = (doc, parseTextFlow) => {
    const adapter = sandbox.BlogRedactionBridge.codec({...editor,media,parseTextFlow});
    const draft = adapter.read(doc,'H1');
    draft.document = validateComposition(draft.document);
    return {adapter,draft,lines:draft.document.sections[0].rows[0].items[0].value.content};
};

test('simple legacy quotes are projected as editable lines; untouched text and undo recover the original HTML', () => {
    const html = '<h2>Izenburua</h2>\n\n<p>Testu\nbat</p>\n<blockquote class="wp-block-quote">' +
        '<p>Hau <strong>bai</strong></p></blockquote>\n<blockquote>\n<p><em>Bestea</em></p>\n</blockquote>';
    const doc = advancedDocument(html);
    doc.show_index = true;
    const original = structuredClone(doc);
    let parsed;
    const text = (value,...marks) => ({type:'text',text:value,marks});
    const {adapter,draft,lines} = readAdvanced(doc,source => {
        parsed = source;
        return [
            {type:'heading',level:2,content:[text('Izenburua')]},
            {type:'paragraph',content:[text('Testu bat')]},
            {type:'quote',content:[text('Hau '),text('bai','strong')]},
            {type:'quote',content:[text('Bestea','em')]}
        ];
    });
    assert.equal(parsed,'<h2>Izenburua</h2><p>Testu bat</p><blockquote>Hau <strong>bai</strong></blockquote>' +
        '<blockquote><em>Bestea</em></blockquote>');
    assert.deepEqual(lines.map(line=>line.type),['h2','p','quote','quote']);
    assert.ok(!JSON.stringify(draft).includes('wp-block-quote'));
    assert.deepEqual(adapter.write(doc,draft),original);
    lines[2].content[1].text = 'ez';
    const changed = adapter.write(doc,draft);
    assert.ok(editor.validV2Document(changed));
    assert.deepEqual(changed.blocks[0],original.blocks[0]);
    const [updated,photo] = changed.blocks[1].children;
    assert.deepEqual(photo,original.blocks[1].children[1]);
    assert.equal(updated.id,original.blocks[1].children[0].id);
    assert.deepEqual(updated.presentation,original.blocks[1].children[0].presentation);
    assert.ok(!('html' in updated) && !('css' in updated));
    assert.deepEqual(updated.content[2].content[1],text('ez','strong'));
    assert.deepEqual(updated.content[3].content[0],text('Bestea','em'));
    const reopened = readAdvanced(changed);
    assert.deepEqual(reopened.lines,lines);
    assert.deepEqual(reopened.adapter.write(changed,reopened.draft),changed);
    lines[2].content[1].text = 'bai';
    assert.deepEqual(adapter.write(changed,draft),original);
    assert.deepEqual(doc,original);
});

test('unsupported advanced HTML stays in the host without entering the parser or iframe', () => {
    const quote = '<blockquote><p>Text</p></blockquote>';
    let calls = 0;
    for (const [html,css] of [
        [quote,'p { color: red }'], ['<blockquote><p>A</p><p>B</p></blockquote>'],
        ['<blockquote class="extra"><p>Text</p></blockquote>'], ['<blockquote><p id="a">A</p></blockquote>'],
        ['<blockquote>A</blockquote>'], ['<blockquote><p>Before</p><span>After</span></blockquote>'],
        ['<p>Text<img src="https://example.test/a"></p>'], ['<p><script>1</script></p>'],
        ['<p><a href="/news" target="_blank">Help</a></p>'], ['<p><strong title="a">A</strong></p>'],
        ['<p><em>X</p></em>'], ['<p><h2>X</h2></p>'], ['<p>X</p><!-- note -->'], ['<h1>X</h1>'],
        ['<p>Text</p>dangling'], ['<p>Unclosed'], ['<p><br onerror="bad()"></p>']
    ]) {
        const doc = advancedDocument(html,css);
        const {adapter,draft,lines} = readAdvanced(doc,() => { calls++; throw new Error(); });
        assert.equal(lines[0].type,'preserved');
        assert.ok(!JSON.stringify(draft).includes(html));
        assert.deepEqual(adapter.write(doc,draft),doc);
    }
    assert.equal(calls,0);
    for (const parse of [undefined,() => { throw new Error('Rejected by host'); }]) {
        const doc = advancedDocument(quote);
        const {adapter,draft,lines} = readAdvanced(doc,parse);
        assert.equal(lines[0].type,'preserved');
        assert.deepEqual(adapter.write(doc,draft),doc);
    }
});
