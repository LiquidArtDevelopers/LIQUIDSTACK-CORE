'use strict';
const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
const source=fs.readFileSync(path.resolve(__dirname,'../../../modules/webadmin/published/assets/webadmin-calendar.js'),'utf8');

function fixture(href='https://example.test/admin/calendar/events/edit?id=public-id&saved=1',controls=[]) {
    const listeners={},notices=[{removed:false,remove(){this.removed=true;}}],errors={textContent:'Revisa los campos indicados.',removed:false};
    const historyCalls=[],location={href,origin:'https://example.test'};
    const root={querySelector:()=>null,querySelectorAll:selector=>selector==='[data-calendar-saved-notice]'?notices.filter(notice=>!notice.removed):selector==='select[data-calendar-end-mode]'?controls:[],addEventListener(name,handler,options){listeners[name]={handler,options};}};
    class Form { constructor(method){this.method=method;} }
    const window={addEventListener(){},history:{state:{panel:'event'},replaceState(state,title,url){historyCalls.push({state,title,url});location.href=url;}}};
    const sandbox={window,location,URL,AbortController,HTMLFormElement:Form,document:{querySelectorAll:()=>[],addEventListener(){}}};
    vm.runInNewContext(source.replace('(function () {','(function () { globalThis.qaCalendarInitialize=initialize;'),sandbox);
    sandbox.qaCalendarInitialize(root);
    return {listeners,notices,errors,historyCalls,location,Form,window};
}
test('a new native save retires the old SSR success before async handlers without hiding errors',()=>{
    const view=fixture();assert.equal(view.listeners.submit.options.capture,true);
    view.listeners.submit.handler({target:new view.Form('post')});
    assert.equal(view.notices[0].removed,true);assert.equal(view.errors.removed,false);assert.equal(view.errors.textContent,'Revisa los campos indicados.');
    const current=new URL(view.location.href);assert.equal(current.searchParams.has('saved'),false);assert.equal(current.searchParams.get('id'),'public-id');
    assert.equal(view.historyCalls[0].state.panel,'event');
});
test('GET filtering does not erase an unrelated saved notice and repeated saves stay idempotent',()=>{
    const view=fixture();view.listeners.submit.handler({target:new view.Form('get')});assert.equal(view.notices[0].removed,false);
    view.listeners.submit.handler({target:new view.Form('POST')});view.listeners.submit.handler({target:new view.Form('post')});
    assert.equal(view.historyCalls.length,1);
});
test('history failure does not prevent clearing the stale notice or the next native save',()=>{
    const view=fixture();view.window.history.replaceState=()=>{throw new Error('history unavailable');};
    assert.doesNotThrow(()=>view.listeners.submit.handler({target:new view.Form('post')}));assert.equal(view.notices[0].removed,true);
});
function endingControl(action=null){
    const end={value:'2030-01-01T17:00',disabled:false,required:false};
    const unknown={disabled:false};const mode={value:'known',listeners:{},addEventListener(name,callback){this.listeners[name]=callback;},querySelector:()=>unknown};
    const fields={ends_local:end,action};const form={elements:{namedItem:name=>fields[name]||null}};mode.closest=()=>form;
    if(action){action.listeners={};action.addEventListener=function(name,callback){this.listeners[name]=callback;};}
    return {mode,end,unknown};
}
test('unknown final disables the previous value without erasing it and known final restores the input',()=>{
    const control=endingControl();fixture(undefined,[control.mode]);assert.equal(control.end.required,true);
    control.mode.value='unknown';control.mode.listeners.change();assert.equal(control.end.disabled,true);assert.equal(control.end.required,false);assert.equal(control.end.value,'2030-01-01T17:00');
    control.mode.value='known';control.mode.listeners.change();assert.equal(control.end.disabled,false);assert.equal(control.end.required,true);
});
test('cancel and restore exceptions never require a move end; selecting move enables its explicit end mode',()=>{
    const action={value:'cancel'},control=endingControl(action);fixture(undefined,[control.mode]);
    assert.equal(control.end.disabled,true);assert.equal(control.end.required,false);assert.equal(control.mode.disabled,true);
    action.value='move';action.listeners.change();assert.equal(control.end.disabled,false);assert.equal(control.end.required,true);assert.equal(control.mode.disabled,false);
    action.value='restore';action.listeners.change();assert.equal(control.end.required,false);assert.equal(control.end.disabled,true);
});
