import {L,h,face,icon,locale,animals} from './text.js';
import './speech.js';

const maxPairs=50, maxLetters=6000;
const used=pair=>pair.question.trim() || pair.answer.trim();
export const emptyPair=()=>({question:'',answer:''});

// Las ilustraciones se eligen por entrevista, al margen de los perfiles con acceso.
const guests={
  donkey:['Astoa','Burro'], goat:['Ahuntza','Cabra'],
  hedgehog:['Trikua','Erizo'], pony:['Pottoka','Pottoka'],
  dog:['Txakurra','Perro'], duck:['Ahatea','Pato'], ...animals
};
// Los trabajos que antes eligieron el pottoka azul conservan su dibujo.
const nameOf=id=>id==='pony-blue'?L('Pottoka txuri-urdina','Pottoka blanquiazul'):L(...guests[id]);
const guestTitle=()=>L('Nork erantzungo du?','¿Quién va a responder?');
const drawing=id=>id==='donkey'?'<img src="/assets/egunkaria/art/astoa.png" width="116" height="116" alt="">':face(id);
export function guestButton(id) {
  return `<button type="button" class="choose-guest" aria-haspopup="dialog">
    ${drawing(id)}<span><b>${guestTitle()}</b>${nameOf(id)}</span>
    <span class="secondary">${icon('team')} ${L('Aukeratu','Elegir')}</span>
  </button>`;
}

function answerFace(id,editable) {
  if(!editable) return `<span class="speaker" aria-hidden="true">${drawing(id)}</span>`;
  const label=L(`${nameOf(id)}. Aldatu pertsonaia`,`${nameOf(id)}. Cambiar personaje`);
  return `<button type="button" class="speaker" aria-haspopup="dialog" aria-label="${label}" title="${label}">
    ${drawing(id)}${icon('pen')}</button>`;
}

export function bindGuest(host,s,mark,ctx) {
  host.addEventListener('click',e=>{
    const trigger=e.target.closest('.choose-guest,.answer button.speaker');
    if(!trigger) return;
    const d=ctx.modal(`<h2 id="modal-heading">${guestTitle()}</h2>
      <div class="guests">${Object.keys(guests).map(id=>`<button type="button" data-guest="${id}"
        aria-label="${nameOf(id)}" title="${nameOf(id)}" aria-pressed="${id===s.guest}">
        ${drawing(id)}${nameOf(id)}${id===s.guest?icon('tick'):''}</button>`).join('')}</div>`,'guest-dialog');
    d.querySelector('.guests').onclick=ev=>{
      const id=ev.target.closest('[data-guest]')?.dataset.guest;
      if(!id) return;
      d.close();
      if(id===s.guest) return;
      s.guest=id;
      const selector=trigger.matches('.choose-guest')?'.choose-guest':'.answer button.speaker';
      const buttons=[...host.querySelectorAll(selector)];
      const index=buttons.indexOf(trigger);
      buttons.forEach(b=>b.outerHTML=selector==='.choose-guest'?guestButton(id):answerFace(id,true));
      host.querySelectorAll(selector)[index].focus({preventScroll:true});
      mark();
    };
  });
}

// Se omiten los turnos sin empezar al leer, pero se conservan al editar el borrador.
export function missingTurn(pairs) {
  const index=pairs.findIndex(p=>used(p) && (!p.question.trim() || !p.answer.trim()));
  if(index>=0) return {index,field:pairs[index].question.trim()?'answer':'question'};
  return pairs.some(used) ? null : {index:0,field:'question'};
}

const wave='<img class="wave" src="/assets/egunkaria/art/agurra.svg" width="32" height="32" alt="">';
const mic='<img class="mic" src="/assets/egunkaria/art/mikroa.svg" width="24" height="29" alt="">';

function turn(story,field,text,edit,lang,num) {
  if(!edit && !text.trim()) return '';
  const answering=field==='answer';
  const faceHTML=answering?answerFace(story.guest ?? 'donkey',edit):
    `<span class="speaker" aria-hidden="true">${face(story.reporter??story.owner)}</span>`;
  const tag=edit?'label':'div';
  let title, placeholder, caption;
  if(field==='farewell') {
    title=L('Amaierako agurra','Despedida',lang);
    placeholder=L('Eskerrik asko! Hurrengora arte!','¡Muchas gracias! ¡Hasta la próxima!',lang);
    caption=wave+title;
  } else if(answering) {
    title=L(`${num}. erantzuna`,`Respuesta ${num}`,lang);
    placeholder=L('Hemen idatzi erantzuna','Escribe aquí la respuesta',lang);
    caption=L('Erantzuna','Respuesta',lang);
  } else {
    title=L(`${num}. galdera`,`Pregunta ${num}`,lang);
    placeholder=L('Hemen idatzi galdera','Escribe aquí la pregunta',lang);
    caption=mic+title;
  }
  return `<div class="turn ${field}">
    ${faceHTML}
    <${tag} class="speech">
      <azm-speech aria-hidden="true"></azm-speech>
      <span class="turn-title">${caption}</span>
      ${edit?`<textarea rows="1" name="${field}" aria-label="${title}" placeholder="${placeholder}">${h(text)}</textarea>`:
             `<p>${h(text)}</p>`}
    </${tag}>
  </div>`;
}

function exchange(story,pair,index,edit,lang) {
  const num=index+1;
  return `<div class="exchange" data-turn="${index}">
    ${turn(story,'question',pair.question,edit,lang,num)}${turn(story,'answer',pair.answer,edit,lang,num)}
    ${edit?`<button type="button" class="remove-turn" aria-label="${L(`Kendu ${num}. galdera eta erantzuna`,`Quitar la pregunta ${num} y su respuesta`)}">
      ${icon('close')} ${L('Kendu','Quitar')}</button>`:''}
  </div>`;
}

// El cierre pertenece a la entrevista, fuera de la lista de preguntas numeradas.
function closing(s) {
  return `${turn(s,'farewell',s.farewell,true,locale)}
    <button type="button" class="remove-farewell" aria-label="${L('Kendu agurra','Quitar la despedida')}">
      ${icon('close')} ${L('Kendu','Quitar')}</button>`;
}

export function conversation(s,edit=false,lang=locale) {
  const pairs=edit?s.pairs:s.pairs.filter(used);
  const items=pairs.map((p,i)=>exchange(s,p,i,edit,lang)).join('');
  if(!edit) {
    const end=turn(s,'farewell',s.farewell ?? '',false,lang);
    return `<div class="prose dialogue${pairs.length>=4?' long-talk':''}">${items}${end}</div>`;
  }
  return `<div class="dialogue write-talk">
    <div class="exchanges">${items}</div>
    <p class="talk-budget" role="status" hidden></p>
    <div class="talk-actions">
      <button class="pair" type="button">${icon('plus')} ${L('Beste galdera bat','Añadir otra pregunta')}</button>
      <button class="add-farewell" type="button" ${s.showFarewell?'hidden':''}>${wave} ${L('Agurra gehitu','Añadir despedida')}</button>
    </div>
    <div class="farewell-slot">${s.showFarewell?closing(s):''}</div>
  </div>`;
}

export function bindInterview(host,s,mark,ctx) {
  const turns=host.querySelector('.exchanges');
  const more=host.querySelector('.pair');
  const addFarewell=host.querySelector('.add-farewell');
  const slot=host.querySelector('.farewell-slot');
  const counter=host.querySelector('.talk-budget');
  const pairs=s.pairs;
  function size(area) {
    if(CSS.supports('field-sizing','content')) return;
    area.style.height='auto';
    area.style.height=area.scrollHeight+'px';
  }
  function update() {
    const remaining=maxLetters-pairs.reduce((n,p)=>n+[...p.question].length+[...p.answer].length,[...s.farewell].length);
    counter.hidden=remaining>250;
    if(!counter.hidden) counter.textContent=L(`${remaining} karaktere geratzen dira.`,`Quedan ${remaining} caracteres.`);
    more.disabled=pairs.length>=maxPairs || remaining===0;
    addFarewell.disabled=remaining===0;
    return remaining;
  }
  function focus(row) {
    row.querySelector('textarea').focus({preventScroll:true});
    row.scrollIntoView({block:'nearest'});
  }
  host.querySelectorAll('textarea').forEach(size);
  update();
  host.oninput=event=>{
    const area=event.target;
    const source=area.name==='farewell'?s:pairs[area.closest('[data-turn]').dataset.turn];
    const old=source[area.name];
    source[area.name]=area.value;
    if(update()<0) {
      area.value=source[area.name]=old;
      update();
      ctx.notify(L('Elkarrizketak 6.000 karaktere izan ditzake gehienez.','La entrevista admite hasta 6.000 caracteres.'),true);
      return;
    }
    area.removeAttribute('aria-invalid');
    size(area);
    mark();
  };
  function reveal(row) {
    row.querySelectorAll('textarea').forEach(size);
    update();
    focus(row);
    if(window.gsap && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
      gsap.from(row.querySelectorAll('.turn'),{opacity:0,y:8,scale:.97,stagger:.09,duration:.32,
        ease:'back.out(1.7)',clearProps:'transform,opacity'});
    }
  }
  more.onclick=()=>{
    const pair=emptyPair();
    const index=pairs.length;
    pairs.push(pair);
    turns.insertAdjacentHTML('beforeend',exchange(s,pair,index,true,locale));
    mark();
    reveal(turns.lastElementChild);
  };
  addFarewell.onclick=()=>{
    if(s.showFarewell) return;
    s.showFarewell=addFarewell.hidden=true;
    slot.innerHTML=closing(s);
    reveal(slot);
  };
  function confirmRemoval(title,remove) {
    const d=ctx.modal(`<form>
      <h2 id="modal-heading">${title}</h2>
      <div class="actions">
        <button type="button" class="secondary" autofocus>${L('Utzi','Cancelar')}</button>
        <button class="primary">${L('Kendu','Quitar')}</button>
      </div></form>`,'small');
    d.querySelector('.secondary').onclick=()=>d.close();
    ctx.onForm(d,async()=>{d.close();remove();});
  }
  slot.onclick=event=>{
    if(!event.target.closest('.remove-farewell')) return;
    function remove() {
      if(s.farewell) mark();
      s.farewell='';
      s.showFarewell=addFarewell.hidden=false;
      slot.replaceChildren();
      update();
      addFarewell.focus();
    }
    if(!s.farewell.trim()) return remove();
    confirmRemoval(L('Amaierako agurra kendu?','¿Quitar la despedida?'),remove);
  };
  turns.onclick=event=>{
    const button=event.target.closest('.remove-turn');
    if(!button || pairs.length<=1) return;
    const index=Number(button.closest('[data-turn]').dataset.turn);
    function remove() {
      pairs.splice(index,1);
      turns.innerHTML=pairs.map((p,i)=>exchange(s,p,i,true,locale)).join('');
      turns.querySelectorAll('textarea').forEach(size);
      update();
      mark();
      focus(turns.children[Math.min(index,pairs.length-1)]);
    }
    if(!used(pairs[index])) return remove();
    confirmRemoval(L(`Kendu ${index+1}. galdera eta erantzuna?`,`¿Quitar la pregunta ${index+1} y su respuesta?`),remove);
  };
}
