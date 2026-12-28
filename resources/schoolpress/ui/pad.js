import {h,L} from './text.js';

// El tirador queda fuera de la etiqueta y del espacio de escritura.
export function writingPad(name,value,label,placeholder,limit,rows) {
  return `<div class="writing-pad">
    <label for="pad-${name}">${label}</label>
    <div class="pad-page">
      <textarea id="pad-${name}" name="${name}" rows="${rows}" maxlength="${limit}" placeholder="${placeholder}">${h(value)}</textarea>
      <svg class="pad-edge" viewBox="0 0 640 192" preserveAspectRatio="none" aria-hidden="true">
        <path d="M7 2 Q152 0 313 2 T632 1.7 Q638 1 638 7 L638.5 185 Q638 191 632 190 Q470 188 284 190 L6 190 Q1 190 2 185 C1 132 3 48 1.5 7 Q2 1 7 2Z" />
        <path opacity=".5" d="M4 3 Q145 2 282 3 M403 1.5 L636 3 M637 6 L639 175 M631 188 Q401 192 205 189 T4 188 M3.5 186 L1 22" />
      </svg>
    </div>
    <button class="pad-grip" type="button" aria-controls="pad-${name}"
      title="${L('Sakatu edo arrastatu gora eta behera','Pulsa o arrastra hacia arriba y hacia abajo')}">
      <span></span>
      <svg viewBox="0 0 32 34" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M17 3Q13 11 15 29M6 20Q11 25 15 31Q21 27 26 19" stroke-width="2.6"/>
        <path d="M18 5Q15 11 16.8 26M6 18L15 29L25 20" stroke-width="1.3"/>
        <path d="M5 10 8 14M26 9 23 13M2 14 5 16M30 14 26 16" stroke="#ad4926" stroke-width="1.7"/>
      </svg>
    </button>
  </div>`;
}

export function bindPad(host,sizes) {
  const grip=host.querySelector('.pad-grip');
  if(!grip) return;
  const area=host.querySelector('textarea');
  const label=grip.querySelector('span');
  const line=()=>parseFloat(getComputedStyle(area).lineHeight);
  const rows=()=>Math.round(area.clientHeight/line());
  function fit() {
    // En navegadores sin field-sizing el alto se mide al escribir.
    if(sizes[area.name] || CSS.supports('field-sizing','content')) return;
    area.style.height='auto';
    area.style.height=area.scrollHeight+'px';
  }
  function resize(n) {
    if(n!=null) {
      sizes[area.name]=Math.max(3,Math.min(n,40));
      area.style.setProperty('--pad-height',sizes[area.name]+'lh');
    } else {
      delete sizes[area.name];
      area.style.removeProperty('--pad-height');
      fit();
    }
    const text=n!=null?L('Egokitu','Ajustar'):L('Leku gehiago','Más espacio');
    if(label.textContent!==text)label.textContent=text;
    grip.classList.toggle('manual',n!=null);
  }
  area.addEventListener('input',fit);
  resize(sizes[area.name]);

  let drag, moved=false;
  grip.onpointerdown=e=>{
    if(!e.isPrimary || e.button!==0) return;
    moved=false;
    drag={id:e.pointerId,start:e.clientY,rows:rows(),line:line()};
    grip.setPointerCapture(e.pointerId);
  };
  grip.onpointermove=e=>{
    if(drag?.id!==e.pointerId) return;
    const delta=e.clientY-drag.start;
    if(!moved && Math.abs(delta)<drag.line/2) return;
    moved=true;
    resize(drag.rows+Math.round(delta/drag.line));
  };
  grip.onlostpointercapture=()=>{drag=null;};
  grip.onclick=e=>{
    if(moved && e.detail) return;
    resize(sizes[area.name]?null:rows()+3);
  };
  grip.onkeydown=e=>{
    if(e.key!=='ArrowDown' && e.key!=='ArrowUp') return;
    e.preventDefault();
    resize(rows()+(e.key==='ArrowDown'?1:-1));
  };
}
