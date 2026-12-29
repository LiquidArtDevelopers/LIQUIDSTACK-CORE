'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.resolve(__dirname, '../../../modules/webadmin/published/assets/webadmin.js'), 'utf8');

// Run the actual shared asset with form-associated fields (including controls outside a form).
function page() {
    const listeners = {};
    const slugs = [];
    const document = {
        readyState: 'interactive',
        querySelectorAll: selector => selector.startsWith('input[name="slug"]') ? slugs : [],
        addEventListener(type, handler) { (listeners[type] ??= []).push(handler); }
    };
    function fire(target, type, extra = {}) {
        const event = Object.assign(new Event(type), extra);
        deliver(target, event);
    }
    function deliver(target, event) {
        Object.defineProperty(event, 'target', { value: target });
        for (const listener of listeners[event.type] ?? []) listener(event);
    }
    class Input {
        constructor(name, form, value = '', maxLength = -1) {
            Object.assign(this, { type: 'text', name, form, value, maxLength, notifications: 0 });
            form.elements.push(this);
        }
        matches(selector) { return selector === ':disabled' && this.disabled; }
        dispatchEvent(event) { this.notifications++; deliver(this, event); }
        setSelectionRange(start, end) { this.selectionStart = start; this.selectionEnd = end; }
        input(value, extra) {
            this.value = value;
            this.selectionStart = value.length;
            document.activeElement = this;
            fire(this, 'input', extra);
        }
    }
    function pair(key, value = '', stored = '', form = {elements: []}) {
        form.elements.namedItem = name => form.elements.find(item => item.name === name) ?? null;
        const title = new Input(key, form, value);
        const slug = new Input(key.endsWith('[title]') ? key.replace('[title]', '[slug]') : 'slug',
            form, stored, key === 'h1' ? -1 : 180);
        slugs.push(slug);
        return {title, slug, form};
    }
    vm.runInNewContext(source, {document, window: document, HTMLInputElement: Input, Event});
    return {pair, fire, ready: () => fire(document, 'DOMContentLoaded')};
}

test('Commerce follows a title until a manual edit, even if both normalize to the same value', () => {
    const {pair, fire, ready} = page();
    ready();
    const {title, slug} = pair('title');
    title.input('  ¡FÜRGÓN! — Peña    /  2.0  ');
    assert.equal(slug.value, 'furgon-pena-2-0');
    title.input('Iveco Daily');
    assert.equal(slug.value, 'iveco-daily');
    slug.input('  IVÉCO...  DAILY!  ');
    title.input('Prueba ÆÑ Œ ß');
    assert.equal(slug.value, 'iveco-daily');
    slug.input('');
    fire(slug, 'focusout');
    assert.equal(slug.value, 'prueba-aen-oe-ss');
    title.input('A'.repeat(179) + ' B');
    assert.equal(slug.value, 'a'.repeat(179));
});

test('Typing preserves separators and the caret, waits for IME and finalizes on Enter or submit', () => {
    const {pair, fire} = page();
    const {slug, form} = pair('name');
    const type = value => slug.input(value, {inputType: 'insertText'});
    type('É ');
    type(slug.value + ' VÍA');
    assert.equal(slug.value, 'e-via');
    slug.value = 'e   -via';
    slug.selectionStart = 4;
    fire(slug, 'input');
    assert.equal(slug.selectionStart, 2);
    slug.input('Árbol Ñ', {isComposing: true});
    assert.equal(slug.value, 'Árbol Ñ');
    fire(slug, 'compositionend');
    assert.equal(slug.value, 'arbol-n');
    type('Mi ruta ');
    fire(slug, 'keydown', {key: 'Enter'});
    assert.equal(slug.value, 'mi-ruta');
    type('Última   ');
    fire(form, 'submit');
    assert.equal(slug.value, 'ultima');
});

test('Blog suggests after editor setup and notifies the preview, including quick forms', () => {
    const {pair, ready, fire} = page();
    const {title, slug} = pair('h1', 'Guía de Álava');
    assert.equal(slug.value, '');
    ready();
    assert.equal(slug.value, 'guia-de-alava');
    assert.equal(slug.notifications, 1);
    title.input('Á'.repeat(250));
    assert.equal(slug.value, 'a'.repeat(190));
    const quick = pair('h1', 'Nuevo artículo');
    fire(quick.title, 'focusin');
    assert.equal(quick.slug.value, 'nuevo-articulo');
    const existing = pair('name', 'Categoría');
    existing.slug.value = 'url-personalizada';
    existing.title.input('Renombrada');
    assert.equal(existing.slug.value, 'url-personalizada');
});

test('Calendar locales remain independent and saved, hidden or locked values are protected', () => {
    const {pair, ready, fire} = page();
    const es = pair('localizations[es][title]', 'Feria');
    const eu = pair('localizations[eu][title]', 'Azoka', '', es.form);
    const saved = pair('title', 'Oferta', 'oferta');
    const locked = pair('name', 'Privado');
    locked.slug.readOnly = true;
    const hidden = pair('h1', 'Inicio');
    hidden.slug.type = 'hidden';
    const disabled = pair('title', 'Inactivo');
    disabled.slug.disabled = true;
    ready();
    es.slug.input('FERIA única');
    eu.title.input('Udako azoka');
    es.title.input('Fiesta');
    assert.equal(eu.slug.value, 'udako-azoka');
    assert.equal(es.slug.value, 'feria-unica');
    saved.title.input('Otro título');
    assert.equal(saved.slug.value, 'oferta');
    for (const item of [locked, hidden, disabled]) {
        item.title.input('Cambio');
        fire(item.form, 'submit');
        assert.equal(item.slug.value, '');
    }
    fire(es.form, 'reset');
    es.slug.value = '';
    es.title.input('Fiesta local');
    assert.equal(es.slug.value, 'fiesta-local');
});
