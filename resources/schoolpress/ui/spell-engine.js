// El texto solo viaja entre esta pestaña y su worker dedicado.
const pending = new Map();
let engine;
let serial = 0;

export function disposeSpellEngine() {
  engine?.terminate();
  engine = undefined;
  for (const { timer, reject } of pending.values()) {
    clearTimeout(timer);
    reject(new Error('spell-unavailable'));
  }
  pending.clear();
}

function start() {
  const instance = new Worker('/assets/egunkaria/spell/worker.js', { type: 'module' });
  instance.onmessage = ({ data: { id, result } }) => {
    const task = pending.get(id);
    if (!task) return;
    clearTimeout(task.timer);
    pending.delete(id);
    if (Array.isArray(result)) task.resolve(result);
    else task.reject(new Error('spell-unavailable'));
  };
  instance.onerror = instance.onmessageerror = disposeSpellEngine;
  return instance;
}

function request(lang, method, words) {
  return new Promise((resolve, reject) => {
    if (!['eu', 'es'].includes(lang)) return reject(new RangeError('spell-lang'));
    if (!words.length) return resolve([]);
    engine ??= start();
    const id = ++serial;
    const timer = setTimeout(disposeSpellEngine, 45000);
    pending.set(id, { resolve, reject, timer });
    engine.postMessage({ id, lang, method, words });
  });
}

export async function misspelled(lang, words) {
  return request(lang, 'check', [...new Set(words)]);
}

export async function suggestions(lang, word) {
  return request(lang, 'suggest', [word]);
}

window.addEventListener('pagehide', disposeSpellEngine);
