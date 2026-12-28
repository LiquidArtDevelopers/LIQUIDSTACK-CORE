/* Native WebAdmin form builder. Definitions are data; no executable Admin input. */
((bind) => {
  'use strict';
  document.addEventListener('webadmin:dialog-open', event => bind(event.target));
  bind(document);
})(function bindFormsEditor(root) {
  'use strict';
  const form = root.querySelector('[data-forms-editor]');
  if (!form || form.dataset.formsReady) return;
  form.dataset.formsReady = '1';
  const editor = form.closest('.formsAdmin-editor');
  const dialog = editor.closest('dialog');
  const hidden = name => form.querySelector(`input[name="${name}"]`);
  const workspace = form.querySelector('[data-forms-workspace]');
  const status = form.querySelector('[data-forms-status]');
  const simulator = editor.querySelector('[data-forms-simulator]');
  const locales = JSON.parse(hidden('locales').value);
  const actions = JSON.parse(hidden('actions').value);
  const readonly = form.dataset.readonly === '1';
  const base = form.dataset.base;
  const clone = data => JSON.parse(JSON.stringify(data));
  let data = JSON.parse(hidden('definition').value);
  let localChanges = false;
  let busy = false;
  let previewValues = {};
  let simulationLocale = locales.includes('es') ? 'es' : locales[0];
  let simulationToday = new Date().toLocaleDateString('en-CA');
  // en-CA is not guaranteed to use ISO in every browser locale implementation.
  const now = new Date();
  simulationToday = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
  const types = {text:'Texto',email:'Correo',tel:'Teléfono',date:'Fecha',textarea:'Texto largo',select:'Selector',radio:'Una opción',checkbox:'Aceptación',checkboxes:'Varias casillas',multiselect:'Selección múltiple',number:'Número'};
  const ops = {filled:'Tiene valor',eq:'Es igual a',in:'Está entre estas opciones',contains:'Incluye la opción',between:'Está entre estos números',birth_year_age:'Año natural menos año de nacimiento',date_between:'Fecha entre'};
  const idPattern = /^[a-z][a-z0-9_]{0,63}$/;
  const optionTypes = ['select','radio','checkboxes','multiselect'];

  function el(tag, attrs = {}, ...children) {
    const node = document.createElement(tag);
    Object.entries(attrs).forEach(([key,value]) => {
      if (key === 'class') node.className = value;
      else if (key === 'text') node.textContent = value;
      else if (key.startsWith('on')) node.addEventListener(key.slice(2), value);
      else if (key === 'checked' || key === 'disabled' || key === 'multiple' || key === 'open' || key === 'required') node[key] = Boolean(value);
      else if(value !== undefined && value !== null) node.setAttribute(key, String(value));
    });
    children.flat().forEach(child => { if (child !== null && child !== undefined) node.append(typeof child === 'string' ? document.createTextNode(child) : child); });
    return node;
  }
  function message(text, error = false) { status.textContent = text; status.classList.toggle('formsAdmin-error', error); }
  function changed() {
    if (readonly || document.activeElement?.closest('[data-forms-simulator]')) return;
    localChanges = true;
    hidden('definition').value = JSON.stringify(data);
    const label = form.querySelector('[data-forms-save-state]');
    if (label) label.textContent = 'Cambios sin guardar';
  }
  function button(text, action, disabled = readonly) { return el('button', {type:'button',text,disabled,onclick:action}); }
  function control(label, value, update, settings = {}) {
    const {kind = 'text', disabled = readonly, ...attrs} = settings;
    const input = kind === 'textarea' ? el('textarea', {rows:3,disabled,...attrs}) : el('input', {type:kind,disabled,...attrs});
    if (kind === 'checkbox') input.checked = Boolean(value); else input.value = value ?? '';
    input.addEventListener('input', () => { const simulated=Boolean(input.closest('[data-forms-simulator]'));update(kind === 'checkbox' ? input.checked : input.value);if(!simulated)changed(); });
    return el('label', {class:'formsAdmin-field'}, el('span', {text:label}), input);
  }
  function select(label, value, choices, update, disabled = readonly, multiple = false) {
    const input = el('select', {disabled,multiple});
    Object.entries(choices).forEach(([key,label]) => { const option = el('option', {value:key,text:label}); option.selected = multiple ? value.includes(key) : key === value; input.append(option); });
    input.addEventListener('change', () => { const simulated=Boolean(input.closest('[data-forms-simulator]'));update(multiple ? [...input.selectedOptions].map(o=>o.value) : input.value);if(!simulated)changed(); });
    return el('label', {class:'formsAdmin-field'},el('span',{text:label}),input);
  }
  function idOf(input) {
    const id = input.value.trim();
    if (!idPattern.test(id)) { message('Usa un identificador estable en minúsculas, con letras, números y guiones bajos; por ejemplo birth_date.', true); input.focus(); return null; }
    return id;
  }
  function fieldChoices() { return Object.fromEntries(data.fields.map(f=>[f.id,`${data.copy[simulationLocale]?.fields[f.id]?.label || f.id} (${f.id})`])); }
  function blockChoices() { return Object.fromEntries(data.blocks.map(b=>[b.id,`${data.copy[simulationLocale]?.blocks[b.id]?.title || b.id} (${b.id})`])); }
  function copyField(locale, id) { return data.copy[locale].fields[id]; }
  function localized(title, make) { return locales.map((locale,i)=>el('details',{class:'formsAdmin-locale',open:i===0},el('summary',{text:`${title} · ${locale.toUpperCase()}`}),make(locale))); }
  function orderControls(list, index, rerender) {
    const move = direction => { [list[index],list[index+direction]] = [list[index+direction],list[index]]; changed(); rerender(); };
    return el('div',{class:'formsAdmin-toolbar'},button('Subir',()=>move(-1),readonly || index === 0),button('Bajar',()=>move(1),readonly || index === list.length - 1));
  }
  function removeItem(list,index,description,cleanup,rerender) {
    if (!confirm(`Eliminar ${description}. Revisa las reglas que lo utilizan antes de guardar.`)) return;
    list.splice(index,1); if(cleanup)cleanup();changed();rerender();
  }
  function profile(conditional = false) {
    const fields = [{id:'name',type:'text',required:true,autocomplete:'name'},{id:'email',type:'email',required:true,autocomplete:'email'},{id:'phone',type:'tel',required:false,autocomplete:'tel'}];
    if (conditional) fields.push({id:'birth_date',type:'date',required:true,past_only:true,autocomplete:'bday'});
    fields.push({id:'message',type:'textarea',required:false},{id:'privacy_acceptance',type:'checkbox',required:true});
    const copy = {};
    locales.forEach(locale=> {
      const eu = locale === 'eu';
      const labels = {name:eu?'Izen-abizenak':'Nombre y apellidos',email:eu?'Helbide elektronikoa':'Correo electrónico',phone:eu?'Telefonoa':'Teléfono',birth_date:eu?'Jaioteguna':'Fecha de nacimiento',message:eu?'Mezua':'Mensaje',privacy_acceptance:eu?'Pribatutasun politika irakurri eta onartzen dut':'He leído y acepto la política de privacidad'};
      copy[locale] = {title:eu?'Harremanetarako formularioa':'Formulario de contacto',intro:'',submit:eu?'Bidali':'Enviar',success:eu?'Zure eskaera jaso dugu.':'Hemos recibido tu solicitud.',fields:Object.fromEntries(fields.map(f=>[f.id,{label:labels[f.id],help:'',placeholder:'',options:{}}])),blocks:conditional?{category_information:{title:eu?'Kategoriaren informazioa':'Información de la categoría',text:eu?'Editatu kategoriaren informazioa.':'Edita aquí la información de esta categoría.',columns:[],rows:[]}}:{}};
    });
    return {schema_version:1,key:'',revision:1,action:actions[0] || '',locales:[...locales],timezone:'Europe/Madrid',fields,blocks:conditional?[{id:'category_information',type:'notice'}]:[],rule_sets:conditional?[{id:'categories',fallback:'show_all',rules:[{id:'children',when:{field:'birth_date',op:'birth_year_age',min:0,max:12},show_fields:[],show_blocks:['category_information'],required_fields:[],allow_options:{},set_values:{}}]}]:[],copy};
  }
  function panelKey(panel) {
    if(panel.classList.contains('formsAdmin-card'))return panel.dataset.formsKey;
    return `${panel.parentElement.closest('[data-forms-key]')?.dataset.formsKey || 'workspace'}/${panel.querySelector(':scope > summary')?.textContent || ''}`;
  }
  function captureWorkspace() {
    const panels=new Map([...workspace.querySelectorAll('details')].map(panel=>[panelKey(panel),panel.open]));
    const active=document.activeElement;
    if(!workspace.contains(active))return {panels,focus:null};
    const scope=active.closest('[data-forms-key]') || workspace;
    const label=active.closest('label')?.querySelector('span')?.textContent;
    const locale=active.closest('.formsAdmin-locale')?.querySelector(':scope > summary')?.textContent || '';
    const matching=[...scope.querySelectorAll('input,select,textarea,button')].filter(node=>node.tagName===active.tagName&&(label?node.closest('label')?.querySelector('span')?.textContent===label:node.textContent===active.textContent)&&(node.closest('.formsAdmin-locale')?.querySelector(':scope > summary')?.textContent || '')===locale);
    return {panels,focus:{scope:scope.dataset.formsKey || null,label,locale,tag:active.tagName,text:active.textContent,index:matching.indexOf(active)}};
  }
  function restoreWorkspace(saved) {
    workspace.querySelectorAll('details').forEach(panel=>{const key=panelKey(panel);if(saved.panels.has(key))panel.open=saved.panels.get(key);});
    if(!saved.focus)return;
    const focus=saved.focus;
    const scope=focus.scope?[...workspace.querySelectorAll('[data-forms-key]')].find(node=>node.dataset.formsKey===focus.scope):workspace;
    if(!scope)return;
    const matching=[...scope.querySelectorAll('input,select,textarea,button')].filter(node=>node.tagName===focus.tag&&(focus.label?node.closest('label')?.querySelector('span')?.textContent===focus.label:node.textContent===focus.text)&&(node.closest('.formsAdmin-locale')?.querySelector(':scope > summary')?.textContent || '')===focus.locale);
    const target=matching[Math.max(0,focus.index)];if(target&&!target.disabled)target.focus({preventScroll:true});
  }
  function renderCreateDialog() {
    // The full editor stays available via the ordinary GET and after the first save.
    data = profile();
    const starter = el('div', {class:'formsAdmin-start'});
    const chooseProfile = value => {
      const next = profile(value === 'conditional');
      next.key = data.key;
      next.action = data.action;
      locales.forEach(locale => { next.copy[locale].title = data.copy[locale].title; });
      data = next;
    };
    const languages = {es:'castellano',eu:'euskera',en:'inglés',fr:'francés'};
    starter.append(
      el('p',{text:'Guarda un borrador y ábrelo desde la lista para ajustar sus campos y reglas antes de publicarlo.'}),
      select('Plantilla', 'contact', {contact:'Contacto',conditional:'Contacto con reglas por edad'}, chooseProfile),
      el('div',{},
        control('Identificador', '', value=>{data.key=value.trim();hidden('key').value=data.key;},
          {placeholder:'contacto_general',pattern:'[a-z][a-z0-9_]{0,63}',maxlength:64,required:true,'aria-describedby':'forms-key-help'}),
        el('small',{id:'forms-key-help',text:'Usa letras minúsculas, números y guiones bajos. Empieza por una letra.'})
      ),
      el('div',{class:'formsAdmin-grid'},...locales.map(locale=>control(
        'Título en '+(languages[locale] || locale),data.copy[locale].title,
        value=>{data.copy[locale].title=value;},{required:true}
      ))),
      select('Acción de envío', data.action, Object.fromEntries(actions.map(id=>[id,id])), value=>{data.action=value;})
    );
    workspace.append(starter);
    const sticky = form.querySelector('.formsAdmin-sticky');
    sticky.hidden = false;
    sticky.querySelector('[data-forms-publish]')?.remove();
    sticky.querySelector('[data-forms-save-state]')?.remove();
    sticky.append(el('button',{type:'button',class:'webadminAction','data-webadmin-dialog-close':'',text:'Cancelar'}));
  }
  function render() {
    const saved=captureWorkspace();
    workspace.replaceChildren();
    if (!data) {
      if (readonly || !actions.length) {
        workspace.append(el('p',{class:'formsAdmin-notice',text:readonly
          ? 'Necesitas permiso de edición para crear un formulario.'
          : 'Para crear formularios hay que configurar primero una acción de envío en este proyecto.'}));
        return;
      }
      if (dialog) {
        renderCreateDialog();
        return;
      }
      const start = conditional => {
        data=profile(conditional);
        changed();
        render();
        workspace.querySelector('input')?.focus();
      };
      workspace.append(el('section',{class:'formsAdmin-card formsAdmin-start'},
        el('h2',{text:'Elige una plantilla'}),
        el('p',{text:'Podrás ajustar los campos y las reglas antes de publicar.'}),
        el('div',{class:'formsAdmin-toolbar'},button('Contacto',()=>start(false)),button('Contacto con reglas por edad',()=>start(true)))));
      return;
    }
    const sticky = form.querySelector('.formsAdmin-sticky');
    if(sticky)sticky.hidden=false;
    simulator.closest('section').hidden=false;
    const metadata = el('fieldset',{class:'formsAdmin-grid'},el('legend',{text:'Identidad y envío'}));
    metadata.append(control('Identificador del formulario',data.key,value=>{data.key=value.trim();hidden('key').value=data.key;},{disabled:readonly || Number(hidden('lock_version').value)>0,pattern:'[a-z][a-z0-9_]{0,63}',maxlength:64,required:true}));
    metadata.append(select('Acción de envío',data.action,Object.fromEntries(actions.map(id=>[id,id])),value=>{data.action=value;}));
    if (!actions.length) metadata.append(el('p',{class:'formsAdmin-error',text:'No hay acciones de envío registradas. Un desarrollador debe configurar el backend antes de publicar.'}));
    metadata.append(control('Zona horaria',data.timezone,value=>{data.timezone=value;},{maxlength:64}));
    workspace.append(metadata,el('p',{text:'El identificador es único y se mantiene en todos los idiomas.'}),button('Descargar copia local',()=>{const blob=new Blob([JSON.stringify(data,null,2)+'\n'],{type:'application/json'});const url=URL.createObjectURL(blob);const link=el('a',{href:url,download:`${data.key || 'formulario-borrador'}.json`});document.body.append(link);link.click();link.remove();setTimeout(()=>URL.revokeObjectURL(url),1000);},false));
    const textSection = el('section',{},el('h2',{text:'Textos del formulario'}));
    localized('Textos',locale=>el('div',{class:'formsAdmin-grid'},...['title','intro','submit','success'].map(name=>control(({title:'Título',intro:'Introducción',submit:'Botón de envío',success:'Confirmación'})[name],data.copy[locale][name],value=>{data.copy[locale][name]=value;},{kind:['intro','success'].includes(name)?'textarea':'text'})))).forEach(item=>textSection.append(item));
    const sections = [textSection, renderFields(), renderBlocks(), renderRules()];
    workspace.append(...sections);
    const jump = el('nav', {class:'formsAdmin-jump', 'aria-label':'Ir a una parte del formulario'});
    const destinations = [metadata, ...sections, simulator.closest('section')];
    ['Datos', 'Textos', 'Campos', 'Bloques', 'Reglas', 'Simulador'].forEach((text, index) => {
      const target = destinations[index];
      const id = ['identity','copy','fields','blocks','rules','simulator'][index];
      target.id = 'forms-section-' + id;
      target.tabIndex = -1;
      jump.append(el('a', {class:'webadminAction webadminAction--compact', href:'#' + target.id, text}));
    });
    workspace.prepend(jump);
    restoreWorkspace(saved);
    buildSimulator();
  }
  function renderFields() {
    const section = el('section',{},el('h2',{text:'Campos'}));
    data.fields.forEach((field,index)=> {
      const card = el('details',{class:'formsAdmin-card',open:index===0,'data-forms-key':`field:${field.id}`},el('summary',{text:`${index+1}. ${data.copy[locales[0]].fields[field.id]?.label || field.id} · ${field.id} · ${types[field.type]}`}));
      card.append(orderControls(data.fields,index,render));
      const props = el('div',{class:'formsAdmin-grid'},control('Identificador estable',field.id,()=>{},{disabled:true}),select('Tipo de campo',field.type,types,value=> {
        const wasOptions = optionTypes.includes(field.type); const isOptions = optionTypes.includes(value);
        field.type=value;
        if (!isOptions) {field.options=[];locales.forEach(locale=>{copyField(locale,field.id).options={};});delete field.max_selections;}
        if (isOptions && !wasOptions) {field.options=[{id:'option_one'}];locales.forEach(locale=>{copyField(locale,field.id).options={option_one:locale==='eu'?'Lehen aukera':'Primera opción'};});}
        delete field.min;delete field.max;delete field.date_range;delete field.past_only;if(value!=='text')delete field.digits_length;if(!['select','radio'].includes(value))field.derived=false;changed();render();
      }),control('Obligatorio',field.required,value=>{field.required=value;},{kind:'checkbox'}),control('Autocompletado HTML',field.autocomplete || 'off',value=>{field.autocomplete=value;}));
      if(['select','radio'].includes(field.type))props.append(control('Asignado por reglas',field.derived,value=>{field.derived=value;},{kind:'checkbox'}));
      if (['text','email','tel','textarea'].includes(field.type)) props.append(control('Longitud máxima',field.max_length || (field.type==='textarea'?2000:500),value=>{field.max_length=Number(value);},{kind:'number',min:1,max:8192}));
      if (field.type==='text') props.append(control('Número exacto de dígitos; vacío sin restricción',field.digits_length,value=>{if(value==='')delete field.digits_length;else field.digits_length=Number(value);},{kind:'number',min:1,max:256}),el('p',{text:'Si estableces esta restricción, solo se aceptan dígitos y espacios. Los espacios no cuentan para la longitud exacta.'}));
      if (field.type==='number') ['min','max'].forEach(name=>props.append(control(name==='min'?'Mínimo':'Máximo',field[name],value=>{if(value==='')delete field[name];else field[name]=Number(value);},{kind:'number',step:'any'})));
      if (field.type==='date') {
        props.append(control('Solo fechas hasta hoy',field.past_only || false,value=>{field.past_only=value;},{kind:'checkbox'}));
        props.append(control('Limitar por edad de año natural',Boolean(field.date_range),value=>{if(value)field.date_range={mode:'calendar_birth_age',min:0,max:null};else delete field.date_range;changed();render();},{kind:'checkbox'}));
        if (field.date_range) ['min','max'].forEach(name=>props.append(control(name==='min'?'Edad mínima (año natural)':'Edad máxima; vacío sin límite',field.date_range[name],value=>{field.date_range[name]=value===''?null:Number(value);},{kind:'number',min:0,max:120})));
        else ['min','max'].forEach(name=>props.append(control(name==='min'?'Fecha mínima fija':'Fecha máxima fija',field[name],value=>{if(value==='')delete field[name];else field[name]=value;},{kind:'date'})));
      }
      card.append(props);
      localized('Etiqueta y ayuda',locale=>el('div',{class:'formsAdmin-grid'},control('Etiqueta',copyField(locale,field.id).label,value=>{copyField(locale,field.id).label=value;},{required:true,maxlength:300}),control('Ayuda',copyField(locale,field.id).help,value=>{copyField(locale,field.id).help=value;},{kind:'textarea'}),control('Texto orientativo',copyField(locale,field.id).placeholder,value=>{copyField(locale,field.id).placeholder=value;}))).forEach(item=>card.append(item));
      if (optionTypes.includes(field.type)) {
        const opts = el('fieldset',{},el('legend',{text:'Opciones con identificador estable'}));
        (field.options || []).forEach((option,optIndex)=>{
          const row = el('div',{class:'formsAdmin-option','data-forms-key':`option:${field.id}:${option.id}`},control('ID',option.id,()=>{},{disabled:true}));
          locales.forEach(locale=>row.append(control(`Texto ${locale.toUpperCase()}`,copyField(locale,field.id).options[option.id],value=>{copyField(locale,field.id).options[option.id]=value;},{required:true})));
          row.append(control('Desactivada',option.disabled || false,value=>{option.disabled=value;},{kind:'checkbox'}),orderControls(field.options,optIndex,render),button('Eliminar opción',()=>removeItem(field.options,optIndex,`la opción ${option.id}`,()=>locales.forEach(locale=>{delete copyField(locale,field.id).options[option.id];}),render)));
          opts.append(row);
        });
        const idInput = el('input',{type:'text',placeholder:'por_ejemplo_mensual',disabled:readonly,'aria-label':'Identificador de la nueva opción'});
        opts.append(el('div',{class:'formsAdmin-toolbar'},idInput,button('Añadir opción',()=>{const id=idOf(idInput);if(!id)return;if(field.options.some(o=>o.id===id)){message('Ese identificador ya existe.',true);return;}field.options.push({id});locales.forEach(locale=>{copyField(locale,field.id).options[id]=id;});changed();render();})));
        if(['checkboxes','multiselect'].includes(field.type)) opts.append(control('Máximo de opciones seleccionables; vacío sin límite',field.max_selections,value=>{if(value==='')delete field.max_selections;else field.max_selections=Number(value);},{kind:'number',min:1,max:100}));
        card.append(opts);
      }
      card.append(button('Eliminar campo',()=>removeItem(data.fields,index,`el campo ${field.id}`,()=>locales.forEach(locale=>{delete data.copy[locale].fields[field.id];}),render),readonly || data.fields.length===1));
      section.append(card);
    });
    const input = el('input',{type:'text',placeholder:'por_ejemplo_birth_date',disabled:readonly,'aria-label':'Identificador del nuevo campo'});
    section.append(el('div',{class:'formsAdmin-toolbar'},input,button('Añadir campo de texto',()=>{const id=idOf(input);if(!id)return;if(data.fields.some(f=>f.id===id)){message('Ese identificador ya existe.',true);return;}data.fields.push({id,type:'text',required:false});locales.forEach(locale=>{data.copy[locale].fields[id]={label:id,help:'',placeholder:'',options:{}};});changed();render();})));
    return section;
  }
  function renderBlocks() {
    const section = el('section',{},el('h2',{text:'Bloques informativos'}),el('p',{text:'Solo texto y tablas seguras; no se admite HTML, JavaScript ni código. Puedes usar {year} y los tokens de nacimiento ya definidos sin convertirlos en años fijos.'}));
    data.blocks.forEach((block,index)=>{
      const card = el('details',{class:'formsAdmin-card','data-forms-key':`block:${block.id}`},el('summary',{text:`${index+1}. ${data.copy[locales[0]].blocks[block.id]?.title || block.id} · ${block.type}`}));
      card.append(orderControls(data.blocks,index,render),select('Tipo de contenido',block.type,{text:'Texto',notice:'Aviso',table:'Tabla'},value=>{block.type=value;locales.forEach(locale=>{const copy=data.copy[locale].blocks[block.id];copy.columns=value==='table'?['Concepto','Información']:[];copy.rows=[];});changed();render();}));
      localized('Contenido',locale=>{
        const copy=data.copy[locale].blocks[block.id];
        const panel=el('div',{},control('Título',copy.title,value=>{copy.title=value;},{maxlength:300}),control('Texto',copy.text,value=>{copy.text=value;},{kind:'textarea',rows:5}));
        if(block.type==='table') {
          panel.append(control('Cabeceras: una por línea',copy.columns.join('\n'),value=>{copy.columns=value.split('\n');},{kind:'textarea'}));
          panel.append(control('Filas: una por línea. Separa las celdas con |',copy.rows.map(row=>row.join(' | ')).join('\n'),value=>{copy.rows=value===''?[]:value.split('\n').map(row=>row.split('|').map(cell=>cell.trim()));},{kind:'textarea',rows:6}));
          panel.append(el('p',{text:'Cada fila debe tener el mismo número de celdas que las cabeceras. Mantén la misma cantidad de filas y columnas en todos los idiomas. Las tablas públicas usan su contenedor con desplazamiento horizontal.'}));
        }
        return panel;
      }).forEach(item=>card.append(item));
      card.append(button('Eliminar bloque',()=>removeItem(data.blocks,index,`el bloque ${block.id}`,()=>locales.forEach(locale=>{delete data.copy[locale].blocks[block.id];}),render)));
      section.append(card);
    });
    const input=el('input',{type:'text',placeholder:'por_ejemplo_tarifas',disabled:readonly,'aria-label':'Identificador del nuevo bloque'});
    section.append(el('div',{class:'formsAdmin-toolbar'},input,button('Añadir bloque',()=>{const id=idOf(input);if(!id)return;if(data.blocks.some(b=>b.id===id)){message('Ese identificador ya existe.',true);return;}data.blocks.push({id,type:'notice'});locales.forEach(locale=>{data.copy[locale].blocks[id]={title:id,text:'',columns:[],rows:[]};});changed();render();})));
    return section;
  }
  function newCondition() { return {field:data.fields[0].id,op:'filled'}; }
  function fieldOperators(field) {
    const allowed = field?.type==='number' ? ['filled','eq','in','between'] : field?.type==='date' ? ['filled','eq','in','date_between','birth_year_age'] : field?.type==='checkbox' ? ['filled','eq','in'] : ['checkboxes','multiselect'].includes(field?.type) ? ['filled','contains'] : ['filled','eq','in','contains'];
    return Object.fromEntries(allowed.map(op=>[op,ops[op]]));
  }
  function makeCondition(field,op) {
    const next={field:field.id,op};
    if(['between','birth_year_age','date_between'].includes(op)){next.min=op==='date_between'?'2000-01-01':0;next.max=op==='date_between'?'2100-12-31':12;}
    else if(op==='in')next.values=[];
    else if(op!=='filled')next.value=field.type==='checkbox'?true:field.type==='number'?0:'';
    return next;
  }
  function conditionEditor(condition, replace, depth=0) {
    const branch = Array.isArray(condition.all)?'all':Array.isArray(condition.any)?'any':null;
    const card=el('fieldset',{class:'formsAdmin-condition'},el('legend',{text:branch?'Grupo de condiciones':'Condición'}));
    if(branch) {
      card.append(select('Cumplir',branch,{all:'Todas las condiciones',any:'Alguna de las condiciones'},value=>{condition[value]=condition[branch];delete condition[branch];changed();render();}));
      condition[branch].forEach((child,index)=>card.append(el('div',{},conditionEditor(child,value=>{condition[branch][index]=value;},depth+1),button('Quitar condición',()=>{condition[branch].splice(index,1);changed();render();},readonly || condition[branch].length===1))));
      card.append(button('Añadir condición',()=>{condition[branch].push(newCondition());changed();render();}),button('Añadir grupo',()=>{condition[branch].push({all:[newCondition()]});changed();render();},readonly || depth>=3));
    } else {
      const field=data.fields.find(field=>field.id===condition.field);
      card.append(select('Campo',condition.field,fieldChoices(),value=>{const nextField=data.fields.find(field=>field.id===value);replace(makeCondition(nextField,'filled'));changed();render();}),select('Operador',condition.op,fieldOperators(field),value=>{replace(makeCondition(field,value));changed();render();}));
      if(['between','birth_year_age','date_between'].includes(condition.op)) ['min','max'].forEach(name=>card.append(control(name==='min'?'Desde (incluido)':'Hasta (incluido); vacío sin límite',condition[name],value=>{condition[name]=value===''?null:condition.op==='date_between'?value:Number(value);},{kind:condition.op==='date_between'?'date':'number',min:condition.op==='birth_year_age'?0:undefined})));
      else if(condition.op==='in')card.append(control(`Valores permitidos: uno por línea${field?.type==='checkbox'?' (true / false)':''}`,condition.values.join('\n'),value=>{condition.values=value.split('\n').filter(Boolean).map(item=>field?.type==='number'?Number(item):field?.type==='checkbox'?item==='true':item);},{kind:'textarea'}));
      else if(condition.op!=='filled') {
        if(field?.type==='checkbox')card.append(select('Aceptación',condition.value?'true':'false',{'true':'Marcada','false':'Sin marcar'},value=>{condition.value=value==='true';}));
        else card.append(control('Valor o ID de la opción',condition.value,value=>{condition.value=field?.type==='number'?Number(value):value;},{kind:field?.type==='number'?'number':'text'}));
      }
      if(depth<3)card.append(button('Convertir en grupo',()=>{replace({all:[clone(condition)]});changed();render();}));
    }
    return card;
  }
  function renderRules() {
    const section=el('section',{},el('h2',{text:'Reglas de contenido'}),el('p',{text:'La edad por año natural es el año de referencia menos el año de nacimiento. Si falta un dato condicionante, el modo “Mostrar toda la información” permite consultar el contenido antes de rellenarlo. Las asignaciones derivadas incompatibles se rechazan.'}));
    data.rule_sets.forEach((set,setIndex)=>{
      const group=el('details',{class:'formsAdmin-card',open:true,'data-forms-key':`set:${set.id}`},el('summary',{text:`Conjunto: ${set.id}`}));
      group.append(select('Si falta información o ninguna regla coincide',set.fallback,{show_all:'Mostrar toda la información del conjunto',hide:'Ocultar el contenido del conjunto'},value=>{set.fallback=value;}));
      set.rules.forEach((rule,ruleIndex)=>{
        const card=el('fieldset',{'data-forms-key':`rule:${set.id}:${rule.id}`},el('legend',{text:`Regla: ${rule.id}`}));
        card.append(conditionEditor(rule.when,value=>{rule.when=value;}),select('Mostrar estos campos',rule.show_fields || [],fieldChoices(),value=>{rule.show_fields=value;},readonly,true),select('Mostrar estos bloques',rule.show_blocks || [],blockChoices(),value=>{rule.show_blocks=value;},readonly,true),select('Exigir estos campos cuando se cumpla',rule.required_fields || [],fieldChoices(),value=>{rule.required_fields=value;},readonly,true));
        const effects=el('details',{},el('summary',{text:'Opciones permitidas y asignaciones automáticas'}));
        data.fields.filter(field=>optionTypes.includes(field.type)).forEach(field=>{
          rule.allow_options ||= {};rule.set_values ||= {};
          const options=Object.fromEntries((field.options || []).map(option=>[option.id,`${copyField(simulationLocale,field.id).options[option.id]} (${option.id})`]));
          effects.append(control(`Restringir las opciones de ${field.id}`,Object.hasOwn(rule.allow_options,field.id),value=>{if(value)rule.allow_options[field.id]=field.options.map(o=>o.id);else delete rule.allow_options[field.id];changed();render();},{kind:'checkbox'}));
          if(Object.hasOwn(rule.allow_options,field.id))effects.append(select('Opciones permitidas',rule.allow_options[field.id],options,value=>{rule.allow_options[field.id]=value;},readonly,true));
          if(['select','radio'].includes(field.type))effects.append(select(`Asignar automáticamente ${field.id}`,rule.set_values[field.id] || '',{'':'No asignar',...options},value=>{if(value)rule.set_values[field.id]=value;else delete rule.set_values[field.id];}));
        });
        card.append(effects,button('Eliminar regla',()=>removeItem(set.rules,ruleIndex,`la regla ${rule.id}`,null,render),readonly || set.rules.length===1));
        group.append(card);
      });
      const ruleID=el('input',{type:'text',disabled:readonly,placeholder:'por_ejemplo_juvenil','aria-label':'Identificador de la regla'});
      group.append(el('div',{class:'formsAdmin-toolbar'},ruleID,button('Añadir regla',()=>{const id=idOf(ruleID);if(!id)return;if(set.rules.some(rule=>rule.id===id)){message('Ese identificador ya existe.',true);return;}set.rules.push({id,when:newCondition(),show_fields:[],show_blocks:[],required_fields:[],allow_options:{},set_values:{}});changed();render();})),button('Eliminar conjunto',()=>removeItem(data.rule_sets,setIndex,`el conjunto ${set.id}`,null,render)));
      section.append(group);
    });
    const id=el('input',{type:'text',disabled:readonly,placeholder:'por_ejemplo_categorias','aria-label':'Identificador del conjunto de reglas'});
    section.append(el('div',{class:'formsAdmin-toolbar'},id,button('Añadir conjunto de reglas',()=>{const value=idOf(id);if(!value)return;if(data.rule_sets.some(set=>set.id===value)){message('Ese identificador ya existe.',true);return;}data.rule_sets.push({id:value,fallback:'show_all',rules:[{id:'first_rule',when:newCondition(),show_fields:[],show_blocks:[],required_fields:[],allow_options:{},set_values:{}}]});changed();render();})));
    return section;
  }
  async function request(operation, values) {
    let response;
    try {
      response=await fetch(`${base}/${operation}`,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8','Accept':'application/json','X-LiquidStack-Forms':'async'},body:new URLSearchParams({csrf:hidden('csrf').value,...values})});
    } catch {
      throw new Error('No se ha podido confirmar la operación. Tus cambios siguen en pantalla. Comprueba la conexión y recarga la versión guardada antes de reintentar.');
    }
    let result;
    try { result=await response.json(); } catch { throw new Error('No se recibió una respuesta válida. Tus cambios siguen en pantalla.'); }
    if(!response.ok || !result.ok) {
      const fields=result.field_errors && Object.keys(result.field_errors).length ? ` Campos: ${Object.keys(result.field_errors).join(', ')}.` : '';
      throw new Error((result.message || 'No se ha podido completar la operación.')+fields);
    }
    return result;
  }
  function setBusy(value) { busy=value;form.querySelectorAll('[data-forms-save],[data-forms-publish]').forEach(node=>{node.disabled=value || (node.hasAttribute('data-forms-publish') && Number(hidden('lock_version').value)===0);}); }
  async function save(publish=false) {
    if (readonly || busy || !data) return;
    if(!idPattern.test(data.key)){message('Indica un identificador válido para el formulario.',true);return;}
    if(publish && localChanges){message('Guarda primero el borrador. Publicar utiliza únicamente la versión guardada.',true);return;}
    if(!dialog && !publish && !confirm('Guardar este borrador no cambia la web hasta su publicación. ¿Continuar?'))return;
    if(publish && !confirm('¿Publicar el borrador guardado para todos los visitantes?'))return;
    setBusy(true);message(publish?'Publicando…':'Guardando borrador…');
    try {
      const result=await request(publish?'publish':'save',{key:data.key,lock_version:hidden('lock_version').value,...(!publish?{definition:JSON.stringify(data)}:{})});
      data=result.definition;hidden('key').value=result.key;hidden('lock_version').value=result.lock_version;hidden('definition').value=JSON.stringify(data);localChanges=false;
      if (dialog) {
        window.location.assign(base);
        return;
      }
      history.replaceState(null,'',result.edit_url);
      const heading=form.closest('.formsAdmin')?.querySelector('header h1');if(heading)heading.textContent=`Formulario ${result.key}`;
      const revisions=editor.querySelector('[data-forms-history] ol');
      if(revisions) {
        const published = result.history || [];
        revisions.closest('[data-forms-history]').hidden = published.length === 0;
        revisions.replaceChildren(...published.map(revision=>el('li',{},
          el('span',{text:'Versión '+revision.revision+' · '+revision.published_at}),
          el('a',{class:'webadminAction webadminAction--compact',href:base+'/export?'+new URLSearchParams({key:result.key,revision:revision.revision}),
            'aria-label':'Descargar versión '+revision.revision,text:'Descargar'}))));
      }
      const state=form.querySelector('[data-forms-save-state]');if(state)state.textContent=result.dirty?'Borrador pendiente de publicación':`Versión ${result.revision} publicada`;
      message(result.message);render();
    }catch(error){message(error.message,true);}finally{setBusy(false);}
  }
  function previewInput(field) {
    const label=data.copy[simulationLocale].fields[field.id]?.label || field.id;
    const update=value=>{previewValues[field.id]=value;};
    if(optionTypes.includes(field.type)) {
      const choices={'':'Sin seleccionar',...Object.fromEntries((field.options || []).map(option=>[option.id,copyField(simulationLocale,field.id).options[option.id]]))};
      const multiple=['checkboxes','multiselect'].includes(field.type);
      return select(label,multiple?(previewValues[field.id] || []):(previewValues[field.id] || ''),choices,update,false,multiple);
    }
    const ui=control(label,field.type==='checkbox'?previewValues[field.id]==='1':previewValues[field.id],value=>update(field.type==='checkbox'?(value?'1':''):value),{kind:field.type==='checkbox'?'checkbox':field.type==='textarea'?'textarea':field.type,disabled:false});
    // Simulator edits do not alter the definition or its dirty state.
    return ui;
  }
  function formatPreviewCopy(value, facts) {
    return String(value ?? '').replace(/\{(year|birth_year_min|birth_year_max)(?::([a-z][a-z0-9_]{0,63}))?\}/g,(token,kind,fieldId)=>{
      if(kind==='year')return Number.isInteger(facts?.year)?String(facts.year):token;
      const ranges=facts?.date_ranges || {};
      const entries=Object.values(ranges);
      const range=fieldId?ranges[fieldId]:(entries.length===1?entries[0]:null);
      const date=range?.[kind==='birth_year_min'?'min':'max'];
      return typeof date==='string'&&/^\d{4}-\d{2}-\d{2}$/.test(date)?date.slice(0,4):token;
    });
  }
  function buildSimulator() {
    if(!simulator || !data)return;
    const wasDirty=localChanges;
    simulator.replaceChildren();
    const toolbar=el('div',{class:'formsAdmin-grid'},control('Fecha de referencia del cálculo',simulationToday,value=>{simulationToday=value;},{kind:'date',disabled:false}),select('Idioma de la vista',simulationLocale,Object.fromEntries(locales.map(locale=>[locale,locale.toUpperCase()])),value=>{simulationLocale=value;buildSimulator();},false));
    const inputGroup=el('details',{open:true},el('summary',{text:'Datos ficticios para probar'}),el('div',{class:'formsAdmin-grid'},...data.fields.filter(field=>!field.derived).map(previewInput)));
    const output=el('div',{'aria-live':'polite',class:'formsAdmin-simulationResult'});
    const run=button('Probar condiciones',async()=>{
      run.disabled=true;output.replaceChildren(el('p',{text:'Evaluando…'}));
      try {const result=await request('preview',{key:data.key || 'preview_form',definition:JSON.stringify({...data,key:data.key || 'preview_form'}),values:JSON.stringify(previewValues),today:simulationToday,locale:simulationLocale});renderPreview(output,result.definition,result.state);if(Object.keys(result.input_errors || {}).length)output.append(el('p',{text:`Campos pendientes o no válidos en esta simulación: ${Object.keys(result.input_errors).join(', ')}.`}));}
      catch(error){output.replaceChildren(el('p',{class:'formsAdmin-error',text:error.message}));}
      finally{run.disabled=false;}
    },false);
    simulator.append(toolbar,inputGroup,run,output);
    localChanges=wasDirty;
  }
  function renderPreview(output,definition,state) {
    const copy=definition.copy[simulationLocale];
    const text=value=>formatPreviewCopy(value,state.facts);
    output.replaceChildren(el('h3',{text:text(copy.title)}),el('p',{text:text(copy.intro)}));
    output.append(el('p',{text:`Referencia: ${state.facts.today} · año natural ${state.facts.year}. Los nacidos el 1 de enero y el 31 de diciembre del mismo año pertenecen al mismo rango.`}));
    const list=el('ul');
    definition.fields.forEach(field=>{if(state.fields[field.id]!==false)list.append(el('li',{text:`${text(copy.fields[field.id].label)}${state.required.includes(field.id)?' · obligatorio':''}${Object.hasOwn(state.derived,field.id)?` · asignación: ${state.derived[field.id]}`:''}${state.options[field.id]?.length?` · opciones: ${state.options[field.id].join(', ')}`:''}`}));});
    output.append(list);
    definition.blocks.forEach(block=>{
      if(state.blocks[block.id]===false)return;
      const copyBlock=copy.blocks[block.id];const container=el('section',{class:'formsAdmin-previewBlock'},el('h4',{text:text(copyBlock.title)}),el('p',{text:text(copyBlock.text)}));
      if(block.type==='table')container.append(el('div',{class:'formsAdmin-table'},el('table',{},el('thead',{},el('tr',{},...copyBlock.columns.map(column=>el('th',{text:text(column)})))),el('tbody',{},...copyBlock.rows.map(row=>el('tr',{},...row.map(cell=>el('td',{text:text(cell)}))))))));
      output.append(container);
    });
    output.append(el('p',{text:`Reglas: ${Object.entries(state.sets).map(([id,result])=>`${id}: ${result}`).join(' · ') || 'Sin condiciones'}`}));
  }
  // Only editor controls change the draft; simulator controls are deliberately excluded.
  simulator?.addEventListener('input',event=>{event.stopPropagation();});
  form.addEventListener('submit',event=>{event.preventDefault();save();});
  form.querySelector('[data-forms-publish]')?.addEventListener('click',()=>save(true));
  const beforeUnload = event=>{if(localChanges&&!readonly){event.preventDefault();event.returnValue='';}};
  window.addEventListener('beforeunload',beforeUnload);
  if(dialog) {
    editor.addEventListener('webadmin:dialog-before-close',event=>{
      if(busy || (localChanges && !confirm('¿Descartar los cambios sin guardar?')))event.preventDefault();
    });
    dialog.addEventListener('close',()=>window.removeEventListener('beforeunload',beforeUnload),{once:true});
  }
  render();
});
