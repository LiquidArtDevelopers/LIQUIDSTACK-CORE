import {applyLanguage,icon,L,watchPhotos} from './text.js';
import {edition} from './edition.js';

// El lector solo recibe la copia publicada. No consulta la sesión de la redacción.
const data=JSON.parse(document.getElementById('issue-data').textContent);
watchPhotos();
applyLanguage(data);
const popup=document.getElementById('popup');
function modal(content,style) {
  popup.className=style;
  popup.innerHTML=`<button type="button" class="round close" aria-label="${L('Itxi','Cerrar')}">${icon('close')}</button>${content}`;
  popup.querySelector('.close').onclick=()=>popup.close();
  popup.showModal();
  popup.scrollTop=0;
  return popup;
}
function notify(text) {
  const notice=document.getElementById('notice');
  notice.className='show error';
  notice.textContent=text;
  setTimeout(()=>notice.className='',6500);
}
const main=document.getElementById('stage');
edition({main,data,publicView:true,teacher:()=>false,modal,notify});
window.addEventListener('pageshow',e=>{if(e.persisted)location.reload();});
