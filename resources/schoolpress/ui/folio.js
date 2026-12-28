import {L,h} from './text.js';

export function pageArrow(direction) {
  return `<span class="page-arrow${direction==='back'?' page-arrow-back':''}" aria-hidden="true"></span>`;
}

// Algunos navegadores sustituyen «eu-ES» por castellano al formatear el mes.
const monthsEU=['urtarrila','otsaila','martxoa','apirila','maiatza','ekaina',
  'uztaila','abuztua','iraila','urria','azaroa','abendua'];
const monthsES=['Enero','Febrero','Marzo','Abril','Mayo','Junio',
  'Julio','Agosto','Septiembre','Octubre','Noviembre','Diciembre'];
function monthLabel(date,lang) {
  const [year,month]=date.split('-').map(Number);
  // bat, bost, hamar, hamabost y centenas terminadas en ehun.
  const ending=[1,5,10,15].includes(year%20) || year%100===0 && year%1000!==0?'eko':'ko';
  return L(`${year}${ending} ${monthsEU[month-1]}`,`${monthsES[month-1]} de ${year}`,lang);
}

// Dos pasadas de tinta con pequeñas variaciones en el espesor de la regla.
const rule=`<svg class="folio-rule" aria-hidden="true" focusable="false" viewBox="0 0 960 8" preserveAspectRatio="none" fill="currentColor">
  <path d="M1 1.2Q121 .2 292 1L481 .6Q650 1.5 818 .7L960 1L957 3Q826 3.8 701 3L546 3.6L372 3.1L193 3.7L0 3Z"/>
  <path d="M0 6L219 5.7L426 6.1L585 5.7L811 6.2L960 5.9L958 7.1L773 7.4L556 6.8L379 7.3L222 6.8L2 7.3Z"/>
</svg>`;

const sprig=`<svg class="folio-sprig" aria-hidden="true" focusable="false" viewBox="0 0 59 28" fill="currentColor">
  <path d="M2 19Q24 19 39 12C49 7 50 2 47 2Q43 1 43 7C42 5 38 1 33 3Q38 11 22 17C30 10 26 4 19 4Q23 14 2 19Z"/>
  <path d="M7 20C28 19 40 14 48 10Q44 19 55 18C51 26 40 22 38 17Q31 20 39 26Q25 23 25 20Z"/>
  <path d="M28 15Q37 11 36 7M33 16L47 20" fill="none" stroke="#fff9ec" stroke-width="1.2"/>
  <path d="M49 10C50 4 58 5 57 11C56 16 48 15 49 10Z" fill="#bb4226"/>
</svg>`;

export function folio(issue,index,count,lang,school) {
  const title=issue.title?.trim();
  const page=L(`${index+1}. orria`,`Página ${index+1}`,lang);
  return `<div class="folio" lang="${lang}">
    ${title?`<p class="folio-special">${h(title)}</p>`:''}
    ${rule}
    <div class="folio-meta">
      <strong class="folio-number">${L(`${h(issue.number)}. zenbakia`,`N.º ${h(issue.number)}`,lang)}</strong>
      <time datetime="${h(issue.date)}">${h(monthLabel(issue.date,lang))}</time>
      <span class="folio-school" lang="eu">${sprig}<span>${h(school)}</span>${sprig}</span>
      <b class="folio-page">${page} / ${count}</b>
    </div>
    ${rule}
  </div>`;
}

export function turns(index,count,lang) {
  if(count<=1)return '';
  return `<div class="turns" lang="${lang}">
    <button type="button" class="turn-back" ${index===0?'disabled':''}>${pageArrow('back')}${L('Aurrekoa','Anterior',lang)}</button>
    <span class="turn-count">${index+1} / ${count}</span>
    <button type="button" class="turn-next" ${index===count-1?'disabled':''}>${L('Hurrengoa','Siguiente',lang)}${pageArrow('next')}</button>
  </div>`;
}
