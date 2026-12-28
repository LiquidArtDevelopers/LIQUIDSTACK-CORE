import {icon} from './sketch.js';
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
export function imageOptions(code=locale) {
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
export function mounts() {
  return {pin:L('Txintxeta','Chincheta'),peg:L('Pintza','Pinza'),stitch:L('Josita','Cosido'),tape:L('Zeloa','Celo')};
}
export function picture(s,code=locale) {
  const img = imageOptions(code)[s.image];
  if (!img) return '';
  const attach = Object.hasOwn(mounts(),s.fastener) ? s.fastener : 'tape';
  return `<figure class="print ${img[0].endsWith('avif')?'photo':'illustration'}">
    <img class="shot" src="/assets/egunkaria/art/${img[0]}" alt="${h(img[1])}"><img class="fastener ${attach}" src="/assets/egunkaria/art/${attach}.svg" alt=""></figure>`;
}
export function stateLabel(value) {
  return ({draft:L('Zirriborroa','Borrador'),sent:L('Berrikusteko','En revisión'),
    returned:L('Zuzentzeko','Para corregir'),approved:L('Onartuta','Aprobado')})[value];
}
export const kindLabel = (kind,code=locale) => kind === 'news' ? L('Albistea','Noticia',code) : L('Elkarrizketa','Entrevista',code);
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
  forbidden:L('Ez duzu baimenik. Sartu berriro.','Falta permiso para esta acción. Vuelve a entrar.'),
  csrf:L('Saioa aldatu da. Kargatu berriro orria.','La sesión ha cambiado. Recarga la página.')
})[code] || L('Ezin izan gara konektatu. Saiatu berriro.','No se ha podido conectar. Inténtalo otra vez.');
