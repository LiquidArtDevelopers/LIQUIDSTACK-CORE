import { readLanguageCatalogValue, resolveLanguageCatalogHref } from './_languagePreference.mjs';

const own = (value, key) => Object.hasOwn(value, key);
const scalar = value => typeof value === 'string' || typeof value === 'number';
const set = (node, name, value) => {
  if (!scalar(value)) return;
  const text = String(value);
  if (node.getAttribute(name) !== text) node.setAttribute(name, text);
};
const url = (value, origin, link = false) => {
  if (typeof value !== 'string') return null;
  if (value === '') return '';
  try {
    const parsed = new URL(value, origin + '/');
    return ['http:', 'https:', ...(link ? ['mailto:', 'tel:'] : [])].includes(parsed.protocol)
      && !parsed.username && !parsed.password ? parsed.href : null;
  } catch { return null; }
};

// Numbered candidates are either strings or editable {text} entries. Resolve
// their URLs before history.pushState, independently of the current route.
const textValue = value => typeof value === 'string' ? value : value?.text;
function responsiveAttributes(node, key, entry, read, origin) {
  const sizes = textValue(read(key + '_sizes')) ?? textValue(entry.sizes);
  if (typeof sizes === 'string') {
    if (sizes.trim() && sizes.length <= 512 && !/[\x00-\x1f<>]/.test(sizes)) set(node, 'sizes', sizes.trim());
    else node.removeAttribute('sizes');
  }
  const explicit = textValue(entry.srcset) ?? textValue(read(key + '_srcset'));
  const candidates = typeof explicit === 'string' ? explicit.split(',')
    : Array.from({length: 5}, (_, i) => read(key + '_srcset' + String(i + 1).padStart(2, '0')));
  if (candidates.every(value => value === undefined)) return;
  const accepted = new Map();
  for (const candidate of candidates) {
    const text = textValue(candidate);
    if (typeof text !== 'string') continue;
    const parts = /^(\S+)(?:\s+([1-9]\d{0,4}w|(?:[1-9]\d*|\d+\.\d+)x))?$/.exec(text.trim());
    if (!parts) continue;
    const [, path, descriptor = '1x'] = parts;
    const size = Number.parseFloat(descriptor);
    if (size <= 0 || size > (descriptor.endsWith('w') ? 20000 : 10)) continue;
    if (/^\/\/|(?:^|\/)\.\.(?:\/|$)|[\x00-\x20\x7f\\<>"\x60,]|%0[ad]/i.test(path)) continue;
    const source = url(path, origin);
    if (source) accepted.set(descriptor, source + ' ' + descriptor);
  }
  if (accepted.size) set(node, 'srcset', [...accepted.values()].join(', '));
  else node.removeAttribute('srcset');
}

export function applyLanguageCatalog(documentRef, catalog, origin, language, targetDocument = null) {
  const read = key => readLanguageCatalogValue(catalog, key) ?? catalog.errors?.[key];
  const config = documentRef.defaultView?.__APP_CONFIG__ ?? {};
  // Rendered hrefs already carry the resource's SSR include_lang/file/route policy.
  const renderedHrefs = new Map();
  const renderedBindings = new Map();
  if (targetDocument) {
    for (const source of targetDocument.querySelectorAll('[data-lang]')) {
      const key = source.tagName + ':' + source.getAttribute('data-lang');
      if (!renderedBindings.has(key)) renderedBindings.set(key, source);
    }
    for (const link of targetDocument.querySelectorAll('a[data-lang][href],a[data-lang-href][href]')) {
      for (const attribute of ['data-lang', 'data-lang-href']) {
        const key = link.getAttribute(attribute);
        if (key && !renderedHrefs.has(key)) renderedHrefs.set(key, link.getAttribute('href'));
      }
    }
  }
  const localizedHref = (node, key, value) => {
    const rendered = renderedHrefs.get(node.getAttribute('data-lang-href')) ?? renderedHrefs.get(key);
    return rendered !== undefined ? rendered : resolveLanguageCatalogHref(value, origin, language, config);
  };
  for (const node of documentRef.querySelectorAll('[data-lang]')) {
    if (node.closest('[data-language-inactive]')) continue;
    // Explicit SSR regions were just reconciled from the authorized target.
    // Public UI catalogues must not erase their private/dynamic model values.
    if (targetDocument && node.closest('[data-language-ssr-region]')) continue;
    const key = node.getAttribute('data-lang'), raw = read(key);
    const renderedBinding = renderedBindings.get(node.tagName + ':' + key);
    if (node.dataset.langFormat === 'ssr' && renderedBinding) {
      // Dynamic headings use the resolved page model, even when the static
      // catalogue contains the generic index label for the same resource.
      if (node.textContent !== renderedBinding.textContent) node.textContent = renderedBinding.textContent;
      continue;
    }
    const tag = node.tagName.toLowerCase();
    // The local player owns its source validation and calls load() exactly
    // once after inspecting all sources. Pre-setting src breaks that check.
    if ((tag === 'source' || tag === 'video') && node.closest('video[data-module-video-local]')) continue;
    const image = tag === 'img' || (tag === 'source' && !node.closest('video, audio'));
    if (image && renderedBinding) {
      // Respect the controller's crops, decorative alt, sizes and validated
      // candidates. A missing target attribute must clear its old translation.
      for (const name of ['alt', 'title', 'width', 'height', 'sizes', 'srcset', 'src']) {
        const value = renderedBinding.getAttribute(name);
        if (value !== null) set(node, name, value);
        else if (node.hasAttribute(name)) node.removeAttribute(name);
      }
      continue;
    }
    if (raw === undefined || raw === null) continue;
    const entry = scalar(raw) ? {text: String(raw)} : raw;
    if (!entry || typeof entry !== 'object' || Array.isArray(entry)) continue;
    if (own(entry, 'text') && typeof entry.text === 'string'
      && !(tag === 'a' && node.querySelector('[data-lang]'))) {
      let text = entry.text;
      const rendered = renderedBindings.get(node.tagName + ':' + key);
      const plainText = node.dataset.langFormat === 'text';
      // Rich modules retain the server renderer's sanitization and generated IDs.
      if (!plainText && rendered && (tag === 'div' || node.getAttribute('role') === 'region')) text = rendered.innerHTML;
      if (node.dataset.langFormat === 'date') {
        const date = new Date(text);
        text = rendered ? rendered.textContent : Number.isNaN(date.valueOf()) ? '' : new Intl.DateTimeFormat(language === 'eu' ? 'eu-ES' : 'es-ES',
          {day:'2-digit', month:'2-digit', year:'numeric', timeZone:'UTC'}).format(date);
      }
      if (plainText) {
        if (node.textContent !== text) node.textContent = text;
      } else if (node.innerHTML !== text) {
        // A translated table must retain the caption ID generated by its renderer.
        const labelId = node.getAttribute('aria-labelledby');
        const labelled = labelId && [...node.querySelectorAll('[id]')].find(child => child.id === labelId);
        const labelTag = labelled?.tagName;
        // Link labels may have a decorative arrow/icon outside the translated label.
        // Preserve those marked ornaments; rich HTML bodies continue through their own wrapper.
        const ornaments = tag === 'a' && !/<[a-z!/]/i.test(text)
          ? [...node.children].filter(child => child.getAttribute('aria-hidden') === 'true') : [];
        if (ornaments.length) node.replaceChildren(documentRef.createTextNode(text), ...ornaments);
        else node.innerHTML = text;
        if (labelTag) {
          const replacement = node.querySelector(labelTag.toLowerCase());
          if (replacement) replacement.id = labelId;
        }
      }
    }
    for (const attribute of ['alt', 'title', 'placeholder', 'content', 'width', 'height']) {
      if (own(entry, attribute)) set(node, attribute, entry[attribute]);
    }
    if (own(entry, 'ariaLabel')) set(node, 'aria-label', entry.ariaLabel);
    if (typeof entry.hidden === 'boolean') node.hidden = entry.hidden;
    if (own(entry, 'href') && ['a', 'link'].includes(tag)) {
      const href = localizedHref(node, key, entry.href);
      if (href !== null) set(node, 'href', href);
    }
    if (image) responsiveAttributes(node, key, entry, read, origin);
    if (own(entry, 'src') && ['img', 'source', 'video', 'iframe'].includes(tag)) {
      const source = tag === 'source' && renderedBinding ? renderedBinding.getAttribute('src') ?? '' : url(entry.src, origin);
      if (source === '' && tag === 'source') node.removeAttribute('src');
      else if (source !== null) set(node, 'src', source);
    }
    if (own(entry, 'value') && (tag === 'option' || node.type === 'hidden')) set(node, 'value', entry.value);
  }
  // Optional projections let native dynamic cards bind their source catalogue directly.
  for (const attribute of ['href', 'src', 'alt', 'title', 'content', 'aria-label', 'datetime']) {
    for (const node of documentRef.querySelectorAll('[data-lang-' + attribute + ']')) {
      if (node.closest('[data-language-inactive]')) continue;
      if (targetDocument && node.closest('[data-language-ssr-region]')) continue;
      const value = read(node.getAttribute('data-lang-' + attribute));
      if (!scalar(value)) continue;
      const resolved = attribute === 'href' ? localizedHref(node, node.getAttribute('data-lang-href'), String(value))
        : attribute === 'src' ? url(String(value), origin) : value;
      if (resolved !== null) set(node, attribute, resolved);
    }
  }
}

export function updateLanguageMetadata(documentRef, config, canonical, language, targetDocument = null) {
  const previous = config.canonical;
  config.canonical = canonical;
  if (targetDocument?.head) {
    const selectors = ['title', 'meta[name="description"]', 'meta[name="robots"]',
      'meta[property^="og:"]', 'meta[property^="article:"]', 'meta[name^="twitter:"]',
      'link[rel="canonical"]', 'link[rel="alternate"][hreflang]'];
    for (const selector of selectors) {
      const sources = [...targetDocument.head.querySelectorAll(selector)];
      const current = [...documentRef.head.querySelectorAll(selector)];
      for (let index = 0; index < Math.max(sources.length, current.length); index++) {
        const replacement = sources[index] ? documentRef.importNode(sources[index], true) : null;
        if (current[index]) {
          if (replacement) current[index].replaceWith(replacement);
          else current[index].remove();
        } else if (replacement) documentRef.head.append(replacement);
      }
    }
    const currentSchemas = [...documentRef.head.querySelectorAll('script[type="application/ld+json"]')];
    const sourceSchemas = [...targetDocument.head.querySelectorAll('script[type="application/ld+json"]')];
    const nonce = currentSchemas[0]?.nonce ?? documentRef.querySelector('script[nonce]')?.nonce;
    for (let index = 0; index < Math.max(sourceSchemas.length, currentSchemas.length); index++) {
      const source = sourceSchemas[index];
      if (!source) { currentSchemas[index]?.remove(); continue; }
      // Only inert JSON-LD text is copied; application scripts/config and assets stay intact.
      const replacement = documentRef.createElement('script');
      replacement.type = 'application/ld+json';
      if (nonce) replacement.nonce = nonce;
      if (source.id) replacement.id = source.id;
      replacement.textContent = source.textContent;
      if (currentSchemas[index]) currentSchemas[index].replaceWith(replacement);
      else documentRef.head.append(replacement);
    }
    config.canonical = documentRef.querySelector('link[rel="canonical"]')?.href ?? canonical;
    return;
  }
  const title = documentRef.title;
  const description = documentRef.querySelector('meta[name="description"]')?.content ?? '';
  const fields = {
    'link[rel="canonical"]': ['href', canonical],
    'meta[property="og:url"]': ['content', canonical],
    'meta[property="og:title"]': ['content', title],
    'meta[property="og:description"]': ['content', description],
    'meta[name="twitter:title"]': ['content', title],
    'meta[name="twitter:description"]': ['content', description],
  };
  for (const [selector, [attribute, value]] of Object.entries(fields)) {
    const node = documentRef.querySelector(selector); if (node) set(node, attribute, value);
  }
  for (const node of documentRef.querySelectorAll('script[type="application/ld+json"]')) {
    let data; try { data = JSON.parse(node.textContent); } catch { continue; }
    const visit = item => {
      if (!item || typeof item !== 'object') return;
      if (item['@type'] === 'WebPage') {
        item.url = canonical; item.inLanguage = language;
        if (typeof item['@id'] === 'string' && previous && item['@id'].startsWith(previous)) item['@id'] = canonical + item['@id'].slice(previous.length);
        if (own(item, 'name')) item.name = title;
        if (own(item, 'headline')) item.headline = title;
        if (own(item, 'description')) item.description = description;
      }
      Object.values(item).forEach(child => { if (child && typeof child === 'object') visit(child); });
    };
    visit(data); node.textContent = JSON.stringify(data);
  }
}
