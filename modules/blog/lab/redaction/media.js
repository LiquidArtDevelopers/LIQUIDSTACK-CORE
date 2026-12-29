import {mediaRoot,isPhoto,photo,icon} from './assets.js';

const bytes=value=>new TextEncoder().encode(value).length;
const headers={Accept:'application/json'};
const request={credentials:'same-origin',cache:'no-store',redirect:'manual'};
const loginMessage='Inicia sesión en el panel para usar Media.';
const mimetypes={'image/jpeg':'JPG','image/png':'PNG','image/webp':'WebP','image/avif':'AVIF'};
async function json(response){
 if(response.type==='opaqueredirect'||response.status===401)throw Error(loginMessage);
 if(response.status===403)throw Error('Revisa tu sesión y los permisos de Media.');
 if(response.headers.get('content-type')?.includes('application/json')){
  const data=await response.json();
  if(response.ok && data.ok)return data;
  throw Error(data.error?.message||data.message||'La imagen no se ha podido procesar. Revisa el formato y el tamaño.');
 }
 throw Error('Media no está disponible ahora. Vuelve a intentarlo.');
}
async function upload(root,file,title,alt,id){
 // Read the short-lived token from the authenticated manager, only at submission.
 const signal=AbortSignal.timeout(120000);
 const manager=await fetch(root,{...request,signal});
 if(!manager.ok)throw Error(loginMessage);
 const html=new DOMParser().parseFromString(await manager.text(),'text/html');
 const csrf=html.querySelector('[data-webadmin-media-upload] input[name="csrf"]')?.value;
 if(!csrf)throw Error('Revisa tu sesión y el permiso para subir imágenes.');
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
 '<section class="picker" aria-label="Elegir foto">'+
 '<div class="sources"><button type="button" id="mediaTab">Media</button>'+
 '<button type="button" id="uploadTab" hidden>'+icon('plus')+'Subir foto</button></div>'+
 '<div id="mediaLogin" hidden><a hidden target="_blank" rel="noopener">Acceder al panel</a> <button type="button" id="retry">Actualizar</button></div>'+
 '<div id="browse">'+
 '<input id="look" aria-label="Buscar fotos" type="search" placeholder="Buscar por título…" maxlength="120" autocomplete="off">'+
 '<div class="gallery" aria-label="Fotos disponibles" role="group"></div>'+
 '<nav id="pages" aria-label="Páginas de fotos" hidden><button type="button" id="prevPage">Anterior</button><span></span><button type="button" id="nextPage">Siguiente</button></nav></div>'+
 '<div id="transfer" hidden><div class="drop">'+icon('photo')+'<strong>Elige una foto o arrástrala aquí</strong>'+
 '<span id="limits"></span><input id="localFile" type="file" aria-label="Foto del equipo"><img id="localPreview" alt="Vista previa del archivo" hidden></div>'+
 '<p>Se guardará en Media en formato AVIF, con miniatura y versiones adaptadas a su tamaño.</p></div></section>'+
 '<section class="metadata" aria-label="Información de la imagen">'+
 '<img id="chosen" alt="" hidden><div id="spec"></div>'+
 '<label for="mediaTitle">Título de la foto</label><input id="mediaTitle" type="text" maxlength="500" placeholder="Un nombre para reconocerla">'+
 '<label for="mediaAlt">Texto alternativo (ALT)</label><textarea rows="3" maxlength="500" id="mediaAlt" placeholder="Describe qué se ve en la imagen"></textarea>'+
 '<div id="placement"><label for="mediaCaption">Pie de foto <span>Opcional</span></label><input type="text" id="mediaCaption" maxlength="2000">'+
 (edges?'<label for="edge">Posición en el artículo</label><select name="edge" id="edge">'+edges+'</select>':'')+'</div>'+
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
 const same=(a,b)=>a?.id===b?.id && a?.kind===b?.kind;
 function select(item,fromSaved=false){
  selected=item;
  const data=fromSaved?current:item?.info;
  for(const [input,field] of [[title,'title'],[alt,'alt'],[caption,'caption']]){
   input.disabled=!data&&!send();input.value=data?.[field]||'';
  }
  title.required=send();alt.required=true;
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
  if(preferred&&!first)notice('Esta foto ya no está disponible. Selecciona otra en Media.',true);
  else if(!items.length)notice(search.value?'No hay fotos con ese título.':'La biblioteca está vacía.');
 }
 function switchMode(mode){
  clearTimeout(timer);inflight++;
  source=mode;
  q('#mediaTab').setAttribute('aria-pressed',mode==='media');
  q('#uploadTab').setAttribute('aria-pressed',send());
  q('#transfer').hidden=!send();q('#browse').hidden=send();q('#placement').hidden=send();
  q('#pages').hidden=true;search.value='';notice();
  q('#modalName').textContent=send()?'Subir una foto':current?'Editar foto':'Colocar una foto';
  apply.textContent=send()?'Guardar en Media':current?'Guardar cambios':'Colocar foto';
  select(null);fields.scrollTop=0;
 }
 async function browse(n=1,preferred=null){
  if(!root||send())return;
  page=n;const seq=++inflight;
  clearTimeout(timer);notice();q('#pages').hidden=true;
  select(null);gallery.replaceChildren();notice('Cargando fotos…');
  try{
   const url=root+'/catalog?'+new URLSearchParams({page:String(page),per_page:'24',q:search.value.trim()});
   const data=await json(await fetch(url,{...request,signal,headers:{...headers,'X-LiquidStack-Media-Picker':'async'}}));
   if(seq!==inflight||signal.aborted)return;
   notice();q('#mediaLogin').hidden=true;
   allowed=(data.upload?.accepted_mimes??[]).filter(m=>Object.hasOwn(mimetypes,m));
   q('#uploadTab').hidden=data.permissions?.upload!==true||!allowed.length;
   q('#localFile').accept=allowed.join(',');
   q('#limits').textContent=allowed.map(m=>mimetypes[m]).join(', ')+' · Hasta 12 MiB';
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
   q('#pages span').textContent='Página '+page;
   q('#prevPage').disabled=!p.has_previous;q('#nextPage').disabled=!p.has_next;
  }catch(error){
   if(signal.aborted||seq!==inflight)return;
   allowed=[];select(null);gallery.replaceChildren();
   q('#uploadTab').hidden=true;q('#mediaLogin').hidden=false;
   login.hidden=error.message!==loginMessage;notice(error.message,true);
  }
 }
 function sourceTab(mode){
  if(saving||!root||(mode==='upload'&&q('#uploadTab').hidden))return;
  switchMode(mode);
  if(send()){
   file=null;reader?.abort();q('#localPreview').hidden=true;q('#localFile').value='';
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
  file=null;apply.disabled=true;reader?.abort();
  const img=q('#localPreview');img.hidden=true;
  if(!f ||!allowed.includes(f.type)||!f.size||f.size>12*1024*1024){
   notice('Selecciona una imagen compatible de hasta 12 MiB.',true);q('#localFile').value='';return;
  }
  notice();file=f;fileId=crypto.randomUUID();
  title.value=f.name.replace(/\.[^.]+$/,'').replace(/[_<>-]+/g,' ').trim().slice(0,120);
  alt.value='';apply.disabled=false;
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
  apply.textContent=busy?'Guardando…':'Guardar en Media';
 }
 function invalid(el,text){notice(text,true);el.focus()}
 form.addEventListener('submit',async e=>{
  e.preventDefault();e.stopImmediatePropagation();
  if(!root || saving || apply.disabled)return;
  const data={title:title.value.trim(),alt:alt.value.trim().replace(/[\r\n]+/g,' '),caption:caption.value.trim()};
  if(!data.alt||/[<>\p{Cc}\p{Zl}\p{Zp}]/u.test(data.alt)||bytes(data.alt)>500)return invalid(alt,'Escribe una descripción breve sin < ni >.');
  if(bytes(data.title)>500||/[<>\p{Cc}\p{Zl}\p{Zp}]/u.test(data.title)||(send()&&!data.title))return invalid(title,'Escribe un título breve sin < ni >.');
  if(bytes(data.caption)>2000||/[\p{Cc}\p{Zl}\p{Zp}]/u.test(data.caption))return invalid(caption,'Escribe un pie de foto breve en una sola línea.');
  if(!send()){
   const value={...selected.info,...data},edge=q('#edge')?.value;
   if(!isPhoto(value))return invalid(search,'Selecciona una imagen disponible en Media.');
   dialog.close();insert(value,edge);return;
  }
  if(!file)return;
  pending(true);notice('Preparando las versiones de la foto…');
  try{
   const asset=await upload(root,file,data.title,data.alt,fileId);
   pending(false);
   const saved=itemFromAsset(asset);
   switchMode('media');
   await browse(1,saved.info);
   if(!signal.aborted && same(selected?.info,saved.info))notice(current?'Foto guardada en Media. Pulsa «Guardar cambios» para usarla.':'Guardada en Media. Ya puedes colocarla.');
  }catch(error){
   pending(false);
   notice(error.name==='TimeoutError'?'La subida está tardando demasiado. Comprueba Media antes de repetirla.':error.message,true);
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
  fields.textContent='La biblioteca de imágenes no está configurada en este proyecto.';
  apply.disabled=true;
 }
 dialog.showModal();
 if(root)browse(1,current);
}
