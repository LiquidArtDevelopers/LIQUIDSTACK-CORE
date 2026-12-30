import {t} from './ui.js';
import {Schema, DOMParser as ModelParser, DOMSerializer, Fragment, Slice} from 'prosemirror-model';
import {EditorState, TextSelection, Selection} from 'prosemirror-state';
import {EditorView} from 'prosemirror-view';
import {keymap} from 'prosemirror-keymap';
import {baseKeymap, splitBlock, toggleMark} from 'prosemirror-commands';
import {parsePaste} from './paste.mjs';
import {isPhoto,photoDOM} from './assets.js';

const block=(tag,tags=[tag])=>({
 group:'block',content:'inline*',parseDOM:tags.map(tag=>({tag})),toDOM:()=>[tag,0]
});
const list=tag=>({group:'block',content:'li+',parseDOM:[{tag}],toDOM:()=>[tag,0]});
const tagMark=(tag,rules=[])=>({parseDOM:[{tag},...rules],toDOM:()=>[tag,0]});
const safeLink=href=>typeof href==='string' && /^(https?:\/\/|mailto:|\/(?!\/)|#)/i.test(href.trim())?href.trim():null;
const isList=t=>t==='ul'||t==='ol';
const encoder=new TextEncoder();
const permitted=predicate=>value=>{
 if(!predicate(value))throw Error(t('Atributo del bloque no válido','Blokearen atributua ez da baliozkoa'));
};
const singleLine=value=>typeof value==='string'&&value.trim()!==''&&!/[\p{Cc}\p{Cs}]/u.test(value);
const attribution=limit=>({validate:permitted(v=>v===null||(singleLine(v)&&v===v.trim()&&encoder.encode(v).length<=limit))});
const quoteDOM=({attrs:{author,source,preset}})=>{
 const spec=['blockquote',{class:'richQuote','data-preset':preset,'aria-label':t('Cita','Aipua')},['p',0]];
 if(author!==null||source!==null){
  const credit=['div',{class:'richAttribution',contenteditable:'false'}];
  if(author!==null)credit.push(['span',author]);
  if(source!==null)credit.push(['cite',source]);
  spec.push(credit);
 }
 return spec;
};
const schema=new Schema({
 nodes:{
  doc:{content:'block+'},
  p:block('p'),h2:block('h2',['h2','h1']),h3:block('h3'),h4:block('h4'),h5:block('h5'),h6:block('h6'),
  quote:{group:'block',content:'inline*',attrs:{
   author:attribution(255),source:attribution(500),preset:{validate:permitted(v=>v==='default'||v==='accent')}
  },toDOM:quoteDOM},
  callout:{group:'block',content:'inline*',attrs:{tone:{validate:permitted(v=>v==='neutral'||v==='info')}},
   toDOM:n=>['aside',{class:'richCallout','data-tone':n.attrs.tone,role:'note','aria-label':t('Nota destacada','Ohar nabarmendua')},['p',0]]},
  // The host keeps the original module. Only its opaque identity and a plain label enter the editor.
  preserved:{group:'block',atom:true,draggable:false,selectable:false,attrs:{
   id:{validate:permitted(v=>typeof v==='string'&&/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/.test(v))},
   label:{validate:permitted(v=>singleLine(v)&&[...v].length<=180)}
  },toDOM:n=>['div',{class:'richPreserved',contenteditable:'false',draggable:'false',role:'note',
   title:t('Este bloque conserva su formato original','Bloke honek jatorrizko formatua gordetzen du')},n.attrs.label]},
  ul:list('ul'),ol:list('ol'),li:{content:'inline*',parseDOM:[{tag:'li'}],toDOM:()=>['li',0]},
  photo:{group:'block',atom:true,draggable:false,attrs:{key:{validate:k=>{if(!isPhoto(k))throw Error(t('Imagen desconocida','Irudi ezezaguna'))}}},
   toDOM:n=>photoDOM(n.attrs.key)},
  text:{group:'inline'},br:{inline:true,group:'inline',selectable:false,parseDOM:[{tag:'br'}],toDOM:()=>['br']},
 },
 marks:{
  strong:tagMark('strong',[{tag:'b',getAttrs:n=>n.style.fontWeight==='normal'?false:null},{style:'font-weight',getAttrs:v=>/^(bold(er)?|[6-9]00)$/.test(v)?null:false}]),
  em:tagMark('em',[{tag:'i'},{style:'font-style=italic'}]),
  underline:tagMark('u',[{style:'text-decoration',getAttrs:v=>v.includes('underline')?null:false},{style:'text-decoration-line=underline'}]),
  link:{attrs:{href:{validate:v=>{if(!safeLink(v))throw Error(t('Enlace inválido','Esteka baliogabea'))}}},inclusive:false,
   parseDOM:[{tag:'a[href]',getAttrs:n=>{const href=safeLink(n.getAttribute('href'));return href?{href}:false}}],
   toDOM:m=>['a',{href:safeLink(m.attrs.href),rel:'noreferrer noopener'},0]}
 }
});
export const model=json=>{const doc=schema.nodeFromJSON(json);doc.check();return doc};
const single=(type,value)=>({type,...(value?{content:[{type:'text',text:value}]}:{})});
export function plainDoc(blocks){
 const content=blocks.flatMap(({type,value})=>isList(type)
  ? [{type,content:value.split('\n').map(s=>single('li',s))}]
  : value.split('\n').map(s=>single(type,s)));
 return {type:'doc',content:content.length?content:[{type:'p'}]};
}
export const textOf=json=>{const doc=model(json);return doc.textBetween(0,doc.content.size,' ',n=>n.type.name==='preserved'?n.attrs.label:'')};
export const paint=(el,json)=>el.append(DOMSerializer.fromSchema(schema).serializeFragment(model(json).content));
export function readClipboard(data,forcePlain=false){
 const html=!forcePlain&&data.getData('text/html');
 if(html){
  // Parse off-document. Only the schema above can produce new DOM.
  const tpl=document.createElement('template');tpl.innerHTML=html;
  const root=tpl.content;
  root.querySelectorAll('script,style,svg,iframe,object,img,link,meta,noscript,template,button,video,audio,form,canvas,head').forEach(n=>n.remove());
  for(const p of root.querySelectorAll('p,div[role=heading]')){
   const level=p.getAttribute('aria-level')||p.className.match(/MsoHeading([1-6])/i)?.[1];
   if(!/^[1-6]$/.test(level))continue;
   const h=document.createElement('h'+Math.max(2,Number(level)));h.append(...p.childNodes);p.replaceWith(h);
  }
  for(const li of root.querySelectorAll('li > p:only-child'))li.replaceWith(...li.childNodes);
  const parsed=ModelParser.fromSchema(schema).parse(root);
  if(parsed.textContent.trim())return parsed;
 }
 const text=data.getData('text/plain');
 if(!text)return null;
 return model(plainDoc(parsePaste(text)));
}
function paste(view,e){
 if(!e.clipboardData)return false;
 e.preventDefault();
 const data=e.clipboardData,raw=data.getData('text/plain');
 if(!data.getData('text/html')&&!/[\r\n]/.test(raw)&&!/^(\s*#|[-*•] |\d+[.)] )/.test(raw)){
  if(raw)view.dispatch(view.state.tr.insertText(raw).setMeta('group',true).scrollIntoView());
  return true;
 }
 const incoming=readClipboard(data);if(!incoming)return true;
 const {state}=view,sel=state.selection;
 const inline=incoming.childCount===1&&incoming.firstChild.type.name==='p'&&sel.$from.sameParent(sel.$to)&&sel.$from.parent.isTextblock;
 let tr=state.tr;
 if(inline)tr.replaceSelection(new Slice(incoming.firstChild.content,0,0));
 else if((state.doc.childCount===1&&state.doc.firstChild.isTextblock&&!state.doc.firstChild.content.size)||(sel.from<=1&&sel.to>=state.doc.content.size-1)){
  tr.replaceWith(0,state.doc.content.size,incoming.content);
  tr.setSelection(Selection.atEnd(tr.doc));
 }else{
  tr.replaceSelection(new Slice(incoming.content,0,0));
 }
 view.dispatch(tr.setMeta('group',true).scrollIntoView());return true;
}
// Flatten semantic lines while retaining their positions, marks and the single outer handle.
function lines(doc){
 const out=[];
 doc.descendants((node,pos,parent)=>{
  if(node.type.name==='photo'||node.type.name==='preserved'){out.push({atom:node});return false}
  if(!node.isTextblock)return true;
  out.push({type:node.type.name==='li'?parent.type.name:node.type.name,start:pos+1,end:pos+1+node.content.size,content:node.content,attrs:node.attrs});
  return false;
 });
 return out;
}
function build(parts){
 const result=[],focus=[];
 let pos=0,prev=null;
 for(const part of parts){
  if(part.atom){result.push(part.atom);pos+=part.atom.nodeSize;prev=null;continue}
  const nested=isList(part.type);
  const n=schema.nodes[nested?'li':part.type].create(part.attrs,part.content);
  let start=pos+1;
  if(nested&&prev===part.type){
   const old=result.pop();result.push(old.copy(old.content.append(Fragment.from(n))));start=pos;pos+=n.nodeSize;
  }else if(nested){
   result.push(schema.nodes[part.type].create(null,[n]));start+=1;pos+=n.nodeSize+2;
  }else{result.push(n);pos+=n.nodeSize}
  if(part.highlight)focus.push({start,end:start+n.content.size});
  prev=part.type;
 }
 return {content:Fragment.from(result),focus};
}
export function format(view,type){
 const {state}=view,{from,to,empty}=state.selection;
 if(type in schema.marks){
  toggleMark(schema.marks[type])(state,tr=>view.dispatch(tr.setMeta('group',true)));
  view.focus();return;
 }
 const parts=[];
 for(const line of lines(state.doc)){
  if(line.atom|| (empty ? (from<line.start||from>line.end) : (from>=line.end||to<=line.start))){
   parts.push(line);continue;
  }
  const a=empty?0:Math.max(0,from-line.start),b=empty?line.content.size:Math.min(line.content.size,to-line.start);
  if(a>0)parts.push({...line,content:line.content.cut(0,a)});
  const chosen=line.content.cut(a,b);
  let last=0;
  // A soft break in pasted text also delimits a selected list item.
  if(isList(type))chosen.forEach((n,offset)=>{
   if(n.type.name==='br'){parts.push({type,content:chosen.cut(last,offset),highlight:true});last=offset+n.nodeSize}
  });
  parts.push({type,content:chosen.cut(last),highlight:true});
  if(b<line.content.size)parts.push({...line,content:line.content.cut(b)});
 }
 const built=build(parts);if(!built.focus.length)return;
 const tr=state.tr.replaceWith(0,state.doc.content.size,built.content);
 const first=built.focus[0],last=built.focus.at(-1);
 const a=empty?Math.min(first.start+state.selection.$from.parentOffset,first.end):first.start;
 tr.setSelection(TextSelection.create(tr.doc,a,empty?a:last.end));
 view.dispatch(tr.setMeta('group',true));view.focus();
}
export function formats(view){
 const {selection:s,doc,storedMarks}=view.state;
 const line=lines(doc).find(l=>!l.atom&&l.start<=s.from&&l.end>=s.from);
 const set=new Set([line?.type]);
 for(const m of Object.values(schema.marks)){
  if(s.empty?m.isInSet(storedMarks||s.$from.marks()):doc.rangeHasMark(s.from,s.to,m))set.add(m.name);
 }
 return set;
}
export function addPhoto(view,key){
 const tr=view.state.tr;
 const pos=view.state.selection.to;
 const photoNode=schema.nodes.photo.create({key});
 tr.insert(pos,photoNode);
 view.dispatch(tr.setMeta('group',true).scrollIntoView());
}
export function takePhoto(view,figure){
 const p=view.posAtDOM(figure,0),pos=view.state.doc.nodeAt(p)?.type.name==='photo'?p:p-1;
 const node=view.state.doc.nodeAt(pos);if(node?.type.name!=='photo')return null;
 const tr=view.state.tr.delete(pos,pos+node.nodeSize);
 return {key:node.attrs.key,value:tr.doc.toJSON()};
}
export function editor(el,json,onChange,onSelect,placeholder=t('Escribe o pega el texto aquí…','Idatzi edo itsatsi testua hemen…'),photoControl){
 const enter=(state,dispatch,view)=>{
  const p=state.selection.$from.parent;
  if(p.type.name==='li'&&!p.content.size){format(view,'p');return true}
  return splitBlock(state,dispatch);
 };
 const shortcuts={
  'Mod-b':toggleMark(schema.marks.strong),'Mod-i':toggleMark(schema.marks.em),'Mod-u':toggleMark(schema.marks.underline),
  Enter:enter,'Shift-Enter':(state,dispatch)=>{dispatch(state.tr.replaceSelectionWith(schema.nodes.br.create()).scrollIntoView());return true}
 };
 const state=EditorState.create({doc:model(json),plugins:[keymap(shortcuts),keymap(baseKeymap)]});
 const view=new EditorView(el,{
  editable:state=>!(state.doc.childCount===1&&state.doc.firstChild.type.name==='preserved'),
  // Keep the control out of the stored article, clipboard and preview.
  nodeViews:photoControl?{photo(node){
   const {dom}=DOMSerializer.renderSpec(document,photoDOM(node.attrs.key));
   const button=photoControl();
   dom.append(button);
   return {dom,stopEvent:event=>button.contains(event.target)};
  }}:{},
  state,attributes:{'aria-label':t('Texto del artículo','Artikuluaren testua'),'role':'textbox','aria-multiline':'true',spellcheck:'false','data-placeholder':placeholder},
  handleDOMEvents:{paste,drop:(v,e)=>{e.preventDefault();return true}},
  dispatchTransaction(tr){
   const next=this.state.apply(tr);
   this.updateState(next);
   if(tr.docChanged)onChange(next.doc.toJSON(),!!tr.getMeta('group'));
   if(tr.selectionSet||tr.docChanged||tr.storedMarksSet)onSelect();
  }
 });
 return view;
}
