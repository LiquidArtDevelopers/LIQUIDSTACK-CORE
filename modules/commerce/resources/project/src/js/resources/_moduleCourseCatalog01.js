import {initCourseCatalog, node} from '../scheduled/storefront.js';
import {connectRealtime} from '../scheduled/realtime.js';

// The standalone portal owns its session and checkout. Embedded placements share
// one private bootstrap and websocket per same-origin endpoint on the page.
export {initCourseCatalog};

function connect(endpoint, roots) {
  const life=new AbortController();
  const url=new URL(endpoint,location.href);
  if(!endpoint||url.origin!==location.origin||url.search||url.hash||url.pathname!==endpoint) throw Error('catalog_path');
  const eu=roots[0].dataset.locale==='eu';
  const t=(es,euLabel)=>eu?euLabel:es;
  let config,disconnect,online=false,busy=false,hasHold=false,sequence=0;
  const active=()=>!life.signal.aborted;
  const mounts=roots.map(element=>{
    const {channel,level,viewDefault}=element.dataset;
    const root=element.querySelector('[data-panel]');
    const link=node('a','',t('Ver mis cursos','Nire ikastaroak'));
    link.href=endpoint+'#mine';
    const note=node('span','');
    note.setAttribute('role','status');
    const bar=node('div','sc-catalog__feedback',note,link);
    element.prepend(bar);
    return {element,root,channel,level,viewDefault,note,bar,link};
  });
  const canReserve=()=>online&&!busy&&active();
  function status(text) {
    for(const {root,note} of mounts) {
      note.textContent=text;
      for(const button of root.querySelectorAll('[data-reserve]')) button.disabled=!canReserve();
    }
  }
  function failed() {
    online=false;
    for(const {root,link} of mounts) {
      root.replaceChildren();
      link.href=endpoint;
      link.textContent=t('Abrir catálogo','Ireki katalogoa');
    }
    status(t('No se pudo actualizar el horario.','Ezin izan da ordutegia eguneratu.'));
  }
  async function request(action,data={}) {
    const opts=action?{
      method:'POST',headers:{'X-Scheduled-Csrf':config.csrf,'Content-Type':'application/json'},
      body:JSON.stringify({action,...data})
    }:{headers:{'X-Scheduled-Catalog':'1'}};
    const response=await fetch(endpoint,{...opts,cache:'no-store',credentials:'same-origin',redirect:'error',
      signal:AbortSignal.any([life.signal,AbortSignal.timeout(15000)])});
    if(!response.ok||!active()) {
      if(active()&&[401,403,404].includes(response.status)) {disconnect?.();failed();}
      throw Error('catalog');
    }
    const result=await response.json();
    if(!result.ok) throw Error('catalog');
    return result.result;
  }
  async function refresh() {
    const current=++sequence;
    const snapshot=await request('catalog');
    if(!active()||current!==sequence) return;
    hasHold=!!snapshot.hold;
    for(const {view,link,channel} of mounts) {
      link.href=endpoint+'#'+(hasHold?channel:'mine');
      link.textContent=hasHold?t('Continuar reserva','Jarraitu erreserbarekin'):t('Ver mis cursos','Nire ikastaroak');
      view.calendar(snapshot,channel);
    }
  }
  async function perform(action,data) {
    if(action!=='hold'||!canReserve()) return;
    busy=true;
    status(t('Reservando plaza…','Lekua gordetzen…'));
    try {
      await request(action,data);
      if(active()) location.assign(endpoint);
    } catch {
      busy=false;
      if(!active()) return;
      try {
        await refresh();
        status(hasHold?t('Comprueba tu reserva.','Egiaztatu zure erreserba.'):t('Revisa la disponibilidad.','Egiaztatu leku libreak.'));
      } catch { if(active()) failed(); }
    }
  }
  async function start() {
    config=await request();
    if(!active()||config.admin||config.simulation||config.paths?.[config.locale]!==endpoint) throw Error('catalog');
    for(const mount of mounts) {
      if(!Object.hasOwn(config.channels,mount.channel)) throw Error('channel');
      mount.view=initCourseCatalog({root:mount.root,config:{...config,catalogView:mount.viewDefault,catalogHeadingLevel:mount.level},
        t,perform,canReserve,go:tab=>location.assign(endpoint+(tab==='mine'?'#mine':''))});
    }
    await refresh();
    if(!active()) return;
    disconnect=connectRealtime({getConfig:()=>request('ticket'),onChange:refresh,onStatus:value=>{
      if(!active()) return;
      online=value==='online';
      status(online?t('En directo','Zuzenean'):value==='connecting'?t('Conectando…','Konektatzen…'):t('Sin conexión en directo','Zuzeneko konexiorik gabe'));
    }});
  }
  window.addEventListener('pageshow',event=>{if(event.persisted) busy=false;},{signal:life.signal});
  start().catch(()=>{if(active()) failed();});
  return ()=>{
    life.abort();disconnect?.();
    for(const {bar,root} of mounts) {bar.remove();root.replaceChildren();}
  };
}

export default function initModuleCourseCatalog01(scope=document) {
  let cleanups=[];
  const clear=()=>{for(const cleanup of cleanups) cleanup();cleanups=[];};
  const scan=()=>{
    clear();
    const groups=new Map();
    const selector='[data-course-catalog01="embedded"]';
    for(const el of scope.matches?.(selector)?[scope]:scope.querySelectorAll(selector)) {
      const key=el.dataset.endpoint;
      if(!groups.has(key)) groups.set(key,[]);
      groups.get(key).push(el);
    }
    for(const [url,roots] of groups) cleanups.push(connect(url,roots));
  };
  scan();
  window.addEventListener('app:languagechange',scan);
  return ()=>{window.removeEventListener('app:languagechange',scan);clear();};
}
