import assert from 'node:assert/strict';
import test from 'node:test';
import { readFile } from 'node:fs/promises';

const file = new URL('../../../modules/commerce/resources/project/src/js/resources/_commerce.js', import.meta.url);
const script = await readFile(file);
const { initCommercePagination } = await import('data:text/javascript;base64,' + script.toString('base64'));

test('La paginación presenta el primer resultado bajo el menú sin robar el foco al filtrar', () => {
  const results = new EventTarget();
  const scrolls = [];
  const focuses = [];
  const doc = {
    defaultView: {
      location: new URL('https://shop.example/es/catalogo'),
      matchMedia: () => ({ matches: true }),
    },
    querySelector: () => results,
  };
  results.querySelector = () => ({ focus: options => focuses.push(options) });
  const dispose = initCommercePagination(doc, { navigation: { offsetHeight: 64 }, smoother: { scrollTo: (...args) => scrolls.push(args) } });
  function update(url) {
    results.dispatchEvent(Object.assign(new Event('liquidstack:commerce-results-updated'), { detail: { url } }));
  }
  update('?category=carga');
  assert.equal(focuses.length, 0);
  update('?category=carga&page=2');
  assert.deepEqual(focuses, [{ preventScroll: true }]);
  assert.deepEqual(scrolls, [[results, false, 'top 84px']]);
  update('?category=carga');
  assert.equal(focuses.length, 2);
  update('?category=carga&page=2');
  update('?q=Ford');
  assert.equal(focuses.length, 3);
  dispose();
  update('?q=Ford&page=2');
  assert.equal(focuses.length, 3);
});
