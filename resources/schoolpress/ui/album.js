import {h,icon,imageOptions,L,albumTopics} from './text.js';
import {pageArrow} from './folio.js';

const perPage=8;
const topics=()=>[
  ['all',L('Guztiak','Todas'),'camera'],
  ...albumTopics().map(t=>[t.id,h(L(t.eu,t.es)),t.art])
];
const normalize=value=>value.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g,'').trim();

export function album() {
  const title=L('Bilatu irudi bat','Busca una imagen');
  return `<div class="picture-picker">
    <div class="picture-filters" role="group" aria-label="${L('Gaiak','Temas')}">
      ${topics().map(([id,name,art])=>`<button type="button" data-topic="${id}">
        <img src="/assets/egunkaria/art/${art}.svg" alt="">${name}</button>`).join('')}
    </div>
    <div class="picture-find"><label>
      <svg viewBox="0 0 32 32" width="26" aria-hidden="true" fill="none" stroke="#304839" stroke-linecap="round" stroke-width="2.6">
        <path d="M21 20L30 28L27 30L19 22Z" fill="#db975e"/>
        <path d="M22 13C22 26 3 26 3 13C3 0 22 0 22 13Z" fill="#d2e8de"/><path d="M7 13Q7 8 12 8" stroke="white"/>
      </svg><input data-find-image type="search" maxlength="80" autocomplete="off" aria-label="${title}" placeholder="${title}"></label>
      <span class="picture-total" role="status"></span></div>
    <div class="album"></div>
    <div class="album-pages">
      <button type="button" data-album-prev aria-label="${L('Aurreko irudiak','Imágenes anteriores')}">${pageArrow('back')}</button>
      <span></span>
      <button type="button" data-album-next aria-label="${L('Hurrengo irudiak','Más imágenes')}">${pageArrow('next')}</button>
    </div>
  </div>`;
}

export function bindAlbum(root,view,selected,mode,onPick,renderCard=null) {
  const picker=root.querySelector('.picture-picker');
  const grid=picker.querySelector('.album');
  const filters=picker.querySelectorAll('[data-topic]');
  const search=picker.querySelector('[data-find-image]');
  const pages=picker.querySelector('.album-pages');
  const prev=pages.querySelector('[data-album-prev]');
  const next=pages.querySelector('[data-album-next]');
  const status=picker.querySelector('.picture-total');
  const options=Object.entries(imageOptions(undefined,'thumb'));
  const attr=mode==='culture'?'data-culture-pick':'data-image';
  if (!topics().some(([id])=>id===view.topic)) view.topic='all';
  view.page??=Math.max(0,Math.floor(options.findIndex(([id])=>id===selected)/perPage));
  search.value=view.search??'';
  function paint() {
    const query=normalize(search.value);
    const matches=options.filter(([, [,alt,label,topic]])=>
      (view.topic==='all'||topic.includes(view.topic)) && (!query || normalize(label+' '+alt).includes(query)));
    const count=matches.length;
    const total=Math.ceil(count/perPage);
    view.page=Math.max(0,Math.min(view.page,total-1));
    const offset=view.page*perPage;
    filters.forEach(button=>button.setAttribute('aria-pressed',String(button.dataset.topic===view.topic)));
    const range=count>perPage?`${offset+1}–${Math.min(count,offset+perPage)} / `:'';
    status.textContent=range+L(`${count} irudi`,count===1?'1 imagen':`${count} imágenes`);
    grid.innerHTML=matches.slice(offset,offset+perPage).map(([id,[file,alt,title]])=>{
      if(renderCard)return renderCard(id);
      return `<button type="button" ${attr}="${h(id)}" aria-pressed="${id===selected}" title="${h(alt)}">
        <img data-school-photo loading="lazy" src="${h(file)}" alt="${h(alt)}" draggable="false"><span>${h(title)}</span>
        ${id===selected?icon('tick'):''}</button>`;
    }).join('') || `<div class="picture-none"><p>${L('Ez dugu irudirik aurkitu.','No hemos encontrado imágenes.')}</p>
      <button type="button" class="secondary" data-reset>${icon('undo')}${L('Ikusi guztiak','Ver todas')}</button></div>`;
    pages.hidden=total<2;
    prev.disabled=view.page===0;
    next.disabled=view.page+1>=total;
    pages.querySelector(':scope > span').textContent=`${view.page+1} / ${total}`;
    if(window.gsap && count && !matchMedia('(prefers-reduced-motion: reduce)').matches)
      gsap.from(grid.children,{opacity:.55,y:4,duration:.15,stagger:.013,clearProps:'opacity,transform'});
  }
  function filter(topic) {
    view.topic=topic;
    search.value=view.search='';
    view.page=0;
    paint();
  }
  function turn(delta) {
    view.page+=delta;
    paint();
    const control=delta<0?prev:next;
    if(control.disabled) (delta<0?next:prev).focus({preventScroll:true});
  }
  filters.forEach(button=>button.onclick=()=>filter(button.dataset.topic));
  search.oninput=()=>{view.search=search.value;view.page=0;paint();};
  prev.onclick=()=>turn(-1);
  next.onclick=()=>turn(1);
  grid.onclick=e=>{
    if(e.target.closest('[data-reset]')){
      filter('all');
      search.focus();
      return;
    }
    const button=e.target.closest(`[${attr}]`);
    if(button)onPick(button.getAttribute(attr));
  };
  paint();
}
