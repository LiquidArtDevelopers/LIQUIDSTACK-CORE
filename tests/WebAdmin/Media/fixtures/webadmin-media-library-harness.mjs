import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

// Exercise the published script, including the asynchronous catalog replacement,
// without a browser, a network connection or a real asset.
class Element {
    dataset = {};
    selectors = {};
    events = {};
    textContent = '';
    hidden = false;
    querySelector(selector) { return this.selectors[selector] ?? null; }
    addEventListener(type, callback) { (this.events[type] ??= []).push(callback); }
    emit(type, target = this) {
        const event = {target, preventDefault() { this.prevented = true; }};
        for (const listener of this.events[type] ?? []) listener(event);
        return event;
    }
    setAttribute() {}
    focus() { focused = this; }
}
class Button extends Element {}
class Input extends Element { value = ''; }
class Form extends Element {}
class Dialog extends Element {
    showModal() { this.open = true; }
    close() { this.open = false; }
}
class Region extends Element {
    constructor(labels) {
        super();
        this.cards = labels.map(textContent => {
            const card = new Element();
            card.selectors.h3 = { textContent };
            return card;
        });
    }
    replaceWith(other) { root.selectors['[data-webadmin-media-catalog-region]'] = other; }
}

let focused;
const root = new Element();
const filter = new Element();
const input = new Input();
const clear = new Button();
const status = new Element();
const feedback = new Element();
const confirm = new Button();
const dialog = new Dialog();
const initial = new Region(['Furgón Ázul', 'FURGON  azul', 'Cámara lateral']);
const replacement = new Region(['Cámara lateral', 'Furgón ázul', 'Interior']);
const cards = () => root.querySelector('[data-webadmin-media-catalog-region]').cards;
root.querySelectorAll = selector => {
    assert.equal(selector, '[data-webadmin-media-catalog] > [data-webadmin-media-card]');
    return cards();
};
root.selectors = {
    '[data-webadmin-media-catalog-region]': initial,
    '[data-webadmin-media-filter]': filter,
    '[data-webadmin-media-delete-dialog]': dialog,
    '[data-webadmin-media-delete-confirm]': confirm,
    '[data-webadmin-media-delete-cancel]': new Button(),
    '[data-webadmin-media-delete-status]': feedback,
};
filter.hidden = true;
filter.selectors = {
    '[data-webadmin-media-filter-input]': input,
    '[data-webadmin-media-filter-clear]': clear,
    '[data-webadmin-media-filter-status]': status,
};
let requests = 0;
const window = Object.assign(new Element(), {
    URL, URLSearchParams, location: new URL('https://example.test/gestion/media'),
    fetch: async (url, options) => {
        requests++;
        assert.equal(url, 'https://example.test/gestion/media/delete');
        assert.equal(options.method, 'POST');
        assert.equal(new URLSearchParams(options.body).size, 5);
        return {
            ok: true, headers: { get: () => 'application/json' },
            json: async () => ({ok: true, catalog_html: '<div data-webadmin-media-catalog-region></div>'}),
        };
    },
});
const document = Object.assign(new Element(), {
    readyState: 'complete',
    querySelectorAll: selector => selector === '.webadminMedia' ? [root] : [],
    createElement: () => ({content: {children: [replacement], querySelectorAll: () => [replacement]}}),
});
runInNewContext(readFileSync(process.argv[2], 'utf8'), {
    window, document, HTMLElement: Element, HTMLFormElement: Form, HTMLDivElement: Region,
    HTMLButtonElement: Button, HTMLInputElement: Input, HTMLDialogElement: Dialog,
});
assert.equal(filter.hidden, false);
assert.equal(status.textContent, '3 imágenes en esta página.');
assert.equal(clear.disabled, true);
input.value = '<script>';
input.emit('input');
assert.equal(status.textContent, 'No hay coincidencias en esta página.');
assert.ok(cards().every(card => card.hidden));
input.value = '  furgon AZÚL ';
window.emit('pageshow');
assert.deepEqual(cards().map(card => card.hidden), [false, false, true]);
assert.equal(status.textContent, '2 de 3 imágenes.');
assert.equal(requests, 0);

const form = new Form();
form.action = '/gestion/media/delete';
form.matches = selector => selector === '[data-webadmin-media-delete-form]';
form.closest = () => initial.cards[0];
form.querySelectorAll = () => Array(5);
form.elements = {namedItem: () => Object.assign(new Input(), {type: 'hidden', value: '1'})};
assert.ok(root.emit('submit', form).prevented);
assert.equal(dialog.open, true);
confirm.emit('click');
await new Promise(resolve => setImmediate(resolve));
assert.equal(requests, 1);
assert.equal(dialog.open, false);
assert.equal(focused, feedback);
assert.equal(cards(), replacement.cards);
assert.equal(input.value, '  furgon AZÚL ');
assert.equal(status.textContent, '1 de 3 imágenes.');
assert.deepEqual(cards().map(card => card.hidden), [true, false, true]);
assert.equal(input.events.input.length, 1);
clear.emit('click');
assert.equal(input.value, '');
assert.equal(focused, input);
assert.equal(clear.disabled, true);
assert.ok(cards().every(card => !card.hidden));
assert.equal(requests, 1);
