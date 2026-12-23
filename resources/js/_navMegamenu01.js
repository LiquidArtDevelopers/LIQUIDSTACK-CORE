import gsap from 'gsap';
import ScrollTrigger from 'gsap/ScrollTrigger';
import initNavMegamenuContext from './_navMegamenuContext.mjs';

gsap.registerPlugin(ScrollTrigger);
const cleanupKey = Symbol.for('liquidstack.navMegamenu01.cleanup');

// Keep derived link targets and disclosure names in step with the visible
// text after an inline edit or a reactive change of language.
export function syncMenuBindings(nav) {
  for (const phone of nav.querySelectorAll('[data-menu-phone]')) {
    const dial = phone.textContent.replace(/[^0-9+]/g, '');
    const link = phone.closest('a');
    if (dial) link?.setAttribute('href', 'tel:' + dial);
    else link?.removeAttribute('href');
  }
  for (const link of nav.querySelectorAll('a[data-menu-email]')) {
    // The historical *_link_href field stores an address without its scheme.
    const address = (link.getAttribute('href') || '').replace(/^mailto:/i, '').replace(/[\r\n]/g, '').trim();
    if (address) link.setAttribute('href', 'mailto:' + address);
    else link.removeAttribute('href');
  }
  for (const button of nav.querySelectorAll('[data-menu-disclosure]')) {
    const label = button.parentElement.querySelector('span[data-lang]')?.textContent.trim();
    if (label) button.setAttribute('aria-label', label);
  }
}

export default function initNavMegamenu01() {
  const nav = document.querySelector('nav.navMegamenu01-shell')
    ?? [...document.querySelectorAll('nav')].find(element => element.querySelector('.megamenu'));
  if (!nav) return () => {};
  nav[cleanupKey]?.();
  const hadShellClass = nav.classList.contains('navMegamenu01-shell');
  nav.classList.add('navMegamenu01-shell');
  const toggleLabel = nav.querySelector('#toggleLabel[for]');
  const toggle = toggleLabel?.control;
  const menu = nav.querySelector('.megamenu');
  const bar = nav.firstElementChild;
  const background = document.querySelector('#smooth-wrapper');
  const context = initNavMegamenuContext(nav);
  let contextMenuOpen = false;
  const hasToggle = toggle instanceof HTMLInputElement && toggle.type === 'checkbox' && menu;
  const originals = [];
  const groups = [];
  const remember = (element, name) => {
    if (element) originals.push({element, name, value: element.getAttribute(name)});
  };
  const floating = () => menu && getComputedStyle(menu).getPropertyValue('--navMegamenu01-submenu-floating').trim() === '1';
  const placeSubmenu = state => {
    const {group, panel} = state;
    panel.classList.remove('is-flipped');
    for (const name of ['--submenu-top', '--submenu-left', '--submenu-max-height']) panel.style.removeProperty(name);
    // Deeper levels stay inside their parent panel so a scrollable flyout cannot clip them.
    if (!floating() || group.closest('.submenu') || panel.hidden) return;
    const bounds = menu.getBoundingClientRect();
    const owner = group.getBoundingClientRect();
    const edge = 12;
    const topEdge = Math.max(bounds.top + edge, nav.getBoundingClientRect().bottom + edge);
    const bottomEdge = Math.min(bounds.bottom, innerHeight) - edge;
    panel.style.setProperty('--submenu-max-height', Math.max(80, bottomEdge - topEdge) + 'px');
    let rect = panel.getBoundingClientRect();
    if (rect.right > bounds.right - edge && owner.left - rect.width >= bounds.left + edge) {
      panel.classList.add('is-flipped');
      rect = panel.getBoundingClientRect();
    }
    if (rect.left < bounds.left + edge || rect.right > bounds.right - edge) {
      const left = Math.max(bounds.left + edge, Math.min(rect.left, bounds.right - edge - rect.width));
      panel.classList.remove('is-flipped');
      panel.style.setProperty('--submenu-left', left - owner.left + 'px');
    }
    panel.style.setProperty('--submenu-top', Math.max(topEdge, Math.min(owner.top - 12, bottomEdge - rect.height)) - owner.top + 'px');
  };
  const closeGroups = () => groups.forEach(state => state.update(false));
  const sync = () => {
    if (!hasToggle) return;
    toggleLabel.setAttribute('aria-expanded', String(toggle.checked));
    menu.inert = !toggle.checked;
    if (!toggle.checked) closeGroups();
    if (background && !background.contains(nav)) background.inert = toggle.checked;
    if (toggle.checked && !contextMenuOpen) void context.refresh();
    contextMenuOpen = toggle.checked;
  };
  const setOpen = open => { if (hasToggle) { toggle.checked = open; sync(); } };
  const onToggleKey = event => {
    if (!hasToggle || !['Enter', ' '].includes(event.key)) return;
    event.preventDefault(); setOpen(!toggle.checked);
  };
  // A dialog can be removed by its own cancel handler before the click reaches document.
  const insideDialog = event => event.composedPath?.().some(node =>
    node instanceof Element && node.matches('dialog, [aria-modal="true"]'));
  const onEscape = event => {
    if (!hasToggle || !toggle.checked || event.defaultPrevented || event.key !== 'Escape' || insideDialog(event)) return;
    event.preventDefault(); setOpen(false); toggleLabel.focus();
  };
  const onOutsideClick = event => {
    if (insideDialog(event)) return;
    const target = event.target instanceof Node ? event.target : null;
    if (hasToggle && toggle.checked && target && !nav.contains(target) && target !== toggle) setOpen(false);
  };
  const onPageShow = () => setOpen(false);
  const onNavigate = event => {
    const target = event.target instanceof Element ? event.target : event.target?.parentElement;
    const link = target?.closest('.megamenu a[href]');
    if (!link || !nav.contains(link) || event.defaultPrevented || event.button !== 0
      || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || link.target === '_blank' || link.hasAttribute('download')) return;
    // Keep real parent links and child links as native browser navigation.
    setOpen(false);
  };
  const onBarClick = event => {
    const target = event.target instanceof Element ? event.target : event.target?.parentElement;
    if (!hasToggle || !target || event.defaultPrevented || event.button !== 0
      || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey
      || (target !== nav && !bar?.contains(target))
      || target.closest('a, button, input, select, textarea, label, [contenteditable]')) return;
    setOpen(!toggle.checked);
  };
  remember(nav, 'data-menu-enhanced');
  nav.setAttribute('data-menu-enhanced', '');
  for (const group of nav.querySelectorAll('.megamenu .menu-group')) {
    const button = group.querySelector(':scope > .menu-group-row > [data-menu-disclosure]');
    const parentLink = group.querySelector(':scope > .menu-group-row > a[href]');
    const panel = group.querySelector(':scope > .submenu');
    if (!button || !panel) continue;
    remember(button, 'aria-expanded'); remember(panel, 'hidden'); remember(panel, 'style');
    if (parentLink) {
      remember(parentLink, 'aria-expanded'); remember(parentLink, 'aria-controls');
      parentLink.setAttribute('aria-controls', panel.id);
    }
    remember(group, 'class');
    let pointerWasOpen = false;
    const state = {group, panel, open: false, update: null};
    state.update = open => {
      state.open = open;
      button.setAttribute('aria-expanded', String(open));
      parentLink?.setAttribute('aria-expanded', String(open));
      panel.hidden = !open;
      group.classList.toggle('is-expanded', open);
      if (open) placeSubmenu(state);
      else groups.filter(child => child.group !== group && group.contains(child.group)).forEach(child => child.update(false));
      const ancestor = groups.find(parent => parent.group === group.parentElement?.closest('.menu-group'));
      if (ancestor?.open) placeSubmenu(ancestor);
    };
    const onEnter = event => { if (event.pointerType !== 'touch' && floating()) state.update(true); };
    const onLeave = () => { if (floating() && !group.contains(document.activeElement)) state.update(false); };
    const onFocus = () => { if (floating()) state.update(true); };
    const onBlur = event => { if (!group.contains(event.relatedTarget)) state.update(false); };
    const onPointerDown = () => { pointerWasOpen = state.open; };
    const onClick = event => { state.update(floating() || (event.detail ? !pointerWasOpen : !state.open)); };
    const onArrow = event => {
      if (event.key !== 'ArrowDown' || event.target.closest('.menu-group') !== group) return;
      event.preventDefault(); state.update(true); panel.querySelector('a[href], button')?.focus();
    };
    group.addEventListener('pointerenter', onEnter);
    group.addEventListener('pointerleave', onLeave);
    group.addEventListener('focusin', onFocus);
    group.addEventListener('focusout', onBlur);
    group.addEventListener('keydown', onArrow);
    button.addEventListener('pointerdown', onPointerDown);
    button.addEventListener('click', onClick);
    state.dispose = () => {
      group.removeEventListener('pointerenter', onEnter);
      group.removeEventListener('pointerleave', onLeave);
      group.removeEventListener('focusin', onFocus);
      group.removeEventListener('focusout', onBlur);
      group.removeEventListener('keydown', onArrow);
      button.removeEventListener('pointerdown', onPointerDown);
      button.removeEventListener('click', onClick);
      panel.classList.remove('is-flipped');
    };
    groups.push(state);
    state.update(false);
  }
  const placeOpenSubmenus = () => groups.filter(state => state.open).forEach(placeSubmenu);
  const onCopyChanged = event => {
    if (event.type === 'liquidstack:inlineupdated' && !event.detail?.elements?.some(element => nav.contains(element))) return;
    syncMenuBindings(nav);
    placeOpenSubmenus();
  };
  if (hasToggle) {
    for (const name of ['role', 'tabindex', 'aria-controls', 'aria-expanded']) remember(toggleLabel, name);
    for (const name of ['id', 'inert']) remember(menu, name);
    remember(toggle, 'tabindex');
    if (background && !background.contains(nav)) remember(background, 'inert');
    menu.id ||= toggle.id + '-panel';
    toggle.setAttribute('tabindex', '-1');
    toggleLabel.setAttribute('role', 'button'); toggleLabel.setAttribute('tabindex', '0');
    toggleLabel.setAttribute('aria-controls', menu.id);
    toggleLabel.addEventListener('keydown', onToggleKey);
    toggle.addEventListener('change', sync);
    document.addEventListener('keydown', onEscape);
    sync();
  }
  nav.addEventListener('click', onNavigate);
  nav.addEventListener('click', onBarClick);
  menu?.addEventListener('scroll', placeOpenSubmenus);
  window.addEventListener('resize', placeOpenSubmenus);
  window.addEventListener('app:languagechange', onCopyChanged);
  document.addEventListener('liquidstack:inlineupdated', onCopyChanged);
  document.addEventListener('click', onOutsideClick);
  window.addEventListener('pageshow', onPageShow);
  const scrollTrigger = ScrollTrigger.create({
    start: 'top -1', end: 999999,
    onEnter: () => nav.classList.add('is-scrolled'),
    onLeaveBack: () => nav.classList.remove('is-scrolled'),
  });
  let disposed = false;
  const cleanup = () => {
    if (disposed) return; disposed = true;
    nav.removeEventListener('click', onNavigate);
    nav.removeEventListener('click', onBarClick);
    menu?.removeEventListener('scroll', placeOpenSubmenus);
    window.removeEventListener('resize', placeOpenSubmenus);
    window.removeEventListener('app:languagechange', onCopyChanged);
    document.removeEventListener('liquidstack:inlineupdated', onCopyChanged);
    document.removeEventListener('click', onOutsideClick);
    window.removeEventListener('pageshow', onPageShow);
    toggleLabel?.removeEventListener('keydown', onToggleKey);
    toggle?.removeEventListener('change', sync);
    document.removeEventListener('keydown', onEscape);
    groups.forEach(state => state.dispose());
    context.dispose();
    scrollTrigger.kill();
    originals.forEach(({element, name, value}) => value === null ? element.removeAttribute(name) : element.setAttribute(name, value));
    if (!hadShellClass) nav.classList.remove('navMegamenu01-shell');
    if (nav[cleanupKey] === cleanup) delete nav[cleanupKey];
  };
  nav[cleanupKey] = cleanup;
  return cleanup;
}
