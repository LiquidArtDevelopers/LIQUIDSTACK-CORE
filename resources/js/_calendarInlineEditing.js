import initInlineEditor from './_inlineEditor.js';
import {registerInlineEditProvider} from './_inlineEditProviders.mjs';

let contexts = new WeakMap();
let initialized = new WeakSet();
let installed = false;
let access = null;
let probe = null;
let generation = 0;
const requests = new Set();
const reads = new Map();
const fields = new Set(['title', 'description', 'featured_alt', 'featured', 'schedule', 'properties', 'phone', 'website', 'venue_id', 'organizer_id']);
const editorialGroups = new Set(['featured', 'schedule', 'properties']);
const modelFor = root => { try { return JSON.parse(root?.getAttribute('data-calendar-inline') || '{}'); } catch { return {}; } };
const rootFor = element => element?.closest?.('[data-calendar-inline]');
const endpoint = value => {
  if (typeof value !== 'string' || !value.startsWith('/') || value.startsWith('//') || /[\s\\<>"`]/.test(value)) return null;
  const url = new URL(value, window.location.href);
  return url.origin === window.location.origin ? url.href : null;
};
const rootsFor = id => [...document.querySelectorAll('[data-calendar-inline]')].filter(root => modelFor(root).event_id === id);
const message = model => model.locale === 'eu' ? 'Edukia edo saioa aldatu da. Kargatu orria berriro eta berrikusi.' : 'El contenido o la sesión ha cambiado. Recarga la página y revisa.';
const decodeGroup = (value) => { try { const parsed = JSON.parse(value); return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : null; } catch { return null; } };
const effectiveField = (element, context) => element.dataset.calendarCopyField === 'featured_alt' && typeof context.copy?.featured === 'string' ? 'featured' : element.dataset.calendarCopyField;
function editorialFields(field, context, model) {
  const copy = decodeGroup(context.copy[field]);
  if (!copy) return null;
  const eu = model.locale === 'eu', values = {}, metadata = {};
  for (const [key, value] of Object.entries(copy)) {
    if (key === 'featured_media_id' && !endpoint(context.properties?.media_picker)) continue;
    values[key] = key === 'all_day' ? (value ? '1' : '0') : String(value ?? '');
    const labels = eu ? {starts_local:'Hasiera',ends_local:'Amaiera (hutsik, ezezaguna bada)',all_day:'Egun osoa',featured_media_id:'Irudi nagusia',featured_alt:'Irudiaren ALT testua',phone:'Telefonoa',website:'Webgunea',venue_id:'Lekua',organizer_id:'Antolatzailea'}
      : {starts_local:'Comienzo',ends_local:'Final (vacío si no se conoce)',all_day:'Todo el día',featured_media_id:'Imagen destacada',featured_alt:'ALT de la imagen',phone:'Teléfono',website:'Web del evento',venue_id:'Ubicación',organizer_id:'Organizador'};
    metadata[key] = {label:labels[key] || key,richText:false};
    if (['starts_local','ends_local'].includes(key)) metadata[key].controlType = 'datetime-local';
    else if (key === 'all_day') Object.assign(metadata[key],{controlType:'select',options:[{value:'0',label:eu?'Ordua adierazita':'Con horario'},{value:'1',label:eu?'Egun osoa':'Todo el día'}],helpText:eu?'Egun osoko ekitaldietan, hasiera eta amaiera gauerdian; amaiera hurrengo egunean gutxienez.':'Para todo el día, inicio y fin a medianoche; el final es exclusivo y debe ser al menos el día siguiente.'});
    else if (key === 'featured_media_id') Object.assign(metadata[key],{controlType:'media',pickerUrl:context.properties.media_picker,preview:context.properties.media_preview});
    else if (key === 'venue_id' || key === 'organizer_id') Object.assign(metadata[key],{controlType:'select',options:context.properties?.directories?.[key === 'venue_id'?'venues':'organizers'] || []});
    else if (key === 'phone') metadata[key].controlType = 'tel';
    else if (key === 'website') metadata[key].controlType = 'url';
    if (context.properties?.recurring && key === 'starts_local') metadata[key].helpText = eu?'Serie osoa aldatzen da; banakako salbuespenak Administrazioan kudeatzen dira.':'Se modifica la serie completa; las excepciones individuales se gestionan en Administración.';
  }
  return {scope:'calendar',type:'object',fields:values,fieldMeta:metadata};
}

/** Re-render from the real owner: dates, references, responsive media and grids
 * must not be reconstructed from browser input after a committed edit. */
async function refreshEditorialProjection(result, context, startingUrl) {
  if (window.location.href !== startingUrl) return;
  const url = new URL(startingUrl);
  const eventUrl = endpoint(context.properties?.event_url);
  if (['schedule','properties'].includes(result.field) && eventUrl && url.pathname === new URL(eventUrl).pathname) url.searchParams.delete('occurrence');
  const controller = new AbortController(); requests.add(controller);
  const timer = setTimeout(() => controller.abort(), 15000);
  try {
    const response = await fetch(url.href,{credentials:'same-origin',cache:'no-store',headers:{Accept:'text/html'},signal:controller.signal});
    if (!response.ok || response.redirected || new URL(response.url).origin !== window.location.origin) throw new Error('calendar_projection');
    const source = new DOMParser().parseFromString(await response.text(),'text/html');
    if (source.documentElement.lang !== document.documentElement.lang || window.location.href !== startingUrl) return;
    const selector = '.heroCalendar01[data-language-ssr-region],.sectionCalendarEvent01[data-language-ssr-region],[data-calendar-region],[data-calendar-slider]';
    let changed = 0;
    for (const root of [...document.querySelectorAll(selector)]) {
      const next = source.getElementById(root.id);
      if (!next?.matches(selector) || next.dataset.calendarCollection !== root.dataset.calendarCollection) continue;
      const clone = document.importNode(next,true);
      clone.querySelectorAll('script').forEach(script => script.remove());
      for (const node of [clone,...clone.querySelectorAll('*')]) for (const attribute of [...node.attributes]) if (/^on/i.test(attribute.name)) node.removeAttribute(attribute.name);
      root.replaceWith(clone); changed++;
    }
    if (!changed) throw new Error('calendar_projection');
    if (url.href !== startingUrl) history.replaceState(history.state,'',url.href);
    document.dispatchEvent(new CustomEvent('liquidstack:calendar-updated',{detail:{sourceDocument:source,url:url.href}}));
  } catch {
    throw new Error(context.locale === 'eu' ? 'Aldaketak gorde dira, baina ezin izan da ikuspegia eguneratu. Kargatu orria berriro.' : 'Los cambios están guardados, pero no se pudo actualizar la vista. Recarga la página.');
  } finally { clearTimeout(timer); requests.delete(controller); }
}

async function readContext(root, probeAccess) {
  const cycle = generation;
  const model = modelFor(root);
  const url = endpoint(model.context);
  if (!url || !endpoint(model.save) || typeof model.event_id !== 'string' || typeof model.locale !== 'string') return null;
  const controller = new AbortController(); requests.add(controller);
  try {
    const headers = {Accept: 'application/json'};
    if (probeAccess) headers['X-LiquidStack-Calendar-Probe'] = '1';
    const response = await fetch(url + '?' + new URLSearchParams({id: model.event_id, locale: model.locale}), {
      credentials: 'same-origin', cache: 'no-store', headers, signal: controller.signal,
    });
    if (!response.ok || response.redirected) return null;
    const context = await response.json();
    if (cycle !== generation) return null;
    if (context.ok !== true || context.owner !== 'admin' || context.event_id !== model.event_id || context.locale !== model.locale || typeof context.csrf !== 'string') return null;
    const notice = context.notice || (context.hash !== model.hash || String(context.revision) !== String(model.revision) ? message(model) : '');
    const result = {...context, notice, saveUrl: endpoint(model.save)};
    contexts.set(root, result);
    return result;
  } finally { requests.delete(controller); }
}
async function contextFor(root, force = false) {
  const cycle = generation;
  const existing = contexts.get(root);
  if (!force && existing) return existing;
  // The admin cookie is HttpOnly and scoped to the admin path. Only the first
  // read asks whether an editor is available for this page.
  if (access === false) return null;
  const load = async (probeAccess = false) => {
    const model = modelFor(root), key = [model.event_id, model.locale, model.revision, model.hash].join(':');
    if (!force && reads.has(key)) {
      const context = await reads.get(key); if (context) contexts.set(root, context); return context;
    }
    const result = readContext(root, probeAccess); reads.set(key, result); return result;
  };
  if (!probe) {
    probe = load(true).then(context => { if (cycle !== generation) return null; access = !!context; return context; }).catch(() => { if (cycle === generation) access = false; return null; });
    return probe;
  }
  await probe;
  return cycle === generation && access ? load() : null;
}
function safeRenderedHtml(value) {
  if (typeof value !== 'string' || value.length > 200000) throw new Error('No se pudo confirmar el contenido guardado.');
  const template = document.createElement('template'); template.innerHTML = value;
  if (template.content.querySelector('script,style,iframe,object,embed,form,input,button,link,meta,img,video,audio,svg,math')) throw new Error('Respuesta de contenido no válida.');
  for (const element of template.content.querySelectorAll('*')) for (const attribute of element.attributes) {
    if (/^on/i.test(attribute.name) || ['style','srcdoc'].includes(attribute.name)) throw new Error('Respuesta de contenido no válida.');
    if (attribute.name === 'href' && !/^(?:https?:\/\/|mailto:|tel:|\/(?!\/))/i.test(attribute.value)) throw new Error('Respuesta de contenido no válida.');
  }
  return value;
}
function applyResult(result) {
  const rendered = result.field === 'description' ? safeRenderedHtml(result.rendered_html) : null;
  for (const root of rootsFor(result.event_id)) {
    const model = modelFor(root);
    if (model.locale === result.locale || result.field === 'featured_alt') {
      for (const node of root.querySelectorAll('[data-inline-provider="calendar"][data-calendar-copy-field]')) {
        if (node.dataset.calendarCopyField !== result.field) continue;
        if (result.field === 'description') node.innerHTML = rendered;
        else if (result.field === 'featured_alt') node.setAttribute('alt', result.value);
        else node.textContent = result.value;
      }
    }
    root.setAttribute('data-calendar-inline', JSON.stringify({...model, revision: result.revision, hash: result.hash}));
    contexts.delete(root);
  }
  document.dispatchEvent(new CustomEvent('liquidstack:calendar-inlineupdated', {detail: {event_id: result.event_id, locale: result.locale, field: result.field}}));
  reads.clear();
}
function install() {
  if (installed) return;
  installed = true;
  registerInlineEditProvider('calendar', {
    canEdit: element => {
      const context = contexts.get(rootFor(element));
      return !!context && (context.editable === true || !!context.notice);
    },
    async resolve({element}) {
      const root = rootFor(element);
      const context = await contextFor(root, true);
      if (!context) return null;
      if (context.notice) return {notice: context.notice};
      const model = modelFor(root), field = effectiveField(element, context);
      if (!fields.has(field) || typeof context.copy?.[field] !== 'string') return null;
      if (editorialGroups.has(field)) return editorialFields(field,context,model);
      const label = ({description:'Descripción (fragmento HTML)',featured_alt:'ALT de la imagen (compartido entre idiomas)',title:'Título del evento',phone:'Teléfono del evento',website:'Web del evento',venue_id:'Ubicación del evento',organizer_id:'Organizador del evento'})[field];
      const input = field === 'featured_alt' ? 'alt' : 'text';
      const meta = {controlType:'textarea',richText:false,label};
      if (field === 'venue_id' || field === 'organizer_id') Object.assign(meta,{controlType:'select',options:context.properties?.directories?.[field === 'venue_id'?'venues':'organizers'] || []});
      if (field === 'phone' || field === 'website') meta.controlType = field === 'phone' ? 'tel' : 'url';
      return {scope: 'calendar', type: input === 'alt' ? 'object' : 'scalar', fields: {[input]: context.copy[field]}, fieldMeta: {[input]:meta}};
    },
    async save({element, values}) {
      const root = rootFor(element), model = modelFor(root), context = contexts.get(root), field = context ? effectiveField(element,context) : element.dataset.calendarCopyField;
      const startingUrl = window.location.href;
      let value = values[field === 'featured_alt' ? 'alt' : 'text'];
      if (context && editorialGroups.has(field)) {
        const current = decodeGroup(context.copy[field]);
        if (!current) throw new Error(message(model));
        const patch = {...current};
        for (const key of Object.keys(current)) if (Object.prototype.hasOwnProperty.call(values,key)) {
          if (typeof values[key] !== 'string') throw new Error(message(model));
          patch[key] = key === 'all_day' ? values[key] === '1' : (values[key] === '' && ['ends_local','featured_media_id','phone','website','venue_id','organizer_id'].includes(key) ? null : values[key]);
        }
        value = JSON.stringify(patch);
      }
      if (!root?.isConnected || !context || context.editable !== true || context.notice || !fields.has(field) || typeof value !== 'string') throw new Error(context?.notice || message(model));
      if (context.copy[field] === value) return;
      const payload = {id: model.event_id, locale: model.locale, field, value,
        expected_revision: String(context.revision), expected_hash: context.hash, csrf: context.csrf};
      const response = await fetch(context.saveUrl, {method: 'POST', credentials: 'same-origin', cache: 'no-store',
        headers: {'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json'}, body: new URLSearchParams(payload)});
      const result = await response.json().catch(() => ({}));
      if (!response.ok || response.redirected || result.ok !== true) throw new Error(result.message || message(model));
      if (result.event_id !== model.event_id || result.locale !== model.locale || result.field !== field || typeof result.value !== 'string' || !Number.isInteger(result.revision) || !/^[0-9a-f]{64}$/.test(result.hash)) throw new Error(message(model));
      if (editorialGroups.has(field) || ['phone','website','venue_id','organizer_id'].includes(field)) {
        // Commit is confirmed before requesting the new SSR projection. Reopen
        // against the fresh source even if its presentation fails to refresh.
        for (const instance of rootsFor(result.event_id)) {
          const previous = modelFor(instance);
          instance.setAttribute('data-calendar-inline',JSON.stringify({...previous,revision:result.revision,hash:result.hash}));
          contexts.delete(instance);
        }
        reads.clear();
        contexts.set(root,{...context,revision:result.revision,hash:result.hash,copy:{...context.copy,[field]:result.value}});
        await refreshEditorialProjection(result,context,startingUrl);
      } else applyResult(result);
      // Related native fields or another edit in the same modal must use the
      // committed version; all other instances resolve the new source on demand.
      contexts.set(root, {...context, revision: result.revision, hash: result.hash, copy: {...context.copy, [field]: result.value}});
    },
  });
}

/** Native modal/gesture, authorized DB owner in DEV and production alike. */
export default function initCalendarInlineEditing(scope = document) {
  install();
  const roots = [...(scope.querySelectorAll?.('[data-calendar-inline]') || [])];
  if (scope instanceof Element && scope.matches('[data-calendar-inline]')) roots.unshift(scope);
  for (const root of roots) {
    if (initialized.has(root)) continue;
    initialized.add(root);
    void contextFor(root).then(context => { if (root.isConnected && (context?.editable || context?.notice)) initInlineEditor({providersOnly: true}); }).catch(() => {});
  }
}
export function cleanupCalendarInlineEditing() {
  generation++;
  for (const controller of requests) controller.abort();
  requests.clear(); reads.clear(); contexts = new WeakMap(); initialized = new WeakSet(); probe = null; access = null;
}
