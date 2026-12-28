import { L, h, locale } from './text.js';
import { pencilScore, setPencilScore, pencilAction } from './challenges.js';

// Los términos de la actividad se mantienen en euskera al cambiar el idioma de la edición.
const themes = [
  ['Baserriko animaliak', 'Los animales del caserío',
    'BEHIA ARDIA ZALDIA OILOA UNTXIA TXERRIA AHUNTZA OILARRA ASTOA AHATEA KATUA TXAKURRA'],
  ['Basoan barrena', 'Un paseo por el bosque',
    'AZERIA URTXINTXA HONTZA TRIKUA OREINA AZKONARRA BASURDEA ZUHAITZA GOROLDIOA PERRETXIKOA HARITZA PAGOA'],
  ['Baratzeko uzta', 'La cosecha de la huerta',
    'PIPERRA TOMATEA TIPULA AZA AZENARIOA LETXUGA BABARRUNA ILARRA KALABAZA BARATXURIA PATATA PORRUA'],
  ['Itsasertzean', 'A la orilla del mar',
    'ITSASOA OLATUA HONDARRA KARRAMARROA KAIOA ITSASARGIA ITSASONTZIA MASKORRA HONDARTZA HARKAITZA PORTUA ARRANTZA'],
  ['Egun bat eskolan', 'Un día en la escuela',
    'ARBELA LIBURUA KOADERNOA ARKATZA MARGOAK GURAIZEAK MOTXILA MAHAIA AULKIA GELAKIDEA JOLASTOKIA IPUINA'],
  ['Begira zerura!', '¡Mira al cielo!',
    'EGUZKIA ILARGIA IZARRA HODEIA EURIA HAIZEA ORTZADARRA ELURRA TXIMISTA TRUMOIA BEHELAINOA TXINGORRA'],
  ['Oria ibaiaren ertzean', 'A orillas del Oria',
    'IBAIA URA ZUBIA IGELA ARRAINA TXALUPA HARRIA AHATEA ZUHAITZA HOSTOA TXORIA SAHATSA'],
  ['Musika gelan', 'En el aula de música',
    'TXISTUA DANBORRA GITARRA PIANOA TXALAPARTA ALBOKA TRIKITIXA BIOLINA FLAUTA PANDEROA ABESTIA ERRITMOA'],
];

const size = 12;
const column = index => index % size;
const row = index => Math.floor(index / size);

// La semilla guardada en la pieza determina el tema, la selección y la cuadrícula.
// No se usa un generador compartido con las demás piezas del periódico.
function build(seed) {
  const [eu, es, vocabulary] = themes[seed % themes.length];
  const random = n => {
    seed = (Math.imul(seed, 1664525) + 1013904223) >>> 0;
    return Math.floor(seed / 4294967296 * n);
  };
  function shuffle(list) {
    for (let i = list.length - 1; i > 0; i--) {
      const j = random(i + 1);
      [list[i], list[j]] = [list[j], list[i]];
    }
    return list;
  }
  const words = shuffle(vocabulary.split(' ')).slice(0,8);
  let board;
  const sorted = [...words].sort((a, b) => b.length - a.length);
  const axes = [[1, 0], [0, 1], [1, 1], [-1, 1]];
  const usedAxes = new Set();
  function place(word, n, offset) {
    for (let a = 0; a < axes.length; a++) {
      const [dx, dy] = axes[(n + a + offset) % axes.length];
      for (const start of shuffle(Array.from(board.keys()))) {
        const x = column(start) + dx * (word.length - 1);
        const y = row(start) + dy * (word.length - 1);
        if (x < 0 || x >= size || y >= size) continue;
        const path = Array.from(word, (_, k) => start + k * (dx + dy * size));
        if (n % 3 === 2) path.reverse();
        if (path.every(p => board[p]) || path.some((p, k) => board[p] && board[p] !== word[k])) continue;
        usedAxes.add(Math.abs(dx + dy * size));
        path.forEach((p, k) => { board[p] = word[k]; });
        return true;
      }
    }
    return false;
  }
  // Volver a probar con otro eje inicial para que las más largas no bloqueen
  // todas las diagonales. El coste no depende de la suerte de los cruces.
  let best;
  for (let attempt = 0; attempt < 8; attempt++) {
    board = Array(size * size);
    usedAxes.clear();
    if (!sorted.every((item,n) => place(item,n,attempt))) continue;
    if (!best || usedAxes.size > best.variety) best = {board, variety:usedAxes.size};
    if (usedAxes.size >= 3) break;
  }
  if (best) {
    board = best.board;
  } else {
    // Siempre caben ocho palabras de hasta doce letras en ocho filas separadas.
    board = Array(size * size);
    const rows = shuffle(Array.from({length:size}, (_, i) => i));
    words.forEach((word, i) => {
      const start = rows[i] * size + random(size + 1 - word.length);
      const path = Array.from(word, (_, k) => start + k);
      if (i % 2) path.reverse();
      path.forEach((p, k) => { board[p] = word[k]; });
    });
  }
  const alphabet = 'AEIOUAEIOUABDEFGHIKLMNOPRSTUXZ';
  for (let i = 0; i < board.length; i++) board[i] ||= alphabet[random(alphabet.length)];
  return {board, words, eu, es};
}

function stroke(a, b, tone) {
  return `<line x1="${column(a)+.5}" y1="${row(a)+.5}" x2="${column(b)+.5}" y2="${row(b)+.5}" class="ws-tone-${tone % 5}"/>`;
}

export function wordGame(seed, lang=locale) {
  const {board, words, eu, es} = build(seed >>> 0);
  const tx = (eu, es) => L(eu, es, lang);
  const cellLabel = (char,i) => char + ', ' + tx(
    `${row(i)+1}. errenkada, ${column(i)+1}. zutabea`, `fila ${row(i)+1}, columna ${column(i)+1}`);
  return `<div class="ws-game" lang="${h(lang)}">
    <div class="ws-layout">
      <div class="ws-intro">
        <div class="ws-heading">
          <strong>${tx('Hizki-zopa','Sopa de letras')}</strong>
        </div>
        <h2 class="ws-title">${h(tx(eu,es))}</h2>
        <p class="ws-guide">${tx('Bilatu zortzi hitzak. Ukitu lehen letra eta azkena, edo arrastatu hatza. Begiratu diagonalean eta atzekoz aurrera ere!',
          'Busca ocho palabras en euskera. Toca la primera letra y la última o arrastra el dedo. ¡Busca también en diagonal y al revés!')}</p>
        <ul class="ws-goals" lang="eu">${words.map((word,i) => `<li data-ws-word="${h(word)}" class="ws-tone-${i%5}">${h(word)}</li>`).join('')}</ul>
      </div>
      <div class="ws-board" role="group" aria-label="${tx('Hizki-zopa. Erabili geziak mugitzeko eta Sartu aukeratzeko.',
        'Sopa de letras. Usa las flechas para moverte y Enter para elegir.')}">
        <svg viewBox="0 0 12 12" aria-hidden="true"></svg>
        ${board.map((letter,i) => `<button type="button" tabindex="-1" data-ws-cell="${i}"
          aria-label="${h(cellLabel(letter,i))}">${h(letter)}</button>`).join('')}
      </div>
      <div class="ws-feedback">
        <div class="ws-score">${pencilScore(words.length)}</div>
        <p role="status" aria-atomic="true"></p>
        ${pencilAction('restart',tx,'data-ws-reset')}
      </div>
    </div>
  </div>`;
}

function bindGame(game) {
  if (game.hasAttribute('data-ws-bound')) return;
  game.setAttribute('data-ws-bound','');
  const tx = (eu,es) => L(eu,es,game.lang);
  const board = game.querySelector('.ws-board');
  const cells = [...board.querySelectorAll('[data-ws-cell]')];
  cells[0].tabIndex = 0;
  const ink = board.querySelector('svg');
  const goals = [...game.querySelectorAll('[data-ws-word]')];
  const status = game.querySelector('[role=status]');
  const reset = game.querySelector('[data-ws-reset]');
  let start = -1, focus = 0, pointer = null, found = 0;
  let marksHTML = '';
  const straight = (a,b) => {
    const dx = column(b)-column(a), dy = row(b)-row(a);
    return !dx || !dy || Math.abs(dx) === Math.abs(dy);
  };
  function position(event) {
    const rect = board.getBoundingClientRect();
    const x = Math.floor(size * (event.clientX - rect.left) / rect.width);
    const y = Math.floor(size * (event.clientY - rect.top) / rect.height);
    return x >= 0 && x < size && y >= 0 && y < size ? y * size + x : -1;
  }
  function focusCell(index) {
    cells[focus].tabIndex = -1;
    focus = index;
    cells[index].tabIndex = 0;
    cells[index].focus({preventScroll:true});
  }
  function trace(a,b) {
    ink.innerHTML = marksHTML + (a < 0 ? '' : stroke(a,b >= 0 && straight(a,b) ? b : a,0));
  }
  function clear(message='') {
    pointer = null;
    start = -1;
    ink.innerHTML = marksHTML;
    status.textContent = message;
  }
  function choose(index) {
    if (found === goals.length) return;
    if (index < 0 || index === start) return clear();
    if (start < 0) {
      start = index;
      trace(start,start);
      status.textContent = tx('Orain ukitu azken letra.','Ahora toca la última letra.');
      return;
    }
    if (!straight(start,index)) return clear(tx('Lotu letrak lerro zuzenean.','Une las letras en línea recta.'));
    const dx = column(index) - column(start), dy = row(index) - row(start);
    const step = Math.sign(dx) + size * Math.sign(dy);
    const letters = Array.from({length:Math.max(Math.abs(dx),Math.abs(dy))+1}, (_,k) => cells[start+k*step].textContent);
    const word = letters.join(''), reverse = letters.reverse().join('');
    const goal = goals.find(g => g.dataset.wsWord === word) || goals.find(g => g.dataset.wsWord === reverse);
    if (!goal) return clear(tx('Saiatu beste lerro batekin.','Prueba con otra línea.'));
    if (goal.classList.contains('is-found')) return clear(tx('Hori aurkitu duzu jada.','Ya has encontrado esa.'));
    goal.classList.add('is-found');
    goal.setAttribute('aria-label',goal.dataset.wsWord + tx(', aurkituta',', encontrada'));
    marksHTML += stroke(start,index,goals.indexOf(goal));
    found++;
    const score = setPencilScore(game,found);
    const complete = found === goals.length;
    game.classList.toggle('is-complete',complete);
    clear(complete ? tx('Bikain! Hitz guztiak aurkitu dituzu!','¡Genial! Has encontrado todas las palabras.')
      : goal.dataset.wsWord + ' ✓  ' + score);
  }

  board.onpointerdown = event => {
    const button = event.target.closest('[data-ws-cell]');
    if (!button || pointer || event.button !== 0 || !event.isPrimary || found === goals.length) return;
    const index = +button.dataset.wsCell;
    pointer = {id:event.pointerId, from:index};
    board.setPointerCapture(event.pointerId);
    focusCell(index);
    trace(start < 0 ? index : start,index);
  };
  board.onpointermove = event => {
    if (pointer?.id === event.pointerId) trace(start < 0 ? pointer.from : start,position(event));
    else if (!pointer && start >= 0 && event.pointerType === 'mouse') trace(start,position(event));
  };
  board.onpointerleave = () => { if (!pointer) trace(start,start); };
  board.onpointerup = event => {
    if (pointer?.id !== event.pointerId) return;
    const end = position(event);
    if (end < 0) return clear();
    if (start < 0 && pointer.from !== end) start = pointer.from;
    pointer = null;
    focusCell(end);
    choose(end);
  };
  board.onlostpointercapture = board.onpointercancel = event => {
    if (pointer?.id === event.pointerId) clear();
  };
  // El clic sin puntero lo genera el teclado o una tecnología de apoyo.
  board.onclick = event => {
    const button = event.target.closest('[data-ws-cell]');
    if (button && event.detail === 0) choose(+button.dataset.wsCell);
  };
  board.onkeydown = event => {
    if (event.key === 'Escape' && (start >= 0 || pointer)) {
      event.preventDefault();
      clear();
      return;
    }
    const index = +event.target.dataset.wsCell;
    const x = column(index), y = row(index);
    const next = {
      ArrowLeft:x ? index-1 : index, ArrowRight:x < size-1 ? index+1 : index,
      ArrowUp:y ? index-size : index, ArrowDown:y < size-1 ? index+size : index,
      Home:event.ctrlKey ? 0 : index-x, End:event.ctrlKey ? cells.length-1 : index-x+size-1,
    }[event.key];
    if (typeof next !== 'number') return;
    event.preventDefault();
    focusCell(next);
    cells[next].scrollIntoView({block:'nearest',inline:'nearest'});
    trace(start,next);
  };
  reset.onclick = () => {
    goals.forEach(g => { g.classList.remove('is-found'); g.removeAttribute('aria-label'); });
    found = 0;
    setPencilScore(game,found);
    marksHTML = '';
    game.classList.remove('is-complete');
    clear(tx('Berriro hasiko gara.','Empezamos de nuevo.'));
    focusCell(0);
    cells[0].scrollIntoView({block:'nearest',inline:'nearest'});
  };
}

export function bindWordGames(host) {
  if (host.matches?.('.ws-game')) bindGame(host);
  host.querySelectorAll('.ws-game').forEach(bindGame);
}
