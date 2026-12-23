'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.resolve(__dirname, '../../../modules/webadmin/published/assets/webadmin-calendar.js'), 'utf8');

function workspace() {
    class Node {
        constructor(tag, parent = null) { this.tagName = tag; this.parentElement = parent; this.open = false; this.attributes = {}; }
        setAttribute(name, value) { this.attributes[name] = value; }
        getAttribute(name) { return this.attributes[name] || null; }
    }
    class List extends Array {}
    const sandbox = {window:{addEventListener(){}}, document:{querySelectorAll:()=>[], addEventListener(){}}, AbortController,
        HTMLElement:Node, RadioNodeList:List};
    vm.runInNewContext(source.replace('(function () {', '(function () { globalThis.calendarWorkspaceQa={revealField,markFieldErrors};'), sandbox);
    return {Node, ...sandbox.calendarWorkspaceQa};
}

test('nested language and advanced panels open without replacing the input or typed value', () => {
    const {Node,revealField} = workspace();
    const language = new Node('DETAILS'), advanced = new Node('DETAILS',language), wrapper = new Node('DIV',advanced), input = new Node('INPUT',wrapper);
    input.value = 'proba-eventua';
    revealField(input);
    assert.equal(language.open,true); assert.equal(advanced.open,true); assert.equal(input.value,'proba-eventua');
});

test('async field errors reveal their panel and retain existing accessibility descriptions', () => {
    const {Node,markFieldErrors} = workspace();
    const panel = new Node('DETAILS'), input = new Node('INPUT',panel);
    input.setAttribute('aria-describedby','calendar-help');
    const form = {elements:{namedItem:name=>name==='localizations[eu][slug]' ? input : null}};
    markFieldErrors(form,{'localizations.eu.slug':'invalid'},{id:'calendar-status'});
    assert.equal(panel.open,true); assert.equal(input.attributes['aria-invalid'],'true');
    assert.equal(input.attributes['aria-describedby'],'calendar-help calendar-status');
    markFieldErrors(form,{'localizations.eu.slug':'invalid'},{id:'calendar-status'});
    assert.equal(input.attributes['aria-describedby'],'calendar-help calendar-status');
});
