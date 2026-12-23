// Progressive enhancement only: every form remains a normal SSR POST without this module.
// Document delegation also covers native language-region replacements without rebinding forms.
const pending = new WeakSet();
const feedbackFor = (form) => {
  let feedback = form.querySelector('[data-accounts-feedback]');
  if (!feedback) {
    feedback = document.createElement('p');
    feedback.dataset.accountsFeedback = '';
    feedback.tabIndex = -1;
    feedback.setAttribute('role', 'status');
    form.append(feedback);
  }
  return feedback;
};

const showFeedback = (form, text, error = true) => {
  const feedback = feedbackFor(form);
  feedback.setAttribute('role', error ? 'alert' : 'status');
  feedback.textContent = text;
  feedback.focus({ preventScroll: false });
};

if (!window.__liquidAccountsFormsInstalled) {
  window.__liquidAccountsFormsInstalled = true;
  document.addEventListener('submit', async (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.matches('[data-accounts-form]') || event.defaultPrevented || typeof window.fetch !== 'function') return;
    if (!form.checkValidity()) return;
    event.preventDefault();
    if (pending.has(form)) return;
    const action = new URL(form.action, window.location.href);
    if (action.origin !== window.location.origin || form.method.toLowerCase() !== 'post') return;
    pending.add(form);
    const buttons = Array.from(form.querySelectorAll('[type="submit"]'));
    const disabledBefore = buttons.map((button) => button.disabled);
    buttons.forEach((button) => { button.disabled = true; });
    form.setAttribute('aria-busy', 'true');
    const controller = new AbortController();
    // Project providers impose their own shorter connect/read deadlines. Never auto-retry a POST.
    const timer = window.setTimeout(() => controller.abort(), 45000);
    const message = form.dataset.accountsNetworkError || 'No se ha podido completar la solicitud. Inténtalo más tarde.';
    try {
      const body = new URLSearchParams();
      for (const [name, value] of new FormData(form)) {
        if (typeof value !== 'string') throw new Error('Invalid form');
        body.append(name, value);
      }
      const response = await fetch(action.href, {
        method: 'POST', body, credentials: 'same-origin', cache: 'no-store',
        headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
        redirect: 'error', signal: controller.signal,
      });
      if (!response.headers.get('content-type')?.includes('application/json')) throw new Error('Unexpected response');
      const result = await response.json();
      if (result.ok === true && typeof result.redirect_url === 'string') {
        const next = new URL(result.redirect_url, window.location.href);
        if (next.origin !== window.location.origin || !result.redirect_url.startsWith('/') || result.redirect_url.startsWith('//')) throw new Error('Invalid redirect');
        window.location.assign(next.href);
        return;
      }
      if (typeof result.csrf_token === 'string' && /^[a-f0-9]{64}$/.test(result.csrf_token)) {
        const csrf = form.elements.namedItem('csrf');
        if (csrf instanceof HTMLInputElement) csrf.value = result.csrf_token;
      }
      // Keep all existing inputs, password values, toggles and focusable controls on failure.
      showFeedback(form, typeof result.message === 'string' && result.message.length <= 1200 ? result.message : message);
    } catch {
      showFeedback(form, message);
    } finally {
      window.clearTimeout(timer);
      pending.delete(form);
      form.removeAttribute('aria-busy');
      buttons.forEach((button, index) => { button.disabled = disabledBefore[index]; });
      const newPassword = form.querySelector('[data-auth02-new-password]');
      if (newPassword instanceof HTMLInputElement) newPassword.dispatchEvent(new Event('input', { bubbles: true }));
    }
  });
}
