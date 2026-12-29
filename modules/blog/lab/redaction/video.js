import {youtubeId,youtubeSrc} from './youtube.js';
import {icon} from './assets.js';
export {youtubeId};

// Keep the same video fields as Blog. The article block owns its separate id.
export function validVideo(value){
 return value?.provider==='youtube' && !!youtubeSrc(value.video_id)
  && typeof value.title==='string' && value.title.trim()!=='' && !/[\p{Cc}<>]/u.test(value.title)
  && new TextEncoder().encode(value.title).length<=500
  && Number.isInteger(value.start_seconds) && value.start_seconds>=0 && value.start_seconds<=86400;
}
function socialAllowed(){
 const flags=document.cookie.split(';').map(x=>x.trim()).filter(x=>x.startsWith('cookie_social='));
 return flags.length===1 && flags[0]==='cookie_social=true';
}
export function videoDialog(show,dialog,positions,previous,pasted,save){
 show(previous?'Editar vídeo':'Colocar un vídeo',
  '<label for="ytInput">Enlace o código iframe de YouTube</label>'+
  '<textarea id="ytInput" name="url" rows="2" required autofocus maxlength="8192" spellcheck="false" placeholder="Pega aquí un enlace de YouTube o su código para insertar"></textarea>'+
  '<small id="ytStatus" role="status"></small>'+
  '<label for="ytLabel">Título del vídeo</label><input id="ytLabel" type="text" name="ytTitle" maxlength="500" placeholder="Vídeo de YouTube">'+
  '<div class="ytPosition">'+(previous?'':'<label>Posición<select name="edge">'+positions+'</select></label>')+
  '<label>Inicio en segundos<input type="number" step="1" min="0" max="86400" name="start" value="0" required></label></div>'+
  '<small>El reproductor solo se carga al pulsar «Reproducir» con las cookies de redes sociales aceptadas.</small>',
  previous?'Guardar cambios':'Colocar vídeo',form=>{
   const value={provider:'youtube',video_id:youtubeId(form.get('url')),title:form.get('ytTitle').trim()||'Vídeo de YouTube',start_seconds:Number(form.get('start'))};
   if(validVideo(value))save(value,form.get('edge'));
  });
 const from=dialog.querySelector('#ytInput'),name=dialog.querySelector('#ytLabel'),status=dialog.querySelector('#ytStatus');
 if(previous){
  from.value='https://youtu.be/'+previous.video_id;
  name.value=previous.title;
  dialog.querySelector('[name=start]').value=previous.start_seconds;
 }
 if(pasted)from.value=pasted;
 function check(){
  const id=youtubeId(from.value);
  const warning='Usa un enlace de YouTube o su iframe, con un único vídeo.';
  from.setCustomValidity(!id&&from.value.trim()?warning:'');
  status.textContent=id?'✓ Vídeo reconocido · '+id:from.value?warning:'También admite enlaces cortos, Shorts y emisiones en directo.';
  status.className=id?'ok':from.value?'invalid':'';
  const label=name.value.trim();
  name.setCustomValidity(/[<>]/.test(label)||new TextEncoder().encode(label).length>500?'Usa un título corto sin < ni >.':'');
 }
 from.oninput=name.oninput=check;
 check();
 if(pasted)name.focus();else from.select();
}

const element=(tag,cls,text)=>{
 const el=document.createElement(tag);if(cls)el.className=cls;if(text)el.textContent=text;return el;
};
function blocked(screen){
 const details=element('div','videoConsent');
 details.innerHTML=icon('video');
 details.append(element('strong',null,'YouTube'),element('span',null,'Para ver el vídeo, acepta las cookies de redes sociales.'));
 if(window.CookieLAD){
  const button=element('button',null,'Configurar cookies');
  button.type='button';
  button.onclick=()=>window.dispatchEvent(new Event('cookielad:open',{cancelable:true}));
  details.append(button);
 }
 screen.replaceChildren(details);
}
function present(screen,value){
 if(!socialAllowed()){blocked(screen);return}
 const play=element('button','videoPlay','Reproducir');
 play.setAttribute('aria-label','Reproducir '+value.title);
 play.type='button';
 play.insertAdjacentHTML('afterbegin',icon('play'));
 play.onclick=()=>{
  if(!socialAllowed()){blocked(screen);return}
  const link=youtubeSrc(value.video_id);
  if(!link)return;
  const src=new URL(link);
  src.searchParams.set('playsinline','1');src.searchParams.set('autoplay','1');
  if(value.start_seconds)src.searchParams.set('start',String(value.start_seconds));
  const frame=element('iframe');
  frame.title=value.title;
  frame.referrerPolicy='strict-origin-when-cross-origin';
  frame.allow='autoplay; encrypted-media; picture-in-picture; fullscreen';
  frame.allowFullscreen=true;
  frame.src=src.href;
  screen.replaceChildren(frame);
 };
 screen.replaceChildren(play);
}
const current=new WeakMap();
export function showVideo(figure,value,mode){
 if(!validVideo(value))return;
 const screen=element('div','videoScreen');
 figure.classList.add('videoBlock');
 const caption=element('figcaption',null,value.title);
 if(mode==='preview'){
  current.set(screen,value);present(screen,value);
 }else{
  const card=element('div','videoEdit');
  card.innerHTML=icon('play');
  card.append(element('strong',null,'YouTube'));
  screen.append(card);
 }
 figure.append(screen,caption);
}
export function observeVideos(root){
 function sync(){
  for(const screen of root.querySelectorAll('.videoScreen')){
   const value=current.get(screen);
   if(value && (!socialAllowed() || !screen.querySelector('iframe,.videoPlay')))present(screen,value);
  }
 }
 for(const name of ['cookielad:consent-change','cookielad:ready','pageshow','focus'])window.addEventListener(name,sync);
 document.addEventListener('visibilitychange',sync);
 window.cookieStore?.addEventListener('change',sync);
}
