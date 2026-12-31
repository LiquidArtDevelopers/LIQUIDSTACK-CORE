import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const source = fs.readFileSync(process.argv[2], 'utf8');
let focused;
class Element extends EventTarget {
  children = [];
  attributes = new Map();
  append(...nodes) { nodes.forEach(node => this.appendChild(node)); }
  appendChild(node) { node.parentElement = this; this.children.push(node); }
  remove() {
    const list = this.parentElement.children;
    list.splice(list.indexOf(this), 1);
  }
  setAttribute(name, value) { this.attributes.set(name, value); }
  hasAttribute(name) { return this.attributes.has(name); }
  getAttribute(name) { return this.attributes.get(name); }
  removeAttribute(name) { this.attributes.delete(name); }
  set tabIndex(value) { this.setAttribute('tabindex', value); }
  focus() {
    focused = this;
    this.focusIn = new Event('focusin', { bubbles: true });
    this.dispatchEvent(this.focusIn);
  }
  click() { this.dispatchEvent(new Event('click')); }
  getBoundingClientRect() { return { top: this.top }; }
}
class Dialog extends Element {
  showModal() { this.open = true; }
  close() { this.open = false; this.dispatchEvent(new Event('close')); }
}

const side = new Element();
side.style = { removeProperty() {} };
const contents = new Element();
side.appendChild(contents);
contents.open = true;
const headings = { first: new Element(), second: new Element() };
headings.second.top = 700;
headings.first.tabIndex = 0;
const links = Object.keys(headings).map(id => {
  const link = new Element();
  link.setAttribute('href', '#' + id);
  return link;
});
contents.querySelectorAll = () => links;
contents.closest = () => links[1];
const figure = new Element();
figure.querySelector = selector => selector === 'figcaption'
  ? { textContent: '<Photo>' } : null;
const image = Object.assign(new Element(), {
  alt: 'Photo', src: 'large.jpg', currentSrc: 'small.jpg',
  closest: selector => selector === 'figure' ? figure : null,
});
const linked = { closest: selector => selector === 'figure' ? figure : {} };
const reading = {
  dataset: { blogEnlarge: 'Handitu irudia', blogClose: 'Itxi irudia' },
  closest: () => null,
  contains: target => Object.values(headings).includes(target),
  querySelector: () => contents,
  querySelectorAll: () => [linked, image],
};
const desktop = Object.assign(new EventTarget(), { matches: true });
let frame;
const window = Object.assign(new EventTarget(), {
  HTMLDialogElement: Dialog,
  location: { protocol: 'https:' },
  innerHeight: 800,
  matchMedia: () => desktop,
  getComputedStyle: () => ({ top: '96px' }),
  requestAnimationFrame(callback) { frame = callback; return 1; },
  cancelAnimationFrame() { frame = null; },
});
const document = Object.assign(new EventTarget(), {
  body: new Element(),
  createElement: tag => tag === 'dialog' ? new Dialog() : new Element(),
  createElementNS: () => new Element(),
  getElementById: id => headings[id],
  querySelector: () => null,
  querySelectorAll: selector => selector === '.artBlogArticle01-reading' ? [reading] : [],
});
const init = () => vm.runInNewContext(source, { window, document, AbortController });
init();
frame();
assert.equal(contents.open, true);
assert.equal(links[0].getAttribute('aria-current'), 'location');
headings.second.top = 60;
window.dispatchEvent(new Event('scroll'));
frame();
assert.equal(links[0].hasAttribute('aria-current'), false);
assert.equal(links[1].getAttribute('aria-current'), 'location');
desktop.matches = false;
desktop.dispatchEvent(new Event('change'));
assert.equal(contents.open, true);
contents.open = false;
desktop.dispatchEvent(new Event('change'));
assert.equal(contents.open, false);
contents.open = true;
const click = ctrlKey => Object.assign(new Event('click', { cancelable: true }), { button: 0, ctrlKey });
contents.dispatchEvent(click(true));
assert.equal(contents.open, true);
assert.equal(contents.dispatchEvent(click(false)), true);
assert.equal(contents.open, true);
assert.equal(focused, headings.second);
assert.equal(headings.second.focusIn.cancelBubble, false);
init();
assert.equal(document.body.children.length, 1);
assert.equal(figure.children.length, 1);
const [button] = figure.children;
const [dialog] = document.body.children;
const [close, full, caption] = dialog.children;
assert.equal(button.getAttribute('aria-label'), 'Handitu irudia. Photo');
button.click();
assert.equal(dialog.open, true);
assert.equal(full.src, image.src);
assert.equal(full.alt, image.alt);
assert.equal(caption.textContent, '<Photo>');
assert.equal(close.getAttribute('aria-label'), 'Itxi irudia');
dialog.click();
assert.equal(dialog.open, false);
assert.equal(focused, button);
// A queued close must not interrupt a new keyboard interaction.
button.click();
document.activeElement = headings.second;
headings.second.focus();
dialog.close();
assert.equal(focused, headings.second);
document.activeElement = undefined;
image.click();
assert.equal(dialog.open, true);
window.LiquidStackBlogPublic.destroy();
assert.equal(dialog.open, false);
assert.equal(frame, null);
assert.equal(document.body.children.length, 0);
assert.equal(figure.children.length, 0);
assert.equal(headings.first.getAttribute('tabindex'), 0);
assert.equal(headings.second.hasAttribute('tabindex'), false);
image.click();
assert.equal(dialog.open, false);
window.HTMLDialogElement = undefined;
// While ScrollSmoother is still easing, the rendered content offset differs
// from window.scrollY. Account for that offset and the fixed navigation.
const wrapper = { id: 'smooth-wrapper' };
reading.closest = () => ({
  parentElement: wrapper, getBoundingClientRect: () => ({ top: -400 }),
});
window.getComputedStyle = node => node === wrapper
  ? { position: 'fixed' } : { scrollMarginTop: '96px' };
window.scrollY = 500;
window.history = { pushState(state, title, hash) { window.location.hash = hash; } };
window.scrollTo = options => { window.scrollY = options.top; };
links[1].hash = '#second';
headings.second.top = 1100;
init();
assert.equal(figure.children.length, 0);
assert.equal(contents.dispatchEvent(click(false)), false);
assert.equal(window.location.hash, '#second');
assert.equal(window.scrollY, 1404);
assert.equal(headings.second.focusIn.cancelBubble, true);
headings.second.focus();
assert.equal(headings.second.focusIn.cancelBubble, false);
// A smoother transform must move the sidebar before the next paint, even if
// a native scroll event has queued a frame already. Exercise fractional pixels.
desktop.matches = true;
let mutation;
window.MutationObserver = class {
  constructor(callback) { mutation = callback; }
  observe() {}
  disconnect() { mutation = null; }
};
let shift = '';
side.style = {
  setProperty(prop, value) { assert.equal(prop, '--ls-blog-side-shift'); shift = value; },
  getPropertyValue() { return shift; },
  removeProperty() { shift = ''; }
};
let y = 110;
window.getComputedStyle = node => node === wrapper ? {position:'fixed'} : {top:'84px'};
reading.getBoundingClientRect = () => ({ top: y, height: 880 });
side.getBoundingClientRect = () => ({ top: y + (parseFloat(shift) || 0), height: 280.5 });
init();
for (const top of [104, 70.25, -25.875, -330.5, -660, -450.75, 96]) {
  y = top;
  window.dispatchEvent(new Event('scroll'));
  mutation();
  assert.equal(parseFloat(shift), Math.min(599.5, Math.max(0, 84 - top)));
  assert.equal(frame, null);
}
desktop.matches = false;
desktop.dispatchEvent(new Event('change'));
frame();
assert.equal(shift, '');
window.LiquidStackBlogPublic.destroy();
assert.equal(mutation, null);
process.stdout.write('ok');
