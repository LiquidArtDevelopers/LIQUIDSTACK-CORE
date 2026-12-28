'use strict';
const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
// Capture the actual private formatter in an isolated sandbox before the UI
// exits for lack of a document form. No browser/global export is added to ship.
const source=fs.readFileSync(path.resolve(__dirname,'../../../modules/webadmin/published/assets/forms-admin.js'),'utf8');
const sandbox={document:{querySelector:()=>null,addEventListener(){}},Date:class{constructor(){throw new Error('A preview must use server facts, not the client clock.');}}};
vm.runInNewContext(source.replace('  const form = root.querySelector', '  globalThis.qaFormatPreviewCopy = formatPreviewCopy; const form = root.querySelector'),sandbox);
const format=sandbox.qaFormatPreviewCopy;
test('Admin simulator interpolates authoritative year and named birth bounds',()=>{
  const facts={year:2027,date_ranges:{birth_date:{min:'2018-01-01',max:'2027-01-01'}}};
  assert.equal(format('Curso {year}: {birth_year_min:birth_date}–{birth_year_max:birth_date}',facts),'Curso 2027: 2018–2027');
  assert.equal(format('Nacidos entre {birth_year_min} & MENORES',facts),'Nacidos entre 2018 & MENORES');
});
test('Reference-year changes follow new facts without a browser age calculation',()=>{
  assert.equal(format('{birth_year_min:birth_date}',{year:2028,date_ranges:{birth_date:{min:'2019-01-01',max:'2028-01-01'}}}),'2019');
});
test('Named fields stay independent and ambiguous or missing facts are not invented',()=>{
  const facts={date_ranges:{child:{min:'2018-01-01',max:'2027-01-01'},adult:{min:'1950-01-01',max:'2000-12-31'}}};
  assert.equal(format('{birth_year_min:child}/{birth_year_max:adult}',facts),'2018/2000');
  assert.equal(format('{year} {birth_year_min} {birth_year_min:unknown}',facts),'{year} {birth_year_min} {birth_year_min:unknown}');
});

// Exercise the real dialog listener and draft request with synthetic DOM nodes and an in-memory transport.
function modal(actions=['contact']) {
  class Field extends EventTarget {
    constructor(tag) {
      super();
      this.tag=tag; this.dataset={}; this.nodes={}; this.children=[]; this.classList={toggle(){}};
    }
    querySelector(selector){return this.nodes[selector] || null;}
    querySelectorAll(){return [];}
    closest(selector){return this.nodes[selector] || null;}
    append(...children){this.children.push(...children);}
    setAttribute(key,value){this[key]=value;}
    replaceChildren(){this.children=[];}
    contains(){return false;}
  }
  const form=new Field('form'), editor=new Field('section'), dialog=new Field('dialog'), sticky=new Field('div');
  sticky.hidden=true;
  const workspace=new Field('div'), fields=[], sent=[], destinations=[];
  const document=new Field('document');
  document.createElement=tag=>{const node=new Field(tag); fields.push(node); return node;};
  document.createTextNode=text=>({textContent:text});
  editor.nodes={'[data-forms-editor]':form,dialog};
  form.nodes={'.formsAdmin-editor':editor,'[data-forms-workspace]':workspace,'[data-forms-status]':new Field('p'),'.formsAdmin-sticky':sticky};
  form.dataset={base:'/manage/forms',readonly:'0'};
  for(const [name,value] of Object.entries({locales:'["eu","es"]',actions:JSON.stringify(actions),definition:'null',lock_version:'0',key:'',csrf:'fixture'})) {
    form.nodes['input[name="'+name+'"]']={value};
  }
  const window=new EventTarget();
  window.location={assign:value=>destinations.push(value)};
  const fetch=async(url,request)=>{
    sent.push({url,request});
    return {ok:true,json:async()=>({ok:true,key:'consulta',definition:{key:'consulta'},lock_version:1})};
  };
  vm.runInNewContext(source,{window,document,URLSearchParams,fetch,confirm:()=>false});
  const open=()=>document.dispatchEvent(new Event('webadmin:dialog-open'));
  // Forward querySelector as a bubbling event would resolve it at the imported editor.
  document.nodes['[data-forms-editor]']=form;
  open();
  return {form,editor,dialog,window,sticky,workspace,fields,open,sent,destinations};
}

test('Creation modal posts a localized draft once, confirms discard and never publishes', async()=>{
  const {form,editor,dialog,window,sticky,fields,open,sent,destinations}=modal();
  assert.equal(sticky.hidden,false);
  const input=fields.filter(node=>node.tag==='input');
  assert.equal(input.length,3);
  assert.equal(input[0].required,true);
  input[0].value='consulta';
  input[0].dispatchEvent(new Event('input'));
  input[1].value='Kontsulta';
  input[1].dispatchEvent(new Event('input'));
  const profile=fields.find(node=>node.tag==='select');
  profile.value='conditional';
  profile.dispatchEvent(new Event('change'));
  assert.equal(editor.dispatchEvent(new Event('webadmin:dialog-before-close',{cancelable:true})),false);
  assert.equal(window.dispatchEvent(new Event('beforeunload',{cancelable:true})),false);
  open();
  form.dispatchEvent(new Event('submit',{cancelable:true}));
  form.dispatchEvent(new Event('submit',{cancelable:true}));
  await new Promise(resolve=>setImmediate(resolve));
  assert.equal(sent.length,1);
  assert.equal(sent[0].url,'/manage/forms/save');
  const body=sent[0].request.body;
  assert.equal(body.get('csrf'),'fixture');
  assert.equal(body.get('lock_version'),'0');
  const draft=JSON.parse(body.get('definition'));
  assert.equal(draft.key,'consulta');
  assert.equal(draft.copy.eu.title,'Kontsulta');
  assert.equal(draft.action,'contact');
  assert.equal(draft.rule_sets.length,1);
  assert.deepEqual(destinations,['/manage/forms']);
  assert.equal(editor.dispatchEvent(new Event('webadmin:dialog-before-close',{cancelable:true})),true);
  dialog.dispatchEvent(new Event('close'));
});

test('Creation modal explains missing server actions without offering save',()=>{
  const {sticky,workspace,fields,sent}=modal([]);
  assert.equal(sticky.hidden,true);
  assert.match(workspace.children[0].textContent,/acción de envío/);
  assert.equal(fields.some(node=>node.tag==='input'),false);
  assert.equal(sent.length,0);
});
