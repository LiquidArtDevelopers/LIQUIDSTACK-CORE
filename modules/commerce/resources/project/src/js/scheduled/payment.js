// Only fetch the SDK required by this action. Never share credentials between mounts.
const libraries = new Map();
function provider(name) {
  const management = name === 'StripeConnect';
  const ready = () => management ? typeof window.StripeConnect?.init === 'function' : typeof window.Stripe === 'function';
  if (ready()) return Promise.resolve(window[name]);
  if (!libraries.has(name)) {
    const sdk = new Promise((resolve, reject) => {
      const tag = document.createElement('script');
      const fail = () => {
        clearTimeout(timeout);
        tag.remove();
        reject(new Error('stripe_unavailable'));
      };
      const timeout = setTimeout(fail, 15000);
      tag.src = management ? 'https://connect-js.stripe.com/v1.0/connect.js' : 'https://js.stripe.com/endive/stripe.js';
      tag.async = true;
      tag.referrerPolicy = 'origin';
      tag.onerror = fail;
      tag.onload = () => {
        clearTimeout(timeout);
        if (!ready()) fail();
        else resolve(window[name]);
      };
      document.head.append(tag);
    }).catch(error => {
      libraries.delete(name);
      throw error;
    });
    libraries.set(name, sdk);
  }
  return libraries.get(name);
}

const messages = {
  es: {
    title: 'Pago con tarjeta',
    info: 'Stripe gestiona los datos de tu tarjeta. La plaza queda confirmada cuando recibimos el pago.',
    loading: 'Preparando el pago…',
    paying: 'Espera a que tu banco confirme la operación.',
    pending: 'Estamos comprobando el pago. No vuelvas a pagar.',
    check: 'Comprobar el estado',
    paid: 'Plaza confirmada. Puedes consultar tu inscripción en Mis cursos.',
    expired: 'El plazo de pago ha terminado. Consulta el estado de tu inscripción antes de reservar de nuevo.',
    card: 'Revisa los datos de la tarjeta y vuelve a intentarlo.',
    declined: 'Tu banco ha rechazado el pago. Puedes probar con otra tarjeta.',
    unavailable: 'No se ha podido abrir el pago. Comprueba tu conexión e inténtalo de nuevo.',
    retry: 'Volver a intentar',
    pay: 'Pagar',
  },
  eu: {
    title: 'Txartel bidezko ordainketa',
    info: 'Stripe-k kudeatzen ditu txartelaren datuak. Ordainketa jasotzean baieztatuko dugu zure plaza.',
    loading: 'Ordainketa prestatzen…',
    paying: 'Itxaron bankuak eragiketa baieztatu arte.',
    pending: 'Ordainketa egiaztatzen ari gara. Ez ordaindu berriro.',
    check: 'Egiaztatu egoera',
    paid: 'Plaza baieztatuta. Nire ikastaroak atalean ikus dezakezu izen-ematea.',
    expired: 'Ordaintzeko epea amaitu da. Berriro erreserbatu aurretik, egiaztatu izen-ematearen egoera.',
    card: 'Egiaztatu txartelaren datuak eta saiatu berriro.',
    declined: 'Bankuak ordainketa ukatu du. Beste txartel batekin saia zaitezke.',
    unavailable: 'Ezin izan da ordainketa ireki. Egiaztatu konexioa eta saiatu berriro.',
    retry: 'Saiatu berriro',
    pay: 'Ordaindu',
  },
};

function node(tag, name, text = '') {
  const element = document.createElement(tag);
  element.className = 'scheduledPayment-' + name;
  element.textContent = text;
  return element;
}

function action(text, handler) {
  const button = node('button', 'action', text);
  button.type = 'button';
  button.addEventListener('click', handler);
  return button;
}

/**
 * The parent owns session, live availability and the visible countdown.
 * This module never grants a place based on a client-side Stripe response.
 */
export function renderPayment(el, {api, locale, refresh, hold, config}) {
  const lang = locale === 'eu' ? 'eu' : 'es';
  const simulation = config?.simulation === true;
  const stripeTest = config?.stripeTest === true;
  const cart = simulation && config.publicPractice && Array.isArray(config.cartIds) && config.cartIds.length > 0;
  const msg = stripeTest ? {...messages[lang],
    title: lang === 'eu' ? 'Probako ordainketa · Stripe' : 'Pago de prueba · Stripe',
    info: lang === 'eu' ? 'Erabili Stripe-ren probako txartela soilik. Ez sartu benetako daturik.' : 'Usa solo una tarjeta de prueba de Stripe. No introduzcas datos reales.',
    pay: lang === 'eu' ? 'Probako ordainketa egin' : 'Probar pago',
    paying: lang === 'eu' ? 'Stripe-ren baieztapenaren zain…' : 'Esperando la confirmación de Stripe…',
    declined: lang === 'eu' ? 'Probako ordainketa ukatu da. Saiatu berriro.' : 'Pago de prueba rechazado. Puedes reintentarlo.',
    paid: lang === 'eu' ? 'Probako izen-ematea baieztatuta.' : 'Inscripción de prueba confirmada.',
  } : simulation ? {...messages[lang],
    title: lang === 'eu' ? 'Ordainketa simulatua' : 'Pago simulado',
    declined: lang === 'eu' ? 'Probako ordainketa ukatu da. Saiatu berriro.' : 'Pago de prueba rechazado. Puedes reintentarlo.',
    paying: lang === 'eu' ? 'Simulazioa prozesatzen…' : 'Procesando la simulación…',
    pay: lang === 'eu' ? 'Ordainketa onartu' : 'Simular pago aprobado',
    info: lang === 'eu' ? 'Ez zaizu ezer kobratuko.' : 'No se hará ningún cobro.',
  } : messages[lang];
  const amount = new Intl.NumberFormat(lang + '-ES', {style: 'currency', currency: 'EUR'}).format(hold.amount / 100);
  const title = node('div', 'header');
  title.append(node('strong', 'title', msg.title), node('strong', 'amount', amount));
  const card = node('div', 'card');
  // Stripe does not currently list Basque as an Elements locale.
  card.lang = 'es';
  const submit = node('button', 'action', cart ? msg.pay : msg.pay + ' · ' + amount);
  if (simulation) submit.classList.add('is-approve');
  submit.type = 'submit';
  submit.disabled = true;
  const message = node('p', 'status', msg.loading);
  message.setAttribute('role', 'status');
  const retry = action(msg.retry, () => { void start(); });
  const check = action(msg.check, () => { void reconcile(); });
  const form = document.createElement('form');
  form.className = 'scheduledPayment';
  form.setAttribute('aria-label', msg.title);
  form.append(title, node('p', 'info', msg.info), ...(simulation ? [message, submit, card] : [card, message, submit]), retry, check);
  el.replaceChildren(form);

  let stripe, elements, element, setupTimer;
  let disposed = false, settled = false, processing = false, generation = 0;
  let verifying = hold.status === 'capturing';
  const seconds = Number(config?.remaining ?? (Number(hold.expires_at) - Date.now() / 1000));
  const deadline = Date.now() + Math.max(0, seconds) * 1000;
  const expired = () => !Number.isFinite(deadline) || Date.now() >= deadline;

  function destroyCard() {
    generation++;
    clearTimeout(setupTimer);
    element?.destroy();
    element = elements = stripe = undefined;
    card.replaceChildren();
    card.hidden = true;
    submit.disabled = submit.hidden = true;
  }

  function show(text, error = false) {
    message.textContent = text;
    message.classList.toggle('is-error', error);
  }

  function finish() {
    if (disposed || settled) return;
    destroyCard();
    retry.hidden = true;
    check.hidden = false;
    show(verifying || processing ? msg.pending : msg.expired);
  }

  async function reconcile() {
    if (disposed || settled || check.disabled) return;
    verifying = true;
    finish();
    check.disabled = true;
    try {
      if (cart) {
        await refresh();
        if (!disposed && !expired()) {
          verifying = false;
          await start();
        }
        return;
      }
      const {status} = await api('check', {id: hold.id});
      if (disposed) return;
      if (status === 'paid') {
        settled = true;
        show(msg.paid);
        check.hidden = true;
        await refresh();
      } else if (['expired', 'cancelled', 'withdrawn', 'late_refund', 'refunding', 'refunded'].includes(status)) {
        await refresh();
      }
    } catch {
      if (!disposed && !settled) show(msg.pending);
    } finally {
      check.disabled = false;
    }
  }

  async function start() {
    if (disposed || settled) return;
    if (verifying) return reconcile();
    if (expired()) return finish();
    destroyCard();
    const version = generation;
    const valid = () => !disposed && generation === version;
    const fail = () => {
      if (!valid()) return;
      destroyCard();
      retry.hidden = false;
      show(msg.unavailable, true);
    };
    retry.hidden = check.hidden = true;
    show(msg.loading);
    try {
      if (stripeTest && simulation) throw new Error('test_mode');
      // The cart creates all simulated intents in the same transaction on submit.
      const intent = cart ? null : await api('intent', {id: hold.id});
      if (!valid()) return;
      if (stripeTest && (typeof intent?.publishable_key !== 'string' || !intent.publishable_key.startsWith('pk_test_')
          || !intent.account_id || !intent.client_secret || intent.simulation)) throw new Error('test_mode');
      if (simulation) {
        if (!cart && (!intent.simulation || intent.client_secret)) throw new Error('simulation');
        if (expired()) return finish();
        const decline = node('button', 'action', lang === 'eu' ? 'Ukatzea simulatu' : 'Simular rechazo');
        decline.type = 'submit';
        decline.value = 'decline';
        decline.classList.add('is-secondary');
        card.replaceChildren(decline);
        card.hidden = submit.hidden = submit.disabled = false;
        show('');
        return;
      }
      const Stripe = await provider('Stripe');
      if (!valid()) return;
      if (expired()) return finish();
      const primary = getComputedStyle(form).getPropertyValue('--scheduled-payment-primary').trim();
      stripe = Stripe(intent.publishable_key, {stripeAccount: intent.account_id, locale: 'es'});
      elements = stripe.elements({
        clientSecret: intent.client_secret,
        appearance: {theme: 'stripe', variables: {borderRadius: '8px', ...(primary && {colorPrimary: primary})}},
      });
      element = elements.create('payment', {
        wallets: {applePay: 'never', googlePay: 'never', link: 'never'},
      });
      element.on('ready', () => {
        if (!valid()) return;
        clearTimeout(setupTimer);
        if (expired()) return finish();
        show('');
        submit.hidden = submit.disabled = false;
      });
      element.on('loaderror', fail);
      setupTimer = setTimeout(fail, 20000);
      card.hidden = false;
      element.mount(card);
    } catch {
      fail();
    }
  }

  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (disposed || processing || settled || submit.disabled) return;
    if (expired()) return finish();
    submit.disabled = processing = true;
    show(msg.paying);
    try {
      if (simulation) {
        const scenario = event.submitter?.value === 'decline' ? 'decline' : 'authorize';
        const decline = card.querySelector('button');
        decline.disabled = true;
        const result = cart
          ? await api('cart-pay', {ids:config.cartIds, scenario})
          : await api('simulate', {id:hold.id, scenario});
        if (disposed) return;
        if (result.status === 'held' && scenario === 'decline' && !expired()) {
          decline.disabled = submit.disabled = false;
          show(msg.declined, true);
          return;
        }
        if (cart && result.status === 'paid') {
          show(msg.paid);
          await refresh();
          return;
        }
        return await reconcile();
      }
      const result = await stripe.confirmPayment({elements, redirect: 'if_required'});
      if (disposed) return;
      if (result.error && ['validation_error', 'card_error'].includes(result.error.type)) {
        if (expired() || !element) return finish();
        show(result.error.code === 'card_declined' ? msg.declined : msg.card, true);
        submit.disabled = false;
        element.focus();
        return;
      }
    } catch {
      // A transport failure can also occur after authorization. Never retry a charge blindly.
    } finally {
      processing = false;
    }
    await reconcile();
  });

  const timer = setTimeout(finish, Math.max(0, deadline - Date.now()));
  void start();
  return () => {
    disposed = true;
    clearTimeout(timer);
    destroyCard();
    form.remove();
  };
}

/** Only the authenticated server status can confirm a merchant after embedded onboarding. */
export function renderConnect(el, {api, stripeTest = false, refresh}) {
  const box = document.createElement('section');
  box.className = 'scheduledPayment scheduledPayment--admin';
  box.setAttribute('aria-label', 'Cuenta de cobro');
  const heading = node('strong', 'title', stripeTest ? 'Stripe · Entorno de pruebas' : 'Cobros con Stripe');
  const status = node('p', 'status');
  status.setAttribute('role', 'status');
  const details = node('ul', 'requirements');
  const actions = node('div', 'actions');
  const manager = node('div', 'manager');
  box.append(heading, status, details, actions, manager);
  el.replaceChildren(box);
  let disposed = false, connect, managerGeneration = 0;

  function closeManager() {
    managerGeneration++;
    manager.replaceChildren();
    const active = connect;
    connect = undefined;
    if (active) void Promise.resolve().then(() => active.logout()).catch(() => {});
  }

  async function run(operation, title) {
    if (disposed || box.getAttribute('aria-busy') === 'true') return;
    box.setAttribute('aria-busy', 'true');
    status.classList.remove('is-error');
    status.textContent = title;
    actions.replaceChildren();
    details.replaceChildren();
    closeManager();
    try {
      await operation();
    } catch {
      if (disposed) return;
      closeManager();
      status.classList.add('is-error');
      status.textContent = 'No se ha podido consultar Stripe. Comprueba el estado antes de continuar.';
      actions.append(action('Volver a comprobar', inspect));
    } finally {
      box.setAttribute('aria-busy', 'false');
    }
  }

  function manage(state, onboard = false) {
    void run(async () => {
      if (!state.account_id) {
        const created = await api('connect-create', {});
        if (disposed) return;
        const linked = await api('connect-status', {});
        if (disposed) return;
        if (!linked.account_id || linked.account_id !== created.account_id ||
            (stripeTest && (linked.mode !== 'test' || linked.inventory_mode !== 'test')) ||
            (linked.mode && state.mode !== linked.mode)) throw new Error('stripe_unlinked');
        if (stripeTest) {
          await refresh?.();
          if (disposed) return;
        }
        if (linked.ready || (linked.details_submitted && !linked.due?.length)) return showStatus(linked);
        state = linked;
      }
      const accountId = state.account_id;
      const StripeConnect = await provider('StripeConnect');
      if (disposed) return;
      let first = await api('connect-session', {});
      if (disposed) return;
      const publishableKey = first.publishable_key;
      if (!publishableKey || !first.client_secret || first.account_id !== accountId ||
          (stripeTest && !publishableKey.startsWith('pk_test_')) ||
          (state.mode && !publishableKey.startsWith('pk_' + state.mode + '_'))) throw new Error('stripe_account_changed');
      const generation = managerGeneration;
      const instance = StripeConnect.init({
        publishableKey,
        locale: 'es-ES',
        fetchClientSecret: async () => {
          if (disposed || generation !== managerGeneration) throw new Error('stripe_closed');
          const current = first || await api('connect-session', {});
          first = undefined;
          if (disposed || generation !== managerGeneration || current.account_id !== accountId || current.publishable_key !== publishableKey || !current.client_secret) {
            throw new Error('stripe_account_changed');
          }
          return current.client_secret;
        },
      });
      connect = instance;
      const widget = instance.create(onboard ? 'account-onboarding' : 'account-management');
      if (onboard) widget.setOnExit(() => {
        if (!disposed && connect === instance) inspect();
      });
      widget.setOnLoadError?.(() => {
        if (disposed || connect !== instance) return;
        closeManager();
        status.classList.add('is-error');
        status.textContent = 'No se ha podido abrir la gestión de la cuenta. Comprueba el estado antes de continuar.';
      });
      status.textContent = state.mode === 'test'
        ? 'Prueba de Stripe. Utiliza únicamente datos de prueba. No introduzcas documentos ni cuentas bancarias reales.'
        : 'Stripe recoge los datos en este panel y puede pedirte que confirmes tu identidad. Puedes salir y continuar más tarde.';
      actions.append(action('Cerrar y comprobar estado', inspect));
      manager.append(widget);
    }, 'Preparando la gestión de la cuenta…');
  }

  function showStatus(state) {
    heading.textContent = stripeTest || state.mode === 'test' ? 'Stripe · Entorno de pruebas' : 'Cobros con Stripe';
    if (stripeTest && state.configured !== false && (state.mode !== 'test' || state.inventory_mode !== 'test')) {
      status.classList.add('is-error');
      status.textContent = 'La cuenta y las plazas deben estar en modo de prueba. Se ha bloqueado la gestión de Stripe.';
      actions.append(action('Comprobar estado', inspect));
      return;
    }
    if (state.configured === false) {
      status.textContent = 'Falta configurar la pasarela en el servidor. Los cobros permanecen desactivados.';
    } else if (!state.account_id) {
      status.textContent = stripeTest ? 'Conecta una cuenta de prueba. Usa solo datos ficticios en Stripe.' :
        'Configura los datos de la entidad, la persona representante y la cuenta bancaria desde este panel.';
      actions.append(action('Conectar con Stripe', () => manage(state, true)));
    } else {
      status.textContent = state.ready ? 'Stripe ha verificado la cuenta. La apertura de inscripciones se gestiona por separado.' :
        state.details_submitted && !state.due?.length
          ? 'Datos enviados. Comprueba el estado de los pagos y las transferencias antes de abrir inscripciones.'
          : 'Completa la verificación de la entidad para habilitar los cobros.';
      for (const [label, active, verified] of [
        ['Datos de la entidad', state.details_submitted, 'Enviados'], ['Pagos con tarjeta', state.charges_enabled && state.card_payments, 'Activos'],
        ['Transferencias bancarias', state.payouts_enabled, 'Activas'], ['Notificaciones de pagos', state.webhook_configured, 'Configuradas'],
      ]) {
        const item = node('li', 'row');
        item.append(node('span', 'label', label), node('strong', 'flag', active ? verified : 'Pendiente'));
        item.classList.toggle('is-active', Boolean(active));
        details.append(item);
      }
      if (!state.details_submitted || state.due?.length) {
        const groups = [
          [/^(business_|company)/, 'datos de la entidad'],
          [/^(individual|representative|person_|owners|directors)/, 'identificación de responsables'],
          [/^external_account/, 'cuenta bancaria'],
          [/^tos_acceptance/, 'aceptación de condiciones'],
        ].filter(([rule]) => state.due?.some(field => rule.test(field))).map(([, label]) => label);
        if (groups.length) details.append(node('li', 'info', 'Por completar · ' + groups.join(', ')));
        actions.append(action('Continuar verificación', () => manage(state, true)));
      }
      if (state.details_submitted) {
        actions.append(action(stripeTest ? 'Gestionar cuenta de prueba' : 'Gestionar cuenta bancaria', () => manage(state)));
      }
    }
    if (state.mode && state.inventory_mode !== state.mode) {
      details.append(node('li', 'status', state.inventory_mode ?
        'Las plazas y la cuenta de Stripe pertenecen a entornos distintos. Los cobros están bloqueados.' :
        'Queda pendiente vincular el inventario de plazas. Los cobros están bloqueados.'));
    }
    actions.append(action('Comprobar estado', inspect));
  }

  function inspect() {
    void run(async () => {
      const state = await api('connect-status', {});
      if (stripeTest && !disposed) await refresh?.();
      if (!disposed) showStatus(state);
    }, 'Consultando el estado de la cuenta…');
  }

  inspect();
  return () => {
    disposed = true;
    closeManager();
    box.remove();
  };
}
