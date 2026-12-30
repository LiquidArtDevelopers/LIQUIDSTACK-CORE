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
