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
        location.assign(target.href);
        return;
      }
      if (typeof result.csrf_token === 'string' && /^[A-Za-z0-9_-]{43}$/.test(result.csrf_token)) {
        const input = form.elements.namedItem('csrf');
        if (input instanceof HTMLInputElement) input.value = result.csrf_token;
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
