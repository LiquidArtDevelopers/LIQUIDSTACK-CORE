'use strict';
const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
const original=fs.readFileSync(path.resolve(__dirname,'../../../resources/js/_calendarInlineEditing.js'),'utf8');
const source=original.replace(/^import .*;\r?\n/gm,'').replace('export default function initCalendarInlineEditing','function initCalendarInlineEditing').replace('export function cleanupCalendarInlineEditing','function cleanupCalendarInlineEditing')+'\nglobalThis.qa={init:initCalendarInlineEditing,cleanup:cleanupCalendarInlineEditing};';
const ID='30000000-0000-4000-8000-000000000003',HASH='a'.repeat(64),NEXT='b'.repeat(64),CSRF='synthetic-in-memory-only';
async function fixture({guest=false,stale=false,field='description',malicious=false,count=1,deniedPost=false,delayedFirst=false,editorial=false,mediaAllowed=true,refreshFails=false}={}){
    const requests=[],editors=[],registry={},roots=[];
    let releaseFirst;
    class Element{}
    for(let index=0;index<count;index++){
        const model={provider:'calendar',owner:'admin',event_id:ID,locale:'es',revision:1,hash:HASH,context:'/backoffice/calendar/inline/context',save:'/backoffice/calendar/inline'};
        const root=new Element();root.isConnected=true;root.model=model;
        root.id='calendar-fixture-'+index;root.dataset={};root.getAttribute=()=>JSON.stringify(root.model);root.setAttribute=(_,value)=>{root.model=JSON.parse(value);};root.replaceWith=()=>{root.isConnected=false;root.replaced=true;};
        const leaf=Object.assign(new Element(),{tagName:field==='featured_alt'?'IMG':'DIV',dataset:{calendarCopyField:field},textContent:'Proyección visible',innerHTML:'HTML público transformado',attributes:{},closest:()=>root,setAttribute(name,value){this.attributes[name]=value;}});
        root.leaf=leaf;root.querySelectorAll=()=>[leaf];root.matches=()=>true;roots.push(root);
    }
    const events=[];const document={documentElement:{lang:'es'},querySelectorAll:()=>roots,dispatchEvent(event){events.push(event.type);},importNode:node=>node,createElement:()=>({innerHTML:'',get content(){const html=this.innerHTML;return {querySelector:()=>/<(?:script|style|iframe|img|form)\b/i.test(html)?{}:null,querySelectorAll:()=>[]};}})};
    const context={ok:true,owner:'admin',event_id:ID,locale:'es',editable:true,revision:1,hash:stale?NEXT:HASH,csrf:CSRF,notice:'',copy:{title:'Título canónico',description:'<h2>Programa</h2><table><tr><td>Origen</td></tr></table>',featured_alt:'ALT original'}};
    if(editorial){
        const properties={starts_local:'2030-02-05T17:00',ends_local:null,all_day:false,featured_media_id:null,featured_alt:'ALT original',phone:'',website:'',venue_id:null,organizer_id:null};
        context.copy.featured=JSON.stringify({featured_media_id:properties.featured_media_id,featured_alt:properties.featured_alt});context.copy.schedule=JSON.stringify({starts_local:properties.starts_local,ends_local:null,all_day:false});context.copy.properties=JSON.stringify(properties);context.copy.venue_id='';
        context.properties={timezone:'UTC',recurring:true,media_picker:mediaAllowed?'/backoffice/media/catalog':null,event_url:'/evento/jornada/',directories:{venues:[{value:'',label:'Sin especificar'},{value:'40000000-0000-4000-8000-000000000004',label:'Sede'}],organizers:[{value:'',label:'Sin especificar'}]}};
    }
    const sandbox={document,Element,AbortController,URL,URLSearchParams,setTimeout,clearTimeout,DOMParser:class{parseFromString(){return {documentElement:{lang:'es'},getElementById:()=>({matches:()=>true,dataset:{},attributes:[],querySelectorAll:()=>[]})};}},CustomEvent:class{constructor(type){this.type=type;}},window:{location:{origin:'https://example.test',href:'https://example.test/evento/jornada/'},__APP_CONFIG__:{devMode:false}},
        initInlineEditor:options=>editors.push(options),registerInlineEditProvider:(name,provider)=>{registry[name]=provider;},
        fetch:async(url,options={})=>{
            requests.push({url,options});
            if(options.headers?.Accept==='text/html')return {ok:!refreshFails,status:refreshFails?503:200,redirected:false,url:'https://example.test/evento/jornada/',text:async()=>'<html lang="es"></html>'};
            if(delayedFirst&&requests.length===1)return new Promise(resolve=>{releaseFirst=()=>resolve({ok:false,status:401,redirected:false,json:async()=>({ok:false})});});
            if(options.method==='POST'){
                if(deniedPost)return {ok:false,status:409,redirected:false,json:async()=>({ok:false,message:'La versión ha cambiado.'})};
                const data=options.body;return {ok:true,status:200,redirected:false,json:async()=>({ok:true,owner:'admin',event_id:ID,locale:'es',field:data.get('field'),revision:2,hash:NEXT,value:data.get('value'),rendered_html:malicious?'<script>bad()</script>':'<h3>Programa nuevo</h3><table><tr><td>Seguro</td></tr></table>'})};
            }
            if (guest === 'unavailable') return {ok:true,status:200,redirected:false,json:async()=>({ok:false,editable:false})};
            return {ok:!guest,status:guest?401:200,redirected:false,json:async()=>context};
        }};
    vm.runInNewContext(source,sandbox);sandbox.qa.init(document);
    for(let tick=0;tick<8;tick++)await new Promise(resolve=>setImmediate(resolve));
    return {requests,editors,registry,roots,provider:registry.calendar,context,sandbox,events,releaseFirst:()=>releaseFirst()};
}
test('production mode uses the existing native editor and loads raw canonical HTML instead of rendered DOM',async()=>{
    const view=await fixture();assert.equal(view.editors[0].providersOnly,true);assert.equal(view.provider.canEdit(view.roots[0].leaf),true);
    const result=await view.provider.resolve({element:view.roots[0].leaf});assert.equal(result.fields.text,view.context.copy.description);assert.equal(result.fieldMeta.text.richText,false);assert.equal(result.scope,'calendar');
    assert.equal(view.requests.every(request=>request.url.startsWith('https://example.test/backoffice/')),true);
    assert.equal(JSON.stringify(view.roots[0].model).includes(CSRF),false);
});
test('guest access performs only one probe for multiple cards and never enables a fallback editor',async()=>{
    const view=await fixture({guest:true,count:5});assert.equal(view.requests.length,1);assert.equal(view.editors.length,0);assert.equal(view.provider.canEdit(view.roots[0].leaf),false);
    assert.equal(view.requests.some(request=>request.options.method==='POST'),false);
});
test('one optional same-origin probe leaves an anonymous calendar without editing or retries',async()=>{
    const view=await fixture({guest:'unavailable',count:8});
    assert.equal(view.requests.length,1);
    const {options}=view.requests[0];
    assert.equal(options.headers['X-LiquidStack-Calendar-Probe'],'1');
    assert.equal(options.credentials,'same-origin');
    assert.equal(options.cache,'no-store');
    assert.equal(view.editors.length,0);
    for (const root of view.roots) assert.equal(view.provider.canEdit(root.leaf),false);
});
test('copy save posts CAS and native CSRF only to the owner, then applies safe server projection and updates all instances',async()=>{
    const view=await fixture({count:2});const leaf=view.roots[0].leaf;
    await view.provider.resolve({element:leaf});await view.provider.save({element:leaf,values:{text:'<h2>Programa nuevo</h2>'}});
    const request=view.requests.find(request=>request.options.method==='POST');assert.equal(request.options.body.get('expected_revision'),'1');assert.equal(request.options.body.get('expected_hash'),HASH);assert.equal(request.options.body.get('csrf'),CSRF);
    assert.equal(view.requests[0].options.headers['X-LiquidStack-Calendar-Probe'],'1');
    assert.equal(view.requests.slice(1).some(r=>r.options.headers?.['X-LiquidStack-Calendar-Probe']),false);
    assert.equal(request.options.body.has('slug'),false);assert.equal(request.options.body.has('status'),false);
    for(const root of view.roots){assert.equal(root.model.revision,2);assert.equal(root.model.hash,NEXT);assert.match(root.leaf.innerHTML,/<h3>Programa nuevo<\/h3>/);assert.equal(JSON.stringify(root.model).includes(CSRF),false);}
});
test('stale SSR content blocks the modal and POST; conflicts preserve the current DOM',async()=>{
    const stale=await fixture({stale:true});const result=await stale.provider.resolve({element:stale.roots[0].leaf});assert.equal(typeof result.notice,'string');
    await assert.rejects(()=>stale.provider.save({element:stale.roots[0].leaf,values:{text:'No sobrescribir'}}));assert.equal(stale.requests.some(request=>request.options.method==='POST'),false);
    const conflict=await fixture({deniedPost:true});await conflict.provider.resolve({element:conflict.roots[0].leaf});
    await assert.rejects(()=>conflict.provider.save({element:conflict.roots[0].leaf,values:{text:'Conservar borrador'}}),/versión/);assert.equal(conflict.roots[0].leaf.innerHTML,'HTML público transformado');
});
test('ALT editing updates the image attribute and unsafe returned HTML never reaches the live projection',async()=>{
    const image=await fixture({field:'featured_alt'});const value=await image.provider.resolve({element:image.roots[0].leaf});assert.equal(value.fields.alt,'ALT original');assert.equal(value.fields.text,undefined);
    await image.provider.save({element:image.roots[0].leaf,values:{alt:'Equipo del club'}});assert.equal(image.roots[0].leaf.attributes.alt,'Equipo del club');assert.equal(image.roots[0].leaf.textContent,'Proyección visible');
    const bad=await fixture({malicious:true});await bad.provider.resolve({element:bad.roots[0].leaf});await assert.rejects(()=>bad.provider.save({element:bad.roots[0].leaf,values:{text:'<p>Permitido</p>'}}),/no válida/);assert.equal(bad.roots[0].leaf.innerHTML,'HTML público transformado');
});
test('a late response from a previous language lifecycle cannot disable the new authorized editor',async()=>{
    const view=await fixture({delayedFirst:true});view.sandbox.qa.cleanup();view.sandbox.qa.init();
    for(let tick=0;tick<8;tick++)await new Promise(resolve=>setImmediate(resolve));
    assert.equal(view.provider.canEdit(view.roots[0].leaf),true);view.releaseFirst();
    for(let tick=0;tick<8;tick++)await new Promise(resolve=>setImmediate(resolve));
    const result=await view.provider.resolve({element:view.roots[0].leaf});assert.equal(result.fields.text,view.context.copy.description);
});
test('native modal builds an ALT control for a real IMG Element instead of dropping an unsupported text field',async()=>{
    const view=await fixture({field:'featured_alt'});const resolved=await view.provider.resolve({element:view.roots[0].leaf});
    const native=fs.readFileSync(path.resolve(__dirname,'../../../resources/js/_inlineEditor.js'),'utf8');
    const supportStart=native.indexOf('const VOID_ELEMENTS =');const supportEnd=native.indexOf('const COMPOUND_WITH_DESCENDANTS =',supportStart);
    assert(supportStart>0&&supportEnd>supportStart,'Native text and read-only attribute helpers must be available.');
    const support={Element:view.sandbox.Element};vm.runInNewContext(native.slice(supportStart,supportEnd)+'\nglobalThis.supports=elementSupportsText;globalThis.display=readonlyAttributeDisplay;',support);
    assert.equal(support.supports(view.roots[0].leaf),false,'The image must exercise the real native void-element branch.');
    const start=native.indexOf('    const supportsText = elementSupportsText(entry.element);');const end=native.indexOf('    if (Array.isArray(entry.related)',start);
    assert(start>0&&end>start);const controls=[];
    const render=new Function('entry','entryIndex','section','createField','elementSupportsText','readonlyAttributeDisplay',native.slice(start,end));
    render({...resolved,element:view.roots[0].leaf},0,{appendChild:control=>controls.push(control)},definition=>definition,support.supports,support.display);
    assert.equal(controls.length,1);assert.equal(controls[0].name,'alt');assert.equal(controls[0].value,'ALT original');assert.equal(controls[0].controlType,'textarea');assert.equal(controls[0].enableRichText,false);
});
test('image editing exposes the native paginated picker and ALT in one atomic editorial group',async()=>{
    const view=await fixture({field:'featured_alt',editorial:true});const leaf=view.roots[0].leaf;
    const resolved=await view.provider.resolve({element:leaf});assert.equal(resolved.fieldMeta.featured_media_id.controlType,'media');assert.equal(resolved.fieldMeta.featured_media_id.pickerUrl,'/backoffice/media/catalog');assert.equal(resolved.fields.featured_alt,'ALT original');
    await view.provider.save({element:leaf,values:{featured_media_id:'40000000-0000-4000-8000-000000000004',featured_alt:'Nueva fotografía'}});
    const post=view.requests.find(request=>request.options.method==='POST');assert.equal(post.options.body.get('field'),'featured');assert.deepEqual(JSON.parse(post.options.body.get('value')),{featured_media_id:'40000000-0000-4000-8000-000000000004',featured_alt:'Nueva fotografía'});
    assert.equal(view.roots[0].replaced,true);assert(view.events.includes('liquidstack:calendar-updated'));
});
test('the details heading edits missing optional properties without inserting public editor controls',async()=>{
    const view=await fixture({field:'properties',editorial:true});const resolved=await view.provider.resolve({element:view.roots[0].leaf});
    assert.equal(resolved.fields.ends_local,'');assert.equal(resolved.fields.all_day,'0');assert.equal(resolved.fieldMeta.starts_local.controlType,'datetime-local');assert.equal(resolved.fieldMeta.venue_id.controlType,'select');assert.equal(resolved.fieldMeta.venue_id.options[1].label,'Sede');assert.match(resolved.fieldMeta.starts_local.helpText,/serie completa/);
    await view.provider.save({element:view.roots[0].leaf,values:{...resolved.fields,starts_local:'2030-02-06T00:00',ends_local:'2030-02-07T00:00',all_day:'1',website:'https://example.test/new'}});
    const patch=JSON.parse(view.requests.find(request=>request.options.method==='POST').options.body.get('value'));assert.equal(patch.all_day,true);assert.equal(patch.featured_media_id,null);assert.equal(patch.website,'https://example.test/new');assert.equal(patch.ends_local,'2030-02-07T00:00');
});
test('media capability absence preserves the existing reference while allowing ALT and failed refresh reports a committed change',async()=>{
    const view=await fixture({field:'featured_alt',editorial:true,mediaAllowed:false,refreshFails:true});const resolved=await view.provider.resolve({element:view.roots[0].leaf});
    assert.equal(Object.hasOwn(resolved.fields,'featured_media_id'),false);assert.equal(resolved.fields.featured_alt,'ALT original');
    await assert.rejects(()=>view.provider.save({element:view.roots[0].leaf,values:{featured_alt:'ALT nuevo'}}),/cambios están guardados/);
    const posts=view.requests.filter(request=>request.options.method==='POST');assert.equal(posts.length,1);assert.equal(JSON.parse(posts[0].options.body.get('value')).featured_media_id,null);assert.equal(view.roots[0].model.revision,2);
});
