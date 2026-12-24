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
    const window={FormDataEvent:class {},addEventListener(){},history:{state:{panel:'event'},replaceState(state,title,url){historyCalls.push({state,title,url});location.href=url;}}};
    const sandbox={window,location,URL,AbortController,HTMLFormElement:Form,document:{createElement:()=>({remove(){}}),querySelectorAll:()=>[],addEventListener(){}}};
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
    function control(value) {
        return {value,disabled:false,required:false,type:'datetime-local',listeners:{},closest:()=>null,
            setCustomValidity(message){this.validationMessage=message;},
            addEventListener(name,callback){this.listeners[name]=callback;}};
    }
    const start=control('2030-01-01T14:00'), end=control('2030-01-01T17:00');
    const unknown={disabled:false}, mode=control('known'), all=control('1');
    const fields={starts_local:start,ends_local:end,action,all_day:action?null:all};
    const form={elements:{namedItem:name=>fields[name]||null},querySelector:()=>null,hasAttribute:()=>false,
        listeners:{},addEventListener(name,callback){this.listeners[name]=callback;}};
    mode.querySelector=()=>unknown;mode.closest=selector=>selector==='form'?form:null;
    if(action){action.listeners={};action.addEventListener=function(name,callback){this.listeners[name]=callback;};}
    return {mode,end,unknown,start,all,form};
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

test('all day uses inclusive dates on screen and an exclusive midnight on the wire, with reversible toggles',()=>{
    const c=endingControl();
    c.mode.value='unknown';
    fixture(undefined,[c.mode]);
    c.all.checked=true;c.all.listeners.change();
    assert.equal(c.start.type,'date');assert.equal(c.end.value,'2030-01-01');
    assert.equal(c.mode.value,'known');assert.equal(c.unknown.disabled,true);
    c.all.checked=false;c.all.listeners.change();
    assert.equal(c.mode.value,'unknown');assert.equal(c.start.value,'2030-01-01T14:00');
    assert.equal(c.end.value,'2030-01-01T17:00');
    c.all.checked=true;c.all.listeners.change();
    for(const [first,last,exclusive] of [['2028-02-29','2028-02-29','2028-03-01'],['2026-03-28','2026-03-29','2026-03-30'],['2026-10-25','2026-10-25','2026-10-26'],['2026-12-30','2026-12-31','2027-01-01']]){
        c.start.value=first;c.end.value=last;
        const data=new Map();
        c.form.listeners.formdata({formData:data});
        assert.equal(data.get('starts_local'),first+'T00:00');
        assert.equal(data.get('ends_local'),exclusive+'T00:00');
    }
});
test('existing all day events reopen on their last included date and invalid intervals can be corrected',()=>{
    const c=endingControl();
    c.start.value='2026-05-04T00:00';c.end.value='2026-05-06T00:00';c.all.checked=true;
    fixture(undefined,[c.mode]);assert.equal(c.end.value,'2026-05-05');
    c.end.value='2026-05-03';c.end.listeners.input();assert.match(c.end.validationMessage,/anterior/);
    c.end.value='2026-05-04';c.end.listeners.input();assert.equal(c.end.validationMessage,'');
});
