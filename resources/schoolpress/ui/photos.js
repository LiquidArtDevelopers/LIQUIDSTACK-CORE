import {L,h,icon,message,storyImage} from './text.js';

const limit=100;
const fields=()=>[
  ['title',500,L('Izenburua','Título')],
  ['alt',500,L('Irudiaren deskribapena (ALT)','Descripción de la foto (ALT)')]
];

function confirmAction(ctx,title,description,button){
  const dialog=ctx.modal(`<h2 id="modal-heading">${title}</h2><p>${description}</p>
    <div class="actions"><button class="secondary cancel" autofocus>${L('Utzi','Cancelar')}</button>
      <button class="primary confirm">${button}</button></div>`);
  return new Promise(resolve=>{
    let accepted=false;
    dialog.addEventListener('close',()=>resolve(accepted),{once:true});
    dialog.querySelector('.cancel').onclick=()=>dialog.close();
    dialog.querySelector('.confirm').onclick=()=>{accepted=true;dialog.close();};
  });
}

// El profesorado prepara una selección para el periódico, sin alterar los metadatos de Media.
export function photoDesk(ctx,adminBase){
  if(!ctx.teacher() || !ctx.data.canManagePhotos || ctx.data.photosUnavailable)return;
  const {main}=ctx;
  let revision=ctx.data.photosRevision;
  const approved=()=>new Map(ctx.data.photos.map(p=>[p.key,{key:p.key,title:p.title,alt:p.alt}]));
  let original=approved(),chosen=approved(),used=new Set(ctx.data.photosUsed);
  const known=new Map();
  let active,selectedOnly=false,query='',page=1,saving=false;
  const dirty=()=>chosen.size!==original.size || [...chosen.values()].some(p=>{
    const v=original.get(p.key);
    return p.title!==v?.title || p.alt!==v?.alt;
  });
  const $=selector=>main.querySelector(selector);
  main.innerHTML=`<section class="dashboard photo-desk">
    <div class="photo-heading"><img src="/assets/egunkaria/art/camera.svg" alt="" width="90">
      <div><h1>${L('Egunkariko argazkiak','Fotos del periódico')}</h1>
      <p>${L('Aukeratu ikasleek erabil ditzaketen argazkiak. Egiaztatu argitaratzeko baimena duzula eta berrikusi deskribapenak.',
        'Elige las fotos que podrá usar el alumnado. Comprueba que tienes permiso para publicarlas y revisa sus descripciones.')}</p>
        <button type="button" class="secondary" data-topics>${icon('pen')}${L('Gaiak eta argazkiak','Categorías de las fotos')}</button>
      </div>
      <a class="text-btn" data-media-upload href="${h(adminBase)}/media" target="_blank" rel="noopener" hidden>
      ${icon('plus')}${L('Igo argazkiak Media atalera','Subir fotos a Media')} ↗</a></div>
    <div class="photo-controls">
      <form class="photo-search" role="search">
        <label>${L('Bilatu Media atalean','Buscar en Media')}<input type="search" name="q" maxlength="120" autocomplete="off"></label>
        <button class="secondary">${L('Bilatu','Buscar')}</button>
      </form>
      <button class="secondary" data-selected-only aria-pressed="false"></button>
      <button class="primary" data-save-photos disabled>${icon('save')}${L('Gorde','Guardar')}</button>
    </div>
    <div class="photo-toolbar">
      <p class="hint" role="status"></p>
      <div class="photo-pagination" hidden>
        <button class="secondary" data-page="-1">${icon('back')}${L('Aurrekoa','Anterior')}</button>
        <span></span><button class="secondary" data-page="1">${L('Hurrengoa','Siguiente')}${icon('arrow')}</button>
      </div>
    </div>
    <p class="form-error" role="alert"></p>
    <div class="photo-grid"></div>
  </section>`;
  $('[data-topics]').onclick=()=>ctx.go('album',null,{refresh:true});
  const grid=$('.photo-grid'),filter=$('[data-selected-only]'),save=$('[data-save-photos]');
  const info=$('[role=status]'),error=$('[role=alert]'),pager=$('.photo-pagination');
  function controls(){
    filter.textContent=L('Aukeratutakoak','Seleccionadas')+' · '+chosen.size+'/'+limit;
    filter.setAttribute('aria-pressed',String(selectedOnly));
    save.disabled=saving || !dirty();
  }
  function card(item){
    const {key}=item,selected=chosen.get(key);
    const photo=selected || item;
    const url=known.get(key)?.src || storyImage(key,ctx,undefined,'thumb')?.src;
    return `<article class="photo-card" data-key="${h(key)}">
      <div class="photo-choice"><label class="photo-check"><img loading="lazy" src="${h(url)}" alt="">
        <span><input type="checkbox" value="${h(key)}" ${selected?'checked':''}>
          <span>${h(item.title)}</span></span></label>
        <button type="button" class="photo-edit" ${selected?'':'hidden'} aria-expanded="${!!selected && selectedOnly}"
          title="${L('Editatu izenburua eta deskribapena','Editar título y descripción')}"
          aria-label="${L('Editatu izenburua eta deskribapena','Editar título y descripción')} · ${h(item.title)}">${icon('pen')}</button>
      </div>
      ${used.has(key)?`<small>${L('Lanen batean erabilita','En uso en el periódico')}</small>`:''}
      <div class="photo-fields" ${selected && selectedOnly?'':'hidden'}>${fields().map(([name,length,label])=>
        `<label>${label}${name==='alt'
          ?`<textarea name="alt" rows="3" maxlength="${length}" required>${h(photo.alt)}</textarea>`
          :`<input name="title" maxlength="${length}" value="${h(photo.title)}" required>`}</label>`).join('')}</div>
    </article>`;
  }
  function showSelected(){
    grid.innerHTML=[...chosen.values()].map(card).join('');
    pager.hidden=true;
    info.textContent=chosen.size
      ?L('Berrikusi argazkiak gorde aurretik.','Revisa las fotos antes de guardar.')
      :L('Ez duzu argazkirik aukeratu.','Todavía no has seleccionado fotos.');
  }
  async function catalog(){
    active?.abort();
    active=new AbortController();
    const {signal}=active;
    error.textContent='';
    if(selectedOnly){showSelected();return;}
    const params=new URLSearchParams({page:String(page),per_page:'12'});
    if(query)params.set('q',query);
    grid.replaceChildren();
    pager.hidden=true;
    info.textContent=L('Argazkiak kargatzen…','Cargando fotos…');
    try{
      const response=await fetch(adminBase+'/media/catalog?'+params,{
        signal,cache:'no-store',mode:'same-origin',redirect:'error',
        headers:{'Accept':'application/json','X-LiquidStack-Media-Picker':'async'}
      });
      if(!response.ok)throw Error('catalog');
      const data=await response.json();
      if(signal.aborted)return;
      if(!data.ok || !Array.isArray(data.items))throw Error('catalog');
      $('[data-media-upload]').hidden=!data.permissions?.upload;
      const items=data.items.map(item=>{
        const key='media:'+item.public_id;
        const url=new URL(item.thumbnail.url,location.origin);
        if(url.origin!==location.origin || url.pathname!==adminBase+'/media/file')throw Error('catalog');
        const title=item.title?.trim() || item.label;
        const photo={key,title,alt:item.alt?.trim() || title,src:url.pathname+url.search};
        known.set(key,photo);
        return photo;
      });
      grid.innerHTML=items.map(card).join('');
      pager.hidden=!data.pagination.has_previous && !data.pagination.has_next;
      $('[data-page="-1"]').disabled=!data.pagination.has_previous;
      $('[data-page="1"]').disabled=!data.pagination.has_next;
      $('.photo-pagination span').textContent=L(page+'. orria','Página '+page);
      info.textContent=items.length?L('Markatu edo desmarkatu argazkiak.','Marca o desmarca las fotos.')
        :L('Ez dugu argazkirik aurkitu.','No hemos encontrado fotos.');
    }catch(e){
      if(signal.aborted)return;
      info.textContent='';
      error.textContent=L('Ezin izan ditugu argazkiak kargatu. Sakatu «Bilatu» berriro saiatzeko.',
        'No se han podido cargar las fotos. Pulsa «Buscar» para volver a intentarlo.');
    }
  }
  $('.photo-search').onsubmit=e=>{
    e.preventDefault();
    query=e.currentTarget.elements.q.value.trim();
    page=1;selectedOnly=false;controls();catalog();
  };
  // Media se abre aparte. Al volver, mostrar primero las fotos nuevas sin perder la selección.
  let visitingMedia=false;
  $('[data-media-upload]').onclick=()=>{visitingMedia=true;};
  function returned(){
    if(!visitingMedia || document.hidden || saving)return;
    visitingMedia=false;
    $('.photo-search').reset();
    query='';page=1;selectedOnly=false;
    controls();catalog();
  }
  window.addEventListener('focus',returned);
  document.addEventListener('visibilitychange',returned);
  filter.onclick=()=>{selectedOnly=!selectedOnly;controls();catalog();};
  pager.querySelectorAll('button').forEach(b=>b.onclick=()=>{page+=Number(b.dataset.page);catalog();});
  grid.onclick=e=>{
    const button=e.target.closest('.photo-edit');
    if(!button)return;
    const fields=button.closest('.photo-card').querySelector('.photo-fields');
    fields.hidden=!fields.hidden;
    button.setAttribute('aria-expanded',String(!fields.hidden));
    if(!fields.hidden)fields.querySelector('input').focus();
  };
  grid.onchange=e=>{
    const checkbox=e.target;
    if(checkbox.type!=='checkbox')return;
    const key=checkbox.value,card=checkbox.closest('.photo-card');
    const inputs=card.querySelector('.photo-fields');
    if(checkbox.checked){
      if(chosen.size>=limit){
        checkbox.checked=false;
        ctx.notify(L('Gehienez 100 argazki aukera ditzakezu.','Puedes elegir hasta 100 fotos.'),true);
        return;
      }
      chosen.set(key,{key,title:inputs.querySelector('[name=title]').value,alt:inputs.querySelector('[name=alt]').value});
    }else chosen.delete(key);
    const button=card.querySelector('.photo-edit');
    button.hidden=!checkbox.checked;
    inputs.hidden=!checkbox.checked || !selectedOnly;
    button.setAttribute('aria-expanded',String(!inputs.hidden));
    controls();
  };
  grid.oninput=e=>{
    const field=e.target;
    if(!['title','alt'].includes(field.name))return;
    const item=chosen.get(field.closest('.photo-card').dataset.key);
    item[field.name]=field.value.replace(/[\r\n]+/g,' ');
    controls();
  };
  save.onclick=async()=>{
    if(saving || !dirty())return;
    const photos=[...chosen.values()].map(p=>({key:p.key,title:p.title.trim(),alt:p.alt.trim()}));
    const invalid=value=>!value || /[\x00-\x1F\x7F<>]/.test(value);
    const missing=photos.findIndex(p=>invalid(p.title) || invalid(p.alt));
    if(missing>=0){
      selectedOnly=true;controls();await catalog();
      error.textContent=L('Osatu izenburua eta deskribapena. Ez erabili < edo > ikurrak.','Completa el título y la descripción sin usar los signos < o >.');
      grid.children[missing].querySelector(invalid(photos[missing].title)?'[name=title]':'[name=alt]').focus();
      return;
    }
    const removed=[...used].filter(key=>original.has(key) && !chosen.has(key));
    if(removed.length && !await confirmAction(ctx,L('Kendu erabilitako argazkiak?','¿Retirar fotos en uso?'),
      L('Argazki horiek lanetatik eta argitaratutako zenbakietatik desagertuko dira. Berriro aukeratuta ere, ez dira berez itzuliko.',
        'Las fotos retiradas desaparecerán de los trabajos y de los números publicados. Aunque vuelvas a autorizarlas, no se repondrán automáticamente.'),
      L('Kendu eta gorde','Retirar y guardar')))return;
    saving=true;
    $('.photo-desk').inert=true;
    error.textContent='';
    try{
      const result=await ctx.request({action:'photos',photosRevision:revision,photos});
      revision=result.photosRevision;
      used=new Set(result.photosUsed);
      original=approved();chosen=approved();
      catalog();
      ctx.notify(L('Argazkiak gordeta.','Fotos guardadas.'));
    }catch(e){
      error.textContent=e.message==='conflict'
        ?L('Beste irakasle batek aldatu du albuma. Kargatu orria berriro eta berrikusi aukeraketa.',
          'Otro docente ha actualizado el álbum. Recarga la página y revisa la selección.'):message(e.message);
    }finally{
      saving=false;$('.photo-desk').inert=false;controls();
    }
  };
  controls();
  catalog();
  return {dirty, destroy(){
    active?.abort();
    window.removeEventListener('focus',returned);
    document.removeEventListener('visibilitychange',returned);
  },leave:()=>!saving && (!dirty() ||
    confirmAction(ctx,L('Gorde gabe irten?','¿Salir sin guardar?'),
      L('Aukeraketan egindako aldaketak galduko dituzu.','Se perderán los cambios de la selección.'),
      L('Gorde gabe irten','Salir sin guardar')))};
}
