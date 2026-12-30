import test from 'node:test';
import assert from 'node:assert/strict';
import {EditorState, TextSelection} from 'prosemirror-state';
import {validateComposition} from './document.js';
import {model, textOf, format} from './rich.js';
import {move} from './layout.js';

const text=value=>({type:'text',text:value});
const link={...text('Albistea'),marks:[{type:'strong'},{type:'link',attrs:{href:'/albisteak'}}]};
const quote={type:'quote',attrs:{author:null,source:null,preset:'default'},
 content:[text('Irakurri '),link,{type:'br'},text('berriro.')]};
const callout={type:'callout',attrs:{tone:'neutral'},content:[text('Bihar!')]};
const preserved={type:'preserved',attrs:{id:'00000000-0000-4000-8000-000000000033',label:'Esteka <svg onload=alert(1)>'}};
const rich=(...content)=>({type:'doc',content});
const json=value=>JSON.parse(JSON.stringify(value));
const section=(...docs)=>({title:'Izenburua',toc:true,sections:[{id:'owner',rows:docs.map((value,i)=>({
 id:'row-'+i,widths:[100],items:[{id:'cell-'+i,type:'rich',value}]
}))}]});

test('Deep headings retain their own DOM and document levels after typing and reloading',()=>{
 const names=['h4','h5','h6'];
 const value=rich(...names.map(name=>({type:name,content:[text(name),link]})));
 let state=EditorState.create({doc:model(value)});
 for(let i=names.length-1;i>=0;i--){
  const node=state.doc.child(i);
  assert.equal(node.type.spec.toDOM(node)[0],names[i]);
  assert.deepEqual(node.type.spec.parseDOM,[{tag:names[i]}]);
  let pos=1;
  for(let j=0;j<i;j++)pos+=state.doc.child(j).nodeSize;
  state=state.apply(state.tr.insertText('Kaixo ',pos));
 }
 const saved=validateComposition(section(json(state.doc)));
 const restored=model(saved.sections[0].rows[0].items[0].value);
 assert.deepEqual(json(restored),rich(...names.map(name=>({type:name,content:[text('Kaixo '+name),link]}))));
 for(const type of ['h1','h7'])assert.throws(()=>validateComposition(section(rich({type,content:[link]}))));
});

test('Accent quotes and informational callouts retain their distinct presentation',()=>{
 const accent={...quote,attrs:{...quote.attrs,preset:'accent'}};
 const info={...callout,attrs:{tone:'info'}};
 const value=rich(accent,info);
 const document=model(value);
 assert.deepEqual(validateComposition(section(json(document))),section(value));
 assert.equal(document.firstChild.type.spec.toDOM(document.firstChild)[1]['data-preset'],'accent');
 assert.equal(document.lastChild.type.spec.toDOM(document.lastChild)[1]['data-tone'],'info');
});

test('Quote, callout and credit data survive the validated ProseMirror round trip',()=>{
 const credited={...quote,attrs:{author:'Maite & Ane',source:'<b>Hitza</b>',preset:'default'}};
 const value=rich(quote,callout,credited);
 const doc=model(value);
 assert.deepEqual(json(doc),value);
 assert.deepEqual(validateComposition(section(value)),section(value));
 assert.equal(textOf(value),'Irakurri Albisteaberriro. Bihar! Irakurri Albisteaberriro.');
 const quoteSpec=doc.lastChild.type.spec.toDOM(doc.lastChild);
 assert.equal(quoteSpec[0],'blockquote');
 assert.deepEqual(quoteSpec[2],['p',0]);
 assert.deepEqual(quoteSpec[3].slice(2),[['span','Maite & Ane'],['cite','<b>Hitza</b>']]);
 assert.equal(quoteSpec[3][1].contenteditable,'false');
 assert.equal(doc.child(1).type.spec.toDOM(doc.child(1))[1].role,'note');
});

test('Editing text or formatting another paragraph keeps attribution, tone, marks and the preserved block',()=>{
 const credit={...quote,attrs:{author:'Ane',source:'Iturria',preset:'default'}};
 const doc=model(rich(credit,preserved,callout,{type:'p',content:[text('Atal berria')]}));
 const view={
  state:EditorState.create({doc}),
  dispatch(tr){this.state=this.state.apply(tr)},focus(){}
 };
 view.dispatch(view.state.tr.insertText('Kaixo. ',1));
 view.dispatch(view.state.tr.setSelection(TextSelection.create(view.state.doc,view.state.doc.content.size-2)));
 const before=json(view.state.doc);
 format(view,'h2');
 const value=json(view.state.doc);
 assert.deepEqual(value.content.slice(0,3),before.content.slice(0,3));
 assert.deepEqual(value.content[0].attrs,credit.attrs);
 assert.deepEqual(value.content[0].content[1],link);
 assert.equal(value.content[0].content[0].text,'Kaixo. Irakurri ');
 assert.equal(value.content.at(-1).type,'h2');
 assert.deepEqual(validateComposition(section(value)),section(value));
});

test('Preserved cards are plain, atomic and movable without native dragging or duplicated references',()=>{
 const node=model(rich(preserved)).firstChild;
 assert.equal(node.isAtom,true);
 assert.equal(node.type.spec.draggable,false);
 assert.equal(node.type.spec.selectable,false);
 const spec=node.type.spec.toDOM(node);
 assert.equal(spec[1].contenteditable,'false');
 assert.equal(spec[1].draggable,'false');
 assert.equal(spec[2],preserved.attrs.label);
 assert.equal(textOf(rich(preserved)),preserved.attrs.label);
 const before=section(rich(preserved),rich(callout));
 const after=validateComposition(move(before,'cell-0','cell-1','bottom'));
 assert.deepEqual(after.sections[0].rows[1].items[0],before.sections[0].rows[0].items[0]);
 assert.throws(()=>validateComposition(section(rich(preserved),rich(preserved))));
 assert.throws(()=>validateComposition(section(rich(preserved,preserved))));
});

test('Legacy metadata rejects malformed, unsafe or lossy values, including unknown fields',()=>{
 const cases=[
  {...quote,attrs:{preset:'default'}},
  {...quote,attrs:{...quote.attrs,extra:true}},
  {...quote,attrs:{...quote.attrs,preset:'minimal'}},
  {...quote,attrs:{...quote.attrs,author:'ñ'.repeat(128)}},
  {...quote,attrs:{...quote.attrs,author:42}},
  {...quote,attrs:{...quote.attrs,source:' '}},
  {...quote,attrs:{...quote.attrs,source:'a\nb'}},
  {...quote,attrs:{...quote.attrs,source:'a'.repeat(501)}},
  {...quote,content:[callout]},
  {...callout,attrs:{tone:'warning'}},
  {...callout,attrs:{tone:'neutral',html:'<script>'}},
  {...callout,content:[preserved]},
  {...preserved,content:[]},
  {...preserved,attrs:{...preserved.attrs,html:'<b>Contenido</b>'}},
  {...preserved,attrs:{...preserved.attrs,id:'no-id'}},
  {...preserved,attrs:{...preserved.attrs,label:'a'.repeat(181)}},
  {...preserved,attrs:{...preserved.attrs,label:'a\tb'}},
  {...preserved,attrs:{...preserved.attrs,label:['img',{src:'example'}]}}
 ];
 for(const item of cases)assert.throws(()=>validateComposition(section(rich(item))),JSON.stringify(item));
 const valid=section(rich(
  {...quote,attrs:{author:'a'.repeat(255),source:'ñ'.repeat(250),preset:'default'}},
  {...preserved,attrs:{...preserved.attrs,label:'🙂'.repeat(180)}}
 ));
 assert.deepEqual(validateComposition(valid),valid);
});
