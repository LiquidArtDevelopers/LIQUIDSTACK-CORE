import { textOf } from './rich.js';
import { isPhoto } from './assets.js';
import { validVideo } from './video.js';

const encoder = new TextEncoder();
const maxBytes = 300_000;
const maxRows = 200;
const maxColumns = 3;

function check(ok) {
    if (!ok) throw new Error('Invalid redaction document');
}

// Only plain, complete JSON data. Do not lose fields through toJSON, getters or sparse arrays.
function fields(value, required, optional = []) {
    check(value && typeof value === 'object' && !Array.isArray(value));
    const prototype = Object.getPrototypeOf(value);
    check(prototype === Object.prototype || prototype === null);
    check(required.every(key => Object.hasOwn(value, key)));
    for (const key of Reflect.ownKeys(value)) {
        check(required.includes(key) || optional.includes(key));
        const property = Object.getOwnPropertyDescriptor(value, key);
        check(property.enumerable && Object.hasOwn(property, 'value'));
    }
}

function list(value, min, max) {
    check(Array.isArray(value) && value.length >= min && value.length <= max);
    check(Reflect.ownKeys(value).length === value.length + 1);
    for (let i = 0; i < value.length; i++) {
        const property = Object.getOwnPropertyDescriptor(value, i);
        check(property?.enumerable && Object.hasOwn(property, 'value'));
    }
}

function pixels(object, name, min, max) {
    if (!Object.hasOwn(object, name)) return;
    const px = object[name];
    check(Number.isInteger(px) && px >= min && px <= max);
}

function photo(value) {
    fields(value, ['kind', 'id', 'width', 'title', 'alt', 'caption']);
    check(isPhoto(value));
}

function marks(value) {
    list(value, 0, 4);
    const seen = new Set();
    for (const mark of value) {
        fields(mark, ['type'], ['attrs']);
        check(!seen.has(mark.type));
        seen.add(mark.type);
        if (mark.type === 'link') {
            fields(mark.attrs, ['href']);
            const href = mark.attrs.href;
            check(typeof href === 'string' && href === href.trim() && href.length <= 2048);
            check(!/[\p{Cc}\\]/u.test(href) && /^(https?:\/\/|mailto:|\/(?!\/)|#)/i.test(href));
            if (/^https?:/i.test(href)) check(new URL(href).hostname !== '');
        } else {
            check(['strong', 'em', 'underline'].includes(mark.type) && !Object.hasOwn(mark, 'attrs'));
        }
    }
}

// ProseMirror checks the grammar. First reject attributes it would silently discard.
function richText(doc, budget) {
    function inspect(node, depth) {
        check(depth <= 3 && --budget.nodes >= 0);
        fields(node, ['type'], ['text', 'content', 'marks', 'attrs']);
        if (node.type === 'photo') {
            fields(node, ['type', 'attrs']);
            fields(node.attrs, ['key']);
            photo(node.attrs.key);
        } else if (node.type === 'preserved') {
            fields(node, ['type', 'attrs']);
            fields(node.attrs, ['id', 'label']);
            check(!budget.preserved.has(node.attrs.id));
            budget.preserved.add(node.attrs.id);
        } else if (node.type === 'text' || node.type === 'br') {
            if (node.type === 'text') {
                fields(node, ['type', 'text'], ['marks']);
                check(typeof node.text === 'string' && node.text.length > 0 && !node.text.includes('\0'));
                budget.characters -= node.text.length;
                check(budget.characters >= 0);
            } else fields(node, ['type'], ['marks']);
            if (Object.hasOwn(node, 'marks')) marks(node.marks);
        } else {
            if (node.type === 'quote' || node.type === 'callout') {
                fields(node, ['type', 'attrs'], ['content']);
                fields(node.attrs, node.type === 'quote' ? ['author', 'source', 'preset'] : ['tone']);
            } else {
                fields(node, ['type'], ['content']);
                check(['doc', 'p', 'h2', 'h3', 'h4', 'h5', 'h6', 'ol', 'ul', 'li'].includes(node.type));
            }
            if (Object.hasOwn(node, 'content')) {
                list(node.content, 0, budget.nodes);
                for (const child of node.content) inspect(child, depth + 1);
            }
        }
    }
    inspect(doc, 0);
    check(doc.type === 'doc' && typeof textOf(doc) === 'string');
}

/** Validate the LAB composition itself. It is not a projection to a published Blog document. */
export function validateComposition(value) {
    fields(value, ['sections'], ['title', 'toc', 'width', 'tocWidth']);
    const doc = { title: '', toc: false, ...value };
    check(typeof doc.title === 'string' && doc.title.length <= 500 && encoder.encode(doc.title).length <= 500);
    check(!/[\p{Cc}\p{Zl}\p{Zp}]/u.test(doc.title) && typeof doc.toc === 'boolean');
    pixels(doc, 'width', 680, 1120);
    if (Object.hasOwn(doc, 'width')) check(doc.width % 20 === 0);
    // Keep the preferred width even when a smaller viewport temporarily limits it.
    pixels(doc, 'tocWidth', 164, 360);
    list(doc.sections, 1, 1);
    const owner = doc.sections[0];
    fields(owner, ['id', 'rows']);
    check(owner.id === 'owner');
    list(owner.rows, 1, maxRows);
    const ids = new Set([owner.id]);
    const budget = { nodes: 10000, characters: maxBytes, preserved: new Set() };
    function register(id) {
        check(typeof id === 'string' && /^[a-z0-9][a-z0-9_-]{0,95}$/i.test(id) && !ids.has(id));
        ids.add(id);
    }
    for (const row of owner.rows) {
        fields(row, ['id', 'items', 'widths'], ['gapBefore']);
        register(row.id);
        pixels(row, 'gapBefore', 16, 128);
        list(row.items, 1, maxColumns);
        list(row.widths, row.items.length, row.items.length);
        check(row.widths.every(width => Number.isFinite(width) && width >= 18 && width <= 100));
        check(Math.abs(row.widths.reduce((sum, width) => sum + width, 0) - 100) < 1e-8);
        for (const item of row.items) {
            fields(item, ['id', 'type', 'value']);
            register(item.id);
            if (item.type === 'rich') richText(item.value, budget);
            else if (item.type === 'img') photo(item.value);
            else if (item.type === 'video') {
                fields(item.value, ['provider', 'video_id', 'title', 'start_seconds']);
                check(validVideo(item.value));
            } else check(false);
        }
    }
    const json = JSON.stringify(doc);
    check(json.length <= maxBytes && encoder.encode(json).length <= maxBytes);
    return JSON.parse(json);
}
