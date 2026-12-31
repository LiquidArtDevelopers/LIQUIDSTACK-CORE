(() => {
  if (window.__liquidAccountsAdminInstalled) return;
  window.__liquidAccountsAdminInstalled = true;
  const basque = document.documentElement.lang === 'eu';
  // Keep the UTC fallback accessible without JavaScript, or before the shell is ready.
  const localDates = () => {
    if (typeof Intl === 'undefined' || !Intl.DateTimeFormat) return;
    const format = new Intl.DateTimeFormat(basque ? 'eu-ES' : 'es-ES', {
      year: 'numeric', month: '2-digit', day: '2-digit',
      hour: '2-digit', minute: '2-digit', timeZoneName: 'short',
    });
    document.querySelectorAll('.accountsAdmin-activity time[datetime]').forEach((time) => {
      const stamp = Date.parse(time.dateTime);
      if (!Number.isFinite(stamp)) return;
      time.title = time.textContent;
      time.textContent = format.format(stamp);
    });
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', localDates, { once: true });
  else localDates();
  let pending = false;
  const feedback = (form, message, reloadUrl = null) => {
    const region = form.querySelector('[data-accounts-admin-feedback]');
    if (!(region instanceof HTMLElement)) return;
    region.replaceChildren(document.createTextNode(message));
    region.setAttribute('role', 'alert');
    if (typeof reloadUrl === 'string' && reloadUrl.startsWith('/') && !reloadUrl.startsWith('//')) {
      const link = document.createElement('a');
      link.href = reloadUrl;
      link.textContent = basque ? 'Jarraitu aurretik gordetako bertsioa kargatu' : 'Cargar la versión guardada antes de continuar';
      region.append(document.createElement('br'), link);
    }
    region.focus();
  };
  document.addEventListener('submit', async (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.matches('[data-accounts-admin-form]') || event.defaultPrevented || !window.fetch) return;
    if (!form.checkValidity()) return;
    event.preventDefault();
    if (pending) {
      feedback(form, basque
        ? 'Aldaketak gordetzen ari dira. Itxaron amaitu arte jarraitzeko.'
        : 'Hay un guardado en curso. Espera a que termine antes de continuar.');
      return;
    }
    const action = new URL(form.action, location.href);
    if (action.origin !== location.origin || form.method.toLowerCase() !== 'post') return;
    pending = true;
    const buttons = Array.from(document.querySelectorAll('[data-accounts-admin-form] button[type="submit"]'));
    const disabled = buttons.map((button) => button.disabled);
    buttons.forEach((button) => { button.disabled = true; });
    form.setAttribute('aria-busy', 'true');
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 120000);
    try {
      const body = new URLSearchParams();
      for (const [key, value] of new FormData(form)) {
        if (typeof value !== 'string') throw new Error('Invalid form');
        body.append(key, value);
      }
      const response = await fetch(action.href, {
        method: 'POST', body, credentials: 'same-origin', cache: 'no-store', redirect: 'error',
        headers: { Accept: 'application/json', 'X-LiquidStack-Accounts-Admin': 'async', 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
        signal: controller.signal,
      });
      if (!response.headers.get('content-type')?.includes('application/json')) throw new Error('Unexpected response');
      const result = await response.json();
      if (result.ok === true && typeof result.redirect_url === 'string') {
        const target = new URL(result.redirect_url, location.href);
        if (target.origin !== location.origin || !result.redirect_url.startsWith('/') || result.redirect_url.startsWith('//')) throw new Error('Invalid redirect');
        // Never restore a previous recipient when returning from the receipt.
        if (form.querySelector('#accounts-invite')) {
          form.reset();
          form.elements.namedItem('email').value = '';
          const alias = form.elements.namedItem('admin_alias');
          if (alias) alias.value = '';
        }
        if (form.matches('[data-group-save]')) {
          const current = new URL(location.href);
          if (body.get('remove') === '1' && current.searchParams.get('category') === body.get('category')) {
            current.searchParams.delete('category');
            current.searchParams.delete('page');
            location.replace(current.href);
          } else {
            location.reload();
          }
          return;
        }
        location.assign(target.href);
        return;
      }
      if (typeof result.csrf_token === 'string' && /^[A-Za-z0-9_-]{43}$/.test(result.csrf_token)) {
        const input = form.elements.namedItem('csrf');
        if (input instanceof HTMLInputElement) input.value = result.csrf_token;
      }
      if (response.status === 422 && form.matches('[data-group-save]') && body.has('label') && !body.has('remove')) {
        const labels = JSON.parse(form.closest('.accountsAdmin-groups').dataset.labels);
        const normalize = value => value.normalize('NFC').replace(/\p{Zs}+/gu, ' ').trim().toLowerCase();
        const label = normalize(body.get('label'));
        if (Object.entries(labels).some(([key, name]) => key !== body.get('category') && normalize(name) === label)) {
          feedback(form, basque
            ? 'Badago izen hori duen kategoria bat. Aukeratu beste izen bat.'
            : 'Ya existe una categoría con ese nombre. Elige otro.');
          return;
        }
      }
      const fallback = basque ? 'Aldaketak ez dira berretsi.' : 'No se han confirmado los cambios.';
      feedback(form, typeof result.message === 'string' && result.message.length <= 1500 ? result.message : fallback, result.reload_url);
    } catch {
      feedback(form, basque
        ? 'Ezin izan da baieztatu aldaketak gorde direnik. Gorde zure aldaketak eta egiaztatu gordetako bertsioa berriro saiatu aurretik.'
        : 'No se ha podido confirmar el guardado. Conserva tus cambios y comprueba la versión guardada antes de volver a intentar la operación.');
    } finally {
      clearTimeout(timeout);
      pending = false;
      form.removeAttribute('aria-busy');
      buttons.forEach((button, index) => { button.disabled = disabled[index]; });
    }
  });
})();

(() => {
  const panel = document.querySelector('.accountsAdmin-groups');
  if (!panel?.showModal) return;
  const opener = document.querySelector('[data-groups-open]');
  const list = panel.querySelector('[data-group-list]');
  const [group, person] = panel.querySelectorAll('form');
  const people = JSON.parse(panel.dataset.people), labels = JSON.parse(panel.dataset.labels);
  const title = panel.querySelector('h2'), initial = title.textContent;
  const filter = list.querySelector('input'), prev = list.querySelector('[data-prev]'), next = list.querySelector('[data-next]');
  const rows = list.querySelector('.accountsAdmin-groupRows');
  let page = 0, returnTo;
  const show = (part, name) => {
    for (const view of [list, group, person]) view.hidden = view !== part;
    title.textContent = name;
    if (!panel.open) panel.showModal();
    panel.scrollTop = 0;
  };
  const field = (type, name, value) => Object.assign(document.createElement('input'), {type, name, value});
  const option = (parent, name, value, caption, checked) => {
    const label = document.createElement('label');
    label.className = 'accountsAdmin-check';
    label.append(Object.assign(field('checkbox', name, value), {checked}), document.createTextNode(caption));
    parent.append(label);
  };
  const open = (id, account = false) => {
    const form = account ? person : group;
    form.reset();
    const box = form.querySelector('.accountsAdmin-groupItems');
    box.replaceChildren();
    form.querySelector('[data-accounts-admin-feedback]').replaceChildren();
    if (account) {
      const row = people[id];
      form.elements.id.value = id;
      form.elements.revision.value = row.revision;
      form.elements.mail_locale.value = row.locale || '';
      for (const [key,label] of Object.entries(labels)) option(box,'categories[]',key,label,row.selected.includes(key));
      show(form, row.name);
      form.elements.mail_locale.focus();
    } else {
      returnTo = document.activeElement;
      form.elements.category.value = id;
      form.elements.label.value = labels[id] || '';
      form.querySelector('details').hidden = !id;
      form.querySelector('details').open = false;
      for (const [key,row] of Object.entries(people)) {
        box.append(field('hidden','versions[' + key + ']',row.revision));
        option(box,'checked[]',key,row.name,row.selected.includes(id));
      }
      show(form, id ? labels[id] : list.querySelector('[data-create]').textContent);
      form.elements.label.focus();
    }
  };
  const render = () => {
    const pairs = Object.entries(labels).filter(([,label]) => label.toLocaleLowerCase().includes(filter.value.trim().toLocaleLowerCase()));
    const pages = Math.max(1, Math.ceil(pairs.length / 8));
    page = Math.max(0, Math.min(page, pages - 1));
    rows.replaceChildren();
    for (const [key,label] of pairs.slice(page * 8, page * 8 + 8)) {
      const button = Object.assign(document.createElement('button'), {textContent:label, type:'button', className:'webadminAction'});
      button.addEventListener('click', () => open(key));
      rows.append(button);
    }
    prev.disabled = page === 0;
    next.disabled = page + 1 === pages;
    list.querySelector('output').textContent = (page + 1) + ' / ' + pages;
  };
  opener.hidden = false;
  opener.addEventListener('click', () => { render(); show(list,initial); filter.focus(); });
  filter.addEventListener('input', () => { page = 0; render(); });
  prev.addEventListener('click', () => { page--; render(); });
  next.addEventListener('click', () => { page++; render(); });
  list.querySelector('[data-create]').addEventListener('click', () => open(''));
  document.querySelectorAll('[data-group-account]').forEach(link => link.addEventListener('click', event => {
    if (event.ctrlKey || event.metaKey || event.shiftKey) return;
    event.preventDefault();
    open(link.dataset.groupAccount, true);
  }));
  panel.querySelector('[data-group-close]').addEventListener('click', () => panel.close());
  function back() {
    if (group.hidden) return panel.close();
    show(list, initial);
    returnTo?.focus();
  }
  panel.querySelectorAll('[data-group-back]').forEach(button => button.addEventListener('click', back));
  panel.addEventListener('cancel', event => { event.preventDefault(); back(); });
  group.addEventListener('submit', () => {
    group.querySelector('[name=remove]')?.remove();
    if (group.elements.confirm.checked) group.append(field('hidden','remove','1'));
  });
})();
