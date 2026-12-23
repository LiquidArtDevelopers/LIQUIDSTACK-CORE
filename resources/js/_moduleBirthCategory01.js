// Birth-date ranges are resolved once by PHP. Browser enhancement compares ISO
// dates only; server-side submission must always resolve the policy again.
const instances = new WeakMap();
const isoDate = value => {
  if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return false;
  const [year, month, day] = value.split('-').map(Number);
  const date = new Date(0);
  date.setUTCFullYear(year, month - 1, day);
  return year >= 1 && date.getUTCFullYear() === year && date.getUTCMonth() === month - 1 && date.getUTCDate() === day;
};

export function matchBirthCategory(config, birthDate) {
  if (!birthDate) return { status: 'missing', key: null };
  if (!isoDate(birthDate) || !isoDate(config?.asOf) || birthDate > config.asOf
    || !Array.isArray(config.rules) || config.rules.some(rule => !validRule(rule))) return { status: 'invalid', key: null };
  const matches = config.rules.filter(rule => !rule.empty && (!rule.min || birthDate >= rule.min) && birthDate <= rule.max);
  return matches.length === 1 ? { status: 'matched', key: matches[0].key } : { status: 'unmatched', key: null };
}

function validRule(rule) {
  return typeof rule?.key === 'string' && /^[a-z][a-z0-9_-]{0,63}$/.test(rule.key)
    && (rule.empty === true || (isoDate(rule.max)
      && (rule.min === null || (isoDate(rule.min) && rule.min <= rule.max))));
}

function initialize(element) {
  instances.get(element)?.();
  let config;
  try { config = JSON.parse(element.dataset.birthConfig); } catch { return () => {}; }
  const input = element.querySelector('[data-birth-date]');
  const all = element.querySelector('[data-birth-all]');
  const cards = [...element.querySelectorAll('[data-birth-rule]')];
  const messages = [...element.querySelectorAll('[data-birth-message]')];
  if (!input || !all || !isoDate(config?.asOf) || !Array.isArray(config.rules) || !config.rules.length
    || config.rules.length > 26 || config.rules.some(rule => !validRule(rule))
    || new Set(config.rules.map(rule => rule.key)).size !== config.rules.length
    || new Set(cards.map(card => card.dataset.birthRule)).size !== cards.length
    || cards.length !== config.rules.length || cards.some(card => !config.rules.some(rule => rule.key === card.dataset.birthRule))) return () => {};
  let disposed = false;
  const update = () => {
    const result = input.validity.badInput ? { status: 'invalid', key: null } : matchBirthCategory(config, input.value);
    cards.forEach(card => { card.hidden = result.key !== null && card.dataset.birthRule !== result.key; });
    messages.forEach(message => { message.hidden = message.dataset.birthMessage !== result.status; });
    input.setAttribute('aria-invalid', String(result.status === 'invalid'));
    all.hidden = result.status !== 'matched';
    element.dataset.birthStatus = result.status;
  };
  const showAll = () => { input.value = ''; update(); input.focus(); };
  input.disabled = false;
  input.addEventListener('input', update);
  input.addEventListener('change', update);
  all.addEventListener('click', showAll);
  update();
  const cleanup = () => {
    if (disposed) return;
    disposed = true;
    input.removeEventListener('input', update);
    input.removeEventListener('change', update);
    all.removeEventListener('click', showAll);
    if (instances.get(element) === cleanup) {
      cards.forEach(card => { card.hidden = false; });
      messages.forEach(message => { message.hidden = message.dataset.birthMessage !== 'missing'; });
      input.disabled = true; input.removeAttribute('aria-invalid'); all.hidden = true;
      delete element.dataset.birthStatus;
      instances.delete(element);
    }
  };
  instances.set(element, cleanup);
  return cleanup;
}

export default function initModuleBirthCategory01(root = document) {
  const elements = [...root.querySelectorAll('[data-birth-category]')];
  if (root.matches?.('[data-birth-category]')) elements.unshift(root);
  const cleanups = elements.map(initialize);
  return () => cleanups.forEach(cleanup => cleanup());
}
