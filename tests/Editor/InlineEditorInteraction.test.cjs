'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../resources/js/_inlineEditor.js'), 'utf8');
const fragment = (start, end) => {
    const from = source.indexOf(start), to = source.indexOf(end, from);
    assert.ok(from >= 0 && to > from);
    return source.slice(from, to);
};

test('language saves show a readable conflict and keep invalid server responses out of the editor', async () => {
    const read = vm.runInNewContext(
        fragment('const languageSaveMessage =', 'const fetchJson =') + '\nlanguageSaveMessage'
    );
    const message = 'La tarifa está gestionada desde Administración.';
    const failed = (body, type = 'application/json; charset=utf-8') => ({
        text: async () => body, headers: { get: () => type }
    });
    const fallback = 'No se pudo guardar';
    assert.equal(await read(failed(JSON.stringify({ status: 'error', message })), fallback), message);
    assert.equal(await read(failed('  Texto anterior  ', 'text/plain'), fallback), 'Texto anterior');
    assert.equal(await read(failed('{"message":{}}'), fallback), fallback);
    assert.equal(await read(failed('{"message":"   "}'), fallback), fallback);
    assert.equal(await read(failed('<html>Error</html>', 'text/html'), fallback), fallback);
    assert.equal(await read(failed('{"message":'), fallback), fallback);
    assert.equal(source.match(/throw new Error\(await languageSaveMessage\(response,/g)?.length, 2);
});

// Exercise the real event handlers without exporting private code to the site.
function editor(onSubmit) {
    const nodes = [];
    class Node {
        constructor(tag) {
            this.tag = tag;
            this.events = {};
            this.style = {};
            nodes.push(this);
        }
        appendChild(node) { node.parent = this; }
        addEventListener(name, handler) { this.events[name] = handler; }
        setAttribute(name, value) { this[name] = value; }
        showModal() { this.open = true; }
        close() { this.open = false; }
        remove() { this.removed = true; }
        focus() { this.focused = true; }
        requestSubmit() { this.requested = true; }
    }
    class TextArea extends Node {}
    const sandbox = {
        document: {body: new Node('body'), createElement: tag => new Node(tag)},
        HTMLTextAreaElement: TextArea, inlineMediaCleanups: new Set(),
        FormData: class { entries() { return []; } },
        getGlobalConfig: () => ({lang:'es', route:'demo'}), ensureStyles() {},
        validateSelectEntries() {}, validateVideoResourceEntries() {}, validateLocalMediaEntries() {},
    };
    const open = vm.runInNewContext(fragment('const showModal =', 'const createCache =') + '\nshowModal;', sandbox);
    open({entries: [], onSubmit});
    const find = name => nodes.find(node => node.className === name);
    return {
        form: find('dev-inline-editor-form'), dialog: find('dev-inline-editor-backdrop'),
        cancel: find('dev-cancel'), save: find('dev-submit'), error: find('dev-inline-editor-error'),
        textarea: new TextArea('textarea'), title: nodes.find(n => n.tag === 'h3'),
    };
}

test('Enter belongs to the active control. Only Ctrl/Command+Enter in a textarea requests a save', () => {
    const {form, dialog, cancel, save, textarea, title} = editor();
    assert.equal(dialog.tag, 'dialog');
    assert.equal(dialog['aria-labelledby'], title.id);
    assert.ok(title.autofocus && dialog.open);
    for (const target of [cancel, save, textarea]) {
        form.events.keydown({key:'Enter',target,preventDefault:assert.fail});
        assert.ok(!form.requested);
    }
    form.events.keydown({key:'Enter',target:textarea,ctrlKey:true,isComposing:true,preventDefault:assert.fail});
    assert.ok(!form.requested);
    form.events.keydown({key:'Enter',target:textarea,metaKey:true,preventDefault() {}});
    assert.ok(form.requested);
    cancel.events.click();
    assert.ok(dialog.removed);
});

test('Slow saves cannot be dismissed or submitted twice. Failure preserves the dialog and focuses the error', async () => {
    let reject, count = 0;
    const ui = editor(() => new Promise((resolve, fail) => { ++count; reject = fail; }));
    const event = {preventDefault() {}};
    const request = ui.form.events.submit(event);
    assert.equal(ui.form['aria-busy'], 'true');
    ui.dialog.events.cancel(event);
    ui.cancel.events.click();
    await ui.form.events.submit(event);
    assert.equal(count, 1);
    assert.ok(ui.dialog.open && ui.save.disabled && ui.cancel.disabled);
    reject(new Error('Conflict'));
    await request;
    assert.equal(ui.form['aria-busy'], 'false');
    assert.ok(ui.dialog.open && ui.error.focused);
    assert.match(ui.error.textContent, /Conflict/);
    assert.ok(!ui.save.disabled && !ui.cancel.disabled);
});

test('Grouped pictograms and buttons suppress activation only when the editor can handle Ctrl+click', () => {
    class Element {
        closest(selector) {
            if (selector === '[data-lang]') return null;
            if (selector === '[data-inline-group]') return {querySelector: () => this.language};
            return selector.includes('button') ? this : null;
        }
    }
    const config = {devMode: true};
    const capture = vm.runInNewContext(fragment('const handleInlineEditorAnchorClick =', 'const loadScope =') + '\nhandleInlineEditorAnchorClick;', {
        config, Element, inlineProviderName: () => '', getInlineEditProvider: () => null,
    });
    const target = new Element();
    let blocked = 0;
    const click = ctrlKey => capture({target, ctrlKey, preventDefault() { ++blocked; }, stopPropagation() {}});
    click(true);
    target.language = {};
    click(false);
    click(true);
    config.devMode = false;
    click(true);
    assert.equal(blocked, 1);
});
