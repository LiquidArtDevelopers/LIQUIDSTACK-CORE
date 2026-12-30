import {mediaRoot,isPhoto,photo,icon} from './assets.js';
import {t} from './ui.js';

const bytes=value=>new TextEncoder().encode(value).length;
const headers={Accept:'application/json'};
const request={credentials:'same-origin',cache:'no-store',redirect:'manual'};
class MediaError extends Error{}
const unavailable=t('Media no está disponible ahora. Vuelve a intentarlo.','Media ez dago erabilgarri orain. Saiatu berriro.');
const failure=error=>error instanceof MediaError?error.message:unavailable;
const errors={
 rate_limited:t('Espera antes de volver a intentarlo.','Itxaron berriro saiatu aurretik.'),
 avif_source_pending:t('La subida AVIF todavía no está disponible.','Oraindik ezin da AVIF formatuan igo.'),
 idempotency_conflict:t('La subida ya fue procesada con otros datos.','Igoera beste datu batzuekin prozesatu da dagoeneko.'),
 storage_quota_exceeded:t('No queda espacio para la imagen.','Ez dago irudia gordetzeko lekurik.'),
 image_text_invalid:t('Revisa el texto alternativo y el título de la imagen.','Egiaztatu irudiaren ordezko testua eta izenburua.'),
 media_codec_unavailable:t('El servidor no puede procesar imágenes. Contacta con soporte.','Zerbitzariak ezin ditu irudiak prozesatu. Jarri laguntza-zerbitzuarekin harremanetan.'),
 media_unavailable:unavailable
};
const loginMessage=t('Inicia sesión en el panel para usar Media.','Media erabiltzeko, hasi saioa panelean.');
const mimetypes={'image/jpeg':'JPG','image/png':'PNG','image/webp':'WebP','image/avif':'AVIF'};
async function json(response){
 if(response.type==='opaqueredirect'||response.status===401)throw new MediaError(loginMessage);
 if(response.status===403)throw new MediaError(t('Revisa tu sesión y los permisos de Media.','Egiaztatu saioa eta Media erabiltzeko baimenak.'));
 if(response.headers.get('content-type')?.includes('application/json')){
  const data=await response.json();
  if(response.ok && data.ok)return data;
  const code=data?.error?.code??data?.error;
  throw new MediaError(Object.hasOwn(errors,code)?errors[code]:t('No se pudo procesar la imagen. Revisa el formato y el tamaño.','Ezin izan da irudia prozesatu. Egiaztatu formatua eta tamaina.'));
 }
 throw new MediaError(unavailable);
}
async function upload(root,file,title,alt,id){
 // Read the short-lived token from the authenticated manager, only at submission.
 const signal=AbortSignal.timeout(120000);
 const manager=await fetch(root,{...request,signal});
 if(!manager.ok)throw new MediaError(loginMessage);
 const html=new DOMParser().parseFromString(await manager.text(),'text/html');
 const csrf=html.querySelector('[data-webadmin-media-upload] input[name="csrf"]')?.value;
 if(!csrf)throw new MediaError(t('Revisa tu sesión y el permiso para subir imágenes.','Egiaztatu saioa eta irudiak igotzeko baimena.'));
 const body=new FormData();
 const label=Array.from(title).slice(0,120).join('');
 for(const [key,value] of Object.entries({csrf,label,title,alt,image:file,idempotency_key:id}))body.set(key,value);
 const response=await fetch(root+'/upload',{...request,signal,method:'POST',body,headers:{...headers,'X-LiquidStack-Media-Manager':'async'}});
 return (await json(response)).media;
}
function itemFromAsset(asset){
 const widths=asset.variants.map(v=>v.width).sort((a,b)=>a-b);
 const info={kind:'media',id:asset.public_id,width:widths.find(w=>w>=1120)??widths.at(-1),
  alt:asset.alt||asset.label,title:asset.title||asset.label,caption:''};
 const thumb=photo({...info,width:asset.thumbnail?.width??asset.thumbnail_width});
 return {info,thumb,name:asset.label,variants:asset.variants};
}
const template=edges=>'<div class="library">'+
 `<section class="picker" aria-label="${t('Elegir foto','Aukeratu argazkia')}">`+
 '<div class="sources"><button type="button" id="mediaTab">Media</button>'+
 '<button type="button" id="uploadTab" hidden>'+icon('plus')+`${t('Subir foto','Igo argazkia')}</button></div>`+
 `<div id="mediaLogin" hidden><a hidden target="_blank" rel="noopener">${t('Acceder al panel','Sartu panelean')}</a> <button type="button" id="retry">${t('Actualizar','Eguneratu')}</button></div>`+
 '<div id="browse">'+
 `<input id="look" aria-label="${t('Buscar fotos','Bilatu argazkiak')}" type="search" placeholder="${t('Buscar por título…','Bilatu izenburuaren arabera…')}" maxlength="120" autocomplete="off">`+
 `<div class="gallery" aria-label="${t('Fotos disponibles','Argazki erabilgarriak')}" role="group"></div>`+
 `<nav id="pages" aria-label="${t('Páginas de fotos','Argazkien orriak')}" hidden><button type="button" id="prevPage">${t('Anterior','Aurrekoa')}</button><span></span><button type="button" id="nextPage">${t('Siguiente','Hurrengoa')}</button></nav></div>`+
 '<div id="transfer" hidden><div class="drop">'+icon('photo')+`<strong>${t('Elige una foto o arrástrala aquí','Aukeratu argazkia edo arrastatu hona')}</strong>`+
 `<span id="limits"></span><label class="fileTrigger">${t('Elegir archivo','Aukeratu fitxategia')}<input id="localFile" type="file" aria-describedby="limits fileName"></label><span id="fileName"></span><img id="localPreview" alt="${t('Vista previa del archivo','Fitxategiaren aurrebista')}" hidden></div>`+
 `<p>${t('Se guardará en Media en formato AVIF, con miniatura y versiones adaptadas a su tamaño.','Media liburutegian gordeko da AVIF formatuan, miniaturarekin eta hainbat tamainatako bertsioekin.')}</p></div></section>`+
 `<section class="metadata" aria-label="${t('Información de la imagen','Irudiaren informazioa')}">`+
 '<img id="chosen" alt="" hidden><div id="spec"></div>'+
 `<label for="mediaTitle">${t('Título de la foto','Argazkiaren izenburua')}</label><input id="mediaTitle" type="text" maxlength="500" placeholder="${t('Un nombre para reconocerla','Argazkia identifikatzeko izena')}">`+
 `<label for="mediaAlt">${t('Texto alternativo (ALT)','Ordezko testua (ALT)')}</label><textarea rows="3" maxlength="500" id="mediaAlt" placeholder="${t('Describe qué se ve en la imagen','Deskribatu irudian ikusten dena')}"></textarea>`+
 `<div id="placement"><label for="mediaCaption">${t('Pie de foto','Argazki-oina')} <span>${t('Opcional','Aukerakoa')}</span></label><input type="text" id="mediaCaption" maxlength="2000">`+
 (edges?`<label for="edge">${t('Posición en el artículo','Kokapena artikuluan')}</label><select name="edge" id="edge">`+edges+'</select>':'')+'</div>'+
 '</section></div>';

export function choosePhoto({dialog,edges,current,insert}){
 const root=mediaRoot();
 const form=dialog.querySelector('form'),fields=dialog.querySelector('#fields'),apply=dialog.querySelector('#apply');
 const q=s=>dialog.querySelector(s);
 const scope=new AbortController(),signal=scope.signal;
 let source='media',page=1,timer,selected,allowed=[],saving=false,inflight=0,file,fileId,reader;
 dialog.classList.add('libraryDialog');
 fields.innerHTML=template(edges);
 const login=q('#mediaLogin a');
 if(root)login.href=new URL('login',root).href;
 const msg=document.createElement('span');
 msg.id='mediaStatus';msg.setAttribute('role','status');apply.before(msg);
 const gallery=q('.gallery'),search=q('#look'),title=q('#mediaTitle'),alt=q('#mediaAlt'),caption=q('#mediaCaption');
 const notice=(message='',warn=false)=>{msg.textContent=message;msg.classList.toggle('warn',warn)};
 const send=()=>source==='upload';
 function checkRequired(){
  alt.setCustomValidity(alt.value.trim()?'':t('Añade un texto alternativo.','Gehitu ordezko testua.'));
  title.setCustomValidity(send()&&!title.value.trim()?t('Añade un título a la foto.','Gehitu izenburua argazkiari.'):'');
 }
 alt.oninput=title.oninput=checkRequired;
 const same=(a,b)=>a?.id===b?.id && a?.kind===b?.kind;
 function select(item,fromSaved=false){
  selected=item;
  const data=fromSaved?current:item?.info;
  for(const [input,field] of [[title,'title'],[alt,'alt'],[caption,'caption']]){
   input.disabled=!data&&!send();input.value=data?.[field]||'';
  }
  title.required=send();alt.required=true;checkRequired();
  const preview=q('#chosen');
  preview.hidden=!item;
  if(item)preview.src=item.thumb;else preview.removeAttribute('src');
  const spec=q('#spec');
  spec.textContent=item?.variants?'AVIF · '+item.variants.map(v=>v.width).join(' / ')+' px':'';
  spec.hidden=!spec.textContent;
  for(const b of gallery.children)b.setAttribute('aria-pressed',String(b.dataset.id===data?.id));
  apply.disabled=send()?!file:!item;
 }
 function render(items,preferred){
  gallery.replaceChildren();
  for(const item of items){
   const b=document.createElement('button'),img=document.createElement('img'),label=document.createElement('span');
   b.type='button';b.dataset.id=item.info.id;b.title=item.name;
   img.alt='';img.src=item.thumb;img.loading='lazy';label.textContent=item.name;
   b.append(img,label);
   b.onclick=()=>{
    notice();select(item,same(item.info,current));
    if(matchMedia('(max-width:780px)').matches)q('.metadata').scrollIntoView({block:'nearest'});
   };
   gallery.append(b);
  }
  const first=preferred?items.find(a=>same(a.info,preferred)):items[0];
  select(first,!!first&&same(first.info,current));
  gallery.scrollTop=0;
  if(preferred&&!first)notice(t('Esta foto ya no está disponible. Selecciona otra en Media.','Argazki hau ez dago erabilgarri. Aukeratu beste bat Media liburutegian.'),true);
  else if(!items.length)notice(search.value?t('No hay fotos con ese título.','Ez dago izenburu hori duen argazkirik.'):t('La biblioteca está vacía.','Liburutegia hutsik dago.'));
 }
 function switchMode(mode){
  clearTimeout(timer);inflight++;
  source=mode;
  q('#mediaTab').setAttribute('aria-pressed',mode==='media');
  q('#uploadTab').setAttribute('aria-pressed',send());
  q('#transfer').hidden=!send();q('#browse').hidden=send();q('#placement').hidden=send();
  q('#pages').hidden=true;search.value='';notice();
  q('#modalName').textContent=send()?t('Subir una foto','Igo argazkia'):current?t('Editar foto','Editatu argazkia'):t('Colocar una foto','Txertatu argazkia');
  apply.textContent=send()?t('Guardar en Media','Gorde Media liburutegian'):current?t('Guardar cambios','Gorde aldaketak'):t('Colocar foto','Txertatu argazkia');
  select(null);fields.scrollTop=0;
 }
 async function browse(n=1,preferred=null){
  if(!root||send())return;
  page=n;const seq=++inflight;
  clearTimeout(timer);notice();q('#pages').hidden=true;
  select(null);gallery.replaceChildren();notice(t('Cargando fotos…','Argazkiak kargatzen…'));
  try{
   const url=root+'/catalog?'+new URLSearchParams({page:String(page),per_page:'24',q:search.value.trim()});
   const data=await json(await fetch(url,{...request,signal,headers:{...headers,'X-LiquidStack-Media-Picker':'async'}}));
   if(seq!==inflight||signal.aborted)return;
   notice();q('#mediaLogin').hidden=true;
   allowed=(data.upload?.accepted_mimes??[]).filter(m=>Object.hasOwn(mimetypes,m));
   q('#uploadTab').hidden=data.permissions?.upload!==true||!allowed.length;
   q('#localFile').accept=allowed.join(',');
   q('#limits').textContent=allowed.map(m=>mimetypes[m]).join(', ')+t(' · Hasta 12 MiB',' · Gehienez 12 MiB');
   const items=data.items.map(itemFromAsset);
   if(isPhoto(preferred) && !items.some(x=>same(x.info,preferred)) && !search.value && n===1){
    // Outside the first page, recheck access before offering an existing reference.
    const thumb=photo(preferred);
    const response=await fetch(thumb,{...request,signal,method:'HEAD'});
    if(seq!==inflight||signal.aborted)return;
    if(response.ok&&response.headers.get('content-type')?.startsWith('image/')){
     items.unshift({info:preferred,thumb,name:preferred.title||preferred.alt});
    }
   }
   render(items,preferred);
   const p=data.pagination;
   q('#pages').hidden=!p.has_previous&&!p.has_next;
   q('#pages span').textContent=t('Página '+page,page+'. orria');
   q('#prevPage').disabled=!p.has_previous;q('#nextPage').disabled=!p.has_next;
  }catch(error){
   if(signal.aborted||seq!==inflight)return;
   allowed=[];select(null);gallery.replaceChildren();
   q('#uploadTab').hidden=true;q('#mediaLogin').hidden=false;
   login.hidden=error.message!==loginMessage;notice(failure(error),true);
  }
 }
 function sourceTab(mode){
  if(saving||!root||(mode==='upload'&&q('#uploadTab').hidden))return;
  switchMode(mode);
  if(send()){
   file=null;q('#fileName').textContent='';reader?.abort();q('#localPreview').hidden=true;q('#localFile').value='';
   apply.disabled=true;q('#localFile').focus();
  }else browse(1,current);
 }
 q('#mediaTab').onclick=q('#retry').onclick=()=>sourceTab('media');
 q('#uploadTab').onclick=()=>sourceTab('upload');
 q('#prevPage').onclick=()=>browse(page-1);q('#nextPage').onclick=()=>browse(page+1);
 search.oninput=()=>{inflight++;clearTimeout(timer);apply.disabled=true;timer=setTimeout(()=>browse(),200)};
 search.onkeydown=e=>{if(e.key==='Enter'){e.preventDefault();browse()}};
 function pickFile(f){
  if(saving||!send())return;
  file=null;q('#fileName').textContent='';apply.disabled=true;reader?.abort();
  const img=q('#localPreview');img.hidden=true;
  if(!f ||!allowed.includes(f.type)||!f.size||f.size>12*1024*1024){
   notice(t('Selecciona una imagen compatible de hasta 12 MiB.','Aukeratu irudi bateragarri bat, 12 MiB gehienez.'),true);q('#localFile').value='';return;
  }
  notice();q('#fileName').textContent=f.name;file=f;fileId=crypto.randomUUID();
  title.value=f.name.replace(/\.[^.]+$/,'').replace(/[_<>-]+/g,' ').trim().slice(0,120);
  alt.value='';checkRequired();apply.disabled=false;
  reader=new FileReader();
  reader.onload=()=>{
   if(file!==f||!send())return;
   img.src=reader.result;img.hidden=false;
   if(matchMedia('(max-width:780px)').matches)q('.metadata').scrollIntoView({block:'nearest'});
  };
  reader.readAsDataURL(f);
  title.focus();title.select();
 }
 q('#localFile').onchange=e=>pickFile(e.target.files[0]);
 const drop=q('.drop');
 drop.ondragover=e=>{e.preventDefault();drop.classList.add('over')};
 drop.ondragleave=()=>drop.classList.remove('over');
 drop.ondrop=e=>{e.preventDefault();drop.classList.remove('over');q('#localFile').value='';pickFile(e.dataTransfer.files[0])};
 function pending(busy){
  saving=busy;apply.disabled=busy;q('#close').disabled=busy;
  for(const c of fields.querySelectorAll('button,input,textarea'))c.disabled=busy;
  apply.textContent=busy?t('Guardando…','Gordetzen…'):t('Guardar en Media','Gorde Media liburutegian');
 }
 function invalid(el,text){notice(text,true);el.focus()}
 form.addEventListener('submit',async e=>{
  e.preventDefault();e.stopImmediatePropagation();
  if(!root || saving || apply.disabled)return;
  const data={title:title.value.trim(),alt:alt.value.trim().replace(/[\r\n]+/g,' '),caption:caption.value.trim()};
  if(!data.alt||/[<>\p{Cc}\p{Zl}\p{Zp}]/u.test(data.alt)||bytes(data.alt)>500)return invalid(alt,t('Escribe una descripción breve sin < ni >.','Idatzi deskribapen labur bat, < eta > ikurrik gabe.'));
  if(bytes(data.title)>500||/[<>\p{Cc}\p{Zl}\p{Zp}]/u.test(data.title)||(send()&&!data.title))return invalid(title,t('Escribe un título breve sin < ni >.','Idatzi izenburu labur bat, < eta > ikurrik gabe.'));
  if(bytes(data.caption)>2000||/[\p{Cc}\p{Zl}\p{Zp}]/u.test(data.caption))return invalid(caption,t('Escribe un pie de foto breve en una sola línea.','Idatzi argazki-oin labur bat lerro bakarrean.'));
  if(!send()){
   const value={...selected.info,...data},edge=q('#edge')?.value;
   if(!isPhoto(value))return invalid(search,t('Selecciona una imagen disponible en Media.','Aukeratu Media liburutegian erabilgarri dagoen irudi bat.'));
   dialog.close();insert(value,edge);return;
  }
  if(!file)return;
  pending(true);notice(t('Preparando las versiones de la foto…','Argazkiaren bertsioak prestatzen…'));
  try{
   const asset=await upload(root,file,data.title,data.alt,fileId);
   pending(false);
   const saved=itemFromAsset(asset);
   switchMode('media');
   await browse(1,saved.info);
   if(!signal.aborted && same(selected?.info,saved.info))notice(current?t('Foto guardada en Media. Pulsa «Guardar cambios» para usarla.','Argazkia Media liburutegian gorde da. Sakatu «Gorde aldaketak» erabiltzeko.'):t('Guardada en Media. Ya puedes colocarla.','Media liburutegian gorde da. Txerta dezakezu orain.'));
  }catch(error){
   pending(false);
   notice(error.name==='TimeoutError'?t('La subida está tardando demasiado. Comprueba Media antes de repetirla.','Igoera gehiegi luzatzen ari da. Egiaztatu Media liburutegia berriro saiatu aurretik.'):failure(error),true);
   if(error.message===loginMessage){login.hidden=false;q('#mediaLogin').hidden=false}
  }
 },{capture:true,signal});
 dialog.addEventListener('cancel',e=>{if(saving)e.preventDefault()},{signal});
 dialog.addEventListener('close',()=>{
  clearTimeout(timer);reader?.abort();scope.abort();
  dialog.classList.remove('libraryDialog');apply.disabled=false;
  fields.replaceChildren();msg.remove();
 },{once:true});
 switchMode('media');
 if(!root){
  fields.textContent=t('La biblioteca de imágenes no está configurada en este proyecto.','Irudien liburutegia ez dago konfiguratuta proiektu honetan.');
  apply.disabled=true;
 }
 dialog.showModal();
 if(root)browse(1,current);
}
