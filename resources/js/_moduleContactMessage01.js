const cleanupKey = Symbol.for('liquidstack.moduleContactMessage01');
const selector = '.moduleContactMessage01[data-contact-preview], .moduleContactMessage01[data-contact-async]';
const statuses = new Map([
  [200, 'sent'], [409, 'expired'], [422, 'invalid'], [429, 'limited'],
  [502, 'uncertain'], [503, 'unavailable'],
]);

function bindForm(form) {
  const preview = form.hasAttribute('data-contact-preview');
  const button = form.querySelector('button[type="submit"]');
  const token = preview ? null : form.elements.namedItem('csrf');
  const messages = new Map([...form.querySelectorAll('[data-contact-status]')]
    .map(node => [node.dataset.contactStatus, node]));
  const fields = new Map([...form.querySelectorAll('[data-contact-error]')]
    .map(node => [node.dataset.contactError, node]));
  if (!button || !messages.has('sent') || !messages.has('invalid')) return;
  if (!preview && (!token || !messages.has('uncertain') || !window.fetch || !window.AbortController)) return;

  let pending;
  const setStatus = name => {
    for (const [key, node] of messages) node.hidden = key !== name;
  };
  const setError = (name, invalid) => {
    const node = fields.get(name);
    const field = form.elements.namedItem(name);
    node.hidden = !invalid;
    if (invalid) {
      field.setAttribute('aria-invalid', 'true');
      field.setAttribute('aria-describedby', node.id);
    } else {
      field.removeAttribute('aria-invalid');
      field.removeAttribute('aria-describedby');
    }
  };
  const setBusy = busy => {
    button.disabled = busy;
    button.setAttribute('aria-busy', String(busy));
    for (const name of fields.keys()) {
      const field = form.elements.namedItem(name);
      if (field.type === 'checkbox') field.disabled = busy;
      else field.readOnly = busy;
    }
  };
  const onInput = event => {
    if (pending) return;
    if (fields.has(event.target.name)) setError(event.target.name, false);
    if (![...fields.values()].some(node => !node.hidden)) setStatus(null);
  };
  const onInvalid = event => {
    if (pending || !fields.has(event.target.name)) return;
    setError(event.target.name, true);
    setStatus('invalid');
  };

  const submit = async event => {
    event.preventDefault();
    if (pending) return;
    for (const name of fields.keys()) setError(name, false);
    if (preview) {
      form.reset();
      setStatus('sent');
      messages.get('sent').focus();
      return;
    }
    const body = new URLSearchParams(new FormData(form));
    setBusy(true);
    setStatus('sending');
    const request = new AbortController();
    pending = request;
    const timeout = setTimeout(() => request.abort(), 25000);
    let status = 'uncertain';
    let firstInvalid;
    try {
      const response = await fetch(form.action, {
        method: 'POST', credentials: 'same-origin', mode: 'same-origin', redirect: 'error',
        headers: { Accept: 'application/json' }, body, signal: request.signal,
      });
      const result = await response.json();
      if (pending !== request) return;
      if (response.status === 400 && result.status === 'bad_request') {
        status = 'unavailable';
      } else if (statuses.has(response.status) && statuses.get(response.status) === result.status
          && typeof result.csrf === 'string' && result.csrf && Array.isArray(result.errors)
          && result.errors.every(name => fields.has(name))
          && (result.errors.length > 0) === (result.status === 'invalid')) {
        token.value = result.csrf;
        status = result.status;
        if (status === 'sent') {
          // Un POST nativo rechazado pudo dejar valores iniciales en el HTML.
          for (const name of fields.keys()) {
            const field = form.elements.namedItem(name);
            if (field.type === 'checkbox') {
              field.checked = false;
              field.defaultChecked = false;
            } else {
              field.value = '';
              field.defaultValue = '';
            }
          }
        } else {
          for (const name of result.errors) {
            setError(name, true);
            firstInvalid ??= form.elements.namedItem(name);
          }
        }
      }
    } catch {
      // Si se perdió la respuesta, conservar el texto y no repetir el envío.
    } finally {
      clearTimeout(timeout);
      if (pending === request) {
        pending = null;
        setBusy(false);
        setStatus(status);
        (firstInvalid ?? messages.get(status))?.focus();
      }
    }
  };
  form.addEventListener('submit', submit);
  form.addEventListener('input', onInput);
  form.addEventListener('invalid', onInvalid, { capture: true });
  return () => {
    form.removeEventListener('submit', submit);
    form.removeEventListener('input', onInput);
    form.removeEventListener('invalid', onInvalid, { capture: true });
    if (pending) {
      pending.abort();
      pending = null;
      setBusy(false);
      setStatus('uncertain');
    }
  };
}

export default function initModuleContactMessage01(scope = document) {
  const cleanups = [];
  const forms = scope.matches?.(selector) ? [scope] : scope.querySelectorAll(selector);
  for (const form of forms) {
    form[cleanupKey]?.();
    const unbind = bindForm(form);
    if (!unbind) continue;
    const cleanup = () => {
      unbind();
      if (form[cleanupKey] === cleanup) delete form[cleanupKey];
    };
    form[cleanupKey] = cleanup;
    cleanups.push(cleanup);
  }
  const dispose = () => cleanups.forEach(cleanup => cleanup());
  return dispose;
}
