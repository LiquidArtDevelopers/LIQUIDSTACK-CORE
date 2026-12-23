'use strict';
const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
const original=fs.readFileSync(path.resolve(__dirname,'../../resources/js/_formInlineEditing.js'),'utf8');
const source=original.replace(/^import .*;\r?\n/gm,'').replace('export default function initFormInlineEditing','function initFormInlineEditing')+'\nglobalThis.qaInit=initFormInlineEditing;';
const HASH='a'.repeat(64),NEXT='b'.repeat(64);
async function fixture({owner='code',pendingDraft=false,stale=false,locale='es',count=1}={}){
  const requests=[],registry={},roots=[],events=[],editors=[];
  const copy={title:'Formulario {year}',intro:'',submit:'Enviar',success:'Envío confirmado {year}',fields:{name:{label:'Nombre',help:'',placeholder:'Ejemplo',options:{}},sport:{label:'Deporte',help:'Ayuda',placeholder:'',options:{first:'Primera opción'}}},blocks:{empty_info:{title:'',text:''},open_info:{title:'Información {birth_year_min:birth_date}',text:''}}};
  let definition={key:'test_form',revision:1,copy:{es:structuredClone(copy),eu:structuredClone(copy)}};let hash=HASH;
  class Element{}
  for(let i=0;i<count;i++){
    const root=Object.assign(new Element(),{dataset:{formOwner:owner,formKey:'test_form',formLocale:locale},isConnected:true,model:{owner,locale,definition:structuredClone(definition),definition_hash:HASH,inline:{context:'/backoffice/forms/inline/context',save:owner==='code'?'/_liquidstack/forms/inline':'/backoffice/forms/inline'},facts:{year:2030}}});
    root.matches=()=>true;root.getAttribute=()=>JSON.stringify(root.model);root.setAttribute=(_,value)=>{root.model=JSON.parse(value);};root.querySelector=selector=>({value:selector.includes('nonce')?'synthetic-nonce':'synthetic-csrf'});root.dispatchEvent=event=>events.push(event);roots.push(root);
  }
  const sandbox={Element,URLSearchParams,structuredClone,queueMicrotask,window:{APP_CONFIG:{devMode:owner==='code'},addEventListener(){},removeEventListener(){}},document:{querySelectorAll:()=>roots},CustomEvent:class{constructor(type,options){this.type=type;this.detail=options.detail;}},initInlineEditor:options=>editors.push(options),registerInlineEditProvider:(name,provider)=>{registry[name]=provider;},fetch:async(url,options={})=>{
    requests.push({url,options});
    if(options.method!=='POST')return {ok:true,redirected:false,json:async()=>({editable:true,owner:'admin',pending_draft:pendingDraft,csrf:'synthetic-csrf',revision:definition.revision,hash:stale?NEXT:hash})};
    const payload=typeof options.body==='string'?JSON.parse(options.body):Object.fromEntries(options.body.entries());
    const keys=payload.path.split('.'),leaf=keys.pop();let parent=definition.copy[payload.locale];for(const key of keys)parent=parent[key];parent[leaf]=payload.value;definition.revision++;hash=NEXT;
    return {ok:true,redirected:false,json:async()=>owner==='code'?{ok:true,state:{definition:structuredClone(definition),definition_hash:hash,nonce:'new-synthetic-nonce',csrf:'new-synthetic-csrf'},hash}:{ok:true,revision:definition.revision,hash,value:payload.value}};
  }};
  vm.runInNewContext(source,sandbox);for(const root of roots)sandbox.qaInit(root);
  for(let i=0;i<5;i++)await new Promise(resolve=>setImmediate(resolve));
  return {requests,provider:registry.forms,roots,events,editors,definition,leaf:(key,index=0)=>Object.assign(new Element(),{dataset:{formCopyKey:key},closest:()=>roots[index]})};
}
test('form title makes empty introduction and success copy editable without submitting a contact form',async()=>{
  const view=await fixture();const resolved=await view.provider.resolve({element:view.leaf('title')});
  assert.equal(resolved.fields.text,'Formulario {year}');assert.equal(resolved.fieldMeta.text.richText,false);
  const related=Object.fromEntries(resolved.related.map(entry=>[entry.key,entry]));assert.equal(related.intro.fields.text,'');assert.equal(related.success.fields.text,'Envío confirmado {year}');
  assert.equal(related['blocks.empty_info.title'].fields.text,'');assert.equal(related['blocks.empty_info.text'].fields.text,'');assert.equal(view.requests.length,0);
});
test('block title and body retain optional sibling copy and field labels include all select options and placeholders',async()=>{
  const view=await fixture();const block=await view.provider.resolve({element:view.leaf('blocks.open_info.title')});
  assert.equal(block.fields.text,'Información {birth_year_min:birth_date}');assert.equal(block.related[0].key,'blocks.open_info.text');assert.equal(block.related[0].fields.text,'');
  const field=await view.provider.resolve({element:view.leaf('fields.sport.label')});assert.deepEqual(Array.from(field.related,entry=>entry.key),['fields.sport.help','fields.sport.placeholder','fields.sport.options.first']);
  assert.equal(field.related[2].fields.text,'Primera opción');
});
test('code owner saves related copy to its file endpoint and updates all instances without overwriting visitor state',async()=>{
  const view=await fixture({count:2});const element=view.leaf('title');
  await view.provider.resolve({element});await view.provider.save({element,values:{text:'Gracias {year}'},applyMeta:{formCopyPath:'success'}});
  const post=view.requests.find(request=>request.options.method==='POST');const payload=JSON.parse(post.options.body);
  assert.equal(post.url,'/_liquidstack/forms/inline');assert.equal(payload.path,'success');assert.equal(payload.expected_hash,HASH);assert.equal(payload.nonce,'synthetic-nonce');
  assert.equal(view.roots[0].model.definition.copy.es.success,'Gracias {year}');assert.equal(view.roots[1].model.definition.copy.es.success,'Gracias {year}');
  assert.equal(Object.hasOwn(view.events[0].detail,'state'),true);assert.equal(Object.hasOwn(view.events[1].detail,'state'),false);
  assert.equal(view.roots.every(root=>!JSON.stringify(root.model).includes('synthetic-csrf')),true);
});
test('Admin owner uses its native CAS endpoint and pending draft or stale source blocks all writes',async()=>{
  const view=await fixture({owner:'admin',locale:'eu'});const element=view.leaf('blocks.open_info.title');
  await view.provider.resolve({element});await view.provider.save({element,values:{text:'Edukia'},applyMeta:{formCopyPath:'blocks.open_info.text'}});
  const post=view.requests.find(request=>request.options.method==='POST');assert.equal(post.url,'/backoffice/forms/inline');assert.equal(post.options.body.get('expected_revision'),'1');assert.equal(post.options.body.get('locale'),'eu');assert.equal(post.options.body.has('nonce'),false);
  for(const options of [{pendingDraft:true},{stale:true}]){
    const blocked=await fixture({owner:'admin',...options});const leaf=blocked.leaf('title');const resolved=await blocked.provider.resolve({element:leaf});assert.equal(typeof resolved.notice,'string');await assert.rejects(()=>blocked.provider.save({element:leaf,values:{text:'No sobrescribir'}}));assert.equal(blocked.requests.some(request=>request.options.method==='POST'),false);
  }
});
test('optional copy switches visibility after save and locale change without rebuilding a field control',()=>{
  const runtime=fs.readFileSync(path.resolve(__dirname,'../../resources/js/_moduleForm01.js'),'utf8');
  const start=runtime.indexOf("    for (const node of form.querySelectorAll('[data-form-copy-key]'))");
  const end=runtime.indexOf("    for (const node of form.querySelectorAll('[data-form-placeholder]'))",start);
  assert(start>0&&end>start);
  const optional={dataset:{formCopyKey:'intro'},textContent:'',hidden:true,hasAttribute:()=>true};
  const label={dataset:{formCopyKey:'label'},textContent:'Etiqueta',hidden:false,hasAttribute:()=>false};
  const control={value:'VISITOR VALUE',nonce:'VISITOR NONCE'};let queries=0;
  const render=new Function('form','readCopy','formatFormCopy','state','copy','locale',runtime.slice(start,end));
  const form={querySelectorAll(){queries++;return[optional,label];}};
  render(form,(copy,key)=>copy[key],value=>value,{definition:{revision:2},facts:{}},{intro:'Nueva introducción',label:'Label'},'es');
  assert.equal(optional.hidden,false);assert.equal(optional.textContent,'Nueva introducción');assert.equal(optional.dataset.formRevision,'2');
  render(form,(copy,key)=>copy[key],value=>value,{definition:{revision:2},facts:{}},{intro:'',label:'Etiketa'},'eu');
  assert.equal(optional.hidden,true);assert.equal(label.textContent,'Etiketa');assert.equal(optional.dataset.formLocale,'eu');assert.equal(queries,2);assert.equal(control.value,'VISITOR VALUE');assert.equal(control.nonce,'VISITOR NONCE');
});
