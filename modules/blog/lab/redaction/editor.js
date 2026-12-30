import {validateComposition} from './document.js';
import {canMount,contentLanguage,embedded,lang,prepareInterface,readOnly,t} from './ui.js';
import {measurements} from './measurements.js';
import { icon, mediaRoot, photo, photoData } from './assets.js';
import {choosePhoto} from './media.js';
import {showVideo,videoDialog,observeVideos,youtubeId} from './video.js';
import { move, resize } from './layout.js';
import {editor,plainDoc,textOf,paint,format,formats,addPhoto,takePhoto,readClipboard} from './rich.js';

if(canMount())startEditor();

function startEditor(){
let initialized=!embedded;
const views=new Map();
const viewFor=()=>views.get(selected);

const $ = s=>document.querySelector(s);
prepareInterface();
const paper=$('#flow'), dialog=$('#dialog'), form=$('#form'), title=$('#title');
const saved=$('#saved');
observeVideos(paper);

$('#photo').hidden=!mediaRoot();
const settings=document.documentElement.dataset;
const article=document.querySelector('main article');
article.lang=contentLanguage;
if(settings.sectionLabel)$('#kicker').textContent=settings.sectionLabel;

const more={
 copy:'M8 8h13v13H8zM15 5V3H3v12h2',
 paste:'M8 5H5v16h14V5h-3M8 3h8v4H8zM9 12h6M9 16h6',
 list:'M8 6h13M8 12h13M8 18h13 M3 6h.6M3 12h.6M3 18h.6',
 numbers:'M9 6h12M9 12h12M9 18h12M3 4h1v4M2 12c0-2 3-2 3 0l-3 3h3M2 18h3l-2 2c2-1 3 2-1 2',
 index:'M4 5h16M8 10h12M8 15h12M4 20h16'
};
for(const el of document.querySelectorAll('[data-icon]')){
 let name=el.dataset.icon;
 el.insertAdjacentHTML('afterbegin',more[name]?'<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round"><path d="'+more[name]+'"/></svg>':icon(name));
}
function el(tag,cl,txt){
 const item=document.createElement(tag);
 if(cl)item.className=cl;
 if(txt!==undefined)item.textContent=txt;
 return item;
}
// The host expands the existing canvas. Reparenting the frame would lose the draft.
const focusMode=$('#focusMode');
if(embedded){
 let expanded=false;
 function updateFocusButton(){
  const label=expanded?t('Restaurar panel','Panela berrezarri'):t('Ampliar editor','Zabaldu editorea');
  focusMode.title=expanded?label+' (Esc)':label;
  focusMode.setAttribute('aria-label',label);
  focusMode.setAttribute('aria-pressed',String(expanded));
  focusMode.querySelector('span').textContent=expanded?t('Restaurar','Berrezarri'):t('Ampliar','Zabaldu');
  focusMode.querySelector('path').setAttribute('d',expanded
    ? 'M9 3v6H3m12-6v6h6M3 15h6v6m6 0v-6h6'
    : 'M9 4H4v5m11-5h5v5M4 15v5h5m6 0h5v-5');
 }
 focusMode.onclick=()=>window.dispatchEvent(new Event('liquidstack:blog-focus-toggle'));
 window.addEventListener('liquidstack:blog-focus-state',event=>{
  expanded=event.detail===true;
  updateFocusButton();
 });
 updateFocusButton();
 focusMode.hidden=false;
 window.addEventListener('keydown',event=>{
  if(event.key==='Escape'&&expanded&&!event.defaultPrevented&&!event.repeat&&!dialog.open&&!drag){
   event.preventDefault();
   window.dispatchEvent(new Event('liquidstack:blog-focus-toggle'));
  }
 },true);
}
const unique=()=>crypto.randomUUID();
const node=(type,value)=>({type,value,id:unique()});
const line=(items,widths=[100])=>({id:unique(),items,widths});
const list=t=>t==='ol'||t==='ul';
const items=d=>d.sections[0].rows.flatMap(r=>r.items);
const all=d=>d.sections[0].rows;
const rich=(...parts)=>node('rich',plainDoc(parts.map(([type,value])=>({type,value}))));
const fresh=()=>({
 title:'',toc:false,sections:[{id:'owner',rows:[line([rich(['p',''])])]}]
});
let doc=fresh(), mode=readOnly?'preview':'write', timer, drag, pending, typing=null, lastInput=0;
let selected=items(doc)[0].id;
const history=[],future=[];
const active=(d=doc,id=selected)=>items(d).find(i=>i.id===id);
const findRow=(d=doc,id=selected)=>all(d).find(r=>r.items.some(i=>i.id===id));
const cell=id=>document.getElementById('b-'+id);
const label=i=>(i.type==='video'?i.value.title:i.type==='img'?(photoData(i.value).title || photoData(i.value).alt):textOf(i.value).trim()||t('Texto vacío','Testu hutsa')).slice(0,65);
const writing=()=>mode==='write';
const small=()=>matchMedia('(max-width:720px)').matches;
const say=text=>{clearTimeout(timer);$('#note').textContent=text;$('#note').hidden=false;timer=setTimeout(()=>$('#note').hidden=true,2700)};
const updateHistory=()=>{
 if(readOnly)return;
 $('#undo').disabled=!history.length||mode==='preview';
 $('#redo').disabled=!future.length||mode==='preview';
};
const widthInput=$('#width');
const readout=$('#readout');
function applyWidth(value){
 const width=Number.isFinite(value)?Math.min(1120,Math.max(680,value)):900;
 document.documentElement.style.setProperty('--reading-width',width+'px');
 widthInput.value=width;readout.value=width+' px';
 widthInput.setAttribute('aria-valuetext',width+t(' píxeles',' pixel'));
}
widthInput.oninput=()=>applyWidth(Number(widthInput.value));
widthInput.onchange=()=>{
 const width=Number(widthInput.value);
 if(width!==(doc.width??900)){snapshot();doc.width=width;save()}
};
// The host owns persistence. Never share unpublished drafts across users or posts.
function save(){
 if(saved)saved.textContent=t('Sin guardar','Gorde gabe');
 updateHistory();
 window.dispatchEvent(new Event('liquidstack:blog-change'));
}
function snapshot(item=null){
 const now=Date.now();
 if(!item||typing!==item||now-lastInput>950){
  history.push({doc:structuredClone(doc),selected});if(history.length>60)history.shift();
 }
 typing=item;lastInput=now;future.length=0;
}
function change(next,id=selected,focus=false,off=0){
 if(next===doc)return;
 snapshot();doc=next;selected=active(doc,id)?id:items(doc)[0].id;
 save();draw();if(focus)focusItem(selected,off);
}
function restore(from,to){
 if(!from.length||mode==='preview')return;
 to.push({doc,selected});({doc,selected}=from.pop());typing=null;save();draw();
}
$('#undo').onclick=()=>restore(history,future);
$('#redo').onclick=()=>restore(future,history);
function updateToolbar(){
 const view=viewFor(),activeTypes=view?formats(view):new Set();
 for(const b of document.querySelectorAll('[data-type]')){
  b.disabled=!view||document.activeElement===title;
  b.setAttribute('aria-pressed',String(activeTypes.has(b.dataset.type)));
 }
}
function select(id){
 if(readOnly)return;
 selected=id;
 for(const n of paper.querySelectorAll('.cell'))n.classList.toggle('selected',n.dataset.id===id&&mode!=='preview');
 updateToolbar();$('#remove').disabled=!active();
}
const sizes=measurements({
 reading:$('#reading'),read:()=>doc,
 commit:(rowId,px)=>{
  const target=rowId?all(doc).find(row=>row.id===rowId):doc;
  const field=rowId?'gapBefore':'tocWidth';
  if(!target||(target[field]??null)===px)return;
  snapshot();
  if(px===null)delete target[field];else target[field]=px;
  save();
 }
});
function outline(){
 const toc=$('#toc');
 toc.hidden=!doc.toc;
 if(!readOnly)$('#index').setAttribute('aria-pressed',String(doc.toc));
 if(!doc.toc){toc.replaceChildren();return}
 const opened=toc.firstChild?.open??true;
 const details=el('details');details.open=opened;const heading=el('summary',null,settings.indexLabel||t('En este artículo','Artikulu honetan'));heading.lang=lang;details.append(heading);
 const links=el('ol');let major=0,minor=0;
 for(const [n,h] of [...paper.querySelectorAll('h2,h3')].entries()){
  if(!h.textContent.trim())continue;
  const id='atal-'+n;
  if(h.id!==id)h.id=id;
  const nested=h.tagName==='H3'&&major>0;
  if(nested)minor++;else {major++;minor=0}
  const number=nested?major+'.'+minor:String(major).padStart(2,'0');
  const li=el('li',nested?'minor':''),a=el('a');a.href='#'+id;
  a.append(el('span','number',number),el('span',null,h.textContent.trim()));
  li.append(a);links.append(li);
 }
 if(!links.childElementCount){
  if(mode==='preview'){toc.hidden=true;toc.replaceChildren();return}
  details.append(el('p',null,t('Añade un H2 o H3 para verlo aquí.','Gehitu H2 edo H3 bat hemen ikusteko.')));
 }else details.append(links);
 toc.replaceChildren(details);sizes.index(mode!=='preview');
}
function pencil(i){
 const button=el('button','edit-media');
 button.type='button';button.lang=lang;
 button.title=i.type==='video'?t('Editar vídeo','Editatu bideoa'):t('Editar foto','Editatu argazkia');
 button.setAttribute('aria-label',button.title);
 button.setAttribute('aria-haspopup','dialog');
 button.innerHTML=icon('pencil');
 button.onclick=e=>{
  e.stopPropagation();
  select(i.id);
  editMedia(i.id,button.closest('figure'));
 };
 return button;
}
function paintText(block,i){
 if(i.type==='video'){
  showVideo(block,i.value,mode);
  if(mode!=='preview')block.append(pencil(i));
  return;
 }
 if(i.type==='img'){
  const img=el('img'),data=photoData(i.value);
  const src=photo(data);if(src)img.src=src;
  img.alt=data.alt;img.draggable=false;
  if(data.title)img.title=data.title;
  block.append(img);
  if(data.caption)block.append(el('figcaption',null,data.caption));
  if(mode!=='preview')block.append(pencil(i));
  return;
 }
 if(!writing()){
  paint(block,i.value);
  if(mode==='layout')for(const figure of block.querySelectorAll('figure[data-photo]'))figure.append(pencil(i));
  return;
 }
 const view=editor(block,i.value,(value,separate)=>{
  const item=active(doc,i.id);
  if(!item)return;
  snapshot(separate?null:i.id);
  item.value=value;
  const button=cell(i.id)?.querySelector('.grab');
  if(button)button.setAttribute('aria-label',t('Mover · ','Mugitu · ')+label(item));
  save();outline();
 },()=>{if(selected===i.id)updateToolbar()},undefined,()=>pencil(i));
 views.set(i.id,view);
}
function tracks(container,row){
 container.style.setProperty('--tracks',row.widths.map(w=>'minmax(0,'+w+'fr)').join(' '));
}
function draw(){
 sizes.cancel();closeMenu();applyWidth(doc.width);
 for(const view of views.values())view.destroy();views.clear();
 if(writing())title.contentEditable='plaintext-only';else title.removeAttribute('contenteditable');
 title.textContent=doc.title;title.dataset.empty=title.getAttribute('aria-label');
 const frag=document.createDocumentFragment();
 for(const row of all(doc)){
  const container=el('div','row');container.dataset.row=row.id;tracks(container,row);
  row.items.forEach((i,n)=>{
   const c=el('div','cell');c.dataset.id=i.id;c.id='b-'+i.id;
   const body=i.type==='rich'?el('div','rich'):el('figure');
   if(mode!=='preview'){
    const b=el('button','grab');b.lang=lang;b.innerHTML=icon('drag');
    b.title=t('Arrastra para mover · Doble clic para elegir destino · Clic derecho para otras acciones','Arrastatu mugitzeko · Egin klik bikoitza helmuga aukeratzeko · Egin klik eskuineko botoiarekin beste ekintza batzuk ikusteko');b.setAttribute('aria-label',t('Mover · ','Mugitu · ')+label(i));b.setAttribute('aria-controls','options');c.append(b);
    if(n<row.items.length-1){
     const bar=el('button','rail');bar.lang=lang;bar.dataset.n=n;
     bar.title=t('Arrastra o usa las flechas para ajustar las columnas','Arrastatu edo erabili geziak zutabeak doitzeko');
     bar.setAttribute('aria-label',t('Repartir anchura con izquierda y derecha · ','Doitu zabalera ezkerreko eta eskuineko geziekin · ')+Math.round(row.widths[n])+' %');c.append(bar);
    }
   }
   paintText(body,i);
   const empty=mode==='layout'&&i.type==='rich'&&!body.querySelector('figure')
    &&!body.textContent.replace(/[\s\u200B\uFEFF]/gu,'');
   if(empty){
    c.classList.add('is-empty');
    c.append(el('span','emptyLabel',t('Texto vacío','Testu hutsa')));
    c.querySelector('.grab').setAttribute('aria-label',t('Mover · Texto vacío','Mugitu · Testu hutsa'));
   }else c.append(body);
   container.append(c);
  });
  sizes.prepareRow(container,row,frag.childElementCount,mode!=='preview');
  frag.append(container);
 }
 if(writing()){
  const add=el('button','addText',t('Continuar escribiendo','Jarraitu idazten'));add.lang=lang;add.insertAdjacentHTML('afterbegin',icon('plus'));
  add.onclick=()=>{const p=rich(['p','']),next=structuredClone(doc);all(next).push(line([p]));change(next,p.id,true)};
  frag.append(add);
 }
 paper.replaceChildren(frag);outline();select(selected);updateHistory();
}
function newText(after=selected){
 const next=structuredClone(doc),rows=all(next),p=rich(['p','']);
 rows.splice(rows.indexOf(findRow(next,after))+1,0,line([p]));
 if(!writing()){mode='write';document.body.dataset.mode=mode;$('#write').setAttribute('aria-pressed','true');$('#layout').setAttribute('aria-pressed','false')}
 change(next,p.id,true);
}
$('#new').onclick=()=>newText();
function focusItem(id){
 const c=cell(id);if(!c)return;
 const view=views.get(id);
 if(view)view.focus();else c.querySelector('.grab')?.focus({preventScroll:true});
 (view?.dom.firstElementChild||c).scrollIntoView({block:'nearest'});
}
function offsets(t){
 let before=0;
 if(t.tagName==='LI')for(let k of t.parentNode.children){if(k===t)break;before+=k.textContent.length+1}
 const sel=getSelection();
 if(!sel.rangeCount||!t.contains(sel.anchorNode)||!t.contains(sel.focusNode))return [before,before];
 const r=sel.getRangeAt(0),temp=r.cloneRange();temp.selectNodeContents(t);temp.setEnd(r.startContainer,r.startOffset);
 const start=temp.toString().length+before;
 return [start,start+r.toString().length];
}
function remove(next,id){
 const r=findRow(next,id),rows=all(next),n=r.items.findIndex(i=>i.id===id);
 r.items.splice(n,1);r.widths.splice(n,1);
 if(!r.items.length)rows.splice(rows.indexOf(r),1);
 else{const total=r.widths.reduce((sum,w)=>sum+w,0);r.widths=r.widths.map(w=>100*w/total)}
 if(!rows.length)rows.push(line([rich(['p',''])]));
}
new ResizeObserver(()=>document.documentElement.style.setProperty('--bar',$('#bar').offsetHeight+'px')).observe($('#bar'));
function show(name,content,submit,done){
 $('#modalName').textContent=name;$('#fields').innerHTML=content;$('#apply').textContent=submit;
 pending=done;dialog.showModal();
}
$('#close').onclick=()=>dialog.close();
form.onsubmit=e=>{e.preventDefault();const values=new FormData(form);dialog.close();pending?.(values)};
const menu=$('#options');
let opener=null;
function closeMenu(restoreFocus=false){
 if(readOnly)return;
 menu.hidden=true;$('#more').setAttribute('aria-expanded','false');
 if(restoreFocus&&opener?.isConnected)opener.focus({preventScroll:true});
 opener=null;
}
function previewSize(device){
 document.body.dataset.device=device;
 for(const button of document.querySelectorAll('#devices button')){
  button.setAttribute('aria-pressed',String(button.dataset.device===device));
 }
}
for(const button of document.querySelectorAll('#devices button'))button.onclick=()=>previewSize(button.dataset.device);
let editMedia;
if(!readOnly){
 editMedia=bindEditing();
}else{
 document.body.dataset.mode='preview';
 $('#devices').hidden=false;
 $('#bar .top').remove();
 $('#tools').remove();
 dialog.remove();menu.remove();
}
function bindEditing(){
paper.addEventListener('focusin',e=>{const c=e.target.closest('.cell');if(c)select(c.dataset.id)});
paper.addEventListener('click',e=>{
 const c=e.target.closest('.cell');if(!c||mode==='preview')return;
 select(c.dataset.id);if(e.target.closest('.grab')&&e.detail===0)moveDialog();
});
title.addEventListener('focus',()=>{
 for(const b of document.querySelectorAll('[data-type]')){b.disabled=true;b.setAttribute('aria-pressed','false')}
 $('#more').disabled=true;$('#photo').disabled=true;$('#video').disabled=true;
 paper.querySelector('.selected')?.classList.remove('selected');
});
title.addEventListener('blur',()=>{$('#photo').disabled=false;$('#video').disabled=false;$('#more').disabled=false;select(selected)});
title.addEventListener('input',()=>{snapshot('title');doc.title=title.textContent;save()});
title.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();focusItem(items(doc)[0].id)}});
title.addEventListener('paste',e=>{
 e.preventDefault();const lines=e.clipboardData.getData('text/plain').trim().split(/\r?\n/);
 if(lines.length>1){importDialog(readClipboard(e.clipboardData)?.toJSON());return}
 const [a,b]=offsets(title);const next=structuredClone(doc);next.title=doc.title.slice(0,a)+lines[0]+doc.title.slice(b);change(next);
});
paper.addEventListener('keydown',e=>{
 const rail=e.target.closest('.rail');
 if(rail&&['ArrowLeft','ArrowRight'].includes(e.key)){
  e.preventDefault();const key=findRow().id,n=Number(rail.dataset.n);
  change(resize(doc,key,n,e.key==='ArrowRight'?5:-5));cell(selected).querySelector('.rail').focus();
 }
});
for(const button of document.querySelectorAll('[data-type]')){
 button.addEventListener('mousedown',e=>e.preventDefault());
 button.onclick=()=>{
  const view=viewFor();if(!view)return;
  const type=button.dataset.type;
  format(view,list(type)&&formats(view).has(type)&&view.state.selection.empty?'p':type);
  updateToolbar();
 };
}
$('#index').onclick=()=>change({...doc,toc:!doc.toc});
for(const k of ['write','layout','preview'])$('#'+k).onclick=()=>{
 mode=k;document.body.dataset.mode=k;
 if(embedded)$('#devices').hidden=mode!=='preview';
 for(const name of ['write','layout','preview'])$('#'+name).setAttribute('aria-pressed',String(k===name));
 draw();
};
function openMenu(origin,x,y){
 opener=origin;menu.hidden=false;$('#more').setAttribute('aria-expanded','true');
 menu.style.left=Math.max(8,Math.min(x,innerWidth-menu.offsetWidth-8))+'px';
 menu.style.top=Math.max(8,Math.min(y,innerHeight-menu.offsetHeight-8))+'px';
 $('#reposition').focus({preventScroll:true});
}
$('#more').onclick=e=>{
 if(!menu.hidden){closeMenu();return}
 const b=e.currentTarget.getBoundingClientRect();
 openMenu(e.currentTarget,b.left,b.bottom+5);
};
paper.addEventListener('dblclick',e=>{
 const grip=e.target.closest('.grab');
 if(!grip)return;
 e.preventDefault();select(grip.closest('.cell').dataset.id);moveDialog();
});
paper.addEventListener('contextmenu',e=>{
 const grip=e.target.closest('.grab');
 if(!grip)return;
 e.preventDefault();end(true);select(grip.closest('.cell').dataset.id);
 const b=grip.getBoundingClientRect();openMenu(grip,e.clientX||b.right,e.clientY||b.bottom);
});
document.addEventListener('pointerdown',e=>{if(!e.target.closest('#options,#more'))closeMenu()});
document.addEventListener('focusin',e=>{if(!e.target.closest('#options,#more'))closeMenu()});
document.addEventListener('keydown',e=>{if(e.key==='Escape'&&!menu.hidden)closeMenu(true)});
window.addEventListener('resize',()=>closeMenu());
window.addEventListener('scroll',()=>closeMenu());
$('#reposition').onclick=()=>{closeMenu(true);moveDialog()};
$('#duplicate').onclick=()=>{
 const item=active(doc);
 if(item.type==='rich'&&item.value.content.some(n=>n.type==='preserved')){
  closeMenu(true);
  say(t('Este bloque conserva su formato original. Puedes moverlo, pero no duplicarlo.',
   'Bloke honek jatorrizko formatua gordetzen du. Mugitu dezakezu, baina ezin duzu bikoiztu.'));
  return;
 }
 const next=structuredClone(doc),rows=all(next),copy=node(item.type,structuredClone(item.value));
 rows.splice(rows.indexOf(findRow(next))+1,0,line([copy]));
 selectAfter(next,copy.id);say(t('Copia creada debajo de la fila.','Kopia errenkadaren azpian sortu da.'));
};
$('#remove').onclick=()=>{
 const next=structuredClone(doc),arr=items(next),n=arr.indexOf(active(next));
 remove(next,selected);change(next,arr[n-1]?.id);say(t('Elemento retirado. Puedes deshacerlo.','Elementua kendu da. Ekintza desegin dezakezu.'));
};
$('#help').onclick=()=>show(t('Cómo usar el editor','Nola erabili editorea'),
 t(
 '<p><b>Escribir.</b> Selecciona una frase y pulsa H2, H3 o Texto. Para crear una lista, selecciona varias líneas. Con el cursor solo, el cambio afecta al párrafo en curso. Cada texto puede reunir títulos, listas y párrafos.</p>'+
 '<p><b>Añadir.</b> Nuevo texto, Foto y Vídeo crean una fila debajo de la seleccionada. También puedes elegir otra posición. Para insertar una foto en un párrafo, elige «Dentro del texto, en el cursor».</p>'+
 '<p><b>Editar.</b> Pulsa el lápiz de una foto o un vídeo para cambiarlo en el mismo sitio. Si la foto está dentro del texto, pulsa la imagen para separarla o quitarla.</p>'+
 '<p><b>Ordenar.</b> Arrastra los seis puntos de una foto o un texto. La zona azul indica dónde quedará. A los lados creas columnas. Arriba y abajo recuperas toda la anchura. Ajusta el reparto con el separador.</p>'+
 '<p>El doble clic en los puntos abre la posición. Con clic derecho o con «•••» puedes duplicar o eliminar. En Escribir y Ordenar puedes cambiar la separación entre filas con los tiradores horizontales. Un doble clic restablece la separación. Ajusta el ancho del artículo en la barra de herramientas y el del índice arrastrando su borde derecho. En móvil se lee de arriba abajo.</p>',
 '<p><b>Idatzi.</b> Hautatu esaldi bat eta sakatu H2, H3 edo Testua. Zerrenda bat egiteko, hautatu hainbat lerro. Ez baduzu ezer hautatu, kurtsorea dagoen paragrafoa aldatuko da. Testu berean izenburuak, zerrendak eta paragrafoak sar ditzakezu.</p>'+
 '<p><b>Gehitu.</b> Testu berria, Argazkia eta Bideoa botoiek beste errenkada bat sortzen dute hautatutakoaren azpian. Beste kokapen bat ere aukera dezakezu. Argazkia paragrafo batean sartzeko, aukeratu «Testu barruan, kurtsorea dagoen lekuan».</p>'+
 '<p><b>Editatu.</b> Argazki edo bideo bat tokiz aldatu gabe ordezteko, sakatu arkatza. Argazkia testuaren barruan badago, sakatu irudia banantzeko edo kentzeko.</p>'+
 '<p><b>Antolatu.</b> Arrastatu argazkiaren edo testuaren ondoko sei puntuak. Eremu urdinak non kokatuko den erakusten du. Alboetan zutabeak sortuko dituzu. Goian edo behean, berriz, zabalera osoa hartuko du. Mugitu bereizgailua zutabeen zabalera doitzeko.</p>'+
 '<p>Egin klik bikoitza puntuetan kokapena aukeratzeko. Eskuineko botoiarekin edo «•••» aukerarekin, elementua bikoiztu edo ezaba dezakezu. Idatzi eta Antolatu moduetan, mugitu helduleku horizontalak errenkaden arteko tartea aldatzeko. Egin klik bikoitza hasierako tartea berrezartzeko. Artikuluaren zabalera tresna-barran doitu dezakezu. Aurkibidearena doitzeko, arrastatu haren eskuineko ertza. Mugikorrean goitik behera irakurtzen da.</p>')+
 (embedded?t('<p><b>Dispositivos.</b> Comprueba el artículo al ancho disponible, en tableta o en móvil.</p>','<p><b>Gailuak.</b> Ikusi artikulua zabalera osoan, tabletan edo mugikorrean.</p>'):t('<p><b>Vista previa</b> oculta los controles de edición.</p><small>El borrador solo está en esta pestaña. Descarga una copia para conservarlo antes de salir.</small>','<p><b>Aurrebista</b> moduak edizio-tresnak ezkutatzen ditu.</p><small>Zirriborroa fitxa honetan baino ez dago. Deskargatu kopia bat irten aurretik.</small>')),t('Entendido','Ados'));
let pasteView=null;
// ProseMirror handles Escape itself. Let the paste dialog close like the others.
dialog.addEventListener('keydown',e=>{
 if(pasteView&&e.key==='Escape'&&!e.isComposing){
  e.preventDefault();e.stopPropagation();dialog.close();
 }
},{capture:true});
function importDialog(initial){
 show(t('Pegar el artículo','Itsatsi artikulua'),
  t('<div id="pasteArea"></div><small>Pega aquí el texto. Se mantienen los títulos, las listas y el énfasis. El conjunto tendrá un solo agarrador.</small>','<div id="pasteArea"></div><small>Itsatsi testua hemen. Izenburuak, zerrendak eta nabarmentzeak mantenduko dira. Eduki osoa helduleku bakarrarekin mugituko duzu.</small>')+
  t('<label>Destino<select name="where"><option value="body">Sustituir el cuerpo del artículo</option><option value="after">Añadir debajo de la fila</option></select></label>','<label>Helmuga<select name="where"><option value="body">Ordeztu artikuluaren gorputza</option><option value="after">Gehitu errenkadaren azpian</option></select></label>'),
  t('Aplicar texto','Aplikatu testua'),v=>{
    const value=pasteView.state.doc.toJSON();
    if(!textOf(value).trim()){say(t('No había texto para pegar.','Ez zegoen itsasteko testurik.'));return}
    const next=structuredClone(doc),rows=all(next),item=node('rich',value);
    if(v.get('where')==='after')rows.splice(rows.indexOf(findRow(next))+1,0,line([item]));
    else next.sections[0].rows=[line([item])];
    change(next,item.id,true);
  });
 pasteView=editor($('#pasteArea'),initial??plainDoc([]),()=>{},()=>{},t('Pega el texto completo aquí…','Itsatsi testu osoa hemen…'));
 pasteView.focus();
}
dialog.addEventListener('close',()=>{pasteView?.destroy();pasteView=null});
$('#paste').onclick=()=>importDialog();
const sides=t('<option value="bottom">Debajo</option><option value="top">Encima</option><option value="left">A la izquierda</option><option value="right">A la derecha</option>','<option value="bottom">Azpian</option><option value="top">Gainean</option><option value="left">Ezkerrean</option><option value="right">Eskuinean</option>');
function attempt(base,source,target,edge){
 const dest=findRow(base,target);
 if((edge==='left'||edge==='right')&&dest!==findRow(base,source)&&dest.items.length>=3)return null;
 return move(base,source,target,edge);
}
function selectAfter(next,id){
 change(next,id);cell(id)?.scrollIntoView({block:'nearest'});
}
function positions(){
 return findRow().items.length<3?sides:sides.split('<option value="left">')[0];
}
function placeMedia(type,value,edge){
 const next=structuredClone(doc);
 const item=node(type,value);
 all(next).push(line([item]));
 const moved=attempt(next,item.id,selected,edge);
 if(!moved){say(t('Ya hay tres columnas. Prueba encima o debajo.','Hiru zutabe daude dagoeneko. Saiatu gainean edo azpian jartzen.'));return}
 selectAfter(moved,item.id);
}
// Inserting from the toolbar and editing in place are separate operations.
function editMedia(id,figure){
 const item=active(doc,id);
 // Inline photos in a text block can use the same asset more than once.
 const inline=item.type==='rich';
 const ordinal=inline?[...cell(id).querySelectorAll('figure[data-photo]')].indexOf(figure):-1;
 const photoAt=block=>block.value.content.filter(n=>n.type==='photo')[ordinal];
 const apply=value=>{
  const next=structuredClone(doc),target=active(next,id);
  if(inline)photoAt(target).attrs.key=value;
  else target.value=value;
  change(next,id);
  cell(id).querySelectorAll('.edit-media')[inline?ordinal:0]?.focus({preventScroll:true});
 };
 if(item.type==='video'){
  videoDialog(show,dialog,null,item.value,'',apply);
 }else{
  const current=photoData(inline?photoAt(item).attrs.key:item.value);
  choosePhoto({dialog,current,insert:apply});
 }
}
$('#photo').onclick=()=>{
 const point=viewFor();
 const edges=positions()+(point?t('<option value="cursor">Dentro del texto, en el cursor</option>','<option value="cursor">Testu barruan, kurtsorea dagoen lekuan</option>'):'');
 choosePhoto({dialog,edges,insert(value,edge){
  if(edge==='cursor'&&point){addPhoto(point,value);point.focus();return}
  placeMedia('img',value,edge);
 }});
};
function openVideo(pasted=''){
 videoDialog(show,dialog,positions(),null,pasted,(value,edge)=>placeMedia('video',value,edge));
}
$('#video').onclick=()=>openVideo();
paper.addEventListener('paste',e=>{
 if(!writing()||!e.target.closest('.ProseMirror'))return;
 const src=e.clipboardData?.getData('text/plain')?.trim();
 if(src&&src.length<=8192&&youtubeId(src)){
  e.preventDefault();e.stopPropagation();openVideo(src);
 }
},true);
paper.addEventListener('click',e=>{
 const figure=e.target.closest('.ProseMirror figure[data-photo]');
 if(!figure||!writing())return;
 const view=viewFor();if(!view)return;
 const part=takePhoto(view,figure);if(!part)return;
 show(t('Foto dentro del texto','Argazkia testu barruan'),t('<p>Al separarla tendrás un agarrador para moverla a otra columna o a una fila completa.</p><label>Acción<select name="action"><option value="split">Separar en una fila debajo</option><option value="delete">Quitar la foto</option></select></label>','<p>Argazkia bananduta, helduleku bat izango duzu beste zutabe batera edo errenkada oso batera mugitzeko.</p><label>Ekintza<select name="action"><option value="split">Banandu eta jarri azpiko errenkada batean</option><option value="delete">Kendu argazkia</option></select></label>'),t('Aplicar','Aplikatu'),data=>{
  const next=structuredClone(doc);
  active(next).value=part.value;
  if(data.get('action')==='delete'){change(next);return}
  const img=node('img',part.key),rows=all(next);rows.splice(rows.indexOf(findRow(next))+1,0,line([img]));selectAfter(next,img.id);
 });
});
function moveDialog(){
 const other=items(doc).filter(i=>i.id!==selected);
 if(!other.length){say(t('Añade otro texto o una foto para poder moverlo.','Gehitu beste testu bat edo argazki bat hau mugitu ahal izateko.'));return}
 show(t('Mover elemento','Mugitu elementua'),t('<label>Posición<select name="edge">','<label>Kokapena<select name="edge">')+sides+t('</select></label><label>Con respecto a<select name="target"></select></label><small>También puedes arrastrar directamente los seis puntos.</small>','</select></label><label>Erreferentzia<select name="target"></select></label><small>Sei puntuak ere arrasta ditzakezu zuzenean.</small>'),t('Mover','Mugitu'),v=>{
  const result=attempt(doc,selected,v.get('target'),v.get('edge'));
  if(!result){say(t('Ya hay tres columnas. Prueba encima o debajo.','Hiru zutabe daude dagoeneko. Saiatu gainean edo azpian jartzen.'));return}
  selectAfter(result,selected);
 });
 const field=$('#fields select[name="target"]');
 for(const i of other)field.add(new Option(label(i),i.id));
 field.value=(items(doc)[items(doc).indexOf(active())-1]??other[0]).id;
}
const slot=$('#target'), floating=$('#floating');
function hint(rect,text,side){
 slot.hidden=false;slot.classList.toggle('line',!side);
 Object.assign(slot.style,{left:rect.x+'px',top:rect.y+'px',width:rect.w+'px',height:rect.h+'px'});
 slot.firstChild.textContent=text;
}
function hoverAt(x,y){
 if(y<$('#bar').getBoundingClientRect().bottom||x<0||x>innerWidth||y>innerHeight)return null;
 let best=Infinity,hit;
 for(const c of paper.querySelectorAll('.cell')){
  const b=c.getBoundingClientRect(),band=small()?b:c.parentElement.getBoundingClientRect();
  const dx=Math.max(b.left-x,x-b.right,0),dy=Math.max(band.top-y,y-band.bottom,0);
  const dist=Math.hypot(dx,dy);
  if(dist<best){best=dist;hit=c}
 }
 if(!hit||hit.dataset.id===selected||best>52)return null;
 const id=hit.dataset.id,r=findRow(doc,id),b=hit.getBoundingClientRect(),area=hit.parentElement.getBoundingClientRect();
 const horizontal=(x-b.left)/b.width,vertical=(y-b.top)/b.height;
 let edge=vertical<.5?'top':'bottom';
 if(!small()&&r===findRow()&&y>area.top+Math.min(10,area.height*.12)&&y<area.bottom-Math.min(10,area.height*.12)){
  // Any point over a neighbouring column, including the space below short text.
  edge=r.items.findIndex(i=>i.id===selected)<r.items.findIndex(i=>i.id===id)?'right':'left';
 }else if(!small()&&vertical>.12&&vertical<.88){
  if(horizontal<.34)edge='left';
  else if(horizontal>.66)edge='right';
 }
 const result=attempt(doc,selected,id,edge);
 if(!result||result===doc)return null;
 if(edge==='left'||edge==='right'){
  const dest=findRow(result,selected),index=dest.items.findIndex(i=>i.id===selected);
  const free=area.width-(dest.items.length-1)*54,w=dest.widths[index]*free/100;
  const left=area.left+dest.widths.slice(0,index).reduce((a,v)=>a+54+v*free/100,0);
  hint({x:left,y:area.top,w,h:Math.max(area.height,42)},r===findRow()&&r.items.length===2?t('Intercambiar columnas','Trukatu zutabeak'):t('Columna '+(index+1)+' de '+dest.items.length,(index+1)+'. zutabea ('+dest.items.length+' guztira)'),true);
 }else{
  const areaY=small()?b:area;
  hint({x:area.left,y:edge==='top'?areaY.top-10:areaY.bottom+8,w:area.width,h:4},edge==='top'?t('Encima · 100 %','Gainean · % 100'):t('Debajo · 100 %','Azpian · % 100'),false);
 }
 return result;
}
function dragPreview(){
 slot.hidden=true;drag.result=hoverAt(drag.x,drag.y);
 floating.style.left=Math.max(2,Math.min(innerWidth-185,drag.x+25))+'px';floating.style.top=Math.max(2,Math.min(innerHeight-75,drag.y+32))+'px';
}
function autoscroll(){
 if(!drag?.moved||drag.resize)return;
 const step=drag.y<$('#bar').offsetHeight+45?-10:drag.y>innerHeight-60?10:0;
 if(step){scrollBy(0,step);dragPreview()}
 drag.raf=requestAnimationFrame(autoscroll);
}
paper.addEventListener('pointerdown',ev=>{
 if(ev.target.closest('.edit-media'))return;
 const grip=ev.target.closest('.grab,.rail')||(mode==='layout'&&ev.pointerType==='mouse'&&ev.target.closest('.cell'));
 if(!grip||ev.button!==0||drag||mode==='preview')return;
 ev.preventDefault();grip.setPointerCapture(ev.pointerId);
 const c=grip.closest('.cell');select(c.dataset.id);
 drag={grip,c,pointer:ev.pointerId,startX:ev.clientX,startY:ev.clientY,resize:grip.classList.contains('rail'),moved:false};
});
paper.addEventListener('pointermove',ev=>{
 if(!drag||ev.pointerId!==drag.pointer)return;
 const x=ev.clientX,y=ev.clientY;
 if(!drag.moved&&Math.hypot(x-drag.startX,y-drag.startY)<5)return;
 drag.x=x;drag.y=y;
 if(!drag.moved){
  drag.moved=true;document.body.classList.add('dragging');
  if(!drag.resize){drag.c.classList.add('moving');floating.hidden=false;
   const source=active();
   if(source.type==='img'){
    const thumb=el('img'),src=photo(source.value);if(src)thumb.src=src;thumb.alt='';
    floating.replaceChildren(thumb);
   }else floating.textContent=label(source);
   drag.raf=requestAnimationFrame(autoscroll)}
 }
 if(drag.resize){
  const row=findRow(),box=drag.c.parentNode;
  const delta=100*(x-drag.startX)/(box.clientWidth-54*(row.items.length-1));
  drag.result=resize(doc,row.id,Number(drag.grip.dataset.n),delta);
  const next=findRow(drag.result);tracks(box,next);say(next.widths.map(v=>Math.round(v)+' %').join('   /   '));
 }else dragPreview();
});
function end(cancel){
 if(!drag)return;
 const last=drag;drag=null;
 cancelAnimationFrame(last.raf);slot.hidden=true;floating.hidden=true;document.body.classList.remove('dragging');last.c.classList.remove('moving');
 if(last.grip.hasPointerCapture(last.pointer))last.grip.releasePointerCapture(last.pointer);
 if(cancel){if(last.resize)tracks(last.c.parentNode,findRow());return}
 if(!last.moved)return;
 if(last.result)change(last.result);
 else if(!last.resize)say(t('Suelta sobre otro párrafo o foto. Máximo tres columnas.','Askatu beste paragrafo edo argazki baten gainean. Hiru zutabe gehienez.'));
}
paper.addEventListener('pointerup',e=>{if(e.pointerId===drag?.pointer)end(false)});
paper.addEventListener('pointercancel',()=>end(true));
paper.addEventListener('lostpointercapture',()=>end(true));
window.addEventListener('blur',()=>end(true));
document.addEventListener('keydown',e=>{
 if(e.key==='Escape')end(true);
 if(dialog.open||mode==='preview'||!(e.ctrlKey||e.metaKey))return;
 if(['z','y'].includes(e.key.toLowerCase())){
  e.preventDefault();end(true);
  if(e.key.toLowerCase()==='y'||e.shiftKey)restore(future,history);else restore(history,future);
 }
});
return editMedia;
}
// The host and the iframe have different Object prototypes. Only copy plain JSON
// records with enumerable data fields, without invoking getters or toJSON hooks.
function localJson(value,depth=0,budget={fields:100000}){
 if(depth>24||--budget.fields<0)throw new Error('limits');
 if(value===null||['boolean','number','string'].includes(typeof value))return value;
 if(typeof value!=='object')throw new Error('type');
 const array=Array.isArray(value);
 const proto=Object.getPrototypeOf(value);
 if(!array&&proto!==null&&Object.getPrototypeOf(proto)!==null)throw new Error('prototype');
 const local=array?[]:Object.create(null);
 for(const name of Reflect.ownKeys(value)){
  if(array&&name==='length')continue;
  const field=Object.getOwnPropertyDescriptor(value,name);
  if(typeof name!=='string'||!field.enumerable||!Object.hasOwn(field,'value')
    ||(array&&name!==String(local.length)))throw new Error('field');
  local[name]=localJson(field.value,depth+1,budget);
 }
 if(array&&local.length!==value.length)throw new Error('array');
 return local;
}
const schema='liquidstack.blog.redaction';
const invalidDraft=()=>new Error(t('Borrador no compatible','Zirriborroa ez da bateragarria'));
function readDraft(){
 if(!initialized)throw invalidDraft();
 try{return {schema,version:1,document:validateComposition(doc)}}
 catch{throw invalidDraft()}
}
function composition(snapshot){
 try{
  const draft=localJson(snapshot);
  if(!draft||draft.schema!==schema||draft.version!==1||Object.keys(draft).length!==3)throw invalidDraft();
  return validateComposition(draft.document);
 }catch{throw invalidDraft()}
}
function setTitle(value){
 if(!initialized||readOnly)throw invalidDraft();
 if(typeof value!=='string'||value.length>500||new TextEncoder().encode(value).length>500||/[\p{Cc}\p{Zl}\p{Zp}]/u.test(value)){
  throw new TypeError(t('Título no válido','Izenburua ez da baliozkoa'));
 }
 if(doc.title===value)return;
 // Host updates must not reset editor views, selections, undo or emit a change back.
 doc.title=value;title.textContent=value;typing=null;
 if(drag?.result)drag.result.title=value;
 for(const entry of [...history,...future])entry.doc.title=value;
}
function loadDraft(snapshot){
 if(dialog.open||drag)throw invalidDraft();
 const next=composition(snapshot);
 // Never carry the undo stack from one article into another.
 history.length=future.length=0;typing=null;
 doc=next;selected=items(doc)[0].id;
 if(saved)saved.textContent=t('Borrador abierto','Zirriborroa irekita');
 draw();
 initialized=true;document.body.hidden=false;
}
if(!embedded){
$('#reset').onclick=()=>show(t('Vaciar el artículo','Hustu artikulua'),t('<p>Se quitará el contenido del lienzo. Podrás deshacerlo.</p>','<p>Eduki guztia kenduko da. Ekintza desegin dezakezu.</p>'),t('Vaciar','Hustu'),()=>change(fresh()));
$('#download').onclick=()=>{
 try{
  const blob=new Blob([JSON.stringify(readDraft())],{type:'application/json'});
  const a=el('a');a.href=URL.createObjectURL(blob);a.download='blog-redaction.json';
  a.click();setTimeout(()=>URL.revokeObjectURL(a.href),30000);
  saved.textContent=t('Copia solicitada','Kopia eskatu da');
 }catch{say(t('Revisa el tamaño y el formato del borrador antes de descargarlo.','Egiaztatu zirriborroaren tamaina eta formatua deskargatu aurretik.'))}
};
$('#openDraft').onclick=()=>$('#draftFile').click();
$('#draftFile').onchange=async e=>{
 const file=e.target.files[0];e.target.value='';
 if(!file)return;
 try{
  if(file.size>310000)throw new Error('size');
  const draft=JSON.parse(await file.text());
  const next=composition(draft);
  show(t('Abrir borrador','Ireki zirriborroa'),t('<p>Se sustituirá el contenido de esta pestaña. Descarga antes una copia si quieres conservarlo.</p>','<p>Fitxa honen edukia ordeztuko da. Gorde nahi baduzu, deskargatu kopia bat lehenik.</p>'),t('Abrir','Ireki'),()=>loadDraft({schema,version:1,document:next}));
 }catch{say(t('No se puede abrir ese borrador. El artículo sigue intacto.','Ezin da zirriborro hori ireki. Artikulua ez da aldatu.'))}
};
}
if(!embedded){draw();document.body.hidden=false}
window.LiquidStackBlogRedaction=Object.freeze({readDraft,loadDraft,setTitle});
window.dispatchEvent(new Event('liquidstack:blog-ready'));
function openMode(){
 const name=location.hash.slice(1);
 if(!dialog.open&&['write','layout','preview'].includes(name))$('#'+name).click();
}
if(!embedded){
 window.addEventListener('hashchange',openMode);
 openMode();
}
}
