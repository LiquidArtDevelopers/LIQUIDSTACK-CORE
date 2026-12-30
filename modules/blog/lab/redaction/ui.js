// Only these host parameters are consumed. Article text never passes through the UI translator.
const html=typeof document==='undefined'?null:document.documentElement;
const query=new URLSearchParams(html?location.search:'');
const single=name=>query.getAll(name).length>1?'':query.get(name);
const interfaceLang=value=>value==='eu'||value==='es'?value:null;
export const lang=interfaceLang(single('lang'))||interfaceLang(html?.lang.split('-')[0])||'es';
export const embedded=html?.hasAttribute('data-webadmin-frame') || query.getAll('embedded').includes('1');
export const readOnly=embedded&&query.getAll('readonly').includes('1');
export const t=(es,eu)=>lang==='eu'?eu:es;
export const mediaPath=single('mediaRoot')??html?.dataset.mediaRoot??'/admin/media';

function languageTag(value){
 if(!value||value.length>35||!/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/i.test(value))return '';
 try{return Intl.getCanonicalLocales(value)[0]}catch{return ''}
}
export const contentLanguage=languageTag(single('contentLanguage'))||languageTag(html?.dataset.contentLanguage)||lang;

export function canMount(){
 if(!embedded)return true;
 try{
  return window.parent!==window&&location.origin!=='null'&&window.parent.location.origin===location.origin;
 }catch{return false}
}

export function prepareInterface(){
 html.lang=lang;
 if(embedded){
  html.dataset.embedded='1';
  document.querySelector('#preview').textContent='Dispositivos';
  document.querySelector('#preview').dataset.eu='Gailuak';
  document.querySelector('.brand').remove();
  document.querySelector('footer').remove();
  if(!html.dataset.sectionLabel)document.querySelector('#kicker').hidden=true;
 }else{
  document.querySelector('#devices').remove();
  document.querySelector('.brand').hidden=false;
  document.querySelector('footer').hidden=false;
 }
 if(lang!=='eu')return;
 for(const el of document.querySelectorAll('[data-eu]'))el.textContent=el.dataset.eu;
 for(const el of document.querySelectorAll('[data-eu-label]'))el.setAttribute('aria-label',el.dataset.euLabel);
 for(const el of document.querySelectorAll('[data-eu-title]'))el.title=el.dataset.euTitle;
}
