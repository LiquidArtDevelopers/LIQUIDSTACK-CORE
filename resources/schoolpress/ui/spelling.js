import {h,L,icon} from './text.js';

const selector='input[name="title"], input[name="bookTitle"], textarea, [data-culture-text]';
const read=field=>field.isContentEditable ? field.textContent : field.value;

// Los índices del DOM y de los campos de texto usan unidades UTF-16.
function words(field) {
  const tokens=read(field).matchAll(/(?:https?:\/\/|www\.)\S+|\S+@\S+|([\p{L}\p{M}\d_]+)/giu);
  const items=[];
  for(const match of tokens) {
    const word=match[1];
    if(!word || word.length<2 || word.length>100 || /[\d_]/u.test(word) ||
       /^\p{Lu}{2,6}$/u.test(word)) continue;
    items.push({field,word,start:match.index,end:match.index+word.length});
  }
  return items;
}

// El resaltado nativo permite pintar el texto editable sin introducir etiquetas
// dentro de los párrafos. Tampoco altera el cursor al partir un párrafo.
function textRange({field,start,end}) {
  const walker=document.createTreeWalker(field,NodeFilter.SHOW_TEXT);
  const range=new Range();
  let offset=0;
  while(walker.nextNode()) {
    const node=walker.currentNode, next=offset+node.length;
    if(start>=offset && start<next)range.setStart(node,start-offset);
    if(end<=next){range.setEnd(node,end-offset);return range;}
    offset=next;
  }
}

// Los input y textarea no admiten rangos. Una capa transparente, con el mismo
// tamaño interior y desplazamiento, solo dibuja los trazos sobre las palabras.
function mirror(field,items) {
  const copy=document.createElement('span');
  copy.className='spell-mirror';
  copy.inert=true;
  copy.setAttribute('aria-hidden','true');
  let offset=0;
  for(const item of items) {
    const line=document.createElement('span');
    line.className='spell-line';
    line.textContent=item.word;
    copy.append(field.value.slice(offset,item.start),line);
    item.target=line;
    offset=item.end;
  }
  copy.append(field.value.slice(offset),'\u200b');
  field.after(copy);
  return copy;
}

function fitCopy({field,copy}) {
  if(!copy)return;
  const css=getComputedStyle(field);
  for(const key of ['font','letterSpacing','lineHeight','wordSpacing','textAlign','textIndent','overflowWrap','wordBreak','tabSize','padding','direction'])
    copy.style[key]=css[key];
  const single=field.tagName==='INPUT';
  // En Chrome los input descuentan el relleno horizontal en clientWidth.
  const x=single ? parseFloat(css.borderLeftWidth)+parseFloat(css.paddingLeft) : field.clientLeft;
  const width=single ? field.offsetWidth-x-parseFloat(css.paddingRight)-parseFloat(css.borderRightWidth) : field.clientWidth;
  if(single)copy.style.paddingInline='0';
  Object.assign(copy.style,{
    whiteSpace:single?'pre':'pre-wrap',
    left:(field.offsetLeft+x)+'px',top:(field.offsetTop+field.clientTop)+'px',
    width:width+'px',height:field.clientHeight+'px'
  });
  copy.scrollTo(field.scrollLeft,field.scrollTop);
}

function replaceWord({field,start,end},choice) {
  const text=read(field);
  const {scrollLeft,scrollTop}=field;
  field.focus({preventScroll:true});
  if(field.isContentEditable) {
    field.textContent=text.slice(0,start)+choice+text.slice(end);
    getSelection().setPosition(field.firstChild,start+choice.length);
  } else {
    field.setRangeText(choice,start,end,'end');
  }
  field.dispatchEvent(new InputEvent('input',{bubbles:true,inputType:'insertReplacementText',data:choice}));
  field.scrollTo(scrollLeft,scrollTop);
}

export function bindSpelling(content,lang) {
  if(!content.querySelector(selector) || !['eu','es'].includes(lang))return ()=>{};
  const controller=new AbortController();
  const {signal}=controller;
  const fields=new Map(), cache=new Map();
  const lines=globalThis.Highlight && CSS.highlights ? new Highlight() : null;
  const resize=new ResizeObserver(entries=>{
    for(const entry of entries)fitCopy(fields.get(entry.target) || {});
  });
  const button=document.createElement('button');
  button.type='button';
  button.dataset.spelling='';
  button.hidden=true;
  button.setAttribute('aria-haspopup','dialog');
  button.innerHTML=icon('pen')+L('Hitzak berrikusi','Revisar palabras')+' <b></b>';
  content.append(button);
  let popup, anchor, timer, version=0;

  function close() {
    popup?.remove();
    popup=null;
    anchor=null;
  }
  function clear(record) {
    record.copy?.remove();
    record.copy=null;
    for(const item of record.items)if(item.target && record.field.isContentEditable)lines?.delete(item.target);
    record.items=[];
    record.text=null;
  }
  function release(record) {
    const {field,previous}=record;
    clear(record);
    resize.unobserve(field);
    if(previous===null)field.removeAttribute('spellcheck');
    else field.setAttribute('spellcheck',previous);
    fields.delete(field);
  }
  function draw(record,items) {
    clear(record);
    const {field}=record;
    record.text=read(field);
    record.items=items;
    if(!items.length)return;
    if(field.isContentEditable) {
      for(const item of items) {
        item.target=textRange(item);
        if(item.target)lines?.add(item.target);
      }
    } else {
      record.copy=mirror(field,items);
      fitCopy(record);
    }
  }
  function count() {
    let n=0;
    for(const record of fields.values())n+=record.items.length;
    button.hidden=!n;
    button.querySelector('b').textContent=n;
  }
  function schedule() {
    version++;
    clearTimeout(timer);
    timer=setTimeout(()=>check(version),360);
  }
  async function check(seq) {
    const changed=new Map(), pending=new Set();
    for(const record of fields.values()) {
      if(record.text===read(record.field))continue;
      const candidates=words(record.field);
      changed.set(record,candidates);
      for(const {word} of candidates)if(!cache.has(word))pending.add(word);
    }
    try {
      if(pending.size) {
        const {misspelled}=await import('./spell-engine.js');
        const list=Array.from(pending);
        for(let i=0;i<list.length;i+=200) {
          if(seq!==version || signal.aborted)return;
          const part=list.slice(i,i+200);
          const errors=new Set(await misspelled(lang,part));
          for(const word of part)cache.set(word,errors.has(word));
        }
      }
      if(seq!==version || signal.aborted || !content.isConnected)return;
      if(lines)CSS.highlights.set('azm-spell',lines);
      changed.forEach((items,record)=>draw(record,items.filter(item=>cache.get(item.word))));
      count();
    } catch {
      // Si falla la descarga del diccionario se conserva la escritura normal.
      cleanup();
    }
  }

  function position() {
    if(!popup)return;
    const rect=anchor.getBoundingClientRect();
    const view=window.visualViewport;
    const left=view?.offsetLeft||0, top=view?.offsetTop||0;
    const width=view?.width||innerWidth, height=view?.height||innerHeight;
    popup.style.maxHeight=Math.max(100,height-16)+'px';
    const x=rect.left+(rect.width-popup.offsetWidth)/2;
    const y=rect.bottom+8+popup.offsetHeight<=top+height ? rect.bottom+8 : rect.top-popup.offsetHeight-8;
    popup.style.left=Math.max(left+8,Math.min(x,left+width-popup.offsetWidth-8))+'px';
    popup.style.top=Math.max(top+8,y)+'px';
  }
  async function show(item,fromButton=false) {
    const {field,word,start,end}=item;
    const record=fields.get(field);
    const valid=()=>content.contains(field) && record.items.includes(item) && record.text===read(field);
    close();
    if(!valid())return;
    anchor=fromButton?button:item.target;
    const card=popup=document.createElement('div');
    card.className='spell-card';
    card.setAttribute('role','dialog');
    card.setAttribute('aria-label',L('Hitz hau berrikusi','Revisar esta palabra'));
    card.innerHTML='<div>'+icon('pen')+'<strong>'+h(word)+'</strong><button type="button" data-spell-close aria-label="'+
      L('Itxi','Cerrar')+'">'+icon('close')+'</button></div><div class="spell-choices" role="status">'+
      L('Bilatzen…','Buscando…')+'</div><button type="button" data-spell-ignore>'+icon('tick')+
      L('Ondo dago','Está bien así')+'</button>';
    document.body.append(card);
    position();
    const restore=()=>{close();(fromButton && !button.hidden ? button : field).focus({preventScroll:true});};
    card.querySelector('[data-spell-close]').onclick=restore;
    card.querySelector('[data-spell-ignore]').onclick=()=>{
      if(valid()) {
        cache.set(word,false);
        for(const entry of fields.values()) {
          if(entry.items.some(i=>i.word===word))draw(entry,entry.items.filter(i=>i.word!==word));
        }
        count();
      }
      restore();
    };
    card.onkeydown=event=>{
      if(event.key==='Escape'){event.preventDefault();restore();}
    };
    if(fromButton)card.querySelector('button').focus({preventScroll:true});
    const options=card.querySelector('.spell-choices');
    let alternatives;
    try {
      const {suggestions}=await import('./spell-engine.js');
      alternatives=await suggestions(lang,word);
    } catch {alternatives=[];}
    if(card!==popup || !valid())return;
    options.replaceChildren();
    for(const text of alternatives.slice(0,4)) {
      if(field.maxLength>=0 && record.text.length-end+start+text.length>field.maxLength)continue;
      const choice=document.createElement('button');
      choice.type='button';
      choice.textContent=text;
      choice.dataset.spellChoice=text;
      choice.onclick=()=>{
        close();
        if(valid())replaceWord(item,text);
      };
      options.append(choice);
    }
    if(!options.childElementCount)options.textContent=L('Begiratu nola idatzi duzun.','Revisa cómo lo has escrito.');
    position();
  }

  // Los bocadillos y los párrafos de las reseñas cambian sin repintar la hoja.
  function sync() {
    close();
    for(const record of fields.values())if(!content.contains(record.field))release(record);
    for(const field of content.querySelectorAll(selector)) {
      if(fields.has(field))continue;
      fields.set(field,{field,items:[],previous:field.getAttribute('spellcheck')});
      field.spellcheck=false;
      resize.observe(field);
    }
    count();
    schedule();
  }
  const observer=new MutationObserver(changes=>{
    if(changes.some(change=>[...change.addedNodes,...change.removedNodes]
      .some(node=>node.nodeType===1 && (node.matches(selector)||node.querySelector(selector)))))sync();
  });
  observer.observe(content,{childList:true,subtree:true});
  content.addEventListener('input',event=>{
    const record=fields.get(event.target);
    if(!record)return;
    close();
    clear(record);
    count();
    schedule();
  },{signal});
  content.addEventListener('click',event=>{
    const record=fields.get(event.target);
    if(!record)return;
    const {clientX:x,clientY:y}=event;
    const item=record.items.find(i=>i.target && Array.from(i.target.getClientRects())
      .some(r=>x>=r.left-3 && x<=r.right+3 && y>=r.top-5 && y<=r.bottom+5));
    if(item)show(item);
  },{signal});
  button.onclick=()=>{
    for(const field of content.querySelectorAll(selector)){
      const first=fields.get(field)?.items[0];
      if(first)return show(first,true);
    }
  };
  document.addEventListener('pointerdown',event=>{if(!popup?.contains(event.target))close();},{signal});
  document.addEventListener('focusin',event=>{
    if(popup && !popup.contains(event.target) && !fields.has(event.target))close();
  },{signal});
  content.addEventListener('keydown',close,{signal});
  window.addEventListener('scroll',event=>{
    fields.get(event.target)?.copy?.scrollTo(event.target.scrollLeft,event.target.scrollTop);
    // Al llegar con Tab el navegador puede desplazar la hoja al abrir la ficha.
    if(popup && !popup.contains(event.target)){
      const rect=anchor.getBoundingClientRect();
      if(rect.top>innerHeight || rect.bottom<0 || fields.has(event.target))close();
      else position();
    }
  },{signal,capture:true,passive:true});
  window.addEventListener('resize',position,{signal});
  sync();

  function cleanup() {
    controller.abort();
    observer.disconnect();
    resize.disconnect();
    clearTimeout(timer);
    close();
    button.remove();
    for(const record of fields.values())release(record);
    if(lines && CSS.highlights.get('azm-spell')===lines)CSS.highlights.delete('azm-spell');
  }
  return cleanup;
}
