import {L} from './text.js';
import {pencilAction} from './challenges.js';

// Misma semilla en la mesa, en la vista previa y en el papel.
function randomFor(seed) {
  let state = seed >>> 0;
  return limit => {
    state = (Math.imul(state, 1664525) + 1013904223) >>> 0;
    return Math.floor((state / 4294967296) * limit);
  };
}
const range = n => Array.from({length:n}, (_,i) => i);
function shuffle(items, random) {
  for (let i=items.length-1;i>0;i--) {
    const j=random(i+1);
    [items[i],items[j]]=[items[j],items[i]];
  }
  return items;
}

// En 10 × 10 el 0 también es una pista. El único valor vacío es null.
const levels=[
  {size:4,boxRows:2,holes:6,label:['Hasteko','Inicial']},
  {size:6,boxRows:2,holes:17,label:['Erraza','Fácil']},
  {size:9,boxRows:3,holes:43,label:['Ertaina','Medio']},
  {size:10,boxRows:2,holes:58,label:['Zaila','Difícil']},
];
const levelFor=size=>levels.find(level=>level.size===size) || levels[1];

const levelFrame=`<svg viewBox="0 0 92 76" preserveAspectRatio="none" class="level-frame" aria-hidden="true">
  <path class="level-paper" d="M8 6Q42 3 76 5L88 16Q90 38 86 69Q51 72 6 70Q2 47 5 11Q5 7 8 6Z"/>
  <path class="level-fold" d="M76 5L75 17L88 16Z"/>
  <path d="M9 29L9 12L29 9M65 67L82 66L83 52" opacity=".55" stroke-width="1"/>
</svg>`;

export function sudokuOptions(current,lang) {
  return `<fieldset class="sudoku-levels" lang="${lang}">
    <legend>${L('Aukeratu maila','Elige la dificultad',lang)}</legend>
    <div>${levels.map(({size,label})=>`<button type="button" data-sudoku-size="${size}" aria-pressed="${size===current}">
      ${levelFrame}<b>${size} × ${size}</b>${L(...label,lang)}
      <svg viewBox="0 0 28 26" class="level-chosen" aria-hidden="true">
        <path d="M2 14L7 10L11 15Q15 9 24 2L26 6Q18 14 12 24Z" fill="#26664b" stroke="#1f493c" stroke-width="1.7"/>
        <path d="M6 14L10 19M17 11L23 6" stroke="#def5b3" stroke-width="1.5"/>
      </svg></button>`).join('')}</div>
  </fieldset>`;
}

function sudoku(seed,{size,boxRows,holes:target}) {
  const boxCols=size/boxRows;
  const rows=range(size).map(r=>range(size).map(c=>size*r+c));
  const cols=range(size).map(c=>rows.map(row=>row[c]));
  const boxes=range(size).map(b=>range(size).map(i=>
    size*boxRows*Math.floor(b/boxRows)+boxCols*(b%boxRows)+size*Math.floor(i/boxCols)+i%boxCols));
  const cells=range(size*size);
  const groups=cells.map(i=>[rows[Math.floor(i/size)],cols[i%size],
    boxes[boxRows*Math.floor(i/(size*boxRows))+Math.floor((i%size)/boxCols)]]);
  const peers=groups.map(units=>[...new Set(units.flat())]);
  const random=randomFor(seed);
  // Permutar filas y columnas dentro de sus bloques preserva el tablero de cada 6 × 6 anterior.
  const order=band=>shuffle(range(size/band),random).flatMap(b=>shuffle(range(band),random).map(i=>b*band+i));
  const digits=shuffle(range(size).map(i=>size===10?i:i+1),random);
  const r=order(boxRows), c=order(boxCols);
  const answer=r.flatMap(row=>c.map(col=>digits[(boxCols*row+Math.floor(row/boxRows)+col)%size]));
  let clues=answer, best=0;
  for (let attempt=0;attempt<6 && best<target;attempt++) {
    const board=answer.slice();
    let holes=0;
    for (const i of shuffle(cells.slice(),random)) {
      // Cada casilla retirada tiene que poder deducirse al reconstruir en orden inverso.
      if (groups[i].some(g=>g.filter(j=>board[j]!==null).length<=2)) continue;
      const others=new Set(peers[i].filter(j=>j!==i && board[j]!==null).map(j=>board[j]));
      if (others.size!==size-1) continue;
      board[i]=null;
      if (++holes===target) break;
    }
    if (holes>best) { clues=board; best=holes; }
  }
  return {clues,answer,rows,cols};
}

function sudokuHTML(seed,t,level) {
  const {size}=level;
  const {clues,rows}=sudoku(seed,level);
  return `<table class="sudoku-grid" data-size="${size}" style="--side:${size}" aria-label="${t('Sudokua','Sudoku')} ${size} × ${size}"><tbody>
    ${rows.map(row=>`<tr>${row.map(i=>`<td data-index="${i}">${clues[i]??''}</td>`).join('')}</tr>`).join('')}
  </tbody></table>`;
}

function playSudoku(root, t, seed, signal) {
  const level=levelFor(Number(root.querySelector('.sudoku-grid').dataset.size));
  const {size}=level;
  const rangePattern=size===10?'0-9':`1-${size}`;
  const invalid=new RegExp(`[^${rangePattern}]`,'g');
  const {answer,clues,rows,cols}=sudoku(seed,level);
  const controls=root.querySelector('.pastime-controls');
  controls.innerHTML=pencilAction('check',t,'data-sudoku-check')+pencilAction('erase',t,'data-sudoku-clear');
  const status=root.querySelector('.pastime-status');
  const inputs=[];
  for (const td of root.querySelectorAll('td[data-index]')) {
    const i=Number(td.dataset.index);
    if (clues[i]!==null) continue;
    const row=Math.floor(i/size)+1, col=i%size+1;
    const label=t(`${row}. errenkada, ${col}. zutabea`,`Fila ${row}, columna ${col}`);
    td.innerHTML=`<input type="text" inputmode="numeric" pattern="[${rangePattern}]" autocomplete="off" maxlength="1"
      data-cell="${i}" aria-label="${label}">`;
    const input=td.firstElementChild;
    inputs.push(input);
    input.addEventListener('focus',()=>input.select(),{signal});
    input.addEventListener('click',()=>input.select(),{signal});
    input.addEventListener('input',()=>{
      input.value=input.value.replace(invalid,'').slice(-1);
      input.removeAttribute('aria-invalid');
      status.textContent='';
    },{signal});
    input.addEventListener('keydown',e=>{
      const step={ArrowLeft:-1,ArrowRight:1,ArrowUp:-size,ArrowDown:size}[e.key];
      if (!step) return;
      e.preventDefault();
      const line=Math.abs(step)===1?rows[row-1]:cols[col-1];
      for (let j=i+step;line.includes(j);j+=step) {
        const next=inputs.find(el=>Number(el.dataset.cell)===j);
        if (next) { next.focus(); break; }
      }
    },{signal});
  }
  root.querySelector('[data-sudoku-check]').addEventListener('click',()=>{
    let errors=0, blanks=0;
    inputs.forEach(input=>{
      const wrong=input.value!=='' && Number(input.value)!==answer[input.dataset.cell];
      if (!input.value) blanks++;
      if (wrong) errors++;
      input.setAttribute('aria-invalid',String(wrong));
    });
    status.textContent=errors?t('Begiratu azpimarratutako zenbakiak.','Revisa los números subrayados.'):
      blanks?t('Ondo zoaz! Bete falta diren laukiak.','¡Vas bien! Completa las casillas vacías.'):
        t('Primeran! Sudokua osatu duzu.','¡Muy bien! Has completado el sudoku.');
  },{signal});
  root.querySelector('[data-sudoku-clear]').addEventListener('click',()=>{
    inputs.forEach(input=>{input.value='';input.removeAttribute('aria-invalid');});
    status.textContent='';
    inputs[0].focus();
  },{signal});
}

// Los bits 1, 2, 4 y 8 indican pasos abiertos al norte, este, sur y oeste.
const width=10, height=7, last=width*height-1;
const directions=[
  {key:'ArrowUp',bit:1,back:4,step:-width,ok:i=>i>=width},
  {key:'ArrowRight',bit:2,back:8,step:1,ok:i=>i%width<width-1},
  {key:'ArrowDown',bit:4,back:1,step:width,ok:i=>i<=last-width},
  {key:'ArrowLeft',bit:8,back:2,step:-1,ok:i=>i%width>0},
];
export function mazeCells(seed) {
  const random=randomFor(seed), open=Array(last+1).fill(0);
  const stack=[0];
  // Visitar cada casilla una sola vez conecta todo el tablero sin ciclos.
  while (stack.length) {
    const at=stack.at(-1);
    const options=directions.filter(d=>d.ok(at) && open[at+d.step]===0);
    if (!options.length) { stack.pop(); continue; }
    const {bit,back,step}=options[random(options.length)];
    open[at]|=bit;
    open[at+step]|=back;
    stack.push(at+step);
  }
  return {width,height,open};
}

const x=i=>40+(i%width)*32, y=i=>12+Math.floor(i/width)*32;
const point=i=>`${x(i)+16},${y(i)+16}`;

// El centro del dibujo es (0,0), tanto en los mandos como en las dos bocas del laberinto.
const arrowShape='M-14.6-4.8 Q-8-5.3 .4-4.8 L.1-12.1 Q7-7.3 14.8 0 Q8.1 6.1 .2 12.1 L.5 4.7 Q-7.2 5.4-14.7 4.8 Z';
function mazeArrow(i) {
  return `<svg viewBox="-26 -26 52 52" aria-hidden="true" focusable="false">
    <g stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" transform="rotate(${(i-1)*90})">
      <path class="maze-ring" stroke-width="1.8"
        d="M-1-23C12-24 23-14 23-.6S13 23 .5 23C-13 24-23 13-23 0S-14-23 .8-23Z"/>
      <path d="M-21-5Q-18-20-3-21M21 7Q18 17 7 21" fill="none" stroke-width=".85" opacity=".58"/>
      <path d="${arrowShape}" fill="#ffcc57" stroke-width="2.35"/>
      <path d="M-13 1.7L-10 3.2M-10.5.8l4.6 2.4M-6.1 1l4 2M-2 .4l4 2.6M2 7.8l7.8-7M2.4 4.7l4.4-4" stroke="#bc5923" stroke-width="1.3" opacity=".66"/>
      <path d="M-12-2.6Q-8-3-4-2.7M2.7-7.6l5.2 4.2" fill="none" stroke="#fff4ba" stroke-width="1.65"/>
    </g>
  </svg>`;
}

function mazeHTML(seed, t) {
  const {open}=mazeCells(seed);
  const random=randomFor(seed^0x571ab);
  let walls='';
  function line(a,b,horizontal) {
    const bend=(random(19)-9)/10;
    walls+=`M${a} ${b}q${horizontal?`16 ${bend} 32 0`:`${bend} 16 0 32`}`;
  }
  open.forEach((gaps,i)=>{
    if (i<width) line(x(i),y(i),true);
    if (i%width===0 && i!==0) line(x(i),y(i),false);
    if (!(gaps&4)) line(x(i),y(i)+32,true);
    if (!(gaps&2) && i!==last) line(x(i)+32,y(i),false);
  });
  return `<svg class="maze-board" viewBox="0 0 400 248" role="img"
    aria-label="${t('Erlea goian ezkerrean dago eta lorea behean eskuinean.','La abeja sale de arriba a la izquierda y la flor está abajo a la derecha.')}">
    <g fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round">
      <path d="${walls}" stroke-width="2.6"/>
      <g transform="translate(20 27) rotate(-12)" stroke-width="1.65">
        <path d="M-5-3C-22-17-4-24 0-5C4-22 16-13 4-4" fill="#c6e5ea"/>
        <path d="M-15 0Q-3-12 8-4Q16 3 6 8Q-4 12-15 0Z" fill="#f3be42"/>
        <path d="M-9-3Q-11 0-8 5M-4-5Q-7 2-2 8" stroke-width="3"/>
        <path d="M6-4Q5-10 10-11M9-3Q12-8 15-6M6 4Q9 6 11 2"/>
        <circle cx="7" cy="0" r=".7" fill="currentColor"/>
        <path d="M-14 3C-32 19 9 23-5 35C-20 43-22 24-9 30S10 45-7 54" stroke-dasharray="2 4"/>
      </g>
      <g transform="translate(384 220)" stroke-width="1.6">
        <path d="M0-12Q-7-28-3-48M-4-34Q-18-32-14-46Q-4-45-4-34M-3-43Q-3-56 12-58Q13-45-3-43" fill="#8bb17e"/>
        <path d="M-5-6C-10-19 6-21 6-8C18-16 21 1 9 2C22 14 3 19 3 8C-1 22-16 13-8 5C-21 7-19-10-5-6Z" fill="#ed875d"/>
        <circle r="6" fill="#ffd561"/>
        <path d="M-2-2h.2M2-1h.2M0 2h.2" stroke-width="2"/>
      </g>
      <g fill="#ffcc57" stroke-width="3.9">
        <path transform="translate(40 28) scale(.4)" d="${arrowShape}"/>
        <path transform="translate(360 220) scale(.4)" d="${arrowShape}"/>
      </g>
    </g>
  </svg>`;
}

function playMaze(root,t,seed,signal) {
  const svg=root.querySelector('.maze-board');
  const {open}=mazeCells(seed);
  const status=root.querySelector('.pastime-status');
  const controls=root.querySelector('.pastime-controls');
  const labels=[t('Gora','Arriba'),t('Eskuinera','Derecha'),t('Behera','Abajo'),t('Ezkerrera','Izquierda')];
  const buttons=[3,0,2,1].map(i=>`<button type="button" data-maze-step="${i}" aria-label="${labels[i]}">${mazeArrow(i)}</button>`);
  controls.innerHTML=`<span class="maze-arrows">${buttons.join('')}</span>
    ${pencilAction('restart',t,'data-maze-reset')}`;
  svg.setAttribute('tabindex','0');
  svg.setAttribute('role','group');
  svg.setAttribute('aria-keyshortcuts','ArrowUp ArrowRight ArrowDown ArrowLeft');
  svg.insertAdjacentHTML('beforeend',`<g class="maze-pen" aria-hidden="true">
    <polyline fill="none" stroke="#b64022" stroke-width="5" stroke-linejoin="round" stroke-linecap="round"/>
    <circle r="7" stroke="currentColor" stroke-width="2.3" fill="#f3be42"/></g>`);
  const trace=svg.querySelector('polyline'), dot=svg.querySelector('.maze-pen circle');
  const path=[0];
  function draw() {
    const at=path.at(-1);
    trace.setAttribute('points',path.map(point).join(' '));
    dot.setAttribute('cx',x(at)+16);
    dot.setAttribute('cy',y(at)+16);
    const steps=labels.filter((_,i)=>open[at]&directions[i].bit);
    status.textContent=at===last?t('Lortu duzu! Erlea lorera iritsi da.','¡Lo lograste! La abeja ha llegado a la flor.'):
      t(`${Math.floor(at/width)+1}. errenkada, ${at%width+1}. zutabea. `,`Fila ${Math.floor(at/width)+1}, columna ${at%width+1}. `)+steps.join(', ')+'.';
    status.classList.toggle('maze-progress',at!==last);
  }
  function step(direction) {
    const at=path.at(-1);
    if (at===last || !(open[at]&direction.bit)) return false;
    const next=at+direction.step;
    if (next===path.at(-2)) path.pop();
    else path.push(next);
    draw();
    return true;
  }
  svg.addEventListener('keydown',e=>{
    const dir=directions.find(d=>d.key===e.key);
    if (dir) { e.preventDefault(); step(dir); }
  },{signal});
  function follow(e) {
    const p=new DOMPoint(e.clientX,e.clientY).matrixTransform(svg.getScreenCTM().inverse());
    const col=Math.max(0,Math.min(width-1,Math.floor((p.x-40)/32)));
    const row=Math.max(0,Math.min(height-1,Math.floor((p.y-12)/32)));
    const at=path.at(-1);
    if (col!==at%width && row!==Math.floor(at/width)) return;
    const target=row*width+col;
    if (target===at) return;
    const dir=col===at%width?(target>at?2:0):(target>at?1:3);
    while (path.at(-1)!==target && step(directions[dir])) { /* Un tramo recto sin cruzar paredes. */ }
  }
  svg.addEventListener('pointerdown',e=>{
    if (!e.isPrimary || e.button!==0) return;
    svg.focus({preventScroll:true});
    svg.setPointerCapture(e.pointerId);
    follow(e);
  },{signal});
  svg.addEventListener('pointermove',e=>{ if (svg.hasPointerCapture(e.pointerId)) follow(e); },{signal});
  controls.querySelectorAll('[data-maze-step]').forEach(button=>{
    button.addEventListener('click',()=>step(directions[button.dataset.mazeStep]),{signal});
  });
  controls.querySelector('[data-maze-reset]').addEventListener('click',()=>{
    path.length=1;
    draw();
    svg.focus({preventScroll:true});
  },{signal});
  draw();
}

export function pastimeHTML(id,lang,seed,side=6) {
  if (id!=='widget-maze' && id!=='widget-sudoku') return '';
  const code=lang==='es'?'es':'eu';
  const t=(eu,es)=>L(eu,es,code);
  const maze=id==='widget-maze';
  const level=levelFor(side);
  const {size,boxRows}=level;
  const box=`${boxRows} × ${size/boxRows}`;
  const limits=size===10?t('0tik 9ra','del 0 al 9'):t(`1etik ${size}ra`,`del 1 al ${size}`);
  return `<div class="pastime" lang="${code}" data-pastime="${id}" data-seed="${seed>>>0}">
    <div class="pastime-inner">
      <div class="pastime-info">
        <h2>${maze?t('Labirintoa','Laberinto'):t('Sudokua','Sudoku')}${maze?'':` <small>${size} × ${size}</small>`}</h2>
        <p>${maze?t('Eraman erlea loreraino, hormak zeharkatu gabe.','Lleva la abeja hasta la flor sin atravesar las paredes.'):
          t(`Idatzi ${limits} arteko zenbakiak. Ez errepikatu zenbakirik errenkada, zutabe edo ${box} neurriko bloke berean.`,
            `Escribe los números ${limits} sin repetirlos en cada fila, columna o bloque de ${box}.`)}</p>
      </div>
      ${maze?mazeHTML(seed,t):sudokuHTML(seed,t,level)}
    </div>
  </div>`;
}

export function bindPastimes(host) {
  const events=new AbortController();
  const mounted=[];
  host.querySelectorAll('[data-pastime]').forEach(root=>{
    if (root.closest('.print-issue') || root.querySelector('.pastime-controls')) return;
    const t=(eu,es)=>L(eu,es,root.lang);
    const maze=root.dataset.pastime==='widget-maze';
    const info=root.querySelector('.pastime-info');
    info.insertAdjacentHTML('beforeend',`<div class="pastime-live">
      ${maze?`<p>${t('Marraztu bidea hatzarekin edo erabili geziak.','Traza el camino con el dedo o usa las flechas.')}</p>`:''}
      <div class="pastime-controls"></div>
      <p class="pastime-status" role="status" aria-atomic="true"></p></div>`);
    (maze?playMaze:playSudoku)(root,t,Number(root.dataset.seed),events.signal);
    mounted.push(root);
  });
  return ()=>{
    events.abort();
    mounted.forEach(root=>{
      root.querySelectorAll('.pastime-live,.maze-pen,input[data-cell]').forEach(el=>el.remove());
      const svg=root.querySelector('.maze-board');
      if (svg) {
        svg.removeAttribute('tabindex');
        svg.removeAttribute('aria-keyshortcuts');
        svg.setAttribute('role','img');
      }
    });
    mounted.length=0;
  };
}
