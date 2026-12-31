// Progressive enhancement of the optional two-column projection of sectionDocumentLibrary01.
// Every year remains readable as a native disclosure when scripting is unavailable.
const dispose = new WeakMap();
const selector = '.documentLibrary[data-pager]';
const base = '.sectionDocumentLibrary01-';

function enhance(root) {
  const labels = JSON.parse(root.dataset.pager);
  const controller = new AbortController();
  const options = {signal: controller.signal};
  const restore = [];
  const create = (tag, className) => {
    const node = document.createElement(tag);
    node.className = 'documentLibrary-' + className;
    return node;
  };
  const button = (key, text) => {
    const node = create('button', key);
    node.type = 'button';
    node.textContent = text;
    return node;
  };
  const hide = (node, hidden) => {
    if (hidden && !node.hidden) node.dispatchEvent(new CustomEvent('documentlibrary:hide', {bubbles: true}));
    node.hidden = hidden;
  };
  function paginate(container, withMonths) {
    const periods = Array.from(container.querySelectorAll(base + 'period'));
    const entries = Array.from(container.querySelectorAll(base + 'entry'));
    const items = Array.from(container.querySelectorAll(base + 'entry > ul > li'));
    const size = root.classList.contains('documentLibrary--personal') ? 8 : 5;
    if (items.length <= size) return;
    const bar = create('div', 'pager');
    const months = new Map(periods.map(node => [node, node.querySelector(':scope > :is(h3,h4,h5,h6)')?.textContent]));
    const group = node => months.get(node.closest(base + 'period'));
    const filter = create('select', 'filter');
    filter.setAttribute('aria-label', labels.month);
    filter.add(new Option(labels.all, ''));
    if (withMonths) {
      for (const month of new Set(months.values())) if (month) filter.add(new Option(month, month));
      if (filter.length > 2) bar.append(filter);
    }
    const previous = button('previous', labels.previous);
    const next = button('next', labels.next);
    const counter = create('span', 'count');
    counter.setAttribute('role', 'status');
    bar.append(previous, counter, next);
    periods[0].parentNode.before(bar);
    let offset = 0;
    function page(start) {
      const filtered = filter.value ? items.filter(li => group(li) === filter.value) : items;
      offset = start;
      const end = Math.min(start + size, filtered.length);
      const visible = new Set(filtered.slice(start, end));
      for (const li of items) hide(li, !visible.has(li));
      for (const entry of entries) entry.hidden = !entry.querySelector('li:not([hidden])');
      for (const period of periods) period.hidden = !period.querySelector(base + 'entry:not([hidden])');
      counter.textContent = (start + 1) + '–' + end + ' / ' + filtered.length;
      previous.disabled = !start;
      next.disabled = end >= filtered.length;
      const focused = document.activeElement;
      if (focused === previous && previous.disabled) next.focus();
      if (focused === next && next.disabled) previous.focus();
    }
    page(0);
    previous.addEventListener('click', () => page(offset - size), options);
    next.addEventListener('click', () => page(offset + size), options);
    filter.addEventListener('change', () => page(0), options);
    restore.push(() => {
      bar.remove();
      for (const node of [...periods, ...entries, ...items]) node.hidden = false;
    });
  }

  for (const fixed of root.querySelectorAll('.documentLibrary-fixed details')) paginate(fixed, false);
  const archive = root.querySelector('.documentLibrary-archive');
  if (archive) {
    const groups = Array.from(archive.querySelectorAll(base + 'group'));
    const tabs = create('div', 'tabs');
    tabs.setAttribute('role', 'tablist');
    const heading = archive.querySelector('section > :is(h2,h3,h4,h5,h6)');
    tabs.setAttribute('aria-labelledby', heading.id);
    heading.after(tabs);
    const initial = Math.max(0, groups.findIndex(group => group.querySelector('details').open));
    const select = (index, focus) => {
      groups.forEach((group, i) => {
        const tab = tabs.children[i];
        tab.setAttribute('aria-selected', String(i === index));
        tab.tabIndex = i === index ? 0 : -1;
        hide(group, i !== index);
      });
      if (focus) tabs.children[index].focus();
    };
    groups.forEach((group, i) => {
      const detail = group.querySelector('details');
      const opened = detail.open;
      const summary = detail.querySelector('summary');
      const tab = button('year', summary.textContent.trim());
      tab.id = root.id + '-tab-' + i;
      group.id = root.id + '-year-' + i;
      tab.setAttribute('role', 'tab');
      tab.setAttribute('aria-controls', group.id);
      group.setAttribute('role', 'tabpanel');
      group.setAttribute('aria-labelledby', tab.id);
      group.tabIndex = 0;
      detail.open = true;
      summary.hidden = true;
      tabs.append(tab);
      paginate(detail, true);
      tab.addEventListener('click', () => select(i, true), options);
      tab.addEventListener('keydown', event => {
        const index = {ArrowRight:i + 1, ArrowLeft:i - 1, Home:0, End:groups.length - 1}[event.key];
        if (!Number.isInteger(index)) return;
        event.preventDefault();
        select((index + groups.length) % groups.length, true);
      }, options);
      restore.push(() => {
        detail.open = opened;
        summary.hidden = group.hidden = false;
        for (const key of ['role', 'aria-labelledby', 'id', 'tabindex']) group.removeAttribute(key);
      });
    });
    select(initial, false);
    restore.push(() => tabs.remove());
  }
  dispose.set(root, () => {
    controller.abort();
    restore.forEach(fn => fn());
    dispose.delete(root);
  });
}

export default function initSectionDocumentLibrary01(scope = document) {
  const nodes = Array.from(scope.querySelectorAll(selector));
  for (const node of nodes) {
    if (!dispose.has(node)) enhance(node);
  }
  return () => nodes.forEach(node => dispose.get(node)?.());
}
