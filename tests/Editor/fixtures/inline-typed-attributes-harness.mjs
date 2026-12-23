import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';

const source=fs.readFileSync(path.join(process.argv[2],'resources/js/_inlineEditor.js'),'utf8');
const between=(from,to)=>source.slice(source.indexOf(from),source.indexOf(to,source.indexOf(from)));
class Element {
  constructor(){this.tagName='IMG';this.attributes=new Map();this.width=0;this.height=0;this.hidden=false;}
  setAttribute(name,value){this.attributes.set(name,String(value));}
  removeAttribute(name){this.attributes.delete(name);}
  getAttribute(name){return this.attributes.get(name)??null;}
}
const sandbox={Element,window:{location:{origin:'https://fixture.test'}},
  getInlineFieldMeta:()=>({}),getInlineAttributeTargets:()=>({}),
  scheduleVideoReload:()=>{throw new Error('Unexpected video reload');},
  buildHomeUrl:()=>'',isExternalHref:()=>false};
vm.runInNewContext(between('const normalizeForDom =','const ensureStyles =')
  +between('const applyValuesToElement =','let inlineMediaAssets =')
  +between('const readonlyAttributeDisplay =','const COMPOUND_WITH_DESCENDANTS =')
  +';globalThis.apply=applyValuesToElement;globalThis.readonly=readonlyAttributeDisplay;',sandbox);
const image=new Element();image.hidden=true;image.setAttribute('hidden','');
sandbox.apply(image,{width:1600,height:900,hidden:false},{});
assert.equal(image.getAttribute('width'),'1600');assert.equal(image.getAttribute('height'),'900');
assert.equal(image.hidden,false);assert.equal(image.getAttribute('hidden'),null);
sandbox.apply(image,{hidden:true},{});assert.equal(image.hidden,true);assert.equal(image.getAttribute('hidden'),'');
sandbox.apply(image,{width:0},{});assert.equal(image.getAttribute('width'),'0');
image.setAttribute('alt','');assert.equal(sandbox.readonly(image,'alt','Hidden catalog ALT',{readOnly:true}),'');
assert.equal(sandbox.readonly(image,'title','Hidden catalog title',{readOnly:true}),'');
const link=new Element();link.tagName='A';link.setAttribute('href','/actualidad/');
sandbox.apply(link,{ariaLabel:'Noticias'},{});assert.equal(link.getAttribute('aria-label'),'Noticias');
assert.equal(link.getAttribute('ariaLabel'),null);
sandbox.apply(link,{ariaLabel:''},{});assert.equal(link.getAttribute('aria-label'),null);
assert.equal(sandbox.readonly(link,'href','placeholder',{readOnly:true}),'/actualidad/');
assert.equal(sandbox.readonly(link,'business_id','source-id',{readOnly:true}),'source-id');
assert.equal(sandbox.readonly(link,'text','Literal {{year}}',{readOnly:true}),'Literal {{year}}');
process.stdout.write(JSON.stringify({dimensions:true,booleanFalse:true,booleanTrue:true,zero:true,readonlyDisplay:true}));
