import {L,h,icon,message} from './text.js';
import {localDate} from './forecast.js';

const number=i=>L(`${i.number}. zenbakia`,`N.º ${i.number}`);
const date=i=>L(i.date.replaceAll('-','/'),i.date.split('-').reverse().join('/'));
const phase=i=>({
  draft:L('Zirriborroa','Borrador'),
  review:L('Berrikusteko','En revisión'),
  published:L('Argitaratuta','Publicado')
})[i.status];
const label=i=>`<span class="issue-phase is-${i.status}">${phase(i)}</span>`;

const palette=`<svg class="icon" aria-hidden="true" focusable="false" viewBox="0 0 48 48" stroke="#382d23" stroke-width="2.6" stroke-linejoin="round">
  <path d="M22 5C3 7-5 34 15 42Q28 47 28 37C27 30 29 28 37 29C53 29 43 2 22 5Z" fill="#ffdfa0"/>
  <g stroke-width="1.7"><circle cx="13" cy="29" r="4" fill="#73b8a0"/><circle cx="15" cy="17" r="4" fill="#77b3d2"/>
    <circle cx="26" cy="12" r="3.9" fill="#e96948"/><circle cx="36" cy="19" r="3.8" fill="#ffbf3c"/>
    <circle cx="21" cy="36" r="3.1" fill="#fffdf6"/></g>
</svg>`;

export function issueBar(issue,teacher,canEdit=true){
  const draft=issue.status==='draft' && canEdit;
  return `<section class="issue-bar" aria-label="${L('Egunkariaren zenbakia','Número del periódico')}">
    <div class="issue-current">
      <button class="issue-switch" data-issue-action="list" aria-haspopup="dialog">
        <img src="/assets/egunkaria/art/notebook.svg" alt="">
        <span><small>${L('Zenbakiak','Números')} ${icon('down')}</small>
        <strong>${number(issue)}${issue.title?' · '+h(issue.title):''}</strong></span>
      </button>
      ${label(issue)}
      ${teacher && draft?`<button class="round issue-rename" data-issue-action="editIssue" aria-haspopup="dialog" aria-label="${L('Aldatu izenburua eta data','Cambiar título y fecha')}" title="${L('Izenburua eta data','Título y fecha')}">${icon('pen')}</button>`:''}
    </div>
    <div class="issue-links">
      ${teacher?`<button class="issue-create" data-issue-action="createIssue" aria-haspopup="dialog">${icon('plus')}${L('Zenbaki berria','Nuevo número')}</button>`:''}
      <a class="issue-archive" href="/egunkaria/" target="_blank" rel="noopener">${L('Hemeroteka','Hemeroteca')} ${icon('arrow')}</a>
      ${teacher?`<button class="issue-customize" data-issue-action="customize" aria-haspopup="dialog">${palette}${L('Pertsonalizatu','Personalizar')}</button>
      <button class="issue-guide" data-issue-action="guide" aria-haspopup="dialog">${icon('help')}${L('Gida','Guía')}</button>`:''}
    </div>
  </section>`;
}

const captions=teacher=>({
  submitIssue:teacher?L('Hasi berrikuspena','Iniciar revisión'):L('Bidali irakasleari','Enviar al profe'),
  returnIssue:L('Itzuli zuzentzeko','Devolver para corregir'),
  publishIssue:L('Onartu eta argitaratu','Aprobar y publicar'),
  withdrawIssue:L('Kendu webgunetik','Retirar de la web'),
});

function showGuide(ctx){
  const {submitIssue,returnIssue,publishIssue,withdrawIssue}=captions(true);
  const send=captions(false).submitIssue;
  const steps=[
    ['page',L('Sortu edo ireki zenbaki bat','Crea o abre un número'),
      L('Aukeratu data <strong>Zenbaki berria</strong> atalean. Aurreko bat irekitzeko, sakatu <strong>Zenbakiak</strong>.',
        'Elige la fecha en <strong>Nuevo número</strong>. Para retomar uno anterior, abre <strong>Números</strong>.')],
    ['save',L('Maketatu eta gorde','Maqueta y guarda'),
      L('Aukeratu onartutako testuak <strong>Lanak</strong> atalean. Bete orriak eta sakatu <strong>Gorde</strong>. <strong>Ikusi</strong> botoiak aurrebista irekitzen du.',
        'Añade textos aprobados desde <strong>Trabajos</strong>. Rellena las páginas y pulsa <strong>Guardar</strong>. Lee el borrador en <strong>Vista previa</strong>.')],
    ['send',L('Berrikusi orri guztiak','Revisa todas las páginas'),
      L(`Ikasleek <strong>${send}</strong> saka dezakete, edo zuk <strong>${submitIssue}</strong>. Zerbait aldatu behar bada, sakatu <strong>${returnIssue}</strong>.`,
        `La clase pulsa <strong>${send}</strong> o tú pulsas <strong>${submitIssue}</strong>. Para pedir cambios, elige <strong>${returnIssue}</strong>.`)],
    ['tick',L('Argitaratu edo kendu','Publica o retira el número'),
      L(`Sakatu <strong>${publishIssue}</strong> edonork hemerotekan irakur dezan. <strong>${withdrawIssue}</strong> sakatuz gero, zirriborroa izango da berriro.`,
        `Con <strong>${publishIssue}</strong>, cualquiera puede leerlo en la hemeroteca. <strong>${withdrawIssue}</strong> lo devuelve a borradores.`)]
  ];
  ctx.modal(`<h2 id="modal-heading">${L('Egunkaria lau urratsetan','El periódico en cuatro pasos')}</h2>
    <ol role="list" tabindex="0">${steps.map(([symbol,title,text],i)=>`<li>
      <span class="guide-art" aria-hidden="true">${icon(symbol)}<b>${i+1}</b></span>
      <div><h3>${title}</h3><p>${text}</p></div>
    </li>`).join('')}</ol>`, 'issue-dialog issue-guide-dialog');
}

export function issueActions(issue,teacher){
  const button=(key,symbol,style='secondary')=>`<button class="${style}" data-issue-action="${key}" aria-haspopup="dialog">
    ${icon(symbol)}${captions(teacher)[key]}</button>`;
  if(issue.status==='draft')return button('submitIssue',teacher?'page':'send','secondary issue-submit');
  if(issue.status==='review')return teacher
    ?button('returnIssue','undo')+button('publishIssue','tick','primary')
    :`<span class="review-wait">${L('Irakaslearen zain','Esperando al profe')}</span>`;
  return `<a class="primary" href="${h(issue.url)}" target="_blank" rel="noopener">${L('Ireki webgunean','Ver en la web')}${icon('arrow')}</a>`+
    (teacher?button('withdrawIssue','undo'):'');
}

export function issueHint(issue,teacher){
  if(issue.status==='review')return teacher
    ?L('Begiratu orri guztiak. Egunkaria argitaratu edo taldera itzul dezakezu.','Revisa todas las páginas. Puedes publicar el número o devolverlo al equipo.')
    :L('Irakasleak zenbakia berrikusi bitartean, irakurri eta jolastu dezakezu.','Puedes leer y jugar mientras el profe revisa el número.');
  if(issue.status==='published')return L('Zenbaki hau hemerotekan dago.','Este número está en la hemeroteca.');
  return '';
}

function issueDetails(ctx,issue,action,run){
  const edit=action==='editIssue';
  const d=ctx.modal(`<form>
    <h2 id="modal-heading">${edit?number(issue):L('Zenbaki berria','Nuevo número')}</h2>
    ${edit?'':`<p>${L('Orri huts batekin hasiko zara. Aurreko zenbakiak gordeta daude.','Empezarás con una página en blanco. Los números anteriores se conservan.')}</p>`}
    <label>${L('Izenburua','Título')} <small>${L('aukerakoa','opcional')}</small>
      <input autofocus name="title" maxlength="140" autocomplete="off" placeholder="${L('Adibidez, Udaberriko alea','Por ejemplo, Edición de primavera')}" value="${edit?h(issue.title):''}">
    </label>
    <label>${L('Zenbakiaren data','Fecha del número')}
      <input type="date" name="date" required min="0001-01-01" max="9999-12-31" value="${edit?issue.date:localDate()}">
    </label>
    <div class="actions"><button type="button" class="secondary cancel">${L('Utzi','Cancelar')}</button>
      <button class="primary" type="submit">${icon(edit?'tick':'plus')}${edit?L('Gorde','Guardar'):L('Sortu zenbakia','Crear número')}</button></div>
    </form>`,'issue-dialog');
  d.querySelector('.cancel').onclick=()=>d.close();
  ctx.onForm(d,data=>run(action,{date:data.get('date'),title:data.get('title').trim()}));
}

function confirmIssue(ctx,issue,action,pages,run,reviewedPages){
  const descriptions={
    submitIssue:ctx.teacher()?
      L('Berrikuspena hastean, taldeak ezin izango du maketa aldatu. Orri guztiak irakurritakoan, zenbakia itzuli edo argitaratu ahal izango duzu.',
        'Al iniciar la revisión se bloquea la maqueta. Tras leer todas las páginas, podrás devolver el número al equipo o publicarlo.'):
      L('Orri guztiak berrikustera bidaliko dituzu. Bitartean, maketa ezin da aldatu.','Enviarás todas las páginas a revisión. La maqueta quedará bloqueada hasta la decisión del docente.'),
    returnIssue:L('Taldeak berriro aldatu ahal izango ditu orriak.','El equipo podrá volver a maquetar estas páginas.'),
    publishIssue:L('Egiaztatu testuak eta argazkiak argitaratzeko baimena duzula. Zenbakia osorik irakurri ahal izango da gakorik gabe webgunean.','Comprueba que tienes permiso para publicar los textos y las fotos. El número completo se podrá leer sin clave en la web.'),
    withdrawIssue:L('Esteka publikoak ez du funtzionatuko. Zenbakia zirriborroetara itzuliko da.','El enlace público dejará de funcionar y el número volverá a borradores.')
  };
  const publish=action==='publishIssue';
  const returning=action==='returnIssue';
  const unseen=publish && reviewedPages?pages.findIndex((_,i)=>!reviewedPages.has(i)):-1;
  const blank=pages.findIndex(p=>!p.length);
  const incomplete=(publish||action==='submitIssue') && blank>=0;
  const title=captions(ctx.teacher())[action];
  const d=ctx.modal(`<form><h2 id="modal-heading">${title}</h2>
    <p class="issue-summary">${number(issue)} · ${h(issue.title||date(issue))} · ${L(`${pages.length} orri`,`${pages.length} pág.`)}</p>
    ${unseen>=0?`<p class="unseen-page">${L('Oraindik ez dituzu orri guztiak ireki berrikuspen honetan.','Quedan páginas sin abrir en esta revisión.')}
      <button type="button" class="text-btn">${icon('eye')}${L(`Ireki ${unseen+1}. orria`,`Ver página ${unseen+1}`)}</button></p>`:''}
    <p>${incomplete?L(`${blank+1}. orria hutsik dago. Gehitu zerbait edo kendu orria.`,`La página ${blank+1} está vacía. Añade contenido o quita esa página.`):descriptions[action]}</p>
    ${publish?`<p class="issue-url">${h(location.origin+issue.url)}</p>`:''}
    ${returning?`<label class="return-note">${L('Taldearentzako oharra','Nota para el equipo')}
      <small>${L('aukerakoa','opcional')}</small>
      <textarea name="note" rows="3" maxlength="1000" placeholder="${L('Zer aldatu behar da?','¿Qué habría que cambiar?')}"></textarea>
    </label>`:''}
    <div class="actions"><button type="button" class="secondary cancel">${incomplete?L('Ados','De acuerdo'):L('Utzi','Cancelar')}</button>
    ${incomplete?'':`<button class="primary" type="submit">${icon(publish?'tick':'arrow')}${title}</button>`}</div>
    </form>`,'issue-dialog');
  d.querySelector('.cancel').onclick=()=>d.close();
  if(unseen>=0)d.querySelector('.unseen-page button').onclick=()=>{
    d.close();
    ctx.main.querySelector(`[data-page="${unseen+1}"]`).click();
  };
  ctx.onForm(d,async data=>{
    if(!incomplete)await run(action,returning?{note:data.get('note').trim()}:{});
  });
}

export function bindIssues(ctx,issue,pages,flush,version,reviewedPages,tab){
  const run=async(action,fields={})=>{
    await flush();
    const target=action==='createIssue'||action==='openIssue'?{}:{issueId:issue.id,layoutVersion:version(),tab};
    await ctx.request({action,...target,...fields});
    await ctx.go('edition',{page:0});
    const note={
      createIssue:L('Zenbaki berria prest!','¡Nuevo número listo!'),
      editIssue:L('Aldaketak gordeta.','Cambios guardados.'),
      submitIssue:L('Zenbakia berrikusteko prest dago.','Número enviado a revisión.'),
      returnIssue:L('Taldeak berriro maketa dezake.','El equipo ya puede corregirlo.'),
      publishIssue:L('Hemerotekan argitaratuta!','¡Publicado en la hemeroteca!'),
      withdrawIssue:L('Webgunetik kenduta.','Retirado de la web.')
    }[action];
    if(note)ctx.notify(note);
  };
  async function choose(button){
    // Otro grupo puede haber abierto un número desde que entramos en esta pantalla.
    // Leer la lista al abrirla, sin sustituir el ejemplar que se está maquetando.
    button.disabled=true;
    let issues;
    try {
      await flush();
      ({issues}=await ctx.request(null,{refreshState:false}));
      if(!issues)throw Error('forbidden');
    } catch(e) {ctx.notify(message(e.message),true);return;}
    finally {button.disabled=false;}
    if(!button.isConnected)return;
    button.focus({preventScroll:true});
    const d=ctx.modal(`<h2 id="modal-heading">${L('Zenbaki guztiak','Todos los números')}</h2>
      <div class="issue-library">${issues.map(i=>`<button data-open-issue="${i.id}" ${i.id===issue.id?'aria-current="true"':''}>
        <b>${i.number}</b><span><strong>${h(i.title)||number(i)}</strong><small>${date(i)} · ${L(`${i.pageCount} orri`,`${i.pageCount} pág.`)}</small></span>${label(i)}
      </button>`).join('')}</div>`,'issue-dialog');
    d.querySelectorAll('[data-open-issue]').forEach(b=>b.onclick=async()=>{
      const list=d.querySelector('.issue-library');
      list.inert=true;
      try{await run('openIssue',{issueId:Number(b.dataset.openIssue)});}
      catch(e){d.querySelector('.form-error').textContent=message(e.message);list.inert=false;}
    });
  }
  ctx.main.querySelectorAll('[data-issue-action]').forEach(button=>button.onclick=()=>{
    const action=button.dataset.issueAction;
    if(action==='list')choose(button);
    else if(action==='guide')showGuide(ctx);
    else if(action==='customize')ctx.customize();
    else if(action==='createIssue'||action==='editIssue')issueDetails(ctx,issue,action,run);
    else confirmIssue(ctx,issue,action,pages,run,reviewedPages);
  });
}
