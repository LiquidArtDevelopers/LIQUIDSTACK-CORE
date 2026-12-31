import {L} from './text.js';
import {pageArrow} from './folio.js';

const reduced=matchMedia('(prefers-reduced-motion: reduce)');

export function rail(key,cards) {
  const arrow=(direction,label)=>`<button class="tray-step ${direction}" aria-label="${label}"
    aria-controls="${key}-cards" hidden>${pageArrow(direction)}</button>`;
  return `<div class="tray-rail" role="group" aria-labelledby="${key}-heading">
    ${arrow('back',L('Aurreko fitxak','Fichas anteriores'))}
    <div class="tray-viewport" id="${key}-cards">
      <div class="${key==='work'?'work':'shelf'}-items">${cards}</div>
    </div>
    ${arrow('next',L('Hurrengo fitxak','Fichas siguientes'))}
  </div>`;
}

function carousel(root,signal) {
  const {gsap,Draggable,InertiaPlugin}=window;
  const viewport=root.querySelector('.tray-viewport');
  const track=viewport.firstElementChild;
  const cards=[...track.children];
  const prev=root.querySelector('.back'), next=root.querySelector('.next');
  track.style.setProperty('--cards',cards.length);
  let stride=0,slots=0,limit=0,drag;
  const clamp=x=>Math.max(0,Math.min(x,limit));
  const snap=x=>clamp(Math.round(x/stride)*stride);
  const arrows=()=>{
    prev.setAttribute('aria-disabled',String(viewport.scrollLeft<2));
    next.setAttribute('aria-disabled',String(viewport.scrollLeft>=limit-2));
  };
  function stop(){
    drag?.tween?.kill();
    gsap?.killTweensOf(viewport,'scrollLeft');
  }
  function go(x) {
    stop();
    const scrollLeft=clamp(x);
    if(reduced.matches || !gsap)viewport.scrollLeft=scrollLeft;
    else gsap.to(viewport,{scrollLeft,duration:.28,ease:'power2.out'});
  }

  // El desplazamiento es nativo y se puede recorrer con Tab o con el panel
  // táctil. Draggable solo toma el gesto horizontal que le cede el puzle.
  const proxy=document.createElement('span');
  proxy.className='tray-proxy';
  proxy.setAttribute('aria-hidden','true');
  root.append(proxy);
  const follow=function(){viewport.scrollLeft=-this.x;};
  function slide(start,event) {
    if(!limit || !Draggable || !gsap || !root.contains(start.target) ||
       event.clientY>viewport.getBoundingClientRect().bottom)return false;
    stop();
    drag?.kill();
    gsap.set(proxy,{x:-viewport.scrollLeft});
    [drag]=Draggable.create(proxy,{
      type:'x',zIndexBoost:false,allowNativeTouchScrolling:false,
      bounds:{minX:-limit,maxX:0},edgeResistance:1,
      inertia:!!InertiaPlugin && !reduced.matches,overshootTolerance:0,
      minDuration:.16,maxDuration:.56,snap:x=>-snap(-x),
      onDrag:follow,onThrowUpdate:follow,
      onDragEnd(){if(!this.isThrowing)go(snap(-this.x));}
    });
    drag.startDrag(start);
    drag.drag(event);
    return true;
  }

  function showCard(card){
    if(!limit)return;
    const index=cards.indexOf(card);
    const first=viewport.scrollLeft/stride;
    if(index<first-.01)go(index*stride);
    else if(index>first+slots-1+.01)go((index-slots+1)*stride);
  }
  function measure(){
    if(!root.clientWidth)return;
    const first=stride?Math.round(viewport.scrollLeft/stride):0;
    slots=Number(getComputedStyle(track).getPropertyValue('--slots'));
    const overflow=cards.length>slots;
    prev.hidden=next.hidden=!overflow;
    limit=overflow?viewport.scrollWidth-viewport.clientWidth:0;
    stride=overflow?limit/(cards.length-slots):0;
    viewport.scrollLeft=clamp(first*stride);
    if(cards.includes(document.activeElement) && document.activeElement.matches(':focus-visible'))showCard(document.activeElement);
    arrows();
  }
  const observer=new ResizeObserver(measure);
  observer.observe(root);
  measure();
  viewport.addEventListener('scroll',arrows,{signal,passive:true});
  viewport.addEventListener('pointerdown',stop,{signal});
  viewport.addEventListener('wheel',stop,{signal,passive:true});
  for(const [arrow,direction] of [[prev,-1],[next,1]]){
    arrow.addEventListener('click',()=>{
      if(limit && arrow.getAttribute('aria-disabled')!=='true')go(snap(viewport.scrollLeft)+direction*stride);
    },{signal});
  }
  viewport.addEventListener('keydown',event=>{
    const index=cards.indexOf(event.target);
    const moves={ArrowLeft:index-1,ArrowRight:index+1,Home:0,End:cards.length-1};
    if(index<0 || !Object.hasOwn(moves,event.key))return;
    event.preventDefault();
    const card=cards[moves[event.key]];
    if(card===event.target)showCard(card);
    else card?.focus({preventScroll:true});
  },{signal});
  viewport.addEventListener('focusin',event=>{
    if(event.target.matches(':focus-visible'))showCard(event.target);
  },{signal});
  return {slide,measure,
    first:()=>root.clientWidth?cards[stride?Math.round(viewport.scrollLeft/stride):0]:null,
    destroy(){observer.disconnect();stop();drag?.kill();}
  };
}

export function mountTrays(picker) {
  const events=new AbortController();
  const fold=picker.querySelector('.shelf-fold');
  const panels=[...fold.children];
  const rails=Array.from(fold.querySelectorAll('.tray-rail'),el=>carousel(el,events.signal));
  let tween;
  function snapshot(){
    const panel=panels.find(el=>!el.hidden && !el.inert);
    return {panel,height:fold.getBoundingClientRect().height,left:panel?.querySelector('.tray-viewport')?.scrollLeft};
  }
  function show(key,departing,after) {
    const height=departing?.height ?? fold.getBoundingClientRect().height;
    tween?.kill();
    const active=panels.find(panel=>panel.id===key+'-shelf');
    const opening=active?.hidden;
    for(const panel of panels){
      panel.inert=panel!==active;
      picker.querySelector('[aria-controls="'+panel.id+'"]').setAttribute('aria-expanded',String(!panel.inert));
      if(!panel.inert)panel.hidden=false;
    }
    rails.forEach(rail=>rail.measure());
    let restore;
    function finish(){
      restore?.();
      for(const panel of panels){
        panel.hidden=panel!==active;
        panel.style.removeProperty('opacity');
      }
      fold.style.removeProperty('height');
      after?.();
    }
    const {gsap}=window;
    if(!gsap || reduced.matches || (!active && !height))return finish();
    // Durante el cierre no debe asomar la lista recalculada ni volver al inicio
    // del carrusel. Si se pulsa otra pestaña, recuperamos sus controles al instante.
    if(departing?.panel){
      const current=panels.find(el=>el.id===departing.panel.id);
      const fresh=[...current.children];
      current.replaceChildren(...departing.panel.children);
      if(departing.left)current.querySelector('.tray-viewport').scrollLeft=departing.left;
      restore=()=>current.replaceChildren(...fresh);
    }
    const target=active?active.offsetHeight+parseFloat(getComputedStyle(active).marginBottom):0;
    gsap.set(fold,{height});
    tween=gsap.timeline({onComplete:finish,onInterrupt:restore});
    tween.to(fold,{height:target,duration:active ? .28 : .22,ease:'power2.inOut'},0);
    for(const panel of panels){
      if(panel.hidden)continue;
      if(panel===active){
        if(opening)gsap.set(panel,{opacity:0});
        tween.to(panel,{opacity:1,duration:.18},.08);
      }else tween.to(panel,{opacity:0,duration:.12},0);
    }
  }
  return {
    show,snapshot,
    first:panel=>rails.map(rail=>rail.first()).find(card=>panel.contains(card) && !card.disabled),
    slide:(start,event)=>rails.some(rail=>rail.slide(start,event)),
    get scrollBehavior(){return reduced.matches?'instant':'smooth';},
    destroy(){events.abort();tween?.kill();rails.forEach(rail=>rail.destroy());}
  };
}
