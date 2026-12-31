import {icon} from './sketch.js';
let context;
export function useAlbum(ctx) {context=ctx;}
export const albumTopics=()=>context?.data?.album?.topics??[];
export {icon};
// El idioma de la interfaz es independiente de la lengua de cada artículo.
export let locale = 'eu';
export const languageNames = {eu:'Euskara', es:'Castellano'};
export const L = (eu, es, code=locale) => code === 'es' ? es : eu;
// La lengua personal del docente no habilita idiomas en el periódico.
export function paperLanguage(state) {
  const allowed = state.studentLanguages || [];
  return allowed.includes(locale) ? locale : (allowed[0] || 'eu');
}
export function languagesFor(state) {
  const allowed = state.role === 'teacher' ? state.availableLanguages : state.studentLanguages;
  const codes = (allowed || []).filter(code=>Object.hasOwn(languageNames, code));
  return codes.length ? codes : ['eu'];
}
// La URL solo selecciona entre los idiomas ya autorizados para esta vista.
export function applyLanguage(state, cycle=false) {
  const allowed = languagesFor(state);
  const url = new URL(location.href);
  const requested = url.searchParams.get('lang');
  locale = allowed.includes(requested) ? requested : allowed[0];
  if(cycle) locale = allowed[(allowed.indexOf(locale)+1) % allowed.length];
  if (locale !== allowed[0]) url.searchParams.set('lang',locale);
  else url.searchParams.delete('lang');
  if (url.href !== location.href) history.replaceState(null,'',url);
  document.documentElement.lang=locale;
}
export const h = value => String(value ?? '').replace(/[&<>"']/g, c =>
  ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]);
export const animals = {
  sheep:['Ardia','Oveja'], eagle:['Arranoa','Águila'], cow:['Behia','Vaca'], hen:['Oiloa','Gallina'],
  fox:['Azeria','Zorro'], owl:['Hontza','Búho'], badger:['Azkonarra','Tejón'],
  hare:['Erbia','Liebre'], bear:['Hartza','Oso'], cat:['Katua','Gato'],
};
export function animal(id) { return L(...animals[id]); }
export function face(id) {
  return `<span aria-hidden="true" class="portrait ${h(id)}"></span>`;
}
function examplesFor(code=locale) {
  const label=(eu,es)=>L(eu,es,code);
  return {
    bridge:['bridge.webp',label('Egurrezko zubia','Puente de madera')],
    garden:['garden.avif',label('Baratzeko piperrak','Pimientos del huerto')],
    river:['river.webp',label('Paperezko ontzia','Barco de papel')],
    book:['book.avif',label('Eskolako liburutegia','Biblioteca de la escuela')],
    school:['school.webp',label('Eskolako sarrera','Entrada de la escuela')],
    kite:['kite.svg',label('Kometa','Cometa')]
  };
}
// Solo el material autorizado por el profesorado está disponible para nuevas composiciones.
export function imageOptions(code=locale,size='large') {
  const topics=context?.data?.album?.images??{};
  return Object.fromEntries((context?.data?.photos??[]).flatMap(item=>{
    const img=storyImage(item.key,context,code,size);
    return img?[[item.key,[img.src,img.alt,item.title,topics[item.key]??[]]]]:[];
  }));
}
export function mounts() {
  return {pin:L('Txintxeta','Chincheta'),peg:L('Pintza','Pinza'),stitch:L('Josita','Cosido'),tape:L('Zeloa','Celo')};
}
// Las ilustraciones fijas solo se conservan para trabajos antiguos y el ejemplar de muestra.
export function storyImage(key,ctx=context,code=locale,size='large') {
  if (!key) return null;
  const examples=examplesFor(code);
  if(Object.hasOwn(examples,key)) {
    const [file,alt]=examples[key];
    return {src:'/assets/egunkaria/art/'+file,alt,style:file.endsWith('avif')?'photo':'illustration'};
  }
  const item=ctx?.data.photos?.find(p=>p.key===key);
  if(!item || !/^media:[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i.test(key))return null;
  const src=ctx.publicView ? '/egunkaria/irudia/'+key.slice(6)
    : ctx.apiPath+'?'+new URLSearchParams({photo:key,size});
  return {src,alt:item.alt,title:item.title,style:'photo',media:true};
}
// Si la autorización cambia mientras se lee un número, queda el texto sin la foto retirada.
export function watchPhotos() {
  document.addEventListener('error',event=>{
    const img=event.target;
    if(!img.matches?.('img[data-school-photo]'))return;
    const figure=img.closest('figure.print');
    if(figure)figure.remove();
    else img.hidden=true;
  },true);
}
export function picture(s,code=locale,ctx) {
  const img = storyImage(s.image,ctx,code);
  if (!img) return '';
  const attach = Object.hasOwn(mounts(),s.fastener) ? s.fastener : 'tape';
  return `<figure class="print ${img.style}">
    <img class="shot" ${img.media?`data-school-photo title="${h(img.title)}" `:''}src="${h(img.src)}" alt="${h(img.alt)}"><img class="fastener ${attach}" src="/assets/egunkaria/art/${attach}.svg" alt=""></figure>`;
}
export function stateLabel(value) {
  return ({draft:L('Zirriborroa','Borrador'),sent:L('Berrikusteko','En revisión'),
    returned:L('Zuzentzeko','Para corregir'),approved:L('Onartuta','Aprobado')})[value];
}
const storyKinds={
  news:['Albistea','Noticia','notebook'],
  interview:['Elkarrizketa','Entrevista','mikroa'],
  culture:['Kultura-kritika','Crítica cultural','culture'],
  chapter:['Kapitulua','Capítulo','storybook']
};
export const kindLabel = (kind,code=locale) => L(storyKinds[kind][0],storyKinds[kind][1],code);
export const kindArt = kind => storyKinds[kind][2]+'.svg';
const badges={draft:'pen',sent:'send',returned:'undo',approved:'tick'};
export const stateBadge = s => `<span class="badge ${s.status}">${icon(badges[s.status])} ${stateLabel(s.status)}</span>`;
// Las ilustraciones originales solo se usan si representan el nombre configurado.
const emblem=i=>i.logo||i.drawnBadge;
export function markLogo(i) {
  const src=emblem(i);
  return src?`<img src="${h(src)}" width="95" height="42" alt="${h(i.shortName)}">`:
    `<b class="paper-initials">${h(i.shortName)}</b>`;
}
export function brand(i) {
  const mark=i.logo?`<img class="paper-logo" src="${h(i.logo)}" alt="">`:'';
  const title=i.drawnTitle?`<span class="masthead"><img src="${h(i.drawnTitle)}" alt="${h(i.name)}"></span>`:
    `<span class="masthead custom-title">${h(i.name)}</span>`;
  return mark+title;
}
export function applyIdentity(i) {
  document.documentElement.dataset.theme=i.theme;
  document.querySelector('link[rel=icon]').href=emblem(i)||'/assets/egunkaria/art/notebook.svg';
  document.title=[i.name,i.tagline||i.school].join(' · ');
}
export const message = code => ({
  photos:L('Berrikusi argazkiak. Baliteke baten bat jada erabilgarri ez egotea.','Revisa las fotos. Es posible que alguna ya no esté disponible.'),
  logo:L('Aukeratu PNG, JPG edo WebP irudi bat. Gehienez 400 KiB, 4096 px alde bakoitzean eta 8 megapixel.','Elige un PNG, JPG o WebP de hasta 400 KiB, 4096 px por lado y 8 megapíxeles.'),
  emptyIssue:L('Bete edo kendu orri hutsak.','Completa o quita las páginas vacías.'),
  missing:L('Ezin izan dugu zenbaki hori aurkitu.','No hemos encontrado ese número.'),
  credentials:L('Gakoa ez da zuzena. Saiatu berriro.','La clave no coincide. Vuelve a intentarlo.'),
  conflict:L('Beste aldaketa bat dago. Kopiatu zure lana eta kargatu berriro.','Hay cambios en otra sesión. Copia tu trabajo y vuelve a cargar la página.'),
  invalid:L('Begiratu sartu dituzun datuak.','Revisa los datos que has escrito.'),
  incomplete:L('Idatzi izenburua eta testua bidali aurretik.','Escribe el titular y el texto antes de enviar.'),
  note:L('Idatzi zer hobetu behar den.','Explica qué hay que mejorar.'),
  password:L('Gakoak lau zenbaki behar ditu.','La clave debe tener cuatro cifras.'),
  layout:L('Berrikusi egunkariko orriak.','Revisa las páginas del periódico.'),
    turn:L('Txanda amaitu da. Azken aldaketak ez dira gorde.','Ha terminado tu turno. Los últimos cambios no se han guardado.'),
  forbidden:L('Ez duzu baimenik. Sartu berriro.','Falta permiso para esta acción. Vuelve a entrar.'),
  csrf:L('Saioa aldatu da. Kargatu berriro orria.','La sesión ha cambiado. Recarga la página.')
})[code] || L('Ezin izan gara konektatu. Saiatu berriro.','No se ha podido conectar. Inténtalo otra vez.');
