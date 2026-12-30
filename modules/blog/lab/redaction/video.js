import {t,lang,contentLanguage} from './ui.js';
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
 show(previous?t('Editar vídeo','Editatu bideoa'):t('Colocar un vídeo','Txertatu bideoa'),
  t('<label for="ytInput">Enlace o código iframe de YouTube</label>','<label for="ytInput">YouTubeko esteka edo iframe kodea</label>')+
  t('<textarea id="ytInput" name="url" rows="2" required autofocus maxlength="8192" spellcheck="false" placeholder="Pega aquí un enlace de YouTube o su código para insertar"></textarea>','<textarea id="ytInput" name="url" rows="2" required autofocus maxlength="8192" spellcheck="false" placeholder="Itsatsi hemen YouTubeko esteka edo txertatzeko kodea"></textarea>')+
  '<small id="ytStatus" role="status"></small>'+
  t('<label for="ytLabel">Título del vídeo</label><input id="ytLabel" type="text" name="ytTitle" maxlength="500" placeholder="Vídeo de YouTube">','<label for="ytLabel">Bideoaren izenburua</label><input id="ytLabel" type="text" name="ytTitle" maxlength="500" placeholder="YouTubeko bideoa">')+
  '<div class="ytPosition">'+(previous?'':t('<label>Posición<select name="edge">','<label>Kokapena<select name="edge">')+positions+'</select></label>')+
  t('<label>Inicio en segundos<input type="number" step="1" min="0" max="86400" name="start" value="0" required></label></div>','<label>Hasiera segundotan<input type="number" step="1" min="0" max="86400" name="start" value="0" required></label></div>')+
  t('<small>El reproductor solo se carga al pulsar «Reproducir» con las cookies de redes sociales aceptadas.</small>','<small>Erreproduzitzailea kargatzeko, onartu sare sozialetako cookieak eta sakatu «Erreproduzitu».</small>'),
  previous?t('Guardar cambios','Gorde aldaketak'):t('Colocar vídeo','Txertatu bideoa'),form=>{
   const value={provider:'youtube',video_id:youtubeId(form.get('url')),title:form.get('ytTitle').trim()||(contentLanguage.split('-')[0]==='eu'?'YouTubeko bideoa':'Vídeo de YouTube'),start_seconds:Number(form.get('start'))};
   if(validVideo(value))save(value,form.get('edge'));
  });
 const from=dialog.querySelector('#ytInput'),name=dialog.querySelector('#ytLabel'),status=dialog.querySelector('#ytStatus');
 const start=dialog.querySelector('[name=start]');
 if(previous){
  from.value='https://youtu.be/'+previous.video_id;
  name.value=previous.title;
  start.value=previous.start_seconds;
 }
 if(pasted)from.value=pasted;
 function check(){
  const id=youtubeId(from.value);
  const warning=t('Usa un enlace de YouTube o su iframe, con un único vídeo.','Erabili bideo bakarreko YouTubeko esteka edo iframe kodea.');
  from.setCustomValidity(!id?warning:'');
  const seconds=start.valueAsNumber;
  start.setCustomValidity(Number.isInteger(seconds)&&seconds>=0&&seconds<=86400?'':t('Escribe un número entero entre 0 y 86400.','Idatzi 0 eta 86400 arteko zenbaki oso bat.'));
  status.textContent=id?t('✓ Vídeo reconocido · ','✓ Bideoa ezagutu da · ')+id:from.value?warning:t('También admite enlaces cortos, Shorts y emisiones en directo.','Esteka laburrak, Shorts bideoak eta zuzeneko emanaldiak ere onartzen dira.');
  status.className=id?'ok':from.value?'invalid':'';
  const label=name.value.trim();
  name.setCustomValidity(/[<>]/.test(label)||new TextEncoder().encode(label).length>500?t('Usa un título corto sin < ni >.','Erabili izenburu labur bat, < eta > ikurrik gabe.'):'');
 }
 from.oninput=name.oninput=start.oninput=check;
 check();
 if(pasted)name.focus();else from.select();
}

const element=(tag,cls,text)=>{
 const el=document.createElement(tag);if(cls)el.className=cls;if(text)el.textContent=text;return el;
};
function blocked(screen){
 const details=element('div','videoConsent');
 details.innerHTML=icon('video');
 details.append(element('strong',null,'YouTube'),element('span',null,t('Para ver el vídeo, acepta las cookies de redes sociales.','Bideoa ikusteko, onartu sare sozialetako cookieak.')));
 if(window.CookieLAD){
  const button=element('button',null,t('Configurar cookies','Konfiguratu cookieak'));
  button.type='button';
  button.onclick=()=>window.dispatchEvent(new Event('cookielad:open',{cancelable:true}));
  details.append(button);
 }
 screen.replaceChildren(details);
}
function present(screen,value){
 if(!socialAllowed()){blocked(screen);return}
 const play=element('button','videoPlay',t('Reproducir','Erreproduzitu'));
 play.setAttribute('aria-label',t('Reproducir ','Erreproduzitu ')+value.title);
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
 const screen=element('div','videoScreen');screen.lang=lang;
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
