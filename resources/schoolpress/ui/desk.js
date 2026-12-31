import {L,h,icon,animal,face,picture,mounts,stateBadge,kindLabel,kindArt,message,languageNames,languagesFor,locale,paperLanguage} from './text.js';
import {album,bindAlbum} from './album.js';
import {cultureEditor,bindCulture,cultureBody} from './culture.js';
import {chapterText,openLibrary,openBook} from './books.js';
import {bindGuest,bindInterview,conversation,emptyPair,guestButton,missingTurn} from './interview.js';
import {bindPad,writingPad} from './pad.js';
import {storySteps} from './steps.js';

const title = s => h(s.title.trim() || L('Izenbururik gabe','Sin título'));
const note = s => s.note ? `<aside class="note"><b>${L('Irakaslearen oharra','Nota del profe')}</b><p>${h(s.note)}</p></aside>` : '';
export const storyText = (s,lang=locale,ctx) => s.kind==='chapter'?chapterText(s,lang):`<h2>${title(s)}</h2>
  ${s.lead?`<p class="lead">${h(s.lead)}</p>`:''}${picture(s,lang,ctx)}
  ${s.kind==='interview'?conversation(s,false,lang):s.kind==='culture'?cultureBody(s,lang):`<div class="prose">${h(s.body)}</div>`}`;

export function storyDialog(ctx,s,reading = false) {
  const teacher = !reading && ctx.teacher();
  const review = teacher && s.status === 'sent';
  const lang=reading?paperLanguage(ctx.data):locale;
  const book=s.kind==='chapter' && ctx.data.books?.find(b=>b.id===s.bookId && b.chapters.some(c=>c.id===s.id));
  const d = ctx.modal(`<article class="story" lang="${lang}">
    <div class="kicker">${kindLabel(s.kind,lang)} ${reading?'':stateBadge(s)}
      ${teacher?`<button type="button" class="delete-story" aria-haspopup="dialog">${icon('close')}${L('Testua ezabatu','Eliminar texto')}</button>`:''}
    </div>
    ${storyText(s,lang,ctx)}
    ${reading?'':note(s)}
    </article>
    ${book?`<button class="primary whole-book">${icon('page')} ${L('Liburu osoa irakurri','Leer el libro completo',lang)}</button>`:''}
    ${review?`<form class="review">
      <label>${L('Egilearentzako oharra','Nota para quien ha escrito el texto')}
        <small>${L('Lana itzultzeko, azaldu zer zuzendu behar den.','Para devolverlo, indica qué debe corregir.')}</small>
        <textarea name="note" maxlength="1000" rows="3"></textarea>
      </label>
      <div class="actions">
        <button class="secondary" value="return">${icon('undo')}${L('Itzuli','Devolver')}</button>
        <button class="primary" value="approve">${icon('tick')}${L('Egunkarirako onartu','Aprobar para el periódico')}</button>
      </div>
    </form>`:''}`,'article-dialog');
  d.querySelector('.story h2').id='modal-heading';
  if(teacher)d.querySelector('.delete-story').onclick=()=>confirmStoryDeletion(ctx,s,d.querySelector('[name=note]')?.value);
  if(book)d.querySelector('.whole-book').onclick=()=>openBook(ctx,book,s.id,()=>storyDialog(ctx,s,reading));
  if (review) ctx.onForm(d, async(data,button)=>{
    const approve = button?.value==='approve';
    await ctx.request({action:'review',id:s.id,version:s.version,note:data.get('note'),approve});
    await ctx.go();
    ctx.notify(approve?L('Onartuta! Egunkarian jar dezakezu.','¡Aprobado! Puedes añadirlo al periódico.'):L('Oharra bidali da.','Nota enviada.'));
  });
}

function confirmStoryDeletion(ctx,s,draftNote) {
  const placements=ctx.data.storyPlacements[s.id] ?? [];
  const issues=placements.map(([id])=>ctx.data.issues.find(i=>i.id===id));
  const published=issues.filter(i=>i.status==='published');
  const numbers=list=>list.map(i=>i.number).join(', ');
  const d=ctx.modal(`<h2 id="modal-heading">${published.length
    ?L('Testua argitaratuta dago','El texto está publicado')
    :L('Testu hau ezabatu?','¿Eliminar este texto?')}</h2>
    <p class="delete-title"><strong>${title(s)}</strong> · ${animal(s.owner)}</p>
    ${published.length?`<p>${L('Argitaratutako zenbakiak babestuta daude. Testua ezabatu aurretik, kendu zenbaki hauek argitalpenetik.',
      'Los números publicados están protegidos. Para eliminar el texto, retira primero estos números de la web.')} <strong>${numbers(published)}</strong></p>`
    :`<p>${L('Testua ikaslearen lanetatik ere ezabatuko da. Ezin izango da berreskuratu.',
      'También se eliminará de los trabajos del alumno. No podrás recuperarlo.')}</p>
    ${issues.length?`<p>${L('Maketa hauetatik ere kenduko da','Se quitará de estas maquetas')} · <strong>${numbers(issues)}</strong></p>
      <p>${L('Berrikusteko dauden zenbakiak zirriborro bihurtuko dira. Berriro argitaratu aurretik, bete edo kendu orri hutsak.',
        'Los números en revisión volverán a borrador. Antes de publicar de nuevo, completa o quita las páginas vacías.')}</p>`:''}`}
    <form class="actions">
      <button type="button" class="secondary" autofocus>${published.length?L('Itzuli','Volver'):L('Utzi','Cancelar')}</button>
      ${published.length?'':`<button class="primary" type="submit" data-confirm-delete>${icon('close')}${L('Testua ezabatu','Eliminar texto')}</button>`}
    </form>`,'delete-story-dialog');
  d.querySelector('.secondary').onclick=()=>{
    storyDialog(ctx,s);
    if(draftNote)d.querySelector('[name=note]').value=draftNote;
    d.querySelector('.delete-story').focus();
  };
  if(!published.length)ctx.onForm(d,async()=>{
    await ctx.request({action:'deleteStory',id:s.id,version:s.version,confirmed:true,placements});
    await ctx.go();
    ctx.notify(L('Testua ezabatu da.','Texto eliminado.'));
  });
}

function auditTime(iso) {
  const d=new Date(iso);
  const two=n=>String(n).padStart(2,'0');
  const y=d.getFullYear(),m=two(d.getMonth()+1),day=two(d.getDate());
  return `${L(`${y}/${m}/${day}`,`${day}/${m}/${y}`)} · ${two(d.getHours())}:${two(d.getMinutes())}`;
}

function historyDialog(ctx) {
  const entries=ctx.data.audit ?? [];
  const actions={
    importStory:['pen',L('Testua inportatuta','Texto importado')],
    deleteStory:['close',L('Testua ezabatuta','Texto eliminado')],
    accepted:['tick',L('Testua onartuta','Texto aprobado')],
    returned:['undo',L('Testua itzulita','Texto devuelto')],
    submitIssue:['send',L('Zenbakia berrikustera bidalita','Número enviado a revisión')],
    returnIssue:['undo',L('Zenbakia itzulita','Número devuelto')],
    publishIssue:['tick',L('Zenbakia argitaratuta','Número publicado')],
    withdrawIssue:['undo',L('Zenbakia kenduta','Número retirado')]
  };
  const filters=[['all',L('Guztiak','Todo')],['stories',L('Testuak','Textos')],['issues',L('Zenbakiak','Números')]];
  const d=ctx.modal(`<h2 id="modal-heading">${L('Berrikuspenen historia','Historial de revisión')}</h2>
    <div role="group" aria-labelledby="modal-heading">${filters.map(([name,caption])=>
      `<button data-audit-filter="${name}" aria-pressed="${name==='all'}">${caption}</button>`).join('')}</div>
    <ol tabindex="0" role="list"></ol>
    <p role="status"></p>`,'audit-dialog');
  const list=d.querySelector('ol');
  d.addEventListener('close',()=>list.replaceChildren(),{once:true});
  const buttons=d.querySelectorAll('[data-audit-filter]');
  function show(filter) {
    buttons.forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.auditFilter===filter)));
    const isStory=a=>['review','deleteStory','importStory'].includes(a.type);
    const items=entries.filter(a=>filter==='all'||(isStory(a)?'stories':'issues')===filter);
    list.hidden=!items.length;
    list.innerHTML=items.map(a=>{
      const story=isStory(a);
      const by=a.type==='submitIssue' && ctx.data.profiles.some(p=>p.id===a.by)?animal(a.by):a.by;
      const [symbol,action]=actions[a.type==='review'?(a.approved?'accepted':'returned'):a.type];
      const label=story?title(a):L(`${h(a.number)}. zenbakia`,`N.º ${h(a.number)}`)+(a.title?' · '+h(a.title):'');
      return `<li>${icon(symbol)}<div>
        <small>${action}</small><strong>${label}</strong>
        ${a.note?`<p>${h(a.note)}</p>`:''}
        <footer>${h(by)} · <time datetime="${h(a.at)}">${auditTime(a.at)}</time></footer>
      </div></li>`;
    }).join('');
    list.scrollTop=0;
    d.querySelector('[role=status]').textContent=items.length
      ?L(`Azken ekintzak · ${items.length}`,`Acciones recientes · ${items.length}`)
      :L('Oraindik ez dago ekintzarik.','Todavía no hay actividad.');
  }
  buttons.forEach(b=>b.onclick=()=>show(b.dataset.auditFilter));
  show('all');
}

function reviewDesk(data,stories,row,hasExample) {
  const pending=data.issues.filter(i=>i.status==='review');
  const sent=stories.filter(s=>s.status==='sent');
  const others=stories.filter(s=>s.status!=='sent');
  return `<div class="review-heading"><img src="/assets/egunkaria/art/notebook.svg" alt="">
    <h1>${L('Berrikusteko','Por revisar')}</h1>
    ${hasExample?`<button class="example-open">${icon('eye')}${L('Adibidea ikusi','Ver ejemplo')}</button>`:''}
    ${data.books?.length?`<button class="text-btn" data-books aria-haspopup="dialog"><img src="/assets/egunkaria/art/storybook.svg" alt="">${L('Liburuak','Libros')}</button>`:''}
    <button class="audit-open" aria-haspopup="dialog">${icon('save')}${L('Historia','Historial')}</button></div>
    <div class="review-inbox">
      <section><h2>${icon('pen')}${L('Testuak','Textos')} <b>${sent.length}</b></h2>
        <div class="stories">${sent.length?sent.map(row).join(''):`<p>${L('Ez dago testurik berrikusteko.','No quedan textos por revisar.')}</p>`}</div>
      </section>
      <section class="issue-inbox"><h2>${icon('page')}${L('Zenbakiak','Números')} <b>${pending.length}</b></h2>
        ${pending.length?pending.map(i=>`<button data-review-issue="${i.id}">
          <span><strong>${L(`${i.number}. zenbakia`,`N.º ${i.number}`)}${i.title?' · '+h(i.title):''}</strong>
          <small>${L(`${i.pageCount} orri`,i.pageCount===1?'1 página':`${i.pageCount} páginas`)} · ${L('Ireki maketa','Ver maqueta')}</small></span>${icon('arrow')}</button>`).join(''):
          `<p>${L('Ez dago zenbakirik berrikusteko.','No quedan números por revisar.')}</p>`}
      </section>
    </div>
    ${others.length?`<h2 class="section-title">${L('Taldearen beste lanak','Otros textos del equipo')}</h2>
      <div class="stories">${others.map(row).join('')}</div>`:''}`;
}

export function desk(ctx) {
  const {main, data,teacher} = ctx;
  const stories = data.stories.filter(s=>teacher() || s.owner===data.actor);
  const priority = teacher()?['sent','approved','returned','draft']:['returned','draft','sent','approved'];
  stories.sort((a,b)=>priority.indexOf(a.status)-priority.indexOf(b.status));
  const row=s=>`<button class="row" data-story="${s.id}">
    ${teacher()?face(s.owner):`<img src="/assets/egunkaria/art/${kindArt(s.kind)}" alt="">`}
    <span><small>${teacher()?animal(s.owner)+' · ':''}${kindLabel(s.kind)}${s.bookTitle?' · '+h(s.bookTitle):''}</small>
    <strong>${title(s)}</strong></span>${stateBadge(s)}${icon('arrow')}
  </button>`;
  main.innerHTML=teacher()?`<section class="dashboard review-desk">${reviewDesk(data,stories,row,ctx.hasExample)}</section>`:`<section class="dashboard">
    <div class="welcome">
      <div><h1>${L('Kaixo, ','¡Hola, ')+animal(data.actor)+'!'}</h1>
      <p>${L('Zer egin nahi duzu gaur?','¿Qué quieres hacer hoy?')}</p></div>
      ${face(data.actor)}
    </div>
    <div class="choices">
      <button data-new="news"><img alt="" src="/assets/egunkaria/art/pencil.svg">${L('Albistea idatzi','Escribir una noticia')} ${icon('arrow')}</button>
      <button data-new="interview"><img alt="" src="/assets/egunkaria/art/mikroa.svg">${L('Elkarrizketa egin','Hacer una entrevista')} ${icon('arrow')}</button>
      <button data-new="culture"><img alt="" src="/assets/egunkaria/art/culture.svg">${L('Kultura-kritika egin','Escribir una crítica cultural')} ${icon('arrow')}</button>
      <button data-new="chapter" aria-haspopup="dialog"><img alt="" src="/assets/egunkaria/art/storybook.svg">${L('Ipuina idatzi','Escribir un relato')} ${icon('arrow')}</button>
    </div>
    <h2 class="section-title">${L('Nire lanak','Mis textos')}</h2>
    <div class="stories">${stories.length ? stories.map(row).join(''):`<p>${L('Zure lehen lana hemen agertuko da.','Aquí verás tu primer texto.')}</p>`}</div>
    </section>`;
  if(teacher() && data.photosUnavailable)main.querySelector('.review-heading').insertAdjacentHTML('afterend',
    `<p class="note" role="status">${L('Argazkiak ez daude erabilgarri une honetan. Saiatu geroago.','Las fotos no están disponibles en este momento. Inténtalo más tarde.')}</p>`);
  if(teacher())main.querySelector('.audit-open').onclick=()=>historyDialog(ctx);
  if(teacher() && ctx.hasExample)main.querySelector('.example-open').onclick=()=>ctx.go('example');
  main.querySelectorAll('[data-new],[data-books]').forEach(b=>b.onclick=()=>b.hasAttribute('data-books') || b.dataset.new==='chapter'
    ?openLibrary(ctx):ctx.go('edit',{kind:b.dataset.new}));
  main.querySelectorAll('[data-review-issue]').forEach(b=>b.onclick=async()=>{
    b.disabled=true;
    try {
      await ctx.request({action:'openIssue',issueId:Number(b.dataset.reviewIssue)});
      await ctx.go('edition');
    } catch(e) {ctx.notify(message(e.message),true);b.disabled=false;}
  });
  main.querySelectorAll('[data-story]').forEach(b=>b.onclick=()=>{
    const s=stories.find(t=>t.id===b.dataset.story);
    if(!teacher() && ['draft','returned'].includes(s.status)) ctx.go('edit',{...s});
    else ctx.read(s);
  });
}

export function profiles(ctx) {
  const {main,data}=ctx;
  const [primary,...additional]=languagesFor(data);
  const enabled=data.studentLanguages ?? [primary];
  main.innerHTML=`<section class="dashboard">
    <div class="review-heading"><h1>${L('Kazetari taldea','Equipo de redacción')}</h1>
      ${data.failedAccess?.length?`<button class="audit-open" data-failures aria-haspopup="dialog">${icon('key')}
        ${L('Sartzeko arazoak','Fallos de acceso')}</button>`:''}</div>
    <div class="press-access">
      <div><h2 id="class-access">${L('Ikasleen sarbidea','Acceso del alumnado')}</h2>
      <p id="access-hint">${L('Irekitzean, aktibo dagoen animalia eta PINa beharko dituzte. Ixtean, saio guztiak amaituko dira.',
        'Para entrar hace falta un animal activo y su PIN. Al cerrar, se cierran también las sesiones del alumnado.')}</p></div>
      <button type="button" role="switch" aria-checked="${data.accessOpen}" aria-labelledby="class-access" aria-describedby="access-hint">
        <svg class="press-machine" viewBox="0 0 124 90" aria-hidden="true" fill="#faf6e9" stroke="#283e37"
          stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round">
          <g class="press-paper">
            <path d="M37 34 31 9 88 6l4 24Z"/>
            <path d="m41 15 37-2m-36 8 21-1" stroke-width="2"/>
          </g>
          <path d="M17 37q1-10 9-10l71-4q10-1 11 8l3 24q0 7-7 8l-82 3q-7 1-7-8Z" fill="#8fc7af"/>
          <path d="M20 31q38-2 82-5" stroke="#d7f0db" stroke-width="1.7"/>
          <path d="m24 37 2 5m5-5 2 5m4-5 2 5m5-6 2 5M24 55l74-3" stroke-width="2"/>
          <g class="press-wheel" fill="#e1ae50">
            <circle cx="98" cy="42" r="13"/>
            <path d="m97 33 2 18m8-10-18 2" stroke-width="2"/>
            <circle cx="98" cy="42" r="4" fill="#fff1d2"/>
          </g>
          <g class="press-page">
            <path d="m39 55 54-2q2 15-6 27l-60 3q10-12 12-28Z"/>
            <path d="m45 61 39-2m-40 8 18-1m-20 7 19-1" stroke-width="2"/>
            <path d="m68 65 15-1-2 9-16 1Z" fill="#d59262" stroke-width="1.7"/>
          </g>
          <g class="press-sound" fill="none" stroke="#276653">
            <path d="m11 28-7-6m9 1-3-7m99 5 5-7m-1 14 8-4"/>
          </g>
        </svg>
        <span aria-hidden="true"></span><b>${data.accessOpen?L('Irekita','Abierto'):L('Itxita','Cerrado')}</b>
      </button>
    </div>
    <form class="language-settings">
      <fieldset>
        <legend>${L('Ikasleen hizkuntzak','Idiomas del alumnado')}</legend>
        <p>${L('Aukeratu ikasleek sarreran, erredakzioan eta egunkarian erabil ditzaketen hizkuntzak.',
          'Elige los idiomas disponibles en el acceso, la redacción y el periódico del alumnado.')}</p>
        <div class="language-options">
          ${[primary,...additional].map(code=>`<div class="language-row">
            <label><input type="checkbox" ${code===primary?'checked disabled':`name="extra" value="${code}" ${enabled.includes(code)?'checked':''}`}>
              ${languageNames[code]}${code===primary?' · '+L('nagusia','principal'):''}</label>
            <label class="spelling-option"><input name="spelling" type="checkbox" value="${code}" aria-label="${L('Ortografia-zuzentzailea','Corrector ortográfico')} · ${languageNames[code]}"
              ${data.spellingLanguages?.includes(code)?'checked':''}>${L('Ortografia-zuzentzailea','Corrector ortográfico')}</label>
          </div>`).join('')}
          <div class="language-controls"><p class="language-status" role="status"></p>
            <button type="submit" class="primary" disabled>${icon('tick')} ${L('Hizkuntzak gorde','Guardar idiomas')}</button></div>
        </div>
      </fieldset>
    </form>
    <p>${L('Aukeratu animalia bat. Eman gakoa kazetariari aurrez aurre.','Elige un animal. Entrega la clave en persona a quien vaya a usarlo.')}</p>
    <div class="roster">${data.profiles.map(p=>`<div class="profile-slot"><button class="row" data-profile="${p.id}">
      ${face(p.id)}<span><strong>${animal(p.id)}</strong><small>${!p.enabled?L('Sarbiderik gabe','Sin acceso'):
        p.layoutAllowed?L('Idatzi eta maketatu','Redacción y maquetación'):L('Idatzi','Redacción')}</small></span>
      ${icon(p.enabled?'pen':'plus')}</button>
      ${Date.parse(p.lockedUntil)>Date.now()?`<button class="unlock-profile" data-unlock="${p.id}"
        aria-label="${L('Desblokeatu','Desbloquear')} · ${animal(p.id)}">${icon('key')}${L('Desblokeatu','Desbloquear')}</button>`:''}</div>`).join('')}</div>
    </section>`;
  const access=main.querySelector('.press-access button');
  access.onclick=async()=>{
    access.disabled=true;
    try {
      const result=await ctx.request({action:'access',open:access.getAttribute('aria-checked')!=='true'});
      access.setAttribute('aria-checked',String(result.accessOpen));
      access.querySelector('b').textContent=result.accessOpen?L('Irekita','Abierto'):L('Itxita','Cerrado');
      ctx.notify(result.accessOpen?L('Erredakzioa irekita dago.','Redacción abierta.'):L('Erredakzioa itxita dago.','Redacción cerrada.'));
    } catch(e) { ctx.notify(message(e.message),true); }
    finally { access.disabled=false; access.focus({preventScroll:true}); }
  };
  const settings=main.querySelector('.language-settings');
  main.querySelector('[data-failures]')?.addEventListener('click',()=>{
    ctx.modal(`<h2 id="modal-heading">${L('Sartzeko arazoak','Fallos de acceso')}</h2>
      <p>${L('Azken zazpi egunetako saiakerak.','Intentos fallidos de los últimos siete días.')}</p>
      <ol tabindex="0">${data.failedAccess.map(a=>`<li>${icon('key')}<div><strong>${animal(a.animal)}</strong>
        <small>${a.wait_seconds?L(`Blokeoa · ${a.wait_seconds/60} min`,`Bloqueo · ${a.wait_seconds/60} min`):
           L('Gako okerra','Clave incorrecta')}</small>
        <footer>${auditTime(a.happened*1000)}</footer></div></li>`).join('')}</ol>`,'audit-dialog');
  });
  const saveButton=settings.querySelector('button');
  const status=settings.querySelector('[role=status]');
  const selected=()=>[primary,...new FormData(settings).getAll('extra')];
  const spelling=()=>new FormData(settings).getAll('spelling');
  const update=()=>{
    const active=ctx.data.studentLanguages ?? [primary];
    const choices=selected();
    settings.querySelectorAll('[name=spelling]').forEach(input=>{
      input.disabled=!choices.includes(input.value);
      input.closest('label').hidden=input.disabled;
    });
    saveButton.disabled=choices.join()===active.join() && spelling().join()===(ctx.data.spellingLanguages??[]).join();
    status.textContent=saveButton.disabled?
      L('Indarrean dagoen aukera','Selección activa')+' · '+active.map(code=>languageNames[code]).join(' + '):
      L('Aldaketak gorde gabe','Hay cambios sin guardar');
  };
  settings.onchange=update;
  settings.onsubmit=async event=>{
    event.preventDefault();
    if (saveButton.disabled) return;
    const studentLanguages=selected();
    saveButton.disabled=true;
    settings.inert=true;
    try {
      await ctx.request({action:'languages',studentLanguages,spellingLanguages:spelling()});
      update();
      status.textContent+=L(' · Gordeta',' · Guardado');
    } catch (e) {
      saveButton.disabled=false;
      status.textContent=message(e.message);
    } finally { settings.inert=false; }
  };
  update();
  main.querySelectorAll('[data-unlock]').forEach(b=>b.onclick=async()=>{
    const id=b.dataset.unlock;
    b.disabled=true;
    try {
      await ctx.request({action:'unlock',id});
      if(!b.isConnected)return;
      b.closest('.profile-slot').querySelector('[data-profile]').focus();
      b.remove();
      ctx.notify(animal(id)+L(' · Desblokeatuta',' · Acceso desbloqueado'));
    } catch(e){b.disabled=false;ctx.notify(message(e.message),true);}
  });
  main.querySelectorAll('[data-profile]').forEach(b=>b.onclick=()=>{
    const p=data.profiles.find(a=>a.id===b.dataset.profile);
    const d=ctx.modal(`<form class="profile">${face(p.id)}<h2 id="modal-heading">${animal(p.id)}</h2>
      <label><input name="enabled" type="checkbox" checked>${L('Sarrera aktibatu','Activar acceso')}</label>
      <label><input name="layout" type="checkbox" ${p.layoutAllowed?'checked':''}>${L('Egunkaria maketatzeko baimena','Permitir maquetar el periódico')}</label>
      <label>${L('Gako berria (4 zenbaki)','Nueva clave de 4 cifras')}
        <input type="password" maxlength="4" name="pin" inputmode="numeric" pattern="[0-9]{4}" autocomplete="new-password" ${p.enabled?'':'required'}>
      </label>
      <p class="hint">${p.enabled ? L('Utzi hutsik oraingo gakoa mantentzeko.','Déjala en blanco para mantener la clave actual.'):
        L('Aukeratu lau zenbaki.','Elige cuatro cifras.')}</p>
      <p class="hint">${L('Gakoa aldatuta ere, animalia honen lanak eta oharrak ez dira ezabatzen.','Cambiar la clave conserva los trabajos y las notas de este animal.')}</p>
      <button class="primary">${icon('tick')} ${L('Gorde','Guardar')}</button></form>`,'small');
    ctx.onForm(d,async form=>{
      await ctx.request({action:'profile',id:p.id,enabled:form.has('enabled'),password:form.get('pin'),layoutAllowed:form.has('layout')});
      await ctx.go('profiles');
      ctx.notify(L('Gordeta','Guardado'));
    });
  });
}

// El texto se guarda en el idioma en que escribe el alumnado. Cambiar la interfaz conserva el borrador.
export function editStory(ctx,s) {
  const {main} = ctx;
  const interview = s.kind==='interview';
  const chapter=s.kind==='chapter', culture=s.kind==='culture';
  const illustrated=chapter || culture;
  if(illustrated)s.inlineImages=s.inlineImages?.map(img=>({...img})) ?? [];
  if(!('id' in s)) Object.assign(s,{id:'',version:0,title:'',lead:'',body:'',image:'',fastener:'tape'});
  if(interview){
    s.owner ??= ctx.data.actor;
    s.guest ??= 'donkey';
    s.farewell ??= '';
    s.showFarewell ??= !!s.farewell.trim();
    s.pairs=s.pairs?.map(pair=>({...pair})) ?? [emptyPair()];
  }
  let changed=false, saving=null, timeout, generation=0, closing=false, pending=null,stopSpelling;
  let step = s.step ?? 0;
  const saved = () => s.id ? icon('tick')+L(' Gordeta',' Guardado'):'';
  const unsaved = () => L('Gorde gabe','Sin guardar');
  let saveState=saved();
  const status = text=>{
    saveState=text;
    const indicator=main.querySelector('.saved');
    if(indicator)indicator.innerHTML=text;
  };
  async function flush() {
    clearTimeout(timeout);
    while(saving) await saving;
    if(!changed) return;
    // Ante una respuesta perdida, confirmar primero la copia exacta que se envió.
    // El alumno puede seguir escribiendo durante el reintento, incluso en las parejas de la entrevista.
    if(!pending) {
      const {id,version,kind,title,lead,image,fastener}=s;
      const content=interview?{pairs:s.pairs.map(pair=>({...pair})),guest:s.guest,farewell:s.farewell}:{body:s.body};
      if(illustrated)content.inlineImages=s.inlineImages.map(item=>({...item}));
      if(chapter)Object.assign(content,{bookId:s.bookId,bookTitle:s.bookTitle});
      const story={id,version,kind,title,lead,...content,image,fastener};
      if(id && illustrated && !story.inlineImages.length && ctx.data.photosUnavailable)story.keepInline=true;
      if(id && !image && ctx.data.photosUnavailable)story.keepPhoto=true;
      if(!id)story.createId=Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join('');
      pending={seq:generation,story};
    }
    const {seq,story}=pending;
    status(L('Gordetzen…','Guardando…'));
    saving=(async()=>{
      try {
        let result,removed=false;
        try {result=await ctx.request({action:'save',story});}
        catch(error) {
          // Solo ante una retirada inequívoca. Una caída de Media conserva la foto y el reintento original.
          if(!error.rejected || error.message!=='photos')throw error;
          const state=await ctx.request(null);
          if(state.photosUnavailable)throw error;
          const available=id=>state.photos.some(p=>p.key===id);
          const allowed=item=>available(item.image);
          if(story.image.startsWith('media:') && !available(story.image)) {
            if(s.image===story.image)s.image='';
            story.image='';
          }
          if(illustrated) {
            s.inlineImages=s.inlineImages.filter(allowed);
            story.inlineImages=story.inlineImages.filter(allowed);
          }
          removed=true;
          result=await ctx.request({action:'save',story});
        }
        const newStory=result.stories.find(a=>a.id===result.savedId);
        s.id=newStory.id;
        s.version=newStory.version;
        if(story.keepPhoto && !s.image && newStory.image)s.image=newStory.image;
        pending=null;
        if(chapter){
          s.bookId=newStory.bookId;
          if(!s.bookTitle.trim() && seq===generation) {
            s.bookTitle=newStory.bookTitle;
            const field=main.querySelector('[name=bookTitle]');
            if(field)field.value=s.bookTitle;
          }
        }
        changed=seq!==generation;
        status(changed?unsaved():saved());
        if(story.keepInline && seq===generation && !result.photosUnavailable)s.inlineImages=newStory.inlineImages;
        if(removed || (story.keepPhoto || story.keepInline) && !result.photosUnavailable){
          if(step>=2 || illustrated && step===1)paint();
          if(removed)ctx.notify(L('Argazkia jada ezin da erabili. Testua gordeta dago.','La foto ya no está disponible. Tu texto está guardado.'));
        }
      } catch(e) {
        if(e.rejected)pending=null;
        status(unsaved());
        throw e;
      }
      finally {saving=null;}
    })();
    await saving;
    if(changed) await flush();
  }
  function mark() {
    changed=true;
    generation++;
    status(unsaved());
    clearTimeout(timeout);
    timeout=setTimeout(()=>flush().catch(e=>ctx.notify(message(e.message),true)),850);
  }
  const padSizes={};
  const albumView={};
  function sheet() {
    if(step===0) {
      const prompt=interview?L('Nori egin diozu elkarrizketa?','¿A quién has entrevistado?'):
        chapter?L('Nola deituko diozu kapitulu honi?','¿Cómo se llama este capítulo?'):
        culture?L('Zer liburu, film edo ikuskizun aukeratu duzu?','¿Qué libro, película o espectáculo has elegido?'):L('Zer gertatu da?','¿Qué ha pasado?');
      const rename=chapter && (!s.bookId || ctx.data.books?.find(b=>b.id===s.bookId)?.canRename);
      const intro=chapter?`<div class="book-ribbon"><img class="book-art" src="/assets/egunkaria/art/storybook.svg" alt="">
        ${rename?`<label>${L('Liburuaren izenburua','Título del libro')}<input name="bookTitle" maxlength="140" required value="${h(s.bookTitle)}"></label>`:`<strong>${h(s.bookTitle)}</strong>`}</div>`:'';
      return (interview?guestButton(s.guest):intro)+`<label>${chapter?L('Kapituluaren izenburua','Título del capítulo'):L('Eman izenburua','Ponle un título')}
        <input name="title" maxlength="140" placeholder="${prompt}" value="${h(s.title)}"></label>`+
        writingPad('lead',s.lead,L('Sarrera laburra','Entradilla'),chapter||culture?L('Piztu jakin-mina, amaiera kontatu gabe!','¡Despierta la curiosidad sin contar el final!'):L('Azaldu ideia nagusia bi esalditan.','Cuenta lo más importante en dos frases.'),500,5);
    }
    if(step===1) {
      if(interview) return conversation(s,true);
      if(illustrated)return cultureEditor(s);
      return writingPad('body',s.body,L('Kontatu gertatutakoa','Cuenta lo que ha pasado'),
        L('Non eta noiz izan da? Zer gertatu da gero?','¿Dónde y cuándo ha sido? ¿Qué pasó después?'),6000,10);
    }
    if(step===2) return `<div class="cover-picker">
      <h2>${L('Aukeratu irudia','Elige una imagen')}</h2>
      ${ctx.data.photosUnavailable?`<p class="hint">${L('Oraingoz ezin dira argazkiak ikusi. Saiatu geroago.','Ahora no se pueden ver las fotos. Prueba más tarde.')}</p>`:
        !ctx.data.photos.length?`<p class="hint">${L('Irakasleak aukeratutako argazkiak hemen agertuko dira. Irudirik gabe ere jarrai dezakezu.',
        'Aquí aparecerán las fotos que elija tu profe. Puedes continuar sin imagen.')}</p>`:album()}
      <div class="cover-options">
      <div class="mount-preview">${picture(s)||`<img src="/assets/egunkaria/art/camera.svg" width="72" alt="">`}</div>
      <div><button data-image="" class="text-btn" aria-pressed="${!s.image}">${icon(!s.image?'tick':'close')}${L('Irudirik gabe','Sin imagen')}</button>
      <div class="mounts">${Object.entries(mounts()).map(([k,label])=>`<button data-mount="${k}" aria-pressed="${!!s.image && s.fastener===k}" ${!s.image?'disabled':''}>
        <img src="/assets/egunkaria/art/${k}.svg" alt="">${label}</button>`).join('')}</div></div>
      </div></div>`;
    return `<article class="story">${storyText(s,locale,ctx)}</article>`;
  }
  function paint(focus=false) {
    stopSpelling?.();
    main.innerHTML=`<section class="editor">
      <div class="editor-head"><h1>${kindLabel(s.kind)}</h1></div>
      ${storySteps(interview,step)}
      <div class="actions story-nav">
        <button class="secondary prev">${icon('back')} ${step?L('Atzera','Atrás'):L('Nire lanak','Mis textos')}</button>
        ${step<3?`<button class="primary next">${L('Hurrengoa','Siguiente')} ${icon('arrow')}</button>`:''}
        <span class="saved" role="status">${saveState}</span>
        ${step<3?`<button class="secondary save">${icon('save')}${L('Gorde','Guardar')}</button>`:
          `<button class="primary submit-story" aria-haspopup="dialog">
            ${L('Gorde eta bidali irakasleari','Guardar y enviar al profe')} ${icon('send')}
          </button>`}
      </div>
      ${note(s)}
      <div class="sheet">${sheet()}</div>
    </section>`;
    const content=main.querySelector('.sheet');
    content.spellcheck=false;
    if(interview && step<2) bindGuest(content,s,mark,ctx);
    if(step===1 && interview) bindInterview(content,s,mark,ctx);
    else if(step===1 && illustrated) bindCulture(content,s,mark,ctx);
    else if(step<2) {
      bindPad(content,padSizes);
      content.oninput=e=>{s[e.target.name]=e.target.value;mark();};
    }
    function selectPhoto(image,mount) {
      if(mount)s.fastener=mount;
      else s.image=image;
      mark();paint();
      const clipped=main.querySelector('.mount-preview .print');
      if (clipped && window.gsap && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
        gsap.from(clipped, {rotation:-8,scale:.94,duration:.38,ease:'back.out(1.7)',clearProps:'transform'});
      }
      main.querySelector(mount?`[data-mount="${mount}"]`:`[data-image="${image}"]`)?.focus({preventScroll:true});
    }
    if(step===2) {
      if(content.querySelector(".picture-picker"))bindAlbum(content,albumView,s.image,'cover',image=>selectPhoto(image));
      content.querySelector('[data-image=""]').onclick=()=>selectPhoto('');
      content.querySelectorAll('[data-mount]').forEach(b=>b.onclick=()=>selectPhoto(null,b.dataset.mount));
    }
    if(step<2 && ctx.data.spellingLanguages?.includes(locale)){
      const code=locale;
      import('./spelling.js').then(({bindSpelling})=>{
        if(content.isConnected)stopSpelling=bindSpelling(content,code);
      }).catch(()=>{if(content.isConnected)ctx.notify(L('Ezin da ortografia egiaztatu.','No se puede comprobar la ortografía.'),true);});
    }
    main.querySelectorAll('[data-step]').forEach(b=>b.onclick=()=>move(+b.dataset.step));
    main.querySelector('.prev').onclick=()=>step?move(step-1):ctx.go();
    if(step<3) {
      main.querySelector('.next').onclick=()=>move(step+1);
      main.querySelector('.save').onclick=async()=>{
        if(!s.id && !changed) mark();
        try {await flush();ctx.notify(L('Lana gordeta!','¡Trabajo guardado!'));}
        catch(e){ctx.notify(message(e.message),true);}
      };
    } else main.querySelector('.submit-story').onclick=send;
    if(focus) {
      main.querySelector('[aria-current=step]').focus({preventScroll:true});
      if(window.gsap && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
        gsap.from(content,{x:10,opacity:.8,duration:.22,clearProps:'opacity,transform'});
      }
    }
  }
  function move(i) {step=s.step=i;paint(true);}
  function send() {
    if(chapter && !s.bookTitle.trim()){
      move(0);
      ctx.notify(L('Idatzi liburuaren izenburua.','Escribe el título del libro.'),true);
      return;
    }
    if(!s.title.trim() || (!interview && !s.body.trim())) {
      move(s.title.trim()?1:0);
      ctx.notify(message('incomplete'),true);
      return;
    }
    const missing=interview && missingTurn(s.pairs);
    if(missing) {
      move(1);
      const area=main.querySelector(`[data-turn="${missing.index}"] [name="${missing.field}"]`);
      area.setAttribute('aria-invalid','true');
      area.focus();
      ctx.notify(missing.field==='answer'?L('Idatzi erantzuna.','Escribe la respuesta.'):L('Idatzi galdera.','Escribe la pregunta.'),true);
      return;
    }
    const d=ctx.modal(`<form><h2 id="modal-heading">${L('Bidali nahi duzu?','¿Lo enviamos?')}</h2>
      <p>${L('Irakasleak lana berrikusi arte ezin izango duzu aldatu.','Mientras tu profe lo revisa, no podrás editarlo.')}</p>
      <button class="primary">${L('Bai, bidali','Sí, enviar')} ${icon('send')}</button></form>`,'small');
    ctx.onForm(d,async()=>{
      if(closing) return;
      closing=true;
      try {
        await flush();
        await ctx.request({action:'submit',id:s.id,version:s.version});
        await ctx.go();
        ctx.celebrate();
        ctx.notify(L('Bidalita! Irakasleak «Berrikusi» atalean ikusiko du.','¡Enviado! Tu profe lo verá en «Revisar».'));
      }finally {closing=false;}
    });
  }
  paint();
  return {flush,dirty:()=>changed || !!saving,destroy:()=>{clearTimeout(timeout);stopSpelling?.();}};
}
