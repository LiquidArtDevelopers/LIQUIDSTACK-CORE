import {h, icon, L, message, imageOptions} from './text.js';
import {album, bindAlbum} from './album.js';

const label=topic=>L(topic.eu,topic.es);
const title=image=>image[2];
const thumb=(id,image)=>h(image[0]);
const topicIcon=topic=>`<img src="/assets/egunkaria/art/${h(topic.art)}.svg" width="38" alt="">`;
const count=n=>L(`${n} argazki`,n===1?'1 foto':`${n} fotos`);
const normalize=s=>s.trim().replace(/\s+/gu,' ').toLowerCase().normalize('NFC');

// Se guarda cada cambio confirmado con la revisión que se mostró al abrir el diálogo.
export function albumTeacher(ctx) {
  if(!ctx.teacher() || !ctx.data.album) return;
  const {main}=ctx;
  // El nombre de la vista también identifica la cuadrícula de miniaturas en paper.css.
  main.classList.replace('album','album-view');
  let {revision,topics}=ctx.data.album;
  const catalog=()=>Object.fromEntries(Object.entries(imageOptions(undefined,'thumb')).map(([id,[file,alt,title,tags]])=>[id,[file,tags,title,alt]]));
  let images=catalog();
  const view={};
  const selected=new Set();
  let multiple=false;
  const assignments=()=>Object.fromEntries(Object.entries(images).map(([id,photo])=>[id,photo[1]]));
  const size=topic=>Object.values(images).filter(photo=>photo[1].includes(topic.id)).length;

  function panel(heading,body) {
    return ctx.modal(`<h2 id="modal-heading">${heading}</h2>${body}`,'album-dialog');
  }

  function submit(dialog, payload, confirmation) {
    const form=dialog.querySelector('form');
    const error=dialog.querySelector('.form-error');
    const close=dialog.querySelector('.close');
    form.onsubmit=async event=>{
      event.preventDefault();
      if(form.inert) return;
      error.textContent='';
      const data=payload(new FormData(form));
      if(typeof data==='string'){
        error.textContent=data;
        return;
      }
      form.inert=close.disabled=true;
      dialog.oncancel=ev=>ev.preventDefault();
      try{
        const result=await ctx.request({action:'album',revision,topics,assignments:assignments(),...data});
        ({revision,topics}=result.album);
        images=catalog();
        dialog.close();
        const id=document.activeElement?.dataset.image;
        selected.clear();
        multiple=false;
        render();
        const restored=id && main.querySelector(`[data-image="${CSS.escape(id)}"]`);
        (restored || main.querySelector('[data-manage-topics]')).focus({preventScroll:true});
        ctx.notify(confirmation);
      }catch(e){
        error.textContent=message(e.message);
        if(e.message==='conflict'){
          const reload=document.createElement('button');
          reload.className='text-btn';
          reload.textContent=L('Eguneratu albuma','Actualizar álbum');
          reload.onclick=()=>ctx.go('album',null,{refresh:true});
          error.append(reload);
        }
        error.scrollIntoView({block:'nearest'});
      }finally{
        form.inert=close.disabled=false;
        dialog.oncancel=null;
      }
    };
  }

  function assign(ids) {
    const total=ids.length;
    const tally=topic=>ids.filter(id=>images[id][1].includes(topic.id)).length;
    const some=topics.some(t=>tally(t)>0 && tally(t)<total);
    const dialog=panel(L('Aukeratu gaiak','Elegir categorías'),`
      <div class="album-preview">
        <div>${ids.slice(0,4).map(id=>`<img src="${thumb(id,images[id])}" alt="">`).join('')}</div>
        <strong>${total===1?h(title(images[ids[0]])):count(total)}</strong>
      </div>
      <form>
        ${some?`<p class="hint">${L('Marrak adierazten du argazki batzuek bakarrik dutela gai hori.','La raya indica que solo algunas fotos tienen esa categoría.')}</p>`:''}
        <div class="topic-choices">${topics.map(topic=>`
          <label>
            <input type="checkbox" name="topic" value="${h(topic.id)}" ${tally(topic)===total?'checked':''}>
            <span class="album-mark">${icon('tick')}</span>
            ${topicIcon(topic)}<span>${h(label(topic))}</span>
          </label>`).join('')}
        </div>
        <div class="actions">
          <button type="button" class="secondary" data-cancel>${L('Utzi','Cancelar')}</button>
          <button class="primary" type="submit">${icon('save')}${L('Gorde','Guardar')}</button>
        </div>
      </form>`);
    const checks=Array.from(dialog.querySelectorAll('[name=topic]'));
    checks.forEach((box,i)=>box.indeterminate=tally(topics[i])>0 && !box.checked);
    dialog.querySelector('[data-cancel]').onclick=()=>dialog.close();
    submit(dialog,()=>{
      const next=assignments();
      for(const id of ids){
        // Una opción mixta sin tocar conserva el estado de cada foto por separado.
        next[id]=checks.filter(box=>box.indeterminate?next[id].includes(box.value):box.checked).map(box=>box.value);
      }
      return {assignments:next};
    },L('Argazkiak eguneratu dira.','Fotos actualizadas.'));
  }

  function manager() {
    const dialog=panel(L('Argazkien gaiak','Categorías de fotos'),`
      <button class="primary" data-add-topic ${topics.length>=24?'disabled':''}>
        ${icon('plus')}${L('Gai berria','Nueva categoría')}
      </button>
      ${topics.length>=24?`<p class="hint">${L('Gehienez 24 gai.','Máximo de 24 categorías.')}</p>`:''}
      <div class="topic-list">${topics.map(topic=>`
        <button data-edit-topic="${h(topic.id)}">
          ${topicIcon(topic)}<strong>${h(label(topic))}</strong>
          <small>${count(size(topic))}</small>${icon('pen')}
        </button>`).join('')}
      </div>
      <div class="actions"><button class="secondary" data-back>${icon('undo')}${L('Itzuli albumera','Volver al álbum')}</button></div>`);
    dialog.querySelector('[data-back]').onclick=()=>dialog.close();
    dialog.querySelector('[data-add-topic]').onclick=()=>topicForm();
    dialog.querySelectorAll('[data-edit-topic]').forEach((button,i)=>button.onclick=()=>topicForm(topics[i]));
  }

  function topicForm(topic) {
    const icons=[['camera',L('Kamera','Cámara')],['storybook',L('Liburua','Libro')],['notebook',L('Koadernoa','Cuaderno')],['pencil',L('Arkatza','Lápiz')],['butterfly',L('Tximeleta','Mariposa')]];
    const dialog=panel(topic?L('Aldatu gaia','Editar categoría'):L('Gai berria','Nueva categoría'),`
      <form>
        <div class="topic-icons" role="radiogroup" aria-label="${L('Ikurra','Icono')}">
          ${icons.map(([art,name])=>`<label title="${name}"><input type="radio" name="art" value="${art}" aria-label="${name}"
            ${art===(topic?.art??'camera')?'checked':''}>${topicIcon({art})}</label>`).join('')}
        </div>
        <label lang="eu">Izena euskaraz<input name="eu" required maxlength="40" autofocus value="${h(topic?.eu)}"></label>
        <label lang="es">Nombre en castellano<input name="es" required maxlength="40" value="${h(topic?.es)}"></label>
        <div class="actions">
          <button class="secondary" data-back type="button">${icon('undo')}${L('Atzera','Volver')}</button>
          <button type="submit" class="primary">${icon('save')}${L('Gorde','Guardar')}</button>
        </div>
      </form>
      ${topic?`<button class="text-btn" data-delete-topic>${icon('close')}${L('Kendu gaia','Eliminar categoría')}</button>`:''}`);
    dialog.querySelector('[data-back]').onclick=manager;
    if(topic) dialog.querySelector('[data-delete-topic]').onclick=()=>removeTopic(topic);
    submit(dialog,data=>{
      const eu=data.get('eu').trim(),es=data.get('es').trim(),art=data.get('art');
      if(!eu || !es)return L('Idatzi bi izenak.','Completa los dos nombres.');
      if(normalize(eu)==='guztiak'||normalize(es)==='todas'||topics.some(t=>t!==topic && (normalize(t.eu)===normalize(eu)||normalize(t.es)===normalize(es))))
        return L('Izen hori beste gai batek du.','Otra categoría ya tiene ese nombre.');
      const next=topic?topics.map(t=>t===topic?{...t,eu,es,art}:t)
        :[...topics,{id:'topic-'+crypto.randomUUID().slice(0,8),eu,es,art}];
      return {topics:next};
    },L('Gaia gordeta.','Categoría guardada.'));
  }

  function removeTopic(topic) {
    const dialog=panel(L('Gaia kendu?','¿Eliminar la categoría?'),`
      <p><strong>${h(label(topic))}</strong> · ${count(size(topic))}</p>
      <p>${L('Argazkiak albumean geratuko dira.','Las fotos seguirán en el álbum y conservarán sus demás categorías.')}</p>
      <form class="actions">
        <button type="button" class="secondary" data-back>${icon('undo')}${L('Atzera','Volver')}</button>
        <button type="submit" class="primary">${L('Kendu gaia','Eliminar categoría')}</button>
      </form>`);
    dialog.querySelector('[data-back]').onclick=()=>topicForm(topic);
    submit(dialog,()=>{
      const next=assignments();
      for(const id of Object.keys(next))next[id]=next[id].filter(key=>key!==topic.id);
      return {topics:topics.filter(t=>t!==topic),assignments:next};
    },L('Gaia kendu da.','Categoría eliminada.'));
  }

  function card(id) {
    const photo=images[id];
    const names=topics.filter(t=>photo[1].includes(t.id)).map(label);
    const tags=names.length
      ?names.slice(0,2).map(h).join(' · ')+(names.length>2?' +'+(names.length-2):'')
      :L('Gairik gabe','Sin categoría');
    return `<button type="button" data-image="${h(id)}"
      ${multiple?`aria-pressed="${selected.has(id)}"`:'aria-haspopup="dialog"'}>
      <img src="${thumb(id,photo)}" alt="${h(photo[3])}" draggable="false">
      <span>${h(title(photo))}</span>
      <small title="${h(names.join(' · '))}">${tags}</small>
      ${multiple?`<i class="album-mark">${icon('tick')}</i>`:icon('pen')}
    </button>`;
  }

  function render() {
    main.innerHTML=`<section class="dashboard album-office">
      <button class="text-btn" data-photos>${icon('back')} ${L('Argazkiak aukeratu', 'Seleccionar fotos')}</button>
      <div class="album-head">
        <img src="/assets/egunkaria/art/camera.svg" width="82" alt="">
        <div><h1>${L('Argazkiak','Fotos del periódico')}</h1>
          <p>${L('Sakatu argazki bat gai bat edo gehiago aukeratzeko.','Toca una foto para asignarle una o varias categorías.')}</p>
        </div>
        <button type="button" class="secondary" data-manage-topics aria-haspopup="dialog">${icon('pen')}${L('Gaiak kudeatu','Gestionar categorías')}</button>
      </div>
      ${album()}
    </section>`;
    const office=main.querySelector('.album-office');
    office.querySelector('[data-photos]').onclick=()=>ctx.go('photos');
    const manage=office.querySelector('[data-manage-topics]');
    manage.onclick=manager;
    const tools=office.querySelector('.picture-find');
    tools.insertAdjacentHTML('beforeend',`<div class="topic-tools">
      <button type="button" class="text-btn" data-multiple ${!topics.length?'disabled':''}>
        ${multiple?L('Utzi','Cancelar'):icon('tick')+L('Hainbat aukeratu','Seleccionar varias')}
      </button>
      <button type="button" class="primary" data-assign aria-haspopup="dialog" ${multiple?'':'hidden'}>
        ${L('Gaiak aukeratu','Asignar categorías')} <span>0</span>
      </button>
    </div>`);
    const multi=tools.querySelector('[data-multiple]'),save=tools.querySelector('[data-assign]');
    function counter() {
      save.disabled=!selected.size;
      save.querySelector('span').textContent=selected.size;
    }
    multi.onclick=()=>{
      selected.clear();
      multiple=!multiple;
      render();
      main.querySelector('[data-multiple]').focus({preventScroll:true});
    };
    save.onclick=()=>assign([...selected]);
    counter();
    bindAlbum(office,view,'','teacher',id=>{
      if(!topics.length)return topicForm();
      if(!multiple)return assign([id]);
      if(selected.has(id))selected.delete(id);else selected.add(id);
      office.querySelector(`[data-image="${CSS.escape(id)}"]`).setAttribute('aria-pressed',String(selected.has(id)));
      counter();
    },card);
  }
  render();
}
