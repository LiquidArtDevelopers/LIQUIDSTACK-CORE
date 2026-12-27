// El POST y la cookie HttpOnly son de Commerce. El 303 lleva a la consulta
// localizada con toda la selección, también lo que queda fuera de los filtros.
const endpoint = '/_liquidstack/commerce/basket/';
const add = '[data-commerce-interest-add]';
const remove = '[data-commerce-interest-remove]';
const row = '[data-commerce-interest-row]';
const list = '[data-commerce-interest-list]';
const empty = '[data-commerce-interest-empty]';
const inquiry = '[data-commerce-inquiry-root]';
const inquiryForm = '[data-commerce-inquiry-form]';
const scope = '[data-commerce-interest-scope]';
const message = '[data-commerce-interest-status]';
const fixture = '[data-commerce-development-fixture]';
const cleanupKey = Symbol.for('liquidstack.commerce.basket');

function basketAction(form) {
  if (form?.method !== 'post' || form.matches(fixture)) return null;
  const action = form.getAttribute('action');
  if (action !== endpoint + 'add' && action !== endpoint + 'remove') return null;
  return action;
}

async function readBasket(response, url, doc) {
  if (!response.ok || response.url !== url.href
    || !response.headers.get('Content-Type')?.toLowerCase().startsWith('text/html')) {
    throw new Error('Unexpected Commerce response');
  }
  const page = new doc.defaultView.DOMParser().parseFromString(await response.text(), 'text/html');
  const root = page.querySelector(inquiry);
  const items = root?.querySelector(list);
  const notice = root?.querySelector(empty);
  if (!items || !notice || page.documentElement.lang !== doc.documentElement.lang
    || root.querySelector(fixture)) throw new Error('Invalid Commerce list');
  const rows = [...items.children];
  const selected = new Set();
  for (const item of rows) {
    const id = item.dataset.itemId;
    const form = item.querySelector('form');
    if (!item.matches(row) || !id || selected.has(id) || basketAction(form) !== endpoint + 'remove'
      || form.elements.namedItem('product')?.value !== id
      || form.elements.namedItem('locale')?.value !== doc.documentElement.lang) throw new Error('Invalid Commerce row');
    selected.add(id);
  }
  if (notice.hidden !== (selected.size > 0)) throw new Error('Inconsistent Commerce list');
  return { selected, rows };
}

function syncControls(doc, cart, badge, selected) {
  const count = String(selected.size);
  badge.textContent = count;
  badge.hidden = selected.size === 0;
  cart.setAttribute('aria-label', `${cart.title} (${count})`);
  for (const root of doc.querySelectorAll(scope)) {
    if (root.querySelector(fixture)) continue;
    root.dataset.commerceSelectedItems = [...selected].join(',');
    for (const node of root.querySelectorAll('[data-commerce-interest-count]')) node.textContent = count;
  }
  for (const button of doc.querySelectorAll(add)) {
    if (!basketAction(button.form)) continue;
    const active = selected.has(button.dataset.itemId);
    button.form.setAttribute('action', endpoint + (active ? 'remove' : 'add'));
    button.setAttribute('aria-pressed', String(active));
    // Stock trae dos textos editables y alterna su visibilidad mediante CSS.
    const next = active ? button.dataset.addedLabel : button.dataset.defaultLabel;
    if (next) {
      const current = button.textContent.trim();
      const label = button.getAttribute('aria-label');
      if (label?.startsWith(current)) button.setAttribute('aria-label', next + label.slice(current.length));
      button.textContent = next;
    }
  }
}

function syncInquiry(doc, rows) {
  const root = doc.querySelector(inquiry);
  const items = root?.querySelector(list);
  const notice = root?.querySelector(empty);
  if (!items || !notice || root.querySelector(fixture)) return;
  const focusIndex = [...items.children].findIndex(item => item.contains(doc.activeElement));
  const hidingForm = !rows.length && root.querySelector(inquiryForm)?.contains(doc.activeElement);
  // Mantener la lista, el formulario de consulta y su operation_id originales.
  items.replaceChildren(...rows);
  notice.hidden = rows.length > 0;
  if (focusIndex >= 0 || hidingForm) {
    if (!rows.length) notice.tabIndex = -1;
    (rows[Math.min(focusIndex, rows.length - 1)]?.querySelector(remove) ?? notice).focus();
  }
}

/**
 * Una selección por documento. El consumidor decide si activa esta mejora.
 * Conservar el formulario POST nativo si faltan el enlace, los textos o las API.
 */
export function initCommerceBasket(doc = globalThis.document, {
  cart = doc?.querySelector('[data-commerce-basket]'),
  badge = cart?.querySelector('[data-commerce-basket-count]'),
  decorateButton,
  decorateAnnouncement,
} = {}) {
  doc?.[cleanupKey]?.();
  const view = doc?.defaultView;
  if (!cart?.href || !badge || !cart.title || !cart.dataset.cartAdded
    || !cart.dataset.cartRemoved || !cart.dataset.cartError || !view?.fetch
    || !view.DOMParser || !view.FormData || !view.AbortController) return () => {};
  let url;
  try {
    url = new URL(cart.href, view.location.href);
  } catch {
    return () => {};
  }
  if (url.origin !== view.location.origin || url.search || url.hash
    || url.username || url.password) return () => {};

  let pending;
  let selected;
  let status;
  const feedback = doc.createElement('p');
  feedback.setAttribute('role', 'status');
  feedback.setAttribute('aria-live', 'polite');
  feedback.setAttribute('aria-atomic', 'true');

  function prepareButtons() {
    if (!decorateButton) return;
    for (const button of doc.querySelectorAll(add)) {
      if (basketAction(button.form)) decorateButton(button);
    }
  }
  prepareButtons();

  function setBusy(busy) {
    for (const button of doc.querySelectorAll(`${add}, ${remove}`)) {
      if (!basketAction(button.form)) continue;
      if (busy) button.setAttribute('aria-disabled', 'true');
      else button.removeAttribute('aria-disabled');
    }
    const send = doc.querySelector(`${inquiryForm}:not(${fixture}) button[type="submit"]`);
    if (busy) send?.setAttribute('aria-disabled', 'true');
    else send?.removeAttribute('aria-disabled');
    if (busy) cart.setAttribute('aria-busy', 'true');
    else cart.removeAttribute('aria-busy');
  }

  async function update(form, action) {
    const controller = new view.AbortController();
    pending = controller;
    const timer = setTimeout(() => controller.abort(), 15000);
    controller.signal.addEventListener('abort', () => clearTimeout(timer), { once: true });
    const options = {
      cache: 'no-store', credentials: 'same-origin', mode: 'same-origin',
      headers: { Accept: 'text/html' }, signal: controller.signal,
    };
    try {
      setBusy(true);
      if (status) status.textContent = '';
      if (form) {
        feedback.textContent = '';
        const panel = form.closest(inquiry)?.querySelector(list);
        if (panel) panel.after(feedback);
        else form.append(feedback);
        status = form.closest(scope)?.querySelector(message) ?? feedback;
        decorateAnnouncement?.(feedback, true);
        // Conservar los campos originales, incluidos los de protección del POST.
        // El formulario nativo mantiene su return_to al catálogo o a la ficha.
        options.method = 'POST';
        options.body = new URLSearchParams(new view.FormData(form));
        options.body.set('return_to', url.pathname);
      }
      const response = await view.fetch(action ?? url.href, options);
      const result = await readBasket(response, url, doc);
      if (pending !== controller) return;
      if (controller.signal.aborted) throw new Error('Commerce update timed out');
      const adding = action === endpoint + 'add';
      if (form && result.selected.has(options.body.get('product')) !== adding) {
        throw new Error('Commerce update unconfirmed');
      }
      selected = result.selected;
      syncControls(doc, cart, badge, selected);
      syncInquiry(doc, result.rows);
      if (form) {
        // CORE puede haber reemplazado los resultados y su región de estado durante el POST.
        if (!status.isConnected) status = doc.querySelector(message) ?? feedback;
        decorateAnnouncement?.(status, true);
        status.textContent = adding ? cart.dataset.cartAdded : cart.dataset.cartRemoved;
      }
    } catch {
      // Si falla la red o la respuesta, no repetir automáticamente el POST.
      if (form && pending === controller) {
        decorateAnnouncement?.(feedback, false);
        if (!feedback.isConnected) (doc.querySelector('[data-commerce-filter-results]') ?? cart.parentElement)?.prepend(feedback);
        feedback.textContent = cart.dataset.cartError;
        status = feedback;
      }
    } finally {
      clearTimeout(timer);
      if (pending === controller) {
        pending = null;
        setBusy(false);
      }
    }
  }

  function onSubmit(event) {
    const form = event.target;
    if (event.defaultPrevented) return;
    if (pending && form.matches(inquiryForm) && !form.matches(fixture)) {
      event.preventDefault();
      return;
    }
    const action = basketAction(form);
    if (!action || !form.querySelector(`${add}, ${remove}`)) return;
    event.preventDefault();
    if (!pending) void update(form, action);
  }
  function onClick(event) {
    const button = event.target.closest?.(`${add}, ${remove}`);
    if ((pending || event.detail > 1) && basketAction(button?.form)) event.preventDefault();
  }
  function onResultsUpdated() {
    prepareButtons();
    if (selected) syncControls(doc, cart, badge, selected);
    if (pending) setBusy(true);
  }
  function onPageShow(event) {
    const restored = event.persisted || view.performance?.getEntriesByType?.('navigation')[0]?.type === 'back_forward';
    if (restored && !pending) void update();
  }
  function cleanup() {
    doc.removeEventListener('submit', onSubmit);
    doc.removeEventListener('click', onClick);
    doc.removeEventListener('liquidstack:commerce-results-updated', onResultsUpdated);
    view.removeEventListener('pageshow', onPageShow);
    if (pending) {
      pending.abort();
      pending = null;
      setBusy(false);
    }
    feedback.remove();
    if (status && status !== feedback) {
      status.textContent = '';
      decorateAnnouncement?.(status, false);
    }
    if (doc[cleanupKey] === cleanup) delete doc[cleanupKey];
  }
  doc.addEventListener('submit', onSubmit);
  doc.addEventListener('click', onClick);
  doc.addEventListener('liquidstack:commerce-results-updated', onResultsUpdated);
  view.addEventListener('pageshow', onPageShow);
  doc[cleanupKey] = cleanup;
  return cleanup;
}
