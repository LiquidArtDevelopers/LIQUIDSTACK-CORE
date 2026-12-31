import {L,h,icon,brand,kindLabel,kindArt,picture,storyImage,message,paperLanguage,locale} from './text.js';
import {storyDialog} from './desk.js';
import {widgets,widgetHTML,bindWidgets} from './widgets.js';
import {sudokuOptions} from './pastimes.js';
import {isNextScene} from './challenges.js';
import {sky} from './forecast.js';
import {printIssue} from './print.js';
import {folio,pageArrow,turns} from './folio.js';
import {mountTrays,rail} from './trays.js';
import {issueBar,issueActions,issueHint,bindIssues} from './issues.js';
import {turnBar,followTurn} from './layout-turn.js';

const MAX_PAGES = 24;
const MAX_GAMES = 12;
const WEATHER = 'widget-weather';
const isGame = id=>id!==WEATHER && id.startsWith('widget-');
const baseId = id=>id.split(':')[0];
const pageName = (index,lang=locale) => L(`${index+1}. orria`,`Página ${index+1}`,lang);
const disabled = condition => condition ? 'disabled' : '';

// Pequeños dibujos de la bandeja. Los juegos que se crean se pintan en widgets.js.
const doodles={
  writing:'<path d="M3 32 12 7l9 25m-15-8h12M3 36h35" stroke="#286246"/><path d="m22 27 3-8L39 4l5 5-15 16z" fill="#ffce58"/><path d="m37 6 5 5M25 19l4 5m-6 2 3-1" stroke="#b53f23"/>',
  weather:'<circle cx="20" cy="17" r="10" fill="#ffc34e" stroke="#ad522a"/><path d="M20 2v3M4 17h3M32 6l-3 3m-21-3 3 3M35 17h4M8 29l3-3" stroke="#ad522a"/><path d="M19 36c-12 0-9-13 .1-12C20 11 39 13 38 25c9-1 10 12 0 11Z" fill="#d4e8f4"/>',
  maze:'<path d="M5 10V4h36v32H5V16h14v8h-7m0-14h14v19H12M33 5v11m8 7h-8v7"/><path d="M1 13h21v13H9" stroke="#d14a24" stroke-dasharray="2 3"/>',
  sudoku:'<path d="M6 4h34l-1 32H6Zm11 0v32M29 4v32M6 15h34M6 25h34"/><path d="M10 8c0-4 7-1 2 2l-2 2h4M32 29l2-1v5m-8-14h-5v2h4q2 3-4 2" stroke="#b53f23"/>',
  wordsearch:'<path d="M6 11l3-7 3 7m-5-2h4m9-4h5l-5 6h5m8-6 3 6 3-6M6 18h6m-3 0v5m11-6 6 6m0-6-6 6m13-6v6h6M6 36v-7l3 4 3-4v7m9-7v7m0-3 5-4m-4 3 4 4m7-7v7m0-7h6m-6 4h4"/><path d="M5 15C-1 16-1 3 6 2l33-.5c7 0 7 11 1 11Z" stroke="#cf502e"/>',
  maths:'<path d="M8 10h10m-5-5v10m14 16h10m-10-6h10" stroke="#b43a23" stroke-width="3"/><path d="M28 10h10M9 24l9 9m-9 0 9-9" stroke-width="3"/>',
  differences:'<path d="m2 18 10-9 10 10M5 16v16h14V16m-9 16v-8h4v8m10-14 10-9 10 10m-17-3v16h14V16m-9 16v-8h4v8"/><path d="M37 9V5h4v10" stroke="#c74a28"/><circle cx="12" cy="18" r="2" fill="#f3be42"/>',
};
function drawing(id) {
  return `<svg viewBox="0 0 46 40" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${doodles[id.slice(7)]}</svg>`;
}

export function edition(ctx,position) {
  const {main}=ctx;
  const {issue}=ctx.data;
  const publicView=!!ctx.publicView, teacher=ctx.teacher();
  const shared=!publicView && issue.status==='draft';
  let tab=position?.tab;
  let turnState=ctx.data.turn, live;
  let locked=!shared || !turnState?.mine;
  let stock=ctx.data.approvedStamp;
  const reviewedPages=teacher && !publicView && issue.status==='review'?new Set():null;
  const lang=paperLanguage(ctx.data);
  let stories=publicView?ctx.data.stories:ctx.data.stories.filter(s=>s.status==='approved');
  const extras=new Map(widgets(lang).map(w=>[w.id,w]));
  const get=id=>{
    const widget=extras.get(baseId(id));
    return widget?{...widget,id}:stories.find(s=>s.id===id);
  };
  const $=selector=>main.querySelector(selector);
  const previous=[];
  let pages=ctx.data.pages, version=ctx.data.layoutVersion;
  let current=Math.min(position?.page ?? 0,pages.length-1);
  const seeds=new Set(pages.flat().filter(isGame).map(id=>id.split(':')[1]));
  let unmount, unbind, releaseShelf, trays, saving, timeout, failure;
  let destroyed=false, preview=locked, ink=false, shelfOpen='';
  const available=()=>{
    const placed=new Set(pages.flat());
    return stories.filter(s=>!placed.has(s.id));
  };
  const startShelf=()=>!preview && !pages[current].length && available().length?'work':'';

  // Cada operación crea un nuevo reparto de páginas. Una respuesta tardía solo
  // confirma la copia enviada, incluso al deshacer mientras se está guardando.
  let saved=JSON.stringify(pages);
  const changed=()=>JSON.stringify(pages)!==saved;
  const dirty=()=>!!saving || changed();
  const blocked=()=>failure && ['conflict','layout','forbidden','csrf','turn'].includes(failure.message);
  function status() {
    if(destroyed || locked)return;
    $('.saved').classList.toggle('unsaved',!!failure);
    $('.saved').textContent=failure?L('Gorde gabe','Sin guardar'):
      dirty()?L('Gordetzen…','Guardando…'):L('Gordeta','Guardado');
    $('.retry').hidden=!failure || !!blocked();
    $('.issue-alert').hidden=!blocked();
    if(blocked()){
      $('.issue-alert p').textContent=failure.message==='conflict'
        ?L('Beste norbaitek egunkaria aldatu du. Zure azken aldaketak ez dira gorde. Kargatu berriro taldearen bertsioa ikusteko.',
           'Alguien ha cambiado el periódico. Tus últimos cambios no se han guardado. Vuelve a cargar la versión del equipo.')
        :message(failure.message);
      unmount?.();
      releaseShelf?.();
      main.querySelectorAll('.tools button, [data-sudoku-size], .add-page, .remove-page, .collect, .select, .widgets, [data-widget-add], [data-story-add], .save, .undo, [data-issue-action]')
        .forEach(b=>b.disabled=true);
    }
  }
  async function persist() {
    while(!destroyed && changed()){
      const snapshot=pages;
      const result=await ctx.request({action:'layout',issueId:issue.id,pages:snapshot,layoutVersion:version,tab});
      version=result.layoutVersion;
      saved=JSON.stringify(snapshot);
    }
  }
  async function flush() {
    clearTimeout(timeout);
    if(blocked())throw failure;
    if(saving)return saving;
    if(!changed())return;
    failure=null;
    status();
    saving=persist().catch(error=>{
      failure=error;
      throw error;
    }).finally(()=>{saving=null;status();});
    return saving;
  }
  async function save(explicit=false) {
    try {
      await flush();
      if(explicit && !destroyed)ctx.notify(L('Egunkaria gordeta!','¡Periódico guardado!'));
    } catch(e) {
      if(destroyed)return;
      if(blocked())$('.issue-alert').scrollIntoView({block:'nearest'});
      else ctx.notify(message(e.message),true);
    }
  }
  function change(next,index=current,focus='[aria-current="page"]',undo=false) {
    if(blocked())return;
    if(!undo)previous.push({pages,current});
    const newPage=index!==current || next.length!==pages.length;
    pages=next;
    current=index;
    if(newPage)shelfOpen=startShelf();
    failure=null;
    clearTimeout(timeout);
    if(focus){
      render(focus);
      if(newPage && shelfOpen)showShelf();
    }
    else {
      $('.undo').disabled=!previous.length;
      status();
    }
    if(dirty())timeout=setTimeout(()=>save(),350);
  }
  function thumbnail(s) {
    if(s.kind==='widget')return drawing(baseId(s.id));
    const img=storyImage(s.image,ctx,lang,'thumb');
    const fallback=kindArt(s.kind);
    return `<img class="thumb ${img?'':'no-photo'}" ${img?.media?'data-school-photo ':''}src="${h(img?.src || '/assets/egunkaria/art/'+fallback)}" alt="" draggable="false">`;
  }
  function workCard(s) {
    return `<button data-story-add="${h(s.id)}" title="${h(s.bookTitle?s.bookTitle+' · '+s.title:s.title)}">
      <span class="work-photo">${thumbnail(s)}</span>
      <span><small>${kindLabel(s.kind)}${s.bookTitle?' · '+h(s.bookTitle):''}</small><strong>${h(s.title)}</strong></span>
      ${icon('plus')}
    </button>`;
  }
  function emptyShelf() {
    const waiting=ctx.data.stories.filter(s=>s.status==='sent').length;
    const pending=waiting===1
      ? L('Lan bat dago irakaslearen onarpenaren zain.','Queda un trabajo por revisar.')
      : L(`${waiting} lan daude irakaslearen onarpenaren zain.`,`Quedan ${waiting} trabajos por revisar.`);
    return `<p class="stock-note">${stories.length
      ?L('Onartutako lan guztiak egunkarian daude.','Todos los trabajos aprobados están en el periódico.')
      :L('Irakasleak lanak onartzen dituenean, hemen agertuko dira.','Los trabajos aparecerán aquí cuando los apruebe el profesor.')}
      ${waiting?pending+' '+L('Sakatu «Egunkaria» zerrenda eguneratzeko.','Pulsa «Periódico» para actualizar la lista.'):''}</p>`;
  }
  function widgetId(base,prior) {
    if(base===WEATHER)return base;
    const picture=base==='widget-differences';
    if(picture && !prior)prior=pages.flat().findLast(id=>baseId(id)===base);
    const priorSeed=Number(prior?.split(':')[1]);
    let seed=crypto.getRandomValues(new Uint32Array(1))[0];
    while(seeds.has(String(seed)) || (picture && prior && !isNextScene(seed,priorSeed))){
      seed=(seed+1)>>>0;
    }
    seeds.add(String(seed));
    return base+':'+seed;
  }
  function shelf() {
    const free=available();
    const n=pages.flat().filter(isGame).length;
    const weatherIndex=pages.findIndex(ids=>ids.includes(WEATHER));
    const games=widgets(locale).filter(w=>isGame(w.id));
    const heading=(name,caption)=>`<div class="shelf-heading">
      <h2 id="${name}-heading">${caption}</h2>
      ${name==='widget'?`<small>${n} / ${MAX_GAMES}</small>`:''}
      ${name==='widget'||free.length?`<p>${L('Sakatu edo arrastatu orrira.','Pulsa o arrastra a la página.')}</p>`:''}
      <button class="round close-shelf" aria-label="${L('Itxi','Cerrar')}">${icon('close')}</button>
      </div>`;
    return `<div class="piece-picker">
      <div class="add-strip" role="group" aria-labelledby="add-question">
        <strong id="add-question">${L(`Zer jarriko dugu ${current+1}. orrian?`,`¿Qué ponemos en la página ${current+1}?`)}</strong>
        <button class="select" aria-controls="work-shelf" aria-expanded="${shelfOpen==='work'}">
          <img src="/assets/egunkaria/art/notebook.svg" alt=""> <span>${L('Lanak','Trabajos')} <b>${free.length}</b></span>
        </button>
        <button class="widgets" aria-controls="widget-shelf" aria-expanded="${shelfOpen==='widget'}">
          <img src="/assets/egunkaria/art/top.svg" alt=""> <span>${L('Denbora-pasak','Pasatiempos')}</span>
        </button>
        <button class="weather-add" data-widget-add="${WEATHER}" ${disabled(weatherIndex>=0)}>
          ${sky(1)}<span>${L('Eguraldia','El tiempo')}${weatherIndex<0?'':`<small>${pageName(weatherIndex)}</small>`}</span>
        </button>
      </div>
      <div class="shelf-fold">
      <section id="work-shelf" class="work-shelf" aria-labelledby="work-heading" ${shelfOpen==='work'?'':'hidden'}>
        ${heading('work',L('Onartutako lanak','Trabajos aprobados'))}
        ${free.length?rail('work',free.map(workCard).join('')):emptyShelf()}
      </section>
      <section id="widget-shelf" class="widget-shelf" aria-labelledby="widget-heading" ${shelfOpen==='widget'?'':'hidden'}>
        ${heading('widget',L('Denbora-pasak','Pasatiempos'))}
        ${rail('widget',games.map(w=>`<button data-widget-add="${w.id}" ${disabled(n>=MAX_GAMES)}>
          ${drawing(w.id)}<span>${h(w.title)}</span></button>`).join(''))}
        ${n>=MAX_GAMES?`<p>${L('Kendu joko bat beste bat gehitzeko.','Quita un juego para añadir otro.')}</p>`:''}
      </section>
      </div>
    </div>`;
  }
  function addPiece(base,index=pages[current].length) {
    if(blocked())return;
    const ids=pages.flat();
    let id=base;
    if(extras.has(base)){
      if(base===WEATHER?ids.includes(base):ids.filter(isGame).length>=MAX_GAMES)return;
      id=widgetId(base);
    }else if(!available().some(s=>s.id===id))return;
    const next=pages.map(list=>[...list]);
    next[current].splice(index,0,id);
    // Guardar y pintar la pieza inmediatamente. Al plegar se conserva la altura
    // de partida incluso si acabamos de colocar el último trabajo disponible.
    const departing=trays.snapshot();
    change(next,current,null);
    render();
    shelfOpen='';
    // Medir la nueva posición de la ficha solo al terminar de plegar.
    trays.show('',departing,()=>reveal(id));
  }
  function regenerate(id,size) {
    if(blocked() || !isGame(id))return;
    const [base,,priorSize]=id.split(':');
    const side=size ?? priorSize;
    const fresh=widgetId(base,id)+(side && side!=='6'?':'+side:'');
    const control=size?`[data-sudoku-size="${size}"]`:'[data-regenerate]';
    change(pages.map(list=>list.map(item=>item===id?fresh:item)),current,`[data-piece="${fresh}"] ${control}`);
  }
  function showShelf() {
    const rect=$(`.${shelfOpen}-shelf`).getBoundingClientRect();
    // Dejar también un trozo de la hoja a la vista para soltar una ficha.
    if(rect.top<$('.add-strip').offsetHeight || rect.bottom+125>innerHeight){
      $('.page-bar').scrollIntoView({block:'start',behavior:trays.scrollBehavior});
    }
  }
  function toggleShelf(name,close=false) {
    const trigger=$(`[aria-controls="${name}-shelf"]`);
    const tray=$(`.${name}-shelf`);
    const visible=tray.getBoundingClientRect().bottom>$('.add-strip').getBoundingClientRect().bottom+40;
    shelfOpen=close || (shelfOpen===name && visible)?'':name;
    trays.show(shelfOpen);
    if(!shelfOpen)return trigger.focus({preventScroll:true});
    const target=trays.first(tray) || tray.querySelector('.close-shelf');
    target.focus({preventScroll:true});
    showShelf();
  }
  function reveal(id) {
    const card=Array.from(main.querySelectorAll('[data-piece]')).find(el=>el.dataset.piece===id);
    card.querySelector('[data-transfer], [data-regenerate], [data-widget-remove], .read').focus({preventScroll:true});
    card.scrollIntoView({block:'nearest',behavior:trays.scrollBehavior});
  }
  function transfer(id,target) {
    if(blocked() || !pages[target])return;
    const source=pages.findIndex(ids=>ids.includes(id));
    if(source===-1 || source===target)return;
    const next=pages.map(ids=>ids.filter(item=>item!==id));
    next[target].push(id);
    shelfOpen='';
    change(next,target);
    reveal(id);
    ctx.notify(L(`Lana ${target+1}. orrira mugitu duzu.`,`Has movido el trabajo a la página ${target+1}.`));
  }
  function pieceName(id) {
    const name=h(get(id).title);
    if(!isGame(id))return name;
    const same=pages.flat().filter(other=>baseId(other)===baseId(id));
    return same.length>1?`${name} · ${same.indexOf(id)+1}`:name;
  }
  function moveDialog(id) {
    const d=ctx.modal(`<h2 id="modal-heading">${L('Zein orritara?','¿A qué página?')}</h2>
      <p>${pieceName(id)}</p>
      <div class="page-choices">${pages.map((ids,i)=>i===current?'':`
        <button data-destination="${i+1}"><b>${pageName(i)}</b>
          <span>${ids.length?pieceName(ids[0]):L('Hutsik','Vacía')}</span>${icon('arrow')}</button>`).join('')}
      </div>`,'issue-picker');
    d.querySelectorAll('[data-destination]').forEach(b=>b.onclick=()=>{
      d.close();
      transfer(id,Number(b.dataset.destination)-1);
    });
  }
  function collect() {
    const d=ctx.modal(`<h2 id="modal-heading">${L('Zer ekarriko dugu hona?','¿Qué traemos aquí?')}</h2>
      <p>${L('Aukeratu lana beste orri batetik hona mugitzeko.','Elige un trabajo para moverlo desde otra página.')}</p>
      <div class="page-choices">${pages.map((ids,i)=>ids.map(id=>`
        <button data-collect="${h(id)}">${thumbnail(get(id))}
          <span><b>${pageName(i)}</b>${pieceName(id)}</span>${icon('arrow')}</button>`).join('')).join('')}</div>`,'issue-picker');
    d.querySelectorAll('[data-collect]').forEach(b=>b.onclick=()=>{
      d.close();
      transfer(b.dataset.collect,current);
    });
  }
  const piece=s=>`<article data-piece="${h(s.id)}" ${s.kind==='widget'?'class="widget-piece"':''}>
    ${preview?'':`<div class="tools" lang="${locale}" role="group" aria-label="${h(s.title)}">
      <button data-back aria-label="${L('Aurreratu','Adelantar')}">${icon('back')}</button>
      <button data-drag aria-label="${L('Arrastatu edo erabili teklatuko geziak','Arrastra o usa las flechas del teclado')}">${icon('move')}</button>
      <button data-next aria-label="${L('Atzeratu','Retrasar')}">${icon('arrow')}</button>
      ${pages.length>1?`<button data-transfer aria-haspopup="dialog">${icon('send')}${L('Mugitu','Mover')}</button>`:''}
      ${isGame(s.id)?`<button data-regenerate>${icon('undo')}${L('Beste bat','Otro juego')}</button>`:''}
      <button ${s.kind==='widget'?'data-widget-remove':'data-story-remove'} aria-label="${L('Kendu orritik','Quitar de la página')} · ${h(s.title)}"
        title="${L('Kendu orritik','Quitar de la página')}">${icon('close')}</button>
    </div>`}
    <div class="clipping">
      ${s.kind==='widget'?widgetHTML(s.id,lang):`${picture(s,lang,ctx)}
      <div>
        <span class="kicker">${['chapter','culture'].includes(s.kind)?`<img class="kind-art" alt="" src="/assets/egunkaria/art/${kindArt(s.kind)}">`:''}${kindLabel(s.kind,lang)}${s.bookTitle?' · '+h(s.bookTitle):''}</span>
        <h2><button class="read" data-story="${h(s.id)}">${h(s.title)}</button></h2>
        ${s.lead?`<p>${h(s.lead)}</p>`:''}
      </div>`}
    </div>
    </article>`;
  function emptyPage() {
    const canMove=pages.some(ids=>ids.length);
    return `<div class="blank-page" lang="${preview?lang:locale}">
      <img src="/assets/egunkaria/art/plane.svg" alt="">
      <p>${L('Orri hau hutsik dago.','Esta página está vacía.',preview?lang:locale)}</p>
      ${preview?'':`<span>${L('Aukeratu goian lan bat, joko bat edo eguraldia.','Elige arriba un trabajo, un juego o el tiempo.')}</span>
        ${canMove?`<button class="text-btn collect">${icon('undo')}${L('Ekarri beste orri batetik','Traer de otra página')}</button>`:''}`}
      </div>`;
  }
  function pageBar() {
    return `<div class="page-bar" role="group" aria-label="${L('Egunkariko orriak','Páginas del periódico')}">
      <div class="page-list">
        <button class="prev-page round" aria-label="${L('Aurreko orria','Página anterior')}" ${disabled(!current)}>${pageArrow('back')}</button>
        <div class="page-index">${pages.map((ids,i)=>`<button data-page="${i+1}" ${current===i?'aria-current="page"':''}
            ${reviewedPages?.has(i)?'data-seen':''}
            aria-label="${pageName(i)}${ids.length?'':L(', hutsik',', vacía')}${reviewedPages?.has(i)?L(', irekita',', abierta'):''}">${i+1}</button>`).join('')}</div>
        <button class="next-page round" aria-label="${L('Hurrengo orria','Página siguiente')}" ${disabled(current===pages.length-1)}>${pageArrow('next')}</button>
      </div>
      ${preview?'':`<div class="page-actions">
        <button class="add-page" ${disabled(pages.length===MAX_PAGES)}>${pages.length<MAX_PAGES?
          icon('plus')+L('Orri berria','Nueva página'):L('24 orri gehienez','Máximo 24 páginas')}</button>
        ${pages.length>1&&!pages[current].length?`<button class="remove-page">${icon('close')}${L('Kendu orria','Quitar página')}</button>`:''}
      </div>`}
    </div>`;
  }
  function turn(index,focus='[aria-current="page"]') {
    if(index===current || !pages[index])return;
    current=index;
    shelfOpen=startShelf();
    render(focus);
    $('.page-bar').scrollIntoView({block:'nearest'});
    if(shelfOpen)showShelf();
  }
  function sizePieces() {
    // Si hay un juego entre dos grupos de noticias, cerrar cada grupo sin huecos.
    let unpaired;
    main.querySelectorAll('[data-piece]').forEach((el,i)=>{
      const wide=i===0 || el.classList.contains('widget-piece');
      el.classList.toggle('wide',wide);
      if(wide)unpaired?.classList.add('wide');
      unpaired=wide || unpaired ? null : el;
    });
    unpaired?.classList.add('wide');
  }
  function render(focus) {
    unmount?.();
    unmount=null;
    releaseShelf?.();
    releaseShelf=null;
    unbind?.();
    const ids=pages[current];
    reviewedPages?.add(current);
    main.innerHTML=`${ctx.backToReview?`<div class="example-heading">
      <button class="example-back">${icon('back')}${L('Berrikuspenera itzuli','Volver a revisión')}</button>
      <strong>${L('Adibide pribatua · Irakasleentzat bakarrik','Ejemplo privado · Solo para docentes')}</strong>
    </div>`:''}${publicView?'':issueBar(issue,teacher,!locked)}${shared?turnBar(turnState):''}<div class="edit-bar">
      <div class="arrange">
        ${preview?`${locked?'':`<button class="primary toggle">${icon('pen')}${L('Maketatu','Maquetar')}</button>`}
          <button class="secondary ink" aria-pressed="${ink}">${icon('ink')}${L('Zuri-beltzean','Blanco y negro')}</button>
          <button class="secondary print-button">${icon('printer')}${L('Inprimatu','Imprimir')}</button>`:
        `<button class="secondary undo" ${disabled(!previous.length)}>${icon('undo')}${L('Desegin','Deshacer')}</button>
          <button class="secondary toggle">${icon('eye')}${L('Ikusi','Vista previa')}</button>
          <button class="primary save">${icon('save')}${L('Gorde','Guardar')}</button>`}
        ${locked?'':`<span class="saved" role="status"></span>
          <button class="retry text-btn" hidden>${L('Berriro','Reintentar')}</button>`}
        ${publicView || shared && locked?'':issueActions(issue,teacher)}
      </div>
      ${locked?'':`<div class="issue-alert" hidden role="alert">
        <p></p><button class="reload text-btn">${L('Kargatu berriro','Volver a cargar')}</button>
      </div>`}
      <p>${publicView?L('Sakatu izenburua lana irakurtzeko. Jolastu orrian bertan.','Pulsa un titular para leer. Puedes jugar en la propia página.'):
        locked?issueHint(issue,teacher):preview?L('Aurrebista pribatua. Sakatu izenburua lana irakurtzeko. Jolastu orrian bertan.',
        'Vista privada. Pulsa un titular para leer. Puedes jugar en la propia página.'):
        L('Arrastatu lanak edo sakatu geziak ordena aldatzeko. Lehen lana izango da orriko nagusia.',
          'Arrastra las piezas o pulsa las flechas para ordenarlas. La primera abre la página.')}</p>
      </div>
      ${shared && issue.note?`<aside class="note issue-note"><b>${L('Taldearentzako oharra','Nota para el equipo')}</b><p>${h(issue.note)}</p></aside>`:''}
      ${reviewedPages && pages.length>1?`<div class="review-count" role="status">${icon('eye')}
        ${L(`Irekitako orriak · ${reviewedPages.size} / ${pages.length}`,`Páginas abiertas · ${reviewedPages.size} / ${pages.length}`)}</div>`:''}
      ${preview && pages.length===1?'':pageBar()}
      ${preview?'':shelf()}
      <div lang="${lang}" class="newspaper ${preview?'proof':''} ${preview&&ink?'mono':''}">
        <h1>${brand(ctx.data.identity)}</h1>
        ${folio(issue,current,pages.length,lang,ctx.data.identity.school)}
        <div class="grid">${ids.length?ids.map(id=>piece(get(id))).join(''):emptyPage()}</div>
        ${turns(current,pages.length,locale)}
      </div>`;
    sizePieces();
    unbind=bindWidgets(main);
    if(!preview)main.querySelectorAll('.sudoku-grid').forEach(board=>{
      const info=board.closest('.pastime').querySelector('.pastime-info');
      info.querySelector('h2').insertAdjacentHTML('afterend',sudokuOptions(Number(board.dataset.size),locale));
      info.querySelectorAll('[data-sudoku-size]').forEach(b=>b.onclick=()=>{
        if(b.dataset.sudokuSize!==board.dataset.size)regenerate(board.closest('[data-piece]').dataset.piece,b.dataset.sudokuSize);
      });
    });
    if(!publicView)bindIssues(ctx,issue,pages,flush,()=>version,reviewedPages,tab);
    if(ctx.backToReview)$('.example-back').onclick=ctx.backToReview;
    if(!locked){
      $('.toggle').onclick=()=>{preview=!preview;shelfOpen=startShelf();render('.toggle');};
      $('.retry').onclick=()=>save(true);
      $('.reload').onclick=()=>ctx.go('edition',null,{refresh:true,discard:true});
    }
    main.querySelectorAll('.read').forEach(b=>b.onclick=()=>storyDialog(ctx,get(b.dataset.story),true));
    if($('.page-bar')){
      $('.prev-page').onclick=()=>turn(current-1,'.prev-page');
      $('.next-page').onclick=()=>turn(current+1,'.next-page');
      main.querySelectorAll('[data-page]').forEach(b=>b.onclick=()=>turn(Number(b.dataset.page)-1));
    }
    if(pages.length>1){
      $('.turn-back').onclick=()=>turn(current-1);
      $('.turn-next').onclick=()=>turn(current+1);
    }
    const here=$('[aria-current="page"]'), list=$('.page-index');
    if(list)list.scrollLeft=here.offsetLeft-(list.clientWidth-here.offsetWidth)/2;
    if(focus){
      const target=$(focus);
      (target && !target.disabled?target:here).focus();
    }
    if(preview) {
      $('.ink').onclick = e=>{
        ink=!ink;
        $('.newspaper').classList.toggle('mono',ink);
        e.currentTarget.setAttribute('aria-pressed',String(ink));
      };
      $('.print-button').onclick=e=>printIssue(ctx,pages,lang,ink,e.currentTarget);
    }else{
      $('.save').onclick=()=>save(true);
      $('.select').onclick=()=>toggleShelf('work');
      $('.widgets').onclick=()=>toggleShelf('widget');
      main.querySelectorAll('.close-shelf').forEach(b=>b.onclick=()=>toggleShelf(shelfOpen,true));
      $('.piece-picker').onkeydown=e=>{
        if(e.key==='Escape' && shelfOpen && !$('.shelf-dragging'))toggleShelf(shelfOpen,true);
      };
      if(!blocked()){
        trays=mountTrays($('.piece-picker'));
        const unbindShelf=window.SchoolPressPuzzle.mountShelf($('.piece-picker'),$('.newspaper'),addPiece,trays.slide);
        releaseShelf=()=>{unbindShelf();trays.destroy();};
      }
      $('.add-page').onclick=()=>change([...pages,[]],pages.length);
      if($('.remove-page'))$('.remove-page').onclick=()=>change(pages.filter((_,i)=>i!==current),Math.max(0,current-1));
      if($('.collect'))$('.collect').onclick=collect;
      main.querySelectorAll('[data-transfer]').forEach(b=>b.onclick=()=>moveDialog(b.closest('[data-piece]').dataset.piece));
      main.querySelectorAll('[data-regenerate]').forEach(b=>b.onclick=()=>regenerate(b.closest('[data-piece]').dataset.piece));
      main.querySelectorAll('[data-widget-remove],[data-story-remove]').forEach(b=>b.onclick=()=>{
        const id=b.closest('[data-piece]').dataset.piece;
        const story=b.hasAttribute('data-story-remove');
        shelfOpen='';
        change(pages.map(ids=>ids.filter(item=>item!==id)),current,'.undo');
        if(story)ctx.notify(L('Lana berriro «Lanak» atalean dago.','El texto vuelve a estar disponible en «Trabajos».'));
      });
      $('.undo').onclick=()=>{
        const last=previous.pop();
        if(last)change(last.pages,last.current,'.undo',true);
      };
      if(!blocked())unmount=window.SchoolPressPuzzle.mount($('.grid'),order=>{
        sizePieces();
        change(pages.map((ids,i)=>i===current?order:ids),current,null);
      });
    }
    status();
  }
  shelfOpen=position?.showWorks?'work':startShelf();
  render();
  if(shared)live=followTurn(ctx,issue,tab,{
    setTab:key=>{tab=key;},
    dirty,flush,turn:()=>turnState,stamp:()=>version+'-'+stock,
    busy:()=>destroyed || dirty() || !!failure || !!document.querySelector('dialog[open],.shelf-dragging,.dragging') || !!main.querySelector(':active'),
    update(next,result,focus=false){
      const switched=turnState.mine!==next.mine;
      const revision=result.issue?.version;
      if(revision && revision<version)return;
      turnState=next;
      if(switched || revision && version!==revision)previous.length=0;
      if(result.issue) {
        Object.assign(issue,result.issue);
        version=revision;
        pages=result.pages;
        saved=JSON.stringify(pages);
        current=Math.min(current,pages.length-1);
        for(const id of pages.flat().filter(isGame))seeds.add(id.split(':')[1]);
        stories=result.stories;
        ctx.data.stories=[...ctx.data.stories.filter(s=>s.status!=='approved' && !stories.some(t=>t.id===s.id)), ...stories];
        for(const key of ['books','photos','album','photosRevision','photosUnavailable']) {
          if(key in result)ctx.data[key]=result[key];
        }
        stock=result.stamp.slice(String(version).length+1);
      }
      locked=!next.mine;
      if(switched){
        preview=locked;
        shelfOpen=startShelf();
      }
      const oldTop=window.scrollY;
      render();
      if(focus)main.querySelector('.layout-turn button')?.focus({preventScroll:true});
      window.scrollTo(0,oldTop);
    }
  });
  return {
    dirty,flush,release:live?.release,issueId:issue.id,
    get position(){return {page:current,showWorks:shelfOpen==='work'};},
    destroy(){destroyed=true;live?.destroy();clearTimeout(timeout);unmount?.();releaseShelf?.();unbind?.();}
  };
}
