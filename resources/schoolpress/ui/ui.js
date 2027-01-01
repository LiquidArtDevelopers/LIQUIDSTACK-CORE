import {L,h,locale,applyLanguage,languagesFor,languageNames,animals,animal,face,icon,brand,markLogo,applyIdentity,message,watchPhotos} from './text.js';
import {photoDesk} from './photos.js';
import {customize} from './identity.js';
import {useAlbum} from './text.js';
let albumTeacher;
import {desk, editStory, profiles, storyDialog} from './desk.js';
import {edition} from './edition.js';
import {pageArrow} from './folio.js';
import {createExpiryTimer} from './expiry.js';
import {confirmsChange} from './confirmation.js';

const byId = id => document.getElementById(id);
const main = byId('stage'), bar = byId('bar'), popup = byId('popup'), notice = byId('notice');
// Preserve the original elements and their listeners across guest renders.
const siteMenu = Array.from(bar.children);
const reduced = matchMedia('(prefers-reduced-motion: reduce)');
let state, view = 'home', detail = null, timer, navigating = false, life;
// Al cambiar de perfil en un equipo compartido, retira de las demás pestañas la vista anterior.
const deskPath=location.pathname.replace(/\/$/,'');
const teacherDesk=deskPath.endsWith('/schoolpress');
const exampleNode=teacherDesk && byId('teacher-example');
const example=exampleNode?JSON.parse(exampleNode.textContent):null;
if(exampleNode)exampleNode.remove();
const adminBase=teacherDesk?deskPath.slice(0,-'/schoolpress'.length):'';
const apiPath=teacherDesk?deskPath+'/api':'/egunkaria/ikasleak/api';
const canManagePhotos=()=>teacherDesk && teacher() && state.canManagePhotos && !state.photosUnavailable;
watchPhotos();
const profilesChannel=!teacherDesk && typeof BroadcastChannel==='function'?new BroadcastChannel('schoolpress-pupils'):null;
const session = new AbortController();
profilesChannel?.addEventListener('message',()=>{
  // Recargar con ?entry=1 aquí invalidaría la sesión recién abierta en la otra pestaña.
  profilesChannel.close();
  session.abort();
  expiry.reset(0);
  life?.destroy?.();
  life=null;
  popup.close();
  popup.replaceChildren();
  notice.replaceChildren();
  notice.className='';
  bar.replaceChildren();
  state=detail=null;
  main.inert=false;
  main.removeAttribute('aria-busy');
  main.className='home';
  main.innerHTML=`<p role="status">${L('Beste fitxa batean aldatu da saioa.','La sesión ha cambiado en otra pestaña.')}</p>
    <button class="primary">${icon('arrow')}${L('Berriro sartu','Volver a entrar')}</button>`;
  main.querySelector('button').onclick=()=>location.reload();
});
const teacher = () => state.role === 'teacher';
const logged = () => state.role !== 'guest';
const expiry = createExpiryTimer(clearDesk);
function clearDesk(){
  life?.destroy?.();
  life=null;
  popup.close();
  popup.replaceChildren();
  main.replaceChildren();
  bar.replaceChildren();
  location.replace(teacherDesk?adminBase+'/login':'/egunkaria/ikasleak/');
}
document.addEventListener('visibilitychange',()=>{
  if(!document.hidden)expiry.check();
});
function notify(text, error = false) {
  clearTimeout(timer);
  notice.textContent = text;
  notice.className = text ? (error ? 'show error' : 'show') : '';
  timer = setTimeout(()=> notice.className='', error ? 7200 : 3200);
}
async function request(payload, {refreshState=true,entry=false,watch,keepalive=false}={}) {
  const options = payload ? {
    method:'POST', headers:{'Content-Type':'application/json','X-CSRF':state.csrf},body:JSON.stringify(payload)
  } : {};
  if(teacherDesk && state?.issue?.id)options.headers={...options.headers,'X-Issue':String(state.issue.id)};
  const endpoint=apiPath+(watch?'?'+new URLSearchParams(watch):!teacherDesk && entry?'?entry=1':'');
  let response,result;
  try {
    response = await fetch(endpoint, { ...options,cache:'no-store',signal:session.signal,keepalive });
    result = await response.json();
  } catch(error) {
    if(session.signal.aborted || (response && !response.ok) ||
      !['review','deleteStory','layout','submitIssue','publishIssue','returnIssue','withdrawIssue'].includes(payload?.action))throw error;
    const current=await request(null,{refreshState:false});
    if(!confirmsChange(payload,current))throw error;
    if(refreshState)state=current;
    return current;
  }
  session.signal.throwIfAborted();
  if(result.error==='expired')clearDesk();
  if(result.error==='locked')throw Object.assign(new Error('locked'),{wait:result.retryAfter});
  if (!response.ok || result.error) throw Object.assign(new Error(result.error || 'network'),{
    rejected:response.status>=400 && response.status<500
  });
  if(watch || keepalive || payload?.mode==='release')return result;
  if(refreshState)state = result;
  expiry.reset(result.idleSeconds);
  if (payload && ['login','logout'].includes(payload.action)) profilesChannel?.postMessage('changed');
  return result;
}
function celebrate() {
  if (reduced.matches || !window.gsap) return;
  const plane = Object.assign(new Image(),{src:'/assets/egunkaria/art/plane.svg',className:'sent-plane',alt:''});
  document.body.append(plane);
  gsap.timeline({onComplete:()=>plane.remove()})
    .fromTo(plane,{autoAlpha:0,x:0,y:0,scale:.5,rotation:-14},{autoAlpha:1,x:'12vw',y:'-14vh',scale:1.1,rotation:10,duration:.5,ease:'power2.out'})
    .to(plane,{x:'55vw',y:'-70vh',autoAlpha:0,scale:.7,rotation:-8,duration:.85,ease:'power2.in'});
}
function modal(content, extra = '') {
  popup.className = extra;
  popup.innerHTML = `<button type="button" class="round close" aria-label="${L('Itxi','Cerrar')}">${icon('close')}</button>${content}
    <p class="form-error" role="alert"></p>`;
  popup.querySelector('.close').onclick = () => popup.close();
  if (!popup.open) popup.showModal();
  popup.querySelector('[autofocus]')?.focus();
  popup.scrollTop=0;
  if (!reduced.matches && window.gsap) gsap.fromTo(popup,{scale:.96,opacity:0},{scale:1,opacity:1,duration:.22,overwrite:true});
  return popup;
}
function onForm(d, callback) {
  const form = d.querySelector('form');
  form.onsubmit = async ev => {
    ev.preventDefault();
    if (form.inert) return;
    form.inert = true;
    const err = d.querySelector('.form-error');
    err.textContent = '';
    try { await callback(new FormData(form),ev.submitter); }
    catch (e) {
      err.textContent = e.wait?L(`Saiatu berriro ${Math.ceil(e.wait/60)} minutu barru edo eskatu laguntza irakasleari.`,
        `Espera ${Math.ceil(e.wait/60)} min o pide ayuda a tu profe.`):message(e.message);
      form.inert = false;
      const pin = form.querySelector('input[type=password]');
      if (pin) { pin.select(); pin.focus(); }
    } finally { form.inert = false; }
  };
}
async function go(next = 'home', args = null, options = {}) {
  if (navigating || session.signal.aborted) return;
  navigating = true;
  main.inert=true;
  try {
    if(life?.leave && !await life.leave())return;
    if (life?.flush && !options.discard) await life.flush();
    if (life?.release) await life.release();
    if (next === 'panel' && teacherDesk && teacher()) {
      // WebAdmin conserva su propio idioma y su sesión. No trasladar parámetros del aula.
      life?.destroy?.();
      life=null;
      location.assign(adminBase);
      return;
    }
    if (next === 'logout' && !teacherDesk) {
      await request({action:'logout'});
      next='home';
    }
    const cycle = next === 'language';
    if (cycle) { next=view; args=detail; }
    if (options.refresh || cycle) await request(null,{entry:!logged()});
    if (next==='podcast') {
      if (logged() && state.podcast) {
        location.assign('/podcast/studio?mode='+state.role+'&lang='+locale);
        return;
      }
      next='home';
    }
    if (!logged() || next==='edition' && !state.layoutVersion || next==='profiles' && !teacher()) next='home';
    if (next==='example' && (!teacher() || !example)) next='home';
    if (['photos','album'].includes(next) && !canManagePhotos()) next='home';
    if (cycle && next==='example') args=life?.position;
    if (next==='album') ({albumTeacher}=await import('./album-teacher.js'));
    // Al consultar nuevas aprobaciones, mantener la hoja que se está maquetando.
    if(next==='edition' && view===next && !args && life?.issueId===state.issue?.id) args=life.position;
    if(next==='edition' && state.issue.status==='draft'){
      const tab=crypto.randomUUID().replaceAll('-','');
      await request({action:'layoutTurn',mode:'take',issueId:state.issue.id,tab});
      args={...args,tab};
    }
    popup.close();
    if(view==='example')popup.replaceChildren();
    life?.destroy?.();
    view=next;
    detail=args;
    main.inert=false;
    render(cycle);
  } catch(e) { notify(message(e.message),true); }
  finally { navigating=false;main.inert=false; }
}
const ctx = { celebrate,get data(){return state;},teacher,main,modal,request,notify,go,onForm,clearDesk,read:s=>storyDialog(ctx,s),
  hasExample:!!example,apiPath,
  customize:()=>{if(teacher())customize(ctx,()=>life?.flush?.());} };
useAlbum(ctx);
function header() {
  const home = view === 'home';
  const allowed = languagesFor(state);
  const next = allowed[(allowed.indexOf(locale)+1) % allowed.length];
  const lang = allowed.length < 2 ? '' : `<button class="lang" data-do="lang" aria-label="${languageNames[next]}">${
    allowed.map(code=>`<span class="${code===locale?'current':''}">${code.toUpperCase()}</span>`).join('<i>/</i>')
  }</button>`;
  const i=state.identity;
  const logo = `${markLogo(i)}
    <span class="paper-id" lang="eu"><strong>${h(i.name)}</strong><span>${h(i.tagline||i.school)}</span></span>`;
  const leave = teacherDesk && teacher()
    ? `<a class="link" data-do="panel" href="${h(adminBase)}">${pageArrow('back')}${L('Panelera itzuli','Volver al panel')}</a>`
    : logged() && !teacherDesk ? `<button class="link" data-do="logout">${icon('exit')}${L('Irten','Salir')}</button>` : '';
  bar.innerHTML = `<div class="top">
    ${logged()?`<button class="mark" data-do="home" aria-label="${h([i.shortName,i.name,i.tagline||i.school,L('Erredakzioa','Redacción')].join(' · '))}">${logo}</button>`:`<span class="mark">${logo}</span>`}
    <div class="controls">${lang}${leave}</div></div>`;
  if (!logged()) bar.querySelector('.top').append(...siteMenu);
  if (logged()) bar.innerHTML += `<nav aria-label="${L('Erredakzioa','Redacción')}"${state.podcast?` data-studio="${state.role}"`:''}>
    <strong>${teacher()?icon('pen'):face(state.actor)} ${teacher()?L('Irakaslea','Docente'):animal(state.actor)}</strong>
    <button data-do="home" ${home?'aria-current="page"':''}>${icon('pen')}${teacher()?L('Berrikusi','Revisar'):L('Nire lanak','Mis textos')}</button>
    ${state.layoutVersion ? `<button data-do="edition" ${view==='edition'?'aria-current="page"':''}>${icon('page')}${L('Egunkaria','Periódico')}</button>`:''}
    ${state.podcast?`<button data-do="podcast"><img class="icon" src="/assets/egunkaria/art/mikroa.svg" width="28" height="34" alt="">${L('Podcasta','Podcast')}</button>`:''}
    ${canManagePhotos()?`<button data-do="photos" ${['photos','album'].includes(view)?'aria-current="page"':''}><img src="/assets/egunkaria/art/camera.svg" width="32" alt="">${L('Argazkiak','Fotos')}</button>`:''}
    ${teacher()?`<button data-do="profiles" ${view==='profiles'?'aria-current="page"':''}>${icon('team')}${L('Taldea','Equipo')}</button>`:''}
  </nav>`;
}
function how() {
  const steps = [
    ['pencil', L('Aukeratu zure animalia eta idatzi lau zenbakiko gakoa.','Elige tu animal y escribe tu clave de cuatro cifras.')],
    ['notebook', L('Aukeratu lana. Albiste bat idatzi, elkarrizketa bat egin, liburu edo film bati buruzko iritzia eman edo ipuin bat jarraitu dezakezu.','Elige qué hacer. Puedes escribir una noticia, entrevistar a alguien, comentar un libro o una película, o continuar un relato.')],
    ['plane', L('Bidali irakasleari. Itzultzen badizu, irakurri oharra eta saiatu berriro.','Envíala al profe. Si te la devuelve, lee su nota y vuelve a intentarlo.')]
  ];
  modal(`<h2 id="modal-heading">${L('Nola hasi?','¿Cómo empiezo?')}</h2>
    <ol class="guide">${steps.map(([src,text])=>`<li><img src="/assets/egunkaria/art/${src}.svg" alt="">${text}</li>`).join('')}</ol>
    <p class="hint">${privacy()}</p>`);
}
function privacy() {return L('Ez idatzi benetako izenik edo datu pertsonalik.','Evita los nombres reales y los datos personales.');}
function login(id) {
  const d=modal(`<form class="login">
    ${face(id)}
    <h2 id="modal-heading">${animal(id)}</h2>
    <label for="key">${L('Idatzi zure gakoa','Escribe tu clave')}</label>
    <input autofocus type="password" inputmode="numeric" name="pin" id="key" pattern="[0-9]{4}" required maxlength="4" autocomplete="off" placeholder="····">
    <button class="primary">${L('Sartu','Entrar')} ${icon('arrow')}</button>
    <p class="hint">${L('Ez dakizu gakoa? Galdetu irakasleari.','¿No sabes la clave? Pregunta a tu profe.')}</p>
    </form>`,'small');
  onForm(d,async data=>{
    await request({action:'login',id,password:data.get('pin')});
    await go();
  });
}
function landing() {
  const active = Object.keys(animals).filter(id=>state.profiles.some(p=>p.id===id && p.enabled));
  const attachments = ['tape','pin','peg','stitch','pin','tape'];
  const items = active.map((id,index)=>{
    const fastener = attachments[index % attachments.length];
    return `<button class="reporter ${h(id)}" data-id="${h(id)}" aria-haspopup="dialog">
      <span class="mini-print">
        <img alt="" class="fastener ${fastener}" src="/assets/egunkaria/art/${fastener}.svg">
        ${face(id)}
        <strong>${animal(id)}</strong>
      </span></button>`;
  });
  main.innerHTML=`<div class="entry ${active.length>3?'large-team':''}">
    <h1>${brand(state.identity)}</h1>
    <p class="overline" lang="eu"><span>${h(state.identity.tagline||state.identity.school)}</span></p>
    ${!state.accessOpen?`<section class="choose">
      <img src="/assets/egunkaria/art/notebook.svg" width="116" height="96" alt="">
      <h2>${L('Erredakzioa itxita dago','La redacción está cerrada')}</h2>
      <p>${L('Irakasleak irekiko duenean, zure animalia aukeratu ahal izango duzu.','Cuando tu profe la abra podrás elegir tu animal.')}</p>
      <a class="issue-archive" href="/egunkaria/">${L('Irakurri egunkaria','Leer el periódico')}</a>
    </section>`:`<section class="choose">
      <h2>${L('Zein kazetari zara?','¿Qué periodista eres?')}</h2>
      <p>${active.length?L('Aukeratu zure animalia erredakzioan sartzeko.','Elige tu animal para entrar en la redacción.'):
        L('Irakasleak taldea prestatu behar du.','Tu profe tiene que preparar el equipo.')}</p>
      <div class="casting">${items.join('')}</div>
    </section>
    <button class="guide-button" data-do="help">${icon('help')} ${L('Nola hasi?','¿Cómo empiezo?')}</button>`}
    <aside aria-hidden="true" class="margins">
      <span class="flight"><img src="/assets/egunkaria/art/plane.svg" alt=""><svg viewBox="0 0 174 124" fill="none"><path d="M3 121C42 90 91 122 95 78C98 44 43 74 75 82C123 93 120 30 170 6" stroke="currentColor" stroke-dasharray="6 6" stroke-linecap="round" stroke-width="2"/></svg></span>
      <img class="pencil" src="/assets/egunkaria/art/pencil.svg" alt=""><img class="camera" src="/assets/egunkaria/art/camera.svg" alt="">
      <img class="boat" src="/assets/egunkaria/art/paperboat.svg" alt="">
    </aside>
  </div>`;
  if (reduced.matches || !window.gsap) return;
  const anim = gsap.context(()=>{
    gsap.from('.reporter',{opacity:0,y:28,scale:.94,duration:.54,ease:'back.out(1.7)',stagger:.09,clearProps:'transform,opacity'});
    gsap.from('.flight',{x:-25,y:18,opacity:0,duration:.8,ease:'power2.out'});
    gsap.to('.flight img',{y:-6,rotation:4,repeat:-1,yoyo:true,duration:3,ease:'sine.inOut'});
    gsap.to('.boat',{rotation:7,repeat:-1,yoyo:true,duration:2.9,ease:'sine.inOut'});
  },main);
  return {destroy:()=>anim.revert()};
}
function render(cycle=false) {
  clearTimeout(timer);
  notice.replaceChildren();
  notice.className='';
  applyLanguage(state,cycle);
  applyIdentity(state.identity);
  header();
  main.removeAttribute('aria-busy');
  main.className=view==='example'?'edition':view;
  byId('colophon').innerHTML=`<span>LiquidStack · Liquid Art Developers</span>
    ${logged()?'':`<a href="/egunkaria/" class="issue-archive">${icon('page')}${L('Hemeroteka','Hemeroteca')}</a>`}
    <span>${privacy()}</span>`;
  life = !logged()?landing():view==='example'?edition({
    main,modal,notify,publicView:true,teacher:()=>false,backToReview:()=>go('home'),
    data:{...example,identity:state.identity},
  },detail):view==='edition'?edition(ctx,detail):view==='profiles'?profiles(ctx):
    view==='album'?albumTeacher(ctx):view==='photos'?photoDesk(ctx,adminBase):view==='edit'?editStory(ctx,detail):desk(ctx);
  if (logged() && !reduced.matches && window.gsap) {
    const entrants=main.querySelectorAll('.choices button, .welcome .portrait, .roster .row, .sheet');
    if(entrants.length) gsap.from(entrants,{y:13,opacity:0,duration:.32,stagger:.045,ease:'power2.out',clearProps:'opacity,transform'});
  }
  main.focus({preventScroll:true});
  window.scrollTo(0,0);
}
byId('press').addEventListener('click',e=>{
  const action=e.target.closest('[data-do]')?.dataset.do;
  if(action==='panel' && teacherDesk && teacher()){
    if(e.button!==0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey)return;
    e.preventDefault();
    return go('panel');
  }
  if(action==='help') how();
  else if(action==='lang') go('language');
  else if(action==='logout') go('logout');
  else if(['home','edition','profiles','photos','album','podcast'].includes(action)) go(action,null,{refresh:true});
  const reporter=e.target.closest('.reporter');
  if(reporter) login(reporter.dataset.id);
});
window.addEventListener('beforeunload',event=>{
  if(life?.dirty?.()) {event.preventDefault();event.returnValue=true;}
});
window.addEventListener('pageshow',e=>{ if(e.persisted && !session.signal.aborted) location.reload(); });
let resumePodcast=false;
try {
  const url=new URL(location.href);
  resumePodcast=url.searchParams.get('resume')==='podcast' && sessionStorage.getItem('schoolpress-podcast-return')==='1';
  sessionStorage.removeItem('schoolpress-podcast-return');
  if(url.searchParams.has('resume')) {url.searchParams.delete('resume'); history.replaceState(null,'',url);}
} catch { /* En un navegador sin almacenamiento, conservar el acceso normal por PIN. */ }
request(null,{entry:!teacherDesk && !resumePodcast}).then(()=>{
  render();
}).catch(()=>{
  if(session.signal.aborted)return;
  main.removeAttribute('aria-busy');
  main.innerHTML=`<p>${message('connection')}</p><button class="primary">${L('Berriro','Reintentar')}</button>`;
  main.querySelector('button').onclick=()=>location.reload();
});
