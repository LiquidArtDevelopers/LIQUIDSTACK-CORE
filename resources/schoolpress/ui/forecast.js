import {L,h} from './text.js';

const labels=[
  ['Eguzkitsu','Soleado'],['Ostarteak','Nubes y claros'],['Hodeitsu','Nublado'],
  ['Lainoa','Niebla'],['Zirimiria','Llovizna'],['Euria','Lluvia'],
  ['Elurra','Nieve'],['Ekaitza','Tormenta'],['Zaparradak','Chubascos']
];
const weekdays=[
  ['Igandea','Domingo'],['Astelehena','Lunes'],['Asteartea','Martes'],['Asteazkena','Miércoles'],
  ['Osteguna','Jueves'],['Ostirala','Viernes'],['Larunbata','Sábado']
];
function symbol(code) {
  if(code===0) return 0;
  if(code<=2) return 1;
  if(code===3) return 2;
  if(code<=48) return 3;
  if(code<=57) return 4;
  if(code<=67) return 5;
  if(code<=77 || code===85 || code===86) return 6;
  return code>=95 ? 7 : 8;
}
export function sky(index) {
  return `<span class="sky row-${Math.floor(index/3)}" aria-hidden="true"><img src="/assets/egunkaria/art/eguraldia.png" alt=""
    style="left:${-(index%3)*100}%;top:${-Math.floor(index/3)*100}%"></span>`;
}
export const localDate=()=>{
  const parts=new Intl.DateTimeFormat('en-GB',{timeZone:'Europe/Madrid',year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(new Date());
  return ['year','month','day'].map(name=>parts.find(p=>p.type===name).value).join('-');
};
let current, expires=0, pending;
function getForecast() {
  if(current && Date.now()<expires && current.days[0].date===localDate())return Promise.resolve(current);
  if(!pending) pending=fetch('/egunkaria/weather',{cache:'no-store'}).then(async response=>{
    if(!response.ok)throw Error('forecast');
    const data=await response.json();
    if(data.days?.length!==7 || data.days[0].date!==localDate())throw Error('dates');
    current=data;
    expires=Date.now()+(data.stale?60_000:900_000);
    return data;
  }).finally(()=>{pending=null;});
  return pending;
}
export function forecastHTML(lang) {
  return `<section class="forecast" lang="${lang}">
    <h2>${L('Zer eguraldi egingo du?','¿Qué tiempo hará?',lang)}</h2>
    <div class="forecast-content" aria-live="polite">${L('Iragarpena jasotzen…','Consultando la previsión…',lang)}</div>
    <footer><span class="forecast-time"></span><a href="https://open-meteo.com/" target="_blank" rel="noopener noreferrer">Open-Meteo</a></footer>
  </section>`;
}
export async function fillForecast(host) {
  const box=host.querySelector('.forecast');
  if(!box)return;
  const content=box.querySelector('.forecast-content');
  const locale=box.lang==='es'?'es-ES':'eu-ES';
  const t=(eu,es)=>L(eu,es,box.lang);
  try{
    const {days,updatedAt,stale}=await getForecast();
    content.innerHTML=`<ol>${days.map(day=>{
      const date=new Date(day.date+'T12:00:00Z');
      const weekday=t(...weekdays[date.getUTCDay()]);
      const index=symbol(day.code);
      return `<li>
        <time datetime="${h(day.date)}"><b>${weekday}</b> ${day.date.slice(8)}/${day.date.slice(5,7)}</time>
        ${sky(index)}<span>${t(...labels[index])}</span>
        <strong><span>${day.max}°</span> ${day.min}°</strong>
      </li>`;
    }).join('')}</ol>`;
    box.querySelector('.forecast-time').textContent=(stale?t('Azken datuak','Últimos datos disponibles'):t('Eguneratua','Actualizado'))+' · '+
      new Date(updatedAt).toLocaleString(locale,{dateStyle:'short',timeStyle:'short',timeZone:'Europe/Madrid'})+' · °C';
  }catch{
    content.innerHTML=`<p>${t('Ezin izan dugu iragarpena lortu.','No se ha podido obtener la previsión.')}</p>
      <button class="secondary">${t('Saiatu berriro','Reintentar')}</button>`;
    content.querySelector('button').onclick=e=>{e.currentTarget.disabled=true;fillForecast(host);};
  }
}
// Actualizar las pestañas abiertas al regresar y al cambiar de día.
export function watchForecast(host) {
  if(!host.querySelector('.forecast'))return;
  let today=localDate();
  const refresh=()=>{
    if(document.hidden)return;
    const day=localDate();
    if(day!==today || Date.now()>=expires){today=day;fillForecast(host);}
  };
  fillForecast(host);
  const id=setInterval(refresh,60_000);
  document.addEventListener('visibilitychange',refresh);
  return ()=>{clearInterval(id);document.removeEventListener('visibilitychange',refresh);};
}
