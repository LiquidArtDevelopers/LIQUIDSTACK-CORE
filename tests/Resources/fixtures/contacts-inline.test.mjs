import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {test} from 'node:test';
const source = await readFile(new URL('../../../resources/js/_moduleContacts01.js', import.meta.url), 'utf8');
const {default: init, deriveContactHref} = await import('data:text/javascript;base64,' + Buffer.from(source).toString('base64'));

class Target extends EventTarget {
  listeners = new Map();
  addEventListener(type, handler) { super.addEventListener(type, handler); if (!this.listeners.has(type)) this.listeners.set(type, new Set()); this.listeners.get(type).add(handler); }
  removeEventListener(type, handler) { super.removeEventListener(type, handler); this.listeners.get(type)?.delete(handler); }
  count() { return [...this.listeners.values()].reduce((n, values) => n + values.size, 0); }
}
const event = (type, detail) => Object.assign(new Event(type), {detail});
function fixture(documentRef = new Target()) {
  documentRef.defaultView ??= new Target();
  const phone = {textContent: '+34 000 000 000', href: 'tel:111111', setAttribute(name,value) {this[name]=value;}, removeAttribute(name) {delete this[name];}};
  const email = {...phone,textContent:'club@example.test',href:'mailto:old@example.test'};
  const root = {ownerDocument:documentRef,isConnected:true,matches:selector=>selector==='.moduleContacts01',contains:element=>element===phone||element===email,querySelectorAll:selector=>selector==='[data-contact-phone]'?[phone]:selector==='[data-contact-email]'?[email]:[]};
  return {root,phone,email,documentRef,view:documentRef.defaultView};
}

test('telephone derivatives accept formatting and reject invalid/non-phone copy', () => {
  assert.equal(deriveContactHref('phone','+34 000 000 000'),'tel:+34000000000');
  assert.equal(deriveContactHref('phone','000.000.000'),'tel:000000000');
  for(const value of['111','++34000000000','+34 000 ext. 2','javascript:alert(1)','1234567890123456','<b>000000000</b>'])assert.equal(deriveContactHref('phone',value),'');
});
test('email derivative accepts standard addresses and refuses header injection or markup', () => {
  assert.equal(deriveContactHref('email',' info+curso@example.test '),'mailto:info+curso@example.test');
  for(const value of['bad','a@b','x@example.test%0aBcc:another@example.test','x@example.test\r\nBcc:y@example.test','<a>@example.test'])assert.equal(deriveContactHref('email',value),'');
});
test('unknown derivative kinds fail closed',()=>assert.equal(deriveContactHref('href','https://example.test/'),''));
test('inline save updates both derived hrefs from their current copy',()=>{
  const f=fixture(),cleanup=init(f.root);
  f.documentRef.dispatchEvent(event('liquidstack:inlineupdated',{elements:[f.phone]}));
  assert.equal(f.phone.href,'tel:+34000000000');assert.equal(f.email.href,'mailto:club@example.test');
  f.phone.textContent='invalid';f.documentRef.dispatchEvent(event('liquidstack:inlineupdated',{elements:[f.phone]}));assert.equal(f.phone.href,undefined);
  cleanup();assert.equal(f.documentRef.count(),0);assert.equal(f.view.count(),0);
});
test('an unrelated resource update does not mutate contact links',()=>{
  const f=fixture(),cleanup=init(f.root);f.documentRef.dispatchEvent(event('liquidstack:inlineupdated',{elements:[{}]}));assert.equal(f.phone.href,'tel:111111');cleanup();
});
test('reactive locale change updates links and reinitialization leaves one pair of listeners',()=>{
  const f=fixture(),first=init(f.root),second=init(f.root);assert.equal(f.documentRef.count(),1);assert.equal(f.view.count(),1);
  f.phone.textContent='222222222';f.email.textContent='other@example.test';f.view.dispatchEvent(new Event('app:languagechange'));
  assert.equal(f.phone.href,'tel:222222222');assert.equal(f.email.href,'mailto:other@example.test');first();assert.equal(f.documentRef.count(),1);second();assert.equal(f.documentRef.count(),0);assert.equal(f.view.count(),0);
});
test('a removed reactive region disposes its own listeners on the next event',()=>{
  const f=fixture();init(f.root);f.root.isConnected=false;f.view.dispatchEvent(new Event('app:languagechange'));assert.equal(f.documentRef.count(),0);assert.equal(f.view.count(),0);assert.equal(f.phone.href,'tel:111111');
});
