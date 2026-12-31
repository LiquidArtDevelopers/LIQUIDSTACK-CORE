// Private functional view. Never serialize drafts, tickets or contact lists to storage.
const panels = new WeakMap();
const size = text => new TextEncoder().encode(text).length;
const key = () => Array.from(crypto.getRandomValues(new Uint8Array(16)),
  n => n.toString(16).padStart(2, '0')).join('');

function node(tag, name, ...content) {
  const el = document.createElement(tag);
  if (name) el.className = 'scChat-' + name;
  el.append(...content);
  return el;
}

function action(text, click, style = 'action') {
  const el = node('button', style, text);
  el.type = 'button';
  el.addEventListener('click', click);
  return el;
}

function notice() {
  const el = node('p', 'notice');
  el.setAttribute('role', 'status');
  return el;
}

function brandIcon(name) {
  const image = node('img', 'icon');
  image.src = '/assets/img/system/' + name + '.svg';
  image.alt = '';
  return image;
}

const normalize = text => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
const userTitle = p => [p?.name?.trim(), p?.email?.trim()].find(Boolean) || '#' + p.id;
const displayTime = (locale, epoch) => new Date(Number(epoch) * 1000).toLocaleString(
  locale === 'eu' ? 'eu-ES' : 'es-ES',
  {day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit'});
const names = {
  held: ['En reserva','Erreserban'], paid: ['Pagado','Ordainduta'], refunded: ['Devuelto','Itzulita'],
  cancelled: ['Cancelado','Bertan behera'], expired: ['Caducado','Iraungita'],
  withdrawn: ['Baja de la inscripción','Izen-ematean baja emanda'],
  capturing: ['Pago en curso','Ordainketa bidean'], refunding: ['En devolución','Itzultzen'],
  pending: ['Pendiente','Zain'], late_refund: ['Devolución pendiente','Itzultzeko zain'],
};

async function updateBadge(count) {
  try {
    if (count > 0) await navigator.setAppBadge?.(count);
    else await navigator.clearAppBadge?.();
  } catch { /* OS badges are optional, in-app unread counts stay available. */ }
}

class Chat {
  constructor(el, options) {
    this.el = el;
    this.options = options;
    this.t = (es, eu) => options.locale === 'eu' ? eu : es;
    this.controller = new AbortController();
    this.drafts = new Map();
    this.readTo = new Map();
    this.inbox = [];
    this.active = options.admin ? null : Number(options.config.userId);
    this.version = 0;
    this.listVersion = 0;
    this.offset = 0;
    this.before = [Number.MAX_SAFE_INTEGER];
    this.mount();
    this.refresh();
  }

  get admin() { return this.options.admin; }
  get alive() { return !this.controller.signal.aborted; }
  get people() { return this.options.config.people || []; }
  api(name, payload = {}) { return this.options.api('chat.' + name, payload); }
  identity() { return this.admin ? {user_id: this.active} : {}; }

  destroy() {
    this.controller.abort();
    this.reader?.disconnect();
    this.version++;
    this.listVersion++;
    this.drafts.clear();
    this.el.replaceChildren();
    panels.delete(this.el);
  }

  mount() {
    const t = this.t;
    const root = node('div');
    this.root = root;
    root.className = 'scChat';
    this.el.replaceChildren(root);
    this.conversation = node('div', 'conversation');
    this.notice = notice();
    this.details = node('div', 'details');
    this.log = node('div', 'log');
    this.log.tabIndex = 0;
    this.log.setAttribute('role', 'log');
    this.log.setAttribute('aria-label', t('Historial de mensajes','Mezuen historia'));
    if ('IntersectionObserver' in window) {
      this.reader = new IntersectionObserver(() => this.markRead(), {threshold:[0,1]});
    }
    this.log.addEventListener('scroll', () => this.markRead());
    document.addEventListener('visibilitychange', () => this.markRead(), {signal:this.controller.signal});
    this.next = action(t('Ver más recientes','Ikusi berriagoak'), () => {
      this.before.pop();
      this.next.hidden = true;
      this.loadThread(true);
    });
    this.next.hidden = true;
    const write = node('form', 'writer');
    this.body = node('textarea', 'input');
    this.body.rows = 2;
    this.body.maxLength = 4000;
    this.body.required = true;
    this.body.placeholder = t('Escribe un mensaje…','Idatzi mezu bat…');
    this.body.setAttribute('aria-label', t('Mensaje','Mezua'));
    this.send = node('button', 'primary', t('Enviar','Bidali'));
    this.send.type = 'submit';
    this.send.disabled = true;
    this.body.oninput = () => {
      const current = this.drafts.get(this.active);
      if (current?.body !== this.body.value) this.drafts.set(this.active, {body:this.body.value, token:key()});
      this.send.disabled = !this.body.value.trim();
    };
    this.body.onkeydown = e => {
      if ((e.ctrlKey || e.metaKey) && e.key === 'Enter' && !e.isComposing && !this.send.disabled) {
        e.preventDefault();
        write.requestSubmit();
      }
    };
    write.onsubmit = e => { e.preventDefault(); this.sendMessage(); };
    write.append(this.body, this.send);
    this.conversation.append(this.details, this.log, this.next, this.notice, write);
    if (this.admin) this.mountAdmin();
    else {
      this.details.append(node('strong','title', t('Administración','Administrazioa')));
      if (!this.options.config.stripeTest) this.mountPush();
      root.append(this.conversation);
    }
  }

  mountAdmin() {
    const t = this.t;
    this.talkTab = action(t('Conversaciones','Elkarrizketak'), () => this.tab(false), 'tab');
    this.mailTab = action(t('Correo por grupos','Posta taldeka'), () => this.tab(true), 'tab');
    this.search = node('input', 'input');
    this.search.type = 'search';
    this.search.placeholder = this.options.config.stripeTest ? t('Nombre','Izena') : t('Nombre o correo','Izena edo helbide elektronikoa');
    this.search.setAttribute('aria-label', t('Buscar persona','Bilatu pertsona'));
    this.search.oninput = () => this.showPeople();
    this.onlyNew = node('input');
    this.onlyNew.type = 'checkbox';
    this.onlyNew.onchange = () => this.showPeople();
    this.contacts = node('div', 'contacts');
    this.listError = notice();
    this.more = action(t('Cargar más','Kargatu gehiago'), () => {
      this.offset += 100;
      this.loadInbox();
    });
    this.more.hidden = true;
    this.choose = node('div', 'choose', this.search,
      node('label','check', this.onlyNew, t('Solo sin leer','Irakurri gabeak bakarrik')),
      this.listError, this.contacts, this.more);
    this.blank = node('p','placeholder', t('Elige a alguien para iniciar una conversación.',
      'Aukeratu norbait elkarrizketa hasteko.'));
    this.conversation.hidden = true;
    this.chatBox = node('div','box', this.choose, this.blank, this.conversation);
    this.mail = node('div','mail');
    if (!this.options.config.stripeTest) this.root.append(node('div','tabs', this.talkTab, this.mailTab));
    this.root.append(this.chatBox, this.mail);
    this.tab(false);
  }

  tab(mail) {
    if (mail && this.options.config.stripeTest) return;
    this.mail.hidden = !mail;
    this.chatBox.hidden = mail;
    this.talkTab.setAttribute('aria-pressed', String(!mail));
    this.mailTab.setAttribute('aria-pressed', String(mail));
    if (mail) {
      if (!this.campaign) this.campaign = new Campaign(this);
      this.campaign.load();
    } else if (this.active) this.loadThread();
  }

  refresh() {
    if (this.admin) {
      if (!this.mail.hidden) return this.campaign.load();
      this.loadInbox();
    }
    if (this.active) this.loadThread();
  }

  async loadInbox() {
    const seq = ++this.listVersion;
    this.more.disabled = true;
    try {
      const sorted = new Map();
      for (let offset = 0; offset <= this.offset; offset += 100) {
        const {inbox} = await this.api('inbox', {offset, limit:100});
        if (seq !== this.listVersion) return;
        for (const info of inbox) sorted.set(Number(info.user_id), info);
        this.more.hidden = inbox.length < 100;
        if (this.more.hidden) break;
      }
      this.inbox = [...sorted.values()];
      this.listError.textContent = '';
      this.showPeople();
    } catch {
      if (this.alive) this.listError.replaceChildren(action(this.t('Reintentar carga','Saiatu berriro'), () => this.loadInbox()));
    } finally { this.more.disabled = false; }
  }

  showPeople() {
    const t = this.t;
    const directory = new Map(this.people.map(p => [Number(p.id), p]));
    const all = new Map();
    for (const row of this.inbox) {
      const id = Number(row.user_id);
      all.set(id, {...row, ...directory.get(id), id});
    }
    for (const [id, person] of directory) if (!all.has(id)) all.set(id, {...person,id});
    this.directory = all;
    const query = normalize(this.search.value.trim());
    const previous = document.activeElement?.dataset?.contact;
    const scroll = this.contacts.scrollTop;
    const choices = [];
    for (const person of all.values()) {
      if ((this.onlyNew.checked && !person.unread)
        || !normalize(userTitle(person) + ' ' + (person.email || '')).includes(query)) continue;
      const name = node('strong','name', userTitle(person));
      if (person.unread) name.append(node('span','count', String(person.unread)));
      const item = action('', () => this.select(person.id, true), 'contact');
      item.append(name, node('span','excerpt', person.body || (!this.options.config.stripeTest && person.email) || t('Sin mensajes','Mezurik gabe')));
      item.dataset.contact = String(person.id);
      item.setAttribute('aria-pressed', String(this.active === person.id));
      choices.push(item);
    }
    this.contacts.replaceChildren(...(choices.length ? choices : [node('p','muted', t('Sin resultados','Emaitzarik gabe'))]));
    this.contacts.scrollTop = scroll;
    if (previous) choices.find(button => button.dataset.contact === previous)?.focus({preventScroll:true});
  }

  open(id) {
    if (!this.admin || !this.alive || !Number.isSafeInteger(id) || id < 1) return false;
    this.showPeople();
    if (!this.directory.has(id)) return false;
    this.tab(false);
    this.select(id, true);
    return true;
  }

  select(id, focus = false) {
    const t = this.t;
    this.version++;
    this.active = id;
    this.before = [Number.MAX_SAFE_INTEGER];
    this.notice.textContent = '';
    this.log.replaceChildren();
    this.next.hidden = true;
    this.chatBox.classList.toggle('scChat-box--open', !!id);
    this.blank.hidden = !!id;
    this.conversation.hidden = !id;
    this.showPeople();
    if (!id) {
      this.search.focus();
      return;
    }
    const p = this.directory.get(id);
    this.body.value = this.drafts.get(id)?.body || '';
    this.updateSending();
    const back = action(t('Volver','Itzuli'), () => this.select(null), 'back');
    this.details.replaceChildren(back, node('strong', 'title', userTitle(p)));
    const links = node('div','links');
    if (!this.options.config.simulation && !this.options.config.stripeTest && /^https:\/\/wa\.me\/[1-9]\d{7,14}$/.test(p.whatsapp)) {
      const link = node('a','small',brandIcon('whatsapp'), 'WhatsApp');
      link.href = p.whatsapp;
      link.target = '_blank';
      link.rel = 'noopener noreferrer';
      links.append(link);
    }
    if (p.email && !this.options.config.stripeTest) {
      const mail = action(t('Correo','Posta'), () => {
        this.tab(true);
        this.campaign.contact(p);
      }, 'small');
      mail.prepend(brandIcon('mail'));
      links.append(mail);
    }
    this.details.append(links);
    if (focus) this.log.focus({preventScroll:true});
    this.loadThread(true);
  }

  updateSending() {
    const sending = this.drafts.get(this.active)?.sending === true;
    this.body.disabled = sending;
    this.send.disabled = sending || !this.body.value.trim();
    this.send.textContent = sending ? this.t('Enviando…','Bidaltzen…') : this.t('Enviar','Bidali');
  }

  async sendMessage() {
    const id = this.active;
    const draft = this.drafts.get(id);
    if (!id || !draft?.body.trim() || draft.sending) return;
    if (size(draft.body) > 4000) {
      this.notice.textContent = this.t('El mensaje es demasiado largo. Acórtalo para enviarlo.',
        'Mezua luzeegia da. Laburtu bidaltzeko.');
      return;
    }
    this.notice.textContent = '';
    draft.sending = true;
    this.updateSending();
    try {
      await this.api('send', {...this.identity(), body:draft.body, token:draft.token});
      if (!this.alive) return;
      this.drafts.delete(id);
      if (this.active === id) {
        this.body.value = '';
        this.before = [Number.MAX_SAFE_INTEGER];
        this.loadThread(true);
      }
      if (this.admin) this.loadInbox();
    } catch (error) {
      if (this.active === id) {
        this.notice.textContent = error.message === 'chat.rate_limited'
          ? this.t('Espera unos segundos antes de enviar otro mensaje.', 'Itxaron segundo batzuk beste mezu bat bidali aurretik.')
          : this.t('No se pudo confirmar el envío. Inténtalo otra vez.', 'Ezin izan da bidalketa baieztatu. Saiatu berriro.');
      }
    } finally {
      draft.sending = false;
      if (this.alive && this.active === id) {
        this.updateSending();
        this.body.focus({preventScroll:true});
      }
    }
  }

  async loadThread(moveToBottom = false) {
    const seq = ++this.version;
    const t = this.t;
    this.log.setAttribute('aria-busy','true');
    try {
      const page = await this.api('thread', {...this.identity(), before:this.before.at(-1)});
      if (!this.alive || seq !== this.version) return;
      this.log.removeAttribute('aria-busy');
      const bottom = this.log.scrollHeight - this.log.scrollTop - this.log.clientHeight < 28;
      const scroll = this.log.scrollTop;
      const messages = page.messages.map(m => {
        const mine = m.from_staff === this.admin;
        const sender = mine ? t('Tú','Zu') : this.admin
          ? userTitle(this.directory.get(this.active)) : t('Administración','Administrazioa');
        const status = mine ? (m.read ? t('Leído','Irakurrita') : t('Enviado','Bidalita')) : '';
        const item = node('div', 'bubble', node('span','sender',sender),
          node('div','copy',m.body), node('small','sent', displayTime(this.options.locale,m.sent_at),
            status ? ' · ' + status : ''));
        item.classList.toggle('scChat-bubble--mine',mine);
        item.dataset.message = m.id;
        return item;
      });
      if (page.before > 0) messages.unshift(action(t('Ver anteriores','Ikusi aurrekoak'), () => {
        this.before.push(page.before);
        this.loadThread(true);
      }));
      this.through = page.through;
      this.readTo.set(this.active, Math.max(this.readTo.get(this.active) || 0, page.read_through || 0));
      this.next.hidden = this.before.length === 1;
      this.log.replaceChildren(...(messages.length ? messages :
        [node('p','placeholder',t('Todavía no hay mensajes. Escribe el primero.',
          'Oraindik ez dago mezurik. Idatzi lehenengoa.'))]));
      this.reader?.disconnect();
      if (messages.length) this.reader?.observe(this.log.lastElementChild);
      this.log.scrollTop = bottom || moveToBottom ? this.log.scrollHeight : scroll;
      this.markRead();
    } catch {
      if (this.alive && seq === this.version) {
        this.log.removeAttribute('aria-busy');
        this.log.replaceChildren(action(t('Reintentar carga','Saiatu berriro'), () => this.loadThread()));
      }
    }
  }

  async markRead() {
    const id = this.active;
    if (!id || !this.alive || document.hidden || !this.through || this.through <= (this.readTo.get(id) || 0)) return;
    const last = this.log.lastElementChild;
    const end = last?.getBoundingClientRect().bottom;
    const log = this.log.getBoundingClientRect();
    if (!last?.dataset.message || !log.height || end < Math.max(log.top,0)
      || end > Math.min(log.bottom + 5, innerHeight) || Number(last.dataset.message) !== this.through) return;
    const through = this.through;
    const before = this.readTo.get(id) || 0;
    this.readTo.set(id, through);
    try {
      const {unread} = await this.api('read', {...this.identity(), through});
      if (!this.alive) return;
      if (!this.admin && !this.options.config.stripeTest) void updateBadge(unread);
      Promise.resolve(this.options.refresh?.()).catch(() => {});
    } catch {
      if (this.readTo.get(id) === through) this.readTo.set(id, before);
    }
  }

  async mountPush() {
    if (!this.options.config.pushKey || !window.isSecureContext || !navigator.serviceWorker
      || !window.PushManager || !window.Notification) return;
    const t = this.t;
    const status = notice();
    const scope = '/assets/scheduled-push/';
    const scripts = new URLSearchParams(this.options.config.paths);
    const workerPath = scope + 'sw.js?' + scripts;
    let active = false;
    let registration;
    let existing;
    const label = () => {
      button.textContent = active
        ? t('Desactivar avisos','Desaktibatu jakinarazpenak')
        : t('Activar avisos','Aktibatu jakinarazpenak');
    };
    const button = action('', async () => {
      button.disabled = true;
      status.textContent = '';
      try {
        if (active && existing) {
          await this.api('unsubscribe',{endpoint:existing.endpoint});
          active = false;
          await existing.unsubscribe();
          existing = null;
        } else {
          const permission = await Notification.requestPermission();
          if (permission !== 'granted') {
            status.textContent = t('Permite los avisos en tu navegador para activarlos.',
              'Baimendu jakinarazpenak nabigatzailean aktibatu ahal izateko.');
            return;
          }
          if (existing) {
            if (!window.confirm(t('Este navegador ya tiene otra suscripción. ¿Sustituirla por la de esta cuenta?',
              'Nabigatzaile honek beste harpidetza bat dauka. Kontu honetakoarekin ordeztu?'))) return;
            await existing.unsubscribe();
            existing = null;
          }
          registration = await navigator.serviceWorker.register(workerPath, {scope});
          const worker = registration.installing || registration.waiting;
          if (!registration.active && worker) {
            await new Promise((resolve, reject) => {
              const timer = setTimeout(() => reject(Error('timeout')), 12000);
              worker.addEventListener('statechange', () => {
                if (['activated','redundant'].includes(worker.state)) {
                  clearTimeout(timer);
                  if (worker.state === 'activated') resolve();
                  else reject(Error('worker'));
                }
              });
            });
          }
          const encoded = this.options.config.pushKey.replace(/-/g,'+').replace(/_/g,'/');
          const bytes = Uint8Array.from(atob(encoded), c => c.charCodeAt(0));
          existing = await registration.pushManager.subscribe({userVisibleOnly:true, applicationServerKey:bytes});
          await this.api('subscribe', {subscription:existing.toJSON(), locale:this.options.locale});
          active = true;
        }
      } catch {
        status.textContent = t('No se pudieron actualizar los avisos. Revisa los permisos y vuelve a intentarlo.',
          'Ezin izan dira jakinarazpenak eguneratu. Begiratu baimenak eta saiatu berriro.');
      } finally {
        label();
        button.disabled = false;
      }
    });
    this.details.append(button, status);
    button.disabled = true;
    label();
    try {
      registration = await navigator.serviceWorker.getRegistration(scope);
      if (registration && registration.scope === new URL(scope, location.origin).href) {
        existing = await registration.pushManager.getSubscription();
        if (existing) active = !!(await this.api('subscribed', {endpoint:existing.endpoint})).subscribed;
        if (active && registration.active?.scriptURL !== new URL(workerPath,location.origin).href) {
          await navigator.serviceWorker.register(workerPath,{scope});
        }
      }
    } catch {
      status.textContent = t('No se pudo consultar la suscripción.','Ezin izan da harpidetza kontsultatu.');
    } finally { label(); button.disabled = false; }
  }
}

class Campaign {
  constructor(chat) {
    this.chat = chat;
    this.t = chat.t;
    this.checks = {};
    this.mount();
  }

  options() {
    const {config} = this.chat.options;
    const groups = config.groups || [];
    const statuses = [...new Set(this.chat.people.flatMap(p => p.statuses || []))].sort();
    return {
      group_ids: groups.map(group => [Number(group.id), [group.title,group.label].filter(Boolean).join(' · ')]),
      statuses: statuses.map(s => [s, names[s] ? this.t(...names[s]) : String(s)]),
      user_ids: this.chat.people.map(p => [Number(p.id), [p.name,p.email].filter(Boolean).join(' · ') || '#' + p.id]),
    };
  }

  field(key, label, rows) {
    const t = this.t;
    const box = node('details', 'filter');
    const summary = node('summary', 'summary');
    const search = node('input', 'input');
    search.type = 'search';
    search.placeholder = t('Buscar','Bilatu');
    search.setAttribute('aria-label', label);
    const list = node('div', 'choices');
    this.checks[key] = {box, summary, label, search, list};
    this.populate(key, rows, []);
    search.oninput = () => {
      const q = normalize(search.value);
      for (const option of list.children) option.hidden = !normalize(option.textContent).includes(q);
    };
    list.addEventListener('change', () => this.update());
    box.append(summary,search,list);
    return box;
  }

  populate(key, rows, checked) {
    const {box, list, search} = this.checks[key];
    box.hidden = !rows.length;
    search.hidden = rows.length < 6;
    list.replaceChildren(...rows.map(([value, name]) => {
      const check = node('input');
      check.type = 'checkbox';
      check.value = value;
      check.checked = checked.includes(value);
      return node('label','check', check, name);
    }));
  }

  inventoryKey() {
    return JSON.stringify([this.options(),
      (this.chat.options.config.groups || []).map(({product_id,category}) => [product_id,category]),
      this.chat.options.config.mailEnabled !== false]);
  }

  groupPresets() {
    const t = this.t;
    const groups = this.chat.options.config.groups || [];
    const select = node('select','input');
    const label = t('Seleccionar por curso o categoría','Aukeratu ikastaro edo kategoria bat');
    select.append(new Option(label,''));
    select.setAttribute('aria-label', label);
    const sets = new Map();
    for (const [field, label] of [['product_id',t('Cursos','Ikastaroak')],['category',t('Categorías','Kategoriak')]]) {
      const section = node('optgroup');
      section.label = label;
      for (const g of groups) {
        if (!g[field]) continue;
        const id = field + ':' + g[field];
        if (!sets.has(id)) {
          sets.set(id,new Set());
          section.append(new Option(field === 'category' ? g.category : g.title, id));
        }
        sets.get(id).add(Number(g.id));
      }
      if (section.childElementCount) select.append(section);
    }
    select.onchange = () => {
      const ids = sets.get(select.value);
      if (!ids) return;
      const {box, list, search} = this.checks.group_ids;
      search.value = '';
      for (const label of list.children) {
        label.hidden = false;
        label.firstChild.checked = ids.has(Number(label.firstChild.value));
      }
      box.open = true;
      select.value = '';
      this.update();
    };
    select.hidden = !sets.size;
    return select;
  }

  mount() {
    const t = this.t;
    this.audience = node('fieldset', 'audience',
      node('legend', 'title', t('Destinatarios','Hartzaileak')));
    const {group_ids, statuses, user_ids} = this.options();
    this.presets = this.groupPresets();
    this.all = node('input');
    this.all.type = 'checkbox';
    this.all.onchange = () => {
      if (this.all.checked) this.clear();
      this.update();
    };
    this.inventory = this.inventoryKey();
    this.audience.append(
      node('label','check', this.all, t('Todas las personas con perfil de cursos','Ikastaroen profila duten pertsona guztiak')),
      this.presets,
      this.field('group_ids',t('Grupos','Taldeak'), group_ids),
      this.field('statuses',t('Estado del pago','Ordainketaren egoera'), statuses),
      this.field('user_ids',t('Personas','Pertsonak'), user_ids),
      node('p','muted',t('Los filtros se combinan. Cada dirección recibirá un solo correo.',
        'Iragazkiak batera aplikatuko dira. Helbide bakoitzak mezu bakarra jasoko du.')));
    this.subject = node('input','input');
    this.subject.type = 'text';
    this.subject.required = true;
    this.subject.maxLength = 255;
    this.message = node('textarea','input');
    this.message.rows = 7;
    this.message.required = true;
    this.message.maxLength = 32000;
    this.subject.oninput = this.message.oninput = () => this.update();
    this.composer = node('fieldset','compose',
      node('legend','title', t('Nuevo correo','Mezu berria')),
      node('label','field', t('Asunto','Gaia'), this.subject),
      node('label','field', t('Mensaje','Mezua'), this.message));
    this.review = action(t('Revisar envío','Berrikusi bidalketa'), () => this.preview(), 'primary');
    this.composer.append(this.review);
    this.notice = notice();
    this.approval = node('div', 'approval');
    this.historyNotice = notice();
    this.history = node('div','history');
    this.chat.mail.append(this.audience, this.composer, this.notice, this.approval,
      node('div','historyTitle', node('strong','title', t('Últimos envíos','Azken bidalketak')),
        action(t('Actualizar','Eguneratu'), () => this.load())),
      this.historyNotice, this.history);
    this.update();
  }

  clear() {
    for (const {list,search} of Object.values(this.checks)) {
      search.value = '';
      for (const label of list.children) {
        label.hidden = false;
        label.firstChild.checked = false;
      }
    }
  }

  contact(person) {
    if (this.busy) return;
    this.clear();
    this.all.checked = false;
    this.update();
    const option = [...this.checks.user_ids.list.children].find(label =>
      label.firstChild.value === String(person.id));
    if (!option) {
      this.notice.textContent = this.t('Esta persona no aparece en la lista de destinatarios.',
        'Pertsona hau ez dago hartzaileen zerrendan.');
      return;
    }
    option.firstChild.checked = true;
    this.update();
    this.subject.focus();
  }

  filters() {
    const filters = {};
    for (const [k,{list}] of Object.entries(this.checks)) {
      filters[k] = Array.from(list.querySelectorAll('input:checked'), el => k === 'statuses' ? el.value : Number(el.value));
    }
    return filters;
  }

  update() {
    this.queueKey = key();
    this.approval.replaceChildren();
    this.notice.textContent = '';
    const filters = this.filters();
    const selected = Object.values(filters).some(row => row.length > 0);
    if (selected) this.all.checked = false;
    for (const [k,{summary,label}] of Object.entries(this.checks)) {
      summary.textContent = label + (filters[k].length ? ' (' + filters[k].length + ')' : '');
    }
    if (this.chat.options.config.mailEnabled === false) {
      this.notice.textContent = this.t('El envío de correo está desactivado. Puedes preparar y revisar los destinatarios.',
        'Posta bidaltzea desgaituta dago. Hartzaileak prestatu eta berrikus ditzakezu.');
    }
    this.review.disabled = (!this.all.checked && !selected) || !this.subject.value.trim() || !this.message.value.trim();
  }

  lock(value) {
    this.busy = value;
    this.composer.disabled = this.audience.disabled = value;
  }

  async preview() {
    if (this.busy || this.review.disabled) return;
    const t = this.t;
    const subject = this.subject.value.trim();
    const body = this.message.value.trim();
    this.notice.textContent = '';
    this.approval.replaceChildren();
    if (size(subject) > 255 || size(body) > 32000) {
      this.notice.textContent = t('Acorta el asunto o el mensaje para poder continuar.',
        'Laburtu gaia edo mezua aurrera egiteko.');
      return;
    }
    this.lock(true);
    const filters = this.filters();
    try {
      const {people,fingerprint} = await this.chat.api('preview', {filters});
      if (!people.length) {
        this.notice.textContent = t('No hay destinatarios con estos filtros.','Ez dago hartzailerik iragazki hauekin.');
        return;
      }
      if (!fingerprint) throw Error('missing fingerprint');
      const payload = {filters, fingerprint, subject, body, token:this.queueKey};
      const confirm = action(t('Confirmar y encolar','Baieztatu eta ilaran jarri'),
        () => this.queue(payload, confirm), 'primary');
      const disabled = this.chat.options.config.mailEnabled === false;
      confirm.disabled = disabled;
      if (disabled) this.notice.textContent = t('El envío de correo está desactivado. Esta vista previa no enviará ningún mensaje.',
        'Posta bidaltzea desgaituta dago. Aurrebista honek ez du mezurik bidaliko.');
      const title = node('strong','title', t('Destinatarios confirmados','Hartzaile egiaztatuak') + ' · ' + people.length);
      title.tabIndex = -1;
      const addresses = node('div','choices',
        ...people.map(p => node('div','recipient', [p.name,p.email].filter(Boolean).join(' · '))));
      this.approval.replaceChildren(title, addresses,
        node('strong','name', subject), node('div','copy',body),
        node('p','muted',t('Se enviará un correo cada diez segundos, con un máximo de 180 por hora.',
          'Hamar segundoan behin mezu bat bidaliko da, gehienez 180 orduko.')), confirm);
      title.focus();
    } catch {
      this.notice.textContent = t('No se pudo calcular el alcance. Revisa los filtros.',
        'Ezin izan da hartzaile kopurua kalkulatu. Berrikusi iragazkiak.');
    } finally { this.lock(false); }
  }

  async queue(payload, confirm) {
    if (this.busy || this.chat.options.config.mailEnabled === false || payload.token !== this.queueKey) return;
    this.lock(true);
    confirm.disabled = true;
    try {
      const result = await this.chat.api('queue', payload);
      this.clear();
      this.subject.value = this.message.value = '';
      this.all.checked = false;
      this.update();
      this.notice.textContent = (this.chat.options.config.simulation ? this.t('Simulación sin envío','Simulazioa, bidalketarik gabe') : this.t('Correos encolados','Ilaran jarritako mezuak')) + ' · ' + result.total;
      this.load();
    } catch (error) {
      if (error.message === 'changed') {
        this.update();
        this.notice.textContent = this.t('Los destinatarios han cambiado. Revisa el envío otra vez.',
          'Hartzaileak aldatu dira. Berrikusi berriro bidalketa.');
        return;
      }
      if (error.message === 'mail_disabled') {
        this.approval.replaceChildren();
        this.notice.textContent = this.t('El envío de correo está desactivado.', 'Posta bidaltzea desgaituta dago.');
        return;
      }
      this.notice.textContent = this.t('No se pudo confirmar el envío. Revisa los destinatarios y el historial antes de reintentar.',
        'Ezin izan da bidalketa baieztatu. Egiaztatu hartzaileak eta historia berriro saiatu aurretik.');
    } finally { this.lock(false); confirm.disabled = false; }
  }

  async load() {
    const t = this.t;
    const rows = this.options();
    if (!this.busy && this.inventory !== this.inventoryKey()) {
      const filters = this.filters();
      const hadPreview = this.approval.childElementCount > 0;
      for (const k of Object.keys(rows)) {
        const {search} = this.checks[k];
        this.populate(k, rows[k], filters[k]);
        search.oninput();
      }
      this.inventory = this.inventoryKey();
      const next = this.groupPresets();
      this.presets.replaceWith(next);
      this.presets = next;
      this.update();
      if (hadPreview) this.notice.textContent = t('Los destinatarios han cambiado. Revisa el envío otra vez.',
        'Hartzaileak aldatu dira. Berrikusi berriro bidalketa.');
    }
    const version = this.version = (this.version || 0) + 1;
    try {
      const {campaigns} = await this.chat.api('campaigns');
      if (version !== this.version || !this.chat.alive) return;
      this.historyNotice.textContent = campaigns.length ? '' : t('Aún no hay envíos.','Oraindik ez dago bidalketarik.');
      this.history.replaceChildren(...campaigns.map(c => node('div','delivery',
        node('strong','name', c.subject),
        node('span','muted', displayTime(this.chat.options.locale, c.created_at)),
        node('span','metric', t('Enviados','Bidalita') + ' ' + c.sent + '/' + c.total),
        node('span','muted', t('Pendientes','Zain') + ' ' + c.pending),
        node('span','muted', t('Fallidos','Huts egin dute') + ' ' + c.failed))));
    } catch {
      this.historyNotice.textContent = t('No se pudo cargar el historial.','Ezin izan da historia kargatu.');
    }
  }
}

export function renderChat(el, options) {
  const panel = panels.get(el);
  if (panel && panel.options.admin === options.admin && panel.options.locale === options.locale
      && panel.options.config.userId === options.config.userId) {
    panel.options = options;
    panel.refresh();
    return panel.close;
  }
  panel?.destroy();
  const next = new Chat(el, options);
  panels.set(el, next);
  next.close = () => { if (panels.get(el) === next) next.destroy(); };
  return next.close;
}

export function openChat(el, id) {
  return panels.get(el)?.open(Number(id)) ?? false;
}

export const init = renderChat;
