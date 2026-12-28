import {L,icon,animals,face} from './text.js';
import baratzea from './baratzea.js';
import tailerra from './tailerra.js';
import plaza from './plaza.js';

// Una semilla del número permite reproducir las mismas actividades en la copia de papel.
function dice(seed) {
  let n=seed>>>0;
  return size=>{
    n=(Math.imul(n,1664525)+1013904223)>>>0;
    return Math.floor(n/4294967296*size);
  };
}
export function sums(seed) {
  const rand=dice(seed);
  return ['+','−','+','−','×','÷','×','÷'].map((op,i)=>{
    const a=1+rand([9,9,47,45,5,5,11,11][i]), b=2+rand([8,8,36,39,7,5,10,9][i]);
    switch(op){
      case '+':return [a,op,b,a+b];
      case '−':return [a+b,op,b,a];
      case '×':return [a,op,b,a*b];
      case '÷':return [a*b,op,b,a];
    }
  });
}
const exercises=t=>`<div class="exercise-tools">
  ${pencilAction('check',t)}${pencilAction('restart',t)}
  <span role="status"></span>
</div>`;

function writing(seed,t) {
  const pick=dice(seed);
  const ids=Object.keys(animals);
  const actors=Array.from({length:3},()=>ids.splice(pick(ids.length),1)[0]);
  return `<div class="writing"><h2>${t('Idatzi animalien izenak','Escribe los nombres de los animales')}</h2>
    <div class="copy-words" lang="eu">${actors.map(id=>`<label>
      ${face(id)}<b>${animals[id][0].toUpperCase()}</b>
      <input type="text" spellcheck="false" maxlength="16" autocomplete="off"><i></i>
    </label>`).join('')}</div>${exercises(t)}</div>`;
}
function maths(seed,t) {
  return `<div class="counting" data-count="${seed}">
    <h2>${t('Kalkulatu buruz','Calcula de cabeza')}</h2>
    <p>${t('Hasi batuketekin eta kenketekin. Ausartuko zara azken laurekin ere?',
      'Empieza por las sumas y restas. ¿Te atreves también con las cuatro últimas?')}</p>
    <div class="sums">${sums(seed).map(([a,op,b])=>`<label>
      <span>${a} ${op} ${b} =</span>
      <input type="text" inputmode="numeric" autocomplete="off" maxlength="3">
      <i></i></label>`).join('')}</div>
    ${exercises(t)}
  </div>`;
}
function practice(root,t) {
  const copying=root.classList.contains('writing');
  const values=copying?[...root.querySelectorAll('label b')].map(b=>b.textContent):
    sums(Number(root.dataset.count)).map(op=>op[3]);
  const inputs=[...root.querySelectorAll('input')];
  const status=root.querySelector('[role=status]');
  const check=()=>{
    let score=0;
    for(const [i,input] of inputs.entries()){
      const ok=copying?input.value.trim().toUpperCase()===values[i]:
        /^\d+$/.test(input.value.trim()) && +input.value===values[i];
      if(ok)score++;
      input.setAttribute('aria-invalid',String(!ok));
      input.nextElementSibling.textContent=ok?'✓':'?';
    }
    status.textContent=score===values.length?t('Primeran! Dena ondo!','¡Todo correcto!'):t(`${score} ondo. Saiatu berriro!`,`${score} aciertos. ¡Sigue!`);
  };
  root.querySelector('.check').onclick=check;
  root.querySelector('.reset').onclick=()=>{
    for(const input of inputs){input.value='';input.oninput();}
    inputs[0].focus();
  };
  inputs.forEach((field,i)=>{
    field.oninput=()=>{field.removeAttribute('aria-invalid');field.nextElementSibling.textContent='';status.textContent='';};
    field.onkeydown=e=>{
      if(e.key==='Enter'){e.preventDefault();if(inputs[i+1])inputs[i+1].focus();else check();}
    };
  });
}

// Coordenadas propias de cada ilustración de la escuela, a escala 1536 × 1024.
// El orden determina la escena de las partidas guardadas.
const pictures=[
  {name:'baratzea',details:baratzea,alt:['Piperrak biltzen baratzean','Recogida de pimientos en la huerta']},
  {name:'tailerra',details:tailerra,alt:['Baserri bat egiten tailerrean','Una maqueta de caserío en el taller']},
  {name:'plaza',details:plaza,alt:['Eskolako patioan jolasean','Jugando en el patio de la escuela']},
];
const pictureFor=seed=>pictures[seed%pictures.length];
export const isNextScene=(seed,previous)=>pictureFor(seed)===pictureFor(previous+1);

export function differences(seed) {
  const rand=dice(seed);
  const {details}=pictureFor(seed);
  const order=details.map((_,i)=>i);
  for(let i=order.length-1;i>0;i--){
    const j=rand(i+1);
    [order[i],order[j]]=[order[j],order[i]];
  }
  // Limitar las zonas muy cargadas sin hacer que una diferencia sea obligatoria.
  const counts=[0,0,0,0];
  const selected=[];
  for(const i of order){
    const [x,y]=details[i];
    const quadrant=Number(x>=768)+2*Number(y>=512);
    if(counts[quadrant]>=3)continue;
    counts[quadrant]++;
    selected.push(i);
    if(selected.length===7)break;
  }
  return selected;
}

// La sopa de letras y las siete diferencias comparten estas marcas a lápiz.
export function pencilScore(total) {
  const stars=Array.from({length:total},(_,i)=>`<svg viewBox="0 0 42 42" aria-hidden="true">
    <g transform="rotate(${[-8,6,-3,9,-7,4,-2,7][i]} 21 21)">
      <path class="star-line" d="M20 5Q21 2 23 6L27 15Q33 14 39 16Q36 20 30 25L32 36Q32 39 29 37L21 31L10 37Q8 38 9 34L12 24Q7 21 3 16Q10 14 16 15Z"/>
      <path class="star-ink" pathLength="1" d="M19 17L22 11L17 23L24 15L13 30L30 19L19 28L26 25L28 31"/>
      <path class="star-glint" d="M13 18L18 18L20 14"/>
    </g>
  </svg>`);
  return `<span class="pencil-score"><span class="pencil-stars" aria-hidden="true">${stars.join('')}</span><span class="pencil-number"><svg aria-hidden="true" viewBox="0 0 92 44" preserveAspectRatio="none">
    <path d="M8 21Q24 15 75 13L5 30Q44 21 86 21L15 36L79 29" stroke="#ffe197" stroke-width="8"/>
    <path d="M13 39Q39 34 82 35" stroke="#cf8427" stroke-width="2"/>
  </svg><b>0 / ${total}</b></span></span>`;
}
export function setPencilScore(root,count) {
  const stars=root.querySelectorAll('.pencil-stars svg');
  stars.forEach((star,i)=>star.classList.toggle('filled',i<count));
  const label=count+' / '+stars.length;
  root.querySelector('.pencil-number b').textContent=label;
  return label;
}
const pencilEdge=`<svg class="pencil-edge" viewBox="0 0 175 52" preserveAspectRatio="none" aria-hidden="true">
  <path d="M27 4C72 4 120 1 152 4C179 6 177 45 152 47Q78 50 24 48C-3 47-5 5 27 4Z" stroke-width="2.4"/>
  <path d="M10 15Q15 6 30 7M163 39Q158 46 145 45" stroke-width="1.3"/>
</svg>`;
const replayArrow=`<svg class="replay-arrow" viewBox="0 0 40 40" aria-hidden="true">
  <path d="M8 29C13 39 30 38 35 25C40 8 19 -1 9 12L4 7L3 23L20 20L14 16C21 7 34 15 30 25Q24 38 8 29Z" fill="#ffca55" stroke-width="2.6"/>
  <path d="M7 17L8 13M21 7Q28 6 32 13" stroke="#fffae4" stroke-width="2"/>
</svg>`;
const eraser=`<svg class="pencil-eraser" viewBox="0 0 40 40" aria-hidden="true">
  <path d="M5 22L20 5Q22 2 25 5L35 13Q38 16 35 19L23 33H13L5 27Q2 25 5 22Z" fill="#ffab94" stroke-width="2.5"/>
  <path d="M13 13L20 5Q22 2 25 5L35 13Q38 16 35 19L29 26Z" fill="#94c6df" stroke-width="2.5"/>
  <path d="M8 23L12 18M19 11L23 7" stroke-width="2.7" stroke="#fff9dc"/>
  <path d="M4 35L33 35M32 29L36 27M30 32H33" stroke-width="2.2"/>
</svg>`;

// Los controles del papel se dibujan en una capa aparte para conservar el texto nativo.
export function pencilAction(action,t,attribute='') {
  const [art,label,hook]=action==='check'?[icon('tick'),t('Egiaztatu','Comprobar'),'check']:
    action==='erase'?[eraser,t('Ezabatu','Borrar'),'']:
      [replayArrow,t('Berriro hasi','Reiniciar'),'reset'];
  return `<button type="button" class="pencil-action pencil-${action} ${attribute?'':hook}" ${attribute}>${pencilEdge}${art}${label}</button>`;
}

function scenes(seed,t) {
  const {name,alt,details}=pictureFor(seed);
  const changes=differences(seed);
  const rand=dice(seed^0x75abc1);
  // Mostrar parte de los detalles en ambos dibujos para que no delaten la solución.
  const first=details.map(()=>rand(3)!==0);
  const start=rand(2);
  changes.forEach((i,k)=>first[i]=k%2===start);
  function panel(side){
    return `<div class="scene" role="group" aria-label="${t(`${side+1}. marrazkia`,`Dibujo ${side+1}`)}">
      <img class="garden" src="/assets/egunkaria/art/${name}.webp" width="1536" height="1024" draggable="false" alt="${t(...alt)}">
      ${details.map(([x,y,r,drawing],i)=>{
        const mark=(side && changes.includes(i)?!first[i]:first[i])?drawing:'';
        return `<button type="button" class="spot" data-spot="${i}" aria-pressed="false"
          aria-label="${t(`${i+1}. eremua`,`Zona ${i+1}`)}"
          style="left:${100*x/1536}%;top:${100*y/1024}%;width:${200*r/1536}%">
          ${mark?`<svg viewBox="${x-r} ${y-r} ${2*r} ${2*r}" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${mark}</svg>`:''}</button>`;
      }).join('')}
    </div>`;
  }
  return `<div class="differences" data-find="${seed}">
    <h2>${t('Aurkitu zazpi aldeak','Encuentra las siete diferencias')}</h2>
    <p>${t('Begiratu arretaz bi marrazkiei. Markatu zazpi aldeak.','Compara los dibujos y marca los siete detalles que cambian.')}</p>
    <div class="both-scenes">${panel(0)}${panel(1)}</div>
    <div class="exercise-tools">
      <div class="find-status" role="status" aria-atomic="true">${pencilScore(7)}
        <span class="find-message"></span>
      </div>
      ${pencilAction('restart',t)}
    </div>
  </div>`;
}
function find(root,t) {
  const found=new Set();
  const changes=differences(Number(root.dataset.find));
  const message=root.querySelector('.find-message');
  const hint=document.createElement('span');
  hint.className='find-miss';
  hint.setAttribute('aria-hidden','true');
  hint.textContent='?';
  let dismiss;
  const show=()=>{
    clearTimeout(dismiss);
    hint.remove();
    setPencilScore(root,found.size);
    message.classList.remove('miss');
    message.textContent=found.size===7?t('Zazpiak aurkitu dituzu!','¡Encontraste las siete!'):'';
  };
  root.querySelector('.both-scenes').onclick=e=>{
    if(found.size===7)return;
    let button=e.target.closest('[data-spot]');
    // En pantallas pequeñas, aceptar también un toque cercano al centro del detalle.
    const scene=e.target.closest('.scene');
    if(!scene)return;
    if(!button && scene && e.pointerType==='touch'){
      let nearest=16;
      for(const spot of scene.querySelectorAll('[data-spot]')){
        const rect=spot.getBoundingClientRect();
        const distance=Math.hypot(rect.left+rect.width/2-e.clientX,rect.top+rect.height/2-e.clientY);
        if(distance<nearest){button=spot;nearest=distance;}
      }
    }
    const i=button?Number(button.dataset.spot):-1;
    if(!changes.includes(i)){
      message.classList.add('miss');
      message.textContent=t('Hemen biak berdinak dira.','Aquí los dos dibujos son iguales.');
      // Si el marcador queda fuera de la pantalla, la pista aparece también junto al toque.
      const box=scene.getBoundingClientRect();
      const point=button?.getBoundingClientRect();
      const x=point?point.x+point.width/2:e.clientX;
      const y=point?point.y+point.height/2:e.clientY;
      hint.style.left=`clamp(1.05rem,${100*(x-box.x)/box.width}%,100% - 1.05rem)`;
      hint.style.top=`clamp(1.05rem,${100*(y-box.y)/box.height}%,100% - 1.05rem)`;
      scene.append(hint);
      clearTimeout(dismiss);
      dismiss=setTimeout(()=>hint.remove(),1350);
      return;
    }
    found.add(i);
    root.querySelectorAll(`[data-spot="${i}"]`).forEach(b=>b.setAttribute('aria-pressed','true'));
    show();
  };
  root.querySelector('.reset').onclick=e=>{
    found.clear();
    root.querySelectorAll('[data-spot]').forEach(b=>b.setAttribute('aria-pressed','false'));
    show();
    if(e.detail===0)root.querySelector('[data-spot]').focus();
  };
}
export function challenge(id,lang,seed) {
  const t=(eu,es)=>L(eu,es,lang);
  const draw=id==='widget-maths'?maths:id==='widget-writing'?writing:scenes;
  return `<div class="challenge" lang="${lang}">${draw(seed,t)}</div>`;
}
export function bindChallenges(host) {
  host.querySelectorAll('.challenge').forEach(el=>{
    const t=(eu,es)=>L(eu,es,el.lang);
    const root=el.firstElementChild;
    if(root.matches('[data-find]'))find(root,t);
    else practice(root,t);
  });
}
