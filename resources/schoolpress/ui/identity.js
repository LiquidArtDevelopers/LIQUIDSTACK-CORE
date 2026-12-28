import {h,icon,L,message,markLogo} from './text.js';

const fields=()=>[
  ['name',80,L('Egunkariaren izena','Nombre del periódico')],
  ['shortName',16,L('Siglak','Siglas')],
  ['school',100,L('Ikastetxea','Centro escolar')],
  ['tagline',140,L('Azpititulua','Subtítulo')]
];
const themes=()=>[
  ['baserri',L('Baserria','Caserío'),'/assets/egunkaria/art/apple.svg'],
  ['space',L('Espazioa','Espacio'),'/assets/egunkaria/art/rocket.svg'],
  ['press',L('Aldizkaria','Revista'),'/assets/egunkaria/art/notebook.svg']
];

export function customize(ctx,flush) {
  const identity=ctx.data.identity;
  const dialog=ctx.modal(`<form>
    <h2 id="modal-heading">${L('Egunkaria pertsonalizatu','Personalizar el periódico')}</h2>
    <p>${L('Itxura zenbaki guztietan aldatuko da, baita argitaratutakoetan ere. Lanak eta orriak bere horretan geratuko dira.',
      'La imagen cambiará en todos los números, incluidos los publicados. Los trabajos y las páginas se conservarán.')}</p>
    <div class="identity-fields">${fields().map(([name,length,label])=>`<label>${label}
      <input name="${name}" maxlength="${length}" value="${h(identity[name])}" ${name==='tagline'?'':'required'} autocomplete="off"></label>`).join('')}</div>
    <div class="identity-image"><div class="identity-logo">${markLogo(identity)}</div>
      <div><label>${L('Logotipoa','Logotipo')} <small>PNG, JPG, WebP · 400 KiB</small>
        <span class="file-choice">${icon('pen')}${L('Aukeratu irudia','Elegir imagen')}
          <input type="file" name="file" accept="image/png,image/jpeg,image/webp"></span></label>
        <button class="text-btn" type="button" data-clear-logo ${identity.logo?'':'hidden'}>${icon('close')}${L('Kendu logotipoa','Quitar logotipo')}</button>
      </div>
    </div>
    <fieldset><legend>${L('Gaia','Tema')}</legend>
      <div class="theme-options">${themes().map(([value,label,src])=>`<label class="theme-${value}">
        <input type="radio" name="theme" value="${value}" ${value===identity.theme?'checked':''}>
        <img src="${src}" alt="">${label}</label>`).join('')}</div>
    </fieldset>
    <div class="actions"><button type="button" class="secondary cancel">${L('Utzi','Cancelar')}</button>
      <button class="primary" type="submit">${icon('save')}${L('Gorde','Guardar')}</button></div>
    </form>`,'identity-dialog');
  const q=selector=>dialog.querySelector(selector);
  const input=q('[name=file]'), remove=q('[data-clear-logo]'), box=q('.identity-logo');
  const error=q('.form-error'), submit=q('[type=submit]'), theme=document.documentElement;
  let logo;
  const reset=()=>{
    if(dialog.classList.contains('identity-dialog'))theme.dataset.theme=ctx.data.identity.theme;
  };
  dialog.addEventListener('close',reset,{once:true});
  q('.cancel').onclick=()=>dialog.close();
  const refresh=()=>{
    if(!input.files.length){
      const current=Object.fromEntries(new FormData(q('form')));
      box.innerHTML=markLogo({...current,logo:logo??identity.logo,
        drawnBadge:current.shortName===identity.shortName?identity.drawnBadge:''});
    }
    theme.dataset.theme=q('[name=theme]:checked').value;
  };
  q('[name=shortName]').oninput=refresh;
  dialog.querySelectorAll('[name=theme]').forEach(option=>option.onchange=refresh);
  remove.onclick=()=>{
    input.value='';logo='';remove.hidden=true;error.textContent='';submit.disabled=false;refresh();
  };
  input.onchange=async()=>{
    const file=input.files[0];
    error.textContent='';
    if(!file){logo=undefined;remove.hidden=!identity.logo;submit.disabled=false;refresh();return;}
    submit.disabled=true;
    try {
      if(!['image/png','image/jpeg','image/webp'].includes(file.type)||file.size>400*1024)throw Error('logo');
      const bitmap=await createImageBitmap(file);
      if(input.files[0]!==file){bitmap.close();return;}
      if(bitmap.width>4096||bitmap.height>4096||bitmap.width*bitmap.height>8000000){bitmap.close();throw Error('logo');}
      const canvas=document.createElement('canvas');
      const ratio=Math.min(1,270/bitmap.width,150/bitmap.height);
      canvas.width=Math.max(1,Math.round(bitmap.width*ratio));
      canvas.height=Math.max(1,Math.round(bitmap.height*ratio));
      canvas.getContext('2d').drawImage(bitmap,0,0,canvas.width,canvas.height);
      bitmap.close();
      const next=await new Promise((resolve,reject)=>{
        const reader=new FileReader();
        reader.onload=()=>resolve(reader.result);
        reader.onerror=reject;
        reader.readAsDataURL(file);
      });
      if(input.files[0]!==file)return;
      box.replaceChildren(canvas);
      logo=next;remove.hidden=false;
    } catch {
      if(input.files[0]!==file)return;
      error.textContent=message('logo');
      input.value='';logo=undefined;remove.hidden=!identity.logo;refresh();
    } finally {
      if(!input.files.length||input.files[0]===file)submit.disabled=false;
    }
  };
  ctx.onForm(dialog,async form=>{
    if(submit.disabled)return;
    const value=Object.fromEntries(fields().map(([key])=>[key,form.get(key).trim()]));
    await flush();
    await ctx.request({action:'identity',identity:{...value,theme:form.get('theme'),version:identity.version,logo}});
    await ctx.go('edition');
    ctx.notify(L('Itxura gordeta!','¡Personalización guardada!'));
  });
}
