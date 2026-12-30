import {t,lang} from './ui.js';
// Local editor only. Keep the requested index width across viewport changes.
export function measurements({reading,read,commit}){
 const toc=reading.querySelector('#toc');
 const clamp=(n,lo,hi)=>Math.min(hi,Math.max(lo,Math.round(n)));
 const gapMin=16,gapMax=128;
 let current=null;
 const tocBounds=()=>{
  const width=reading.clientWidth;
  return {min:164,max:Math.max(164,Math.min(360,Math.floor(width*.38),width-440)),base:clamp(width*.25,180,260)};
 };
 const rail=(kind,label,vertical,min,max)=>{
  const div=document.createElement('div');
  div.className='measureRail '+kind;div.tabIndex=0;
  div.setAttribute('role','slider');div.setAttribute('aria-label',label);
  div.setAttribute('aria-orientation',vertical?'vertical':'horizontal');
  div.setAttribute('aria-valuemin',min);div.setAttribute('aria-valuemax',max);
  div.title=label+t(' · Arrastra o usa las flechas. Doble clic para restablecer.',' · Arrastatu edo erabili geziak. Egin klik bikoitza berrezartzeko.');
  div.lang=lang;return div;
 };
 function value(el,px){
  if(!el)return;
  el.setAttribute('aria-valuenow',px);el.setAttribute('aria-valuetext',px+t(' píxeles',' pixel'));
  el.dataset.px=px+' px';
 }
 function fitIndex(preferred=read().tocWidth){
  if(toc.hidden)return;
  const {min,max,base}=tocBounds();
  const px=clamp(Number.isFinite(preferred)?preferred:base,min,max);
  reading.style.setProperty('--toc-size',px+'px');
  const grip=toc.querySelector('#tocRail');
  if(grip){
   grip.setAttribute('aria-valuemax',max);value(grip,px);
  }
  return px;
 }
 function index(editing){
  if(toc.hidden)return;
  if(editing){
   const {min,max}=tocBounds();
   const grip=rail('indexRail',t('Ancho del índice','Aurkibidearen zabalera'),false,min,max);
   grip.id='tocRail';grip.setAttribute('aria-controls','toc');
   toc.append(grip);
  }
  fitIndex();
 }
 let width=0;
 new ResizeObserver(()=>{
  if(reading.clientWidth!==width){
   width=reading.clientWidth;fitIndex();
  }
 }).observe(reading);
 function setGap(row,px){
  row.style.setProperty('--row-space',px+'px');
  value(row.querySelector('.gapRail'),px);
 }
 function prepareRow(row,model,n,show){
  if(!n)return;
  const base=row.querySelector('h3')?31:row.querySelector('h2')?38:22;
  if(show){
   const grip=rail('gapRail',t('Separación entre las filas '+n+' y '+(n+1),n+'. eta '+(n+1)+'. errenkaden arteko tartea'),true,gapMin,gapMax);
   grip.dataset.base=base;
   row.append(grip);
  }
  if(show||Number.isFinite(model.gapBefore))setGap(row,Number.isFinite(model.gapBefore)?clamp(model.gapBefore,gapMin,gapMax):base);
 }
 function update(grip,n,final=false){
  const row=grip.closest('.row');
  if(row){
   const px=clamp(n??Number(grip.dataset.base),gapMin,gapMax);
   setGap(row,px);
   if(final)commit(row.dataset.row,n==null?null:px);
  }else{
   const px=fitIndex(n);
   if(final)commit(null,n==null?null:px);
  }
 }
 function finish(cancel){
  if(!current)return;
  const {grip,id,initial}=current;current=null;
  grip.classList.remove('resizing');document.body.classList.remove('changingMeasure');
  if(grip.hasPointerCapture(id))grip.releasePointerCapture(id);
  const px=Number(grip.getAttribute('aria-valuenow'));
  if(cancel)update(grip,initial);
  else if(px!==initial)update(grip,px,true);
 }
 reading.addEventListener('pointerdown',e=>{
  const grip=e.target.closest('.measureRail');
  if(!grip||e.button!==0||current||!e.isPrimary)return;
  e.preventDefault();
  const axis=grip.id==='tocRail'?'clientX':'clientY';
  current={grip,id:e.pointerId,axis,origin:e[axis],initial:Number(grip.getAttribute('aria-valuenow'))};
  // A pointer adjustment shouldn't take the selection away from the editor.
  if(!document.activeElement?.isContentEditable)grip.focus({preventScroll:true});
  grip.setPointerCapture(e.pointerId);
  grip.classList.add('resizing');document.body.classList.add('changingMeasure');
 });
 reading.addEventListener('pointermove',e=>{
  if(e.pointerId!==current?.id)return;
  const {grip,axis,origin,initial}=current;
  update(grip,initial+e[axis]-origin);
 });
 for(const type of ['pointerup','pointercancel','lostpointercapture']){
  reading.addEventListener(type,e=>{if(e.pointerId===current?.id)finish(type!=='pointerup')});
 }
 window.addEventListener('blur',()=>finish(true));
 reading.addEventListener('dblclick',e=>{
  const grip=e.target.closest('.measureRail');
  if(grip){e.preventDefault();update(grip,null,true)}
 });
 reading.addEventListener('keydown',e=>{
  if(e.key==='Escape'){finish(true);return}
  const grip=e.target.closest('.measureRail');
  if(!grip||current)return;
  const step=e.shiftKey?10:2;
  const now=Number(grip.getAttribute('aria-valuenow'));
  const keys={ArrowLeft:now-step,ArrowUp:now-step,ArrowRight:now+step,ArrowDown:now+step,
   Home:Number(grip.getAttribute('aria-valuemin')),End:Number(grip.getAttribute('aria-valuemax')),Delete:null};
  if(Object.hasOwn(keys,e.key)){e.preventDefault();update(grip,keys[e.key],true)}
 });
 return {index,prepareRow,cancel:()=>finish(true)};
}
