import assert from 'node:assert/strict';
import test from 'node:test';
import { parsePaste } from './paste.mjs';

test('ignores empty lines and handles Windows, Unix, Mac and Unicode line breaks', () => {
    assert.deepEqual(parsePaste(''), []);
    assert.deepEqual(parsePaste(' \t\r\n\n\u00a0'), []);
    assert.deepEqual(parsePaste('  BAT  \r\nBi\rHiru\nLau\u2028Bost\u2029Sei  eta  zazpi'), [
        { type: 'p', value: 'BAT' },
        { type: 'p', value: 'Bi' },
        { type: 'p', value: 'Hiru' },
        { type: 'p', value: 'Lau' },
        { type: 'p', value: 'Bost' },
        { type: 'p', value: 'Sei  eta  zazpi' },
    ]);
});

test('explicit headings retain levels 2 to 6 and reserve H1 for the article title', () => {
    assert.deepEqual(parsePaste('#   Albisteak\n## Ekainak 9\n### Arratsaldean\n#### Jolasa\n##### Abestia\n######\tAmaiera\n####### Testua\nTEXTO SIN MARCA'), [
        { type: 'h2', value: 'Albisteak' },
        { type: 'h2', value: 'Ekainak 9' },
        { type: 'h3', value: 'Arratsaldean' },
        { type: 'h4', value: 'Jolasa' },
        { type: 'h5', value: 'Abestia' },
        { type: 'h6', value: 'Amaiera' },
        { type: 'p', value: '####### Testua' },
        { type: 'p', value: 'TEXTO SIN MARCA' },
    ]);
});

test('groups contiguous list items by kind and removes only the first marker', () => {
    const source = 'Materiala\r\n •\u00a0Papera\r\n  - Kola\n* Arkatza\n+ Zeloa\n1. Ebaki\n2) Itsatsi\n10. # Proba\n◦ Amaitu';
    assert.deepEqual(parsePaste(source), [
        { type: 'p', value: 'Materiala' },
        { type: 'ul', value: 'Papera\nKola\nArkatza\nZeloa' },
        { type: 'ol', value: 'Ebaki\nItsatsi\n# Proba' },
        { type: 'ul', value: 'Amaitu' },
    ]);
});

test('blank lines, paragraphs and headings close the current list', () => {
    assert.deepEqual(parsePaste('- Uno\n \n- Dos\nTexto\n- Tres\n## Parte 2\n- Cuatro\n'), [
        { type: 'ul', value: 'Uno' },
        { type: 'ul', value: 'Dos' },
        { type: 'p', value: 'Texto' },
        { type: 'ul', value: 'Tres' },
        { type: 'h2', value: 'Parte 2' },
        { type: 'ul', value: 'Cuatro' },
    ]);
});

test('preserves ordinary punctuation, empty markers and literal HTML as text', () => {
    const lines = ['#Titular', '1.5 kg', '-3 ºC', '*texto*', '1)', '•', '##', '<h2>Texto</h2>', '<script>throw 1</script>'];
    assert.deepEqual(parsePaste(lines.join('\n')), lines.map(value => ({ type: 'p', value })));
});
