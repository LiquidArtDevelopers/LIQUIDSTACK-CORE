const stateKey = Symbol.for('liquidstack.languageStructure.inactive');
const inactiveState = globalThis[stateKey] ??= new WeakMap();
const instanceClass = /^[A-Za-z][A-Za-z0-9]*_\d{2}_classVar$/;
const resourceClass = /^(?:section|article|module|art|hero|footer|nav)(?:[A-Z][A-Za-z0-9]*)?\d{2}$/;
const runtimeClone = '[data-blog-slider01-clone], [data-commerce-slider01-clone]';

const isRuntimeWrapper = element => [...element.classList].some(name => name.startsWith('pin-spacer'));
const stableClasses = element => [...element.classList]
  .filter(name => !/^(?:is-|js-|gsap-)/.test(name))
  .sort().join('.');

function resourceKey(element) {
  const instances = [...element.classList].filter(name => instanceClass.test(name));
  if (instances.length) return 'instance:' + instances.sort().join('.');
  const base = [...element.classList].find(name => resourceClass.test(name));
  if (!base) return null;
  // Editorial sections expose an instance ID instead of a classVar token.
  if (element.id) return 'resource:' + base + '#' + element.id;
  const ownBinding = element.getAttribute('data-lang');
  if (ownBinding) return 'binding:' + base + ':' + ownBinding;
  const binding = [...element.querySelectorAll('[data-lang]')].find(child =>
    child.getAttribute('data-lang')?.startsWith(base + '_'));
  const match = binding?.getAttribute('data-lang')?.match(/^(.+?_\d{2})_/);
  return match ? 'binding:' + base + ':' + match[1] : null;
}

function wrapperSignature(element) {
  return element.tagName + '#' + element.id + '.' + stableClasses(element);
}

function wrapperPath(element, owner) {
  const path = [];
  for (let parent = element.parentElement; parent && parent !== owner; parent = parent.parentElement) {
    if (!isRuntimeWrapper(parent)) path.unshift(wrapperSignature(parent));
  }
  return path.join('/');
}

function resourceTree(main) {
  const root = {element: main, children: []};
  const resources = new WeakMap([[main, root]]);
  for (const element of main.querySelectorAll('*')) {
    if (element.closest(runtimeClone)) continue;
    const key = resourceKey(element);
    if (!key) continue;
    let parent = element.parentElement;
    while (parent && !resources.has(parent)) parent = parent.parentElement;
    const owner = resources.get(parent) ?? root;
    const resource = {
      element, children: [],
      key: key + '|within:' + wrapperPath(element, owner.element),
    };
    owner.children.push(resource);
    resources.set(element, resource);
  }
  return root;
}

function deactivate(element) {
  if (!inactiveState.has(element)) {
    inactiveState.set(element, {hidden: element.getAttribute('hidden')});
  }
  element.setAttribute('data-language-inactive', 'true');
  element.hidden = true;
}

function restore(element) {
  const previous = inactiveState.get(element);
  if (!previous) return;
  if (previous.hidden === null) element.removeAttribute('hidden');
  else element.setAttribute('hidden', previous.hidden);
  element.removeAttribute('data-language-inactive');
  inactiveState.delete(element);
}

function shallowBlueprint(element, documentRef) {
  const clone = documentRef.importNode(element, false);
  for (const attribute of [...clone.attributes]) {
    if (/^on/i.test(attribute.name)) clone.removeAttribute(attribute.name);
  }
  return clone;
}

function cloneBlueprint(element, documentRef) {
  const clone = documentRef.importNode(element, true);
  // A target document is an inert SSR blueprint, never an executable page.
  clone.querySelectorAll('script').forEach(script => script.remove());
  for (const child of [clone, ...clone.querySelectorAll('*')]) {
    for (const attribute of [...child.attributes]) {
      if (/^on/i.test(attribute.name)) child.removeAttribute(attribute.name);
    }
  }
  return clone;
}

function childWithin(parent, element) {
  let current = element;
  while (current && current.parentElement !== parent) current = current.parentElement;
  return current;
}

/**
 * Reconcile optional native resources against the equivalent page's inert SSR.
 * Existing resources are retained, including form state, listeners and GSAP.
 * Only newly inserted roots are returned for scoped native initialization.
 */
export function reconcileLanguageStructure(documentRef, targetDocument) {
  const currentMain = documentRef?.querySelector('main');
  const targetMain = targetDocument?.querySelector('main');
  const addedRoots = [];
  if (!currentMain || !targetMain) return {addedRoots};
  const currentTree = resourceTree(currentMain);
  const targetTree = resourceTree(targetMain);
  const mapped = new WeakMap([[targetMain, currentMain]]);

  const existingSibling = (target, parent) => {
    const known = mapped.get(target);
    if (known) return childWithin(parent, known);
    const signature = wrapperSignature(target);
    const peers = [...target.parentElement.children].filter(child => wrapperSignature(child) === signature);
    const ordinal = peers.indexOf(target);
    return [...parent.children].filter(child => wrapperSignature(child) === signature)[ordinal] ?? null;
  };

  const place = (element, target, parent) => {
    for (let sibling = target.nextElementSibling; sibling; sibling = sibling.nextElementSibling) {
      const before = existingSibling(sibling, parent);
      if (before) { parent.insertBefore(element, before); return; }
    }
    for (let sibling = target.previousElementSibling; sibling; sibling = sibling.previousElementSibling) {
      const after = existingSibling(sibling, parent);
      if (after) { parent.insertBefore(element, after.nextSibling); return; }
    }
    parent.appendChild(element);
  };

  const destinationParent = (target, targetOwner, currentOwner) => {
    const path = [];
    for (let parent = target.parentElement; parent && parent !== targetOwner; parent = parent.parentElement) {
      path.unshift(parent);
    }
    let currentParent = currentOwner;
    for (const targetWrapper of path) {
      const known = mapped.get(targetWrapper);
      let wrapper = known ?? existingSibling(targetWrapper, currentParent);
      if (!wrapper) {
        wrapper = shallowBlueprint(targetWrapper, documentRef);
        place(wrapper, targetWrapper, currentParent);
      }
      mapped.set(targetWrapper, wrapper);
      currentParent = wrapper;
    }
    return currentParent;
  };

  const reconcile = (currentOwner, targetOwner) => {
    const available = new Map();
    for (const child of currentOwner.children) {
      if (!available.has(child.key)) available.set(child.key, []);
      available.get(child.key).push(child);
    }
    const pairs = targetOwner.children.map(target => {
      const current = available.get(target.key)?.shift() ?? null;
      if (current) mapped.set(target.element, current.element);
      return {target, current};
    });
    for (const remaining of available.values()) for (const child of remaining) deactivate(child.element);
    for (const {target, current} of pairs) {
      if (current) {
        if (current.element.hasAttribute('data-language-ssr-region')
          && target.element.hasAttribute('data-language-ssr-region')) {
          // Explicit dynamic composers own a complete server-rendered subtree.
          // Their page entry tears down only its widgets before this replacement.
          const clone = cloneBlueprint(target.element, documentRef);
          current.element.replaceWith(clone);
          mapped.set(target.element, clone);
          addedRoots.push(clone);
          continue;
        }
        restore(current.element);
        reconcile(current, target);
      } else {
        const clone = cloneBlueprint(target.element, documentRef);
        const parent = destinationParent(target.element, targetOwner.element, currentOwner.element);
        place(clone, target.element, parent);
        mapped.set(target.element, clone);
        addedRoots.push(clone);
      }
    }
  };
  reconcile(currentTree, targetTree);
  // A public page's semantic hero is a header before main. Explicit SSR heroes
  // own their full subtree and metadata just like dynamic composers inside main.
  // Keep navigation/footer and unmarked headers untouched; the caller already
  // ran native cleanup and initializes addedRoots after this reconciliation.
  for (const current of documentRef.querySelectorAll('header[id][data-language-ssr-region]')) {
    if (currentMain.contains(current) || current.parentElement?.closest('[data-language-ssr-region]')) continue;
    const target = targetDocument.getElementById(current.id);
    if (!target?.matches('header[data-language-ssr-region]') || targetMain.contains(target)
      || target.parentElement?.closest('[data-language-ssr-region]')
      || !resourceKey(current) || resourceKey(current) !== resourceKey(target)) continue;
    const clone = cloneBlueprint(target, documentRef);
    current.replaceWith(clone);
    addedRoots.push(clone);
  }
  return {addedRoots};
}
