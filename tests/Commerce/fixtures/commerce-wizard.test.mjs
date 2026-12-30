import assert from 'node:assert/strict';
import test from 'node:test';
import { readFile } from 'node:fs/promises';
import { runInNewContext } from 'node:vm';

const path = new URL('../../../modules/commerce/published/assets/admin.js', import.meta.url);
const script = await readFile(path, 'utf8');

function wizard(lang, coarse, categories) {
    // Exercise the shipped closure without adding a test hook to the public script.
    const state = {};
    const control = id => ({focus() { state.focus = id; }, setAttribute() {}});
    const form = {
        elements: {price: control('price'), title: control('title')},
        querySelector(selector) {
            if (selector === '[data-commerce-section="product"]') return {querySelectorAll: () => []};
            if (selector === 'button[type=submit]') return {before(button) { state.previous = button; }};
            if (selector === '[data-webadmin-dialog-close]') return {after(button) { state.next = button; }};
            throw new Error(selector);
        },
        addEventListener() {}
    };
    if (categories) form.elements.canonical = control('category');
    const bar = {
        querySelectorAll: () => ['product', 'sale'].map(id => ({click() { state.section = id; }})),
        replaceWith(step) { state.step = step; }
    };
    const source = script.replace('    showReceipt();', '    prepareCreation(editor, form);');
    runInNewContext(source, {
        document: {
            documentElement: {lang},
            querySelector: () => ({querySelectorAll: () => [], querySelector: () => null, addEventListener() {}}),
            createElement: control
        },
        matchMedia: () => ({matches: coarse}),
        editor: {querySelector: () => bar},
        form
    });
    return state;
}

test('El alta en escritorio respeta el orden de campos, también sin clasificación', () => {
    for (const categories of [true, false]) {
        const flow = wizard('es', false, categories);
        assert.equal(flow.section, 'product');
        flow.next.onclick();
        assert.equal(flow.section, 'sale');
        assert.equal(flow.focus, categories ? 'category' : 'price');
        flow.previous.onclick();
        assert.equal(flow.focus, 'title');
    }
});

test('El alta táctil mantiene el foco en el paso, sin activar campos de texto', () => {
    const flow = wizard('eu', true, true);
    assert.equal(flow.next.textContent, 'Hurrengoa');
    flow.next.onclick();
    assert.equal(flow.step.tabIndex, -1);
    assert.match(flow.step.textContent, /Salmenta/);
    assert.equal(flow.focus, 'p');
    flow.previous.onclick();
    assert.match(flow.step.textContent, /Fitxa/);
    assert.equal(flow.focus, 'p');
});
