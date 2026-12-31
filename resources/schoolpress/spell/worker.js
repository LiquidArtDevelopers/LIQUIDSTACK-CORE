import { loadModule } from './hunspell.js';

const dictionaries = new Map();
let modulePromise;

async function readFile(file) {
  const response = await fetch(new URL(file, import.meta.url), {
    mode: 'same-origin', credentials: 'omit', redirect: 'error', referrerPolicy: 'no-referrer'
  });
  if (!response.ok) throw new Error('spell-dictionary');
  return new Uint8Array(await response.arrayBuffer());
}

async function createDictionary(lang) {
  modulePromise ??= loadModule();
  const [factory, aff, dic] = await Promise.all([
    modulePromise, readFile(lang + '.aff'), readFile(lang + '.dic')
  ]);
  const affPath = factory.mountBuffer(aff, lang + '.aff');
  const dicPath = factory.mountBuffer(dic, lang + '.dic');
  try {
    return factory.create(affPath, dicPath);
  } finally {
    factory.unmount(affPath);
    factory.unmount(dicPath);
  }
}

function dictionary(lang) {
  if (!dictionaries.has(lang)) {
    dictionaries.set(lang, createDictionary(lang).catch(error => {
      dictionaries.delete(lang);
      throw error;
    }));
  }
  return dictionaries.get(lang);
}

const valid = word => typeof word === 'string' && word.length > 0 &&
  word.length <= 100 && !/[\s\u0000-\u001f]/u.test(word);

self.onmessage = async ({ data: { id, method, lang, words } }) => {
  try {
    if (!['eu', 'es'].includes(lang)) throw new Error('spell-lang');
    const engine = await dictionary(lang);
    const result = method === 'suggest'
      ? (valid(words[0]) ? [...new Set(engine.suggest(words[0].normalize('NFC')))].slice(0, 8) : [])
      : words.filter(word => valid(word) && !engine.spell(word.normalize('NFC')));
    self.postMessage({ id, result });
  } catch {
    self.postMessage({ id, result: null });
  }
};
