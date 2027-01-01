import {StudioAudio} from './audio.js';
import {watchSession} from './session.js';
import {padArt} from './pads.js';
import {animal,art,h,icon,jacket} from './art.js';
import {lang,t,fx,labels as L,prompts,errorText} from './words.js';

const $=s=>document.querySelector(s), $$=s=>Array.from(document.querySelectorAll(s));
const {mode,school,base}=document.body.dataset, combined=school==='1', student=mode==='student', teacher=mode==='teacher', reader=mode==='public';
const endpoint={student:'/egunkaria/ikasleak/api?podcast=1',teacher:base+'/schoolpress/api?podcast=1',admin:base+'/podcast/api?podcast=1',public:'/podcast/feed'}[mode];
const home=teacher?base+'/schoolpress?lang='+lang:student?'/egunkaria/ikasleak/?resume=podcast&lang='+lang:base;
const content=$('#workspace'), modal=$('#modal'), bar=$('#bar'), status=$('#status');
const clock=n=>[Math.floor(n/60),Math.floor(n%60)].map(v=>String(v).padStart(2,'0')).join(':');
const duration=n=>n>0&&n<1?'&lt; 1 s':clock(n);
const btn=(action,key,label='',css='',attrs='')=>`<button type="button" class="${css}" data-do="${action}" ${attrs}>${key?icon(key):''}${label}</button>`;
const tag=name=>`<span class="tag ${name}">${L[name]}</span>`;
const titleOf=row=>h(row.title||t('Izenbururik gabe','Sin título'));
const playback=(row,take='')=>endpoint+(reader?'?':'&')+'episode='+row.id+(take?'&take='+take:'')+'&v='+(row.version||encodeURIComponent(row.updated));
const episode=id=>state.episodes.find(row=>row.id===id);
const playBar=row=>row.seconds?`<audio controls preload="none" aria-label="${titleOf(row)}" src="${playback(row)}"></audio>`:'';
const myRow=row=>student||row.role!=='student';
const editable=row=>myRow(row)&&['draft','returned','withdrawn'].includes(row.status);
const canReview=row=>!student&&row.role==='student';
const animalName=id=>animal[id]?.[t(0,1)]||'';
let state, album={}, current, view=reader?'public':'studio', waiting=false, dirty=false, pending=null, recording=false, start=0, timer;
let finished=false, musicKey=null, activityTimer, visit=0;
let play=null, level=0, waves=[], frame, modalAction, modalBack, dragged;
const engine=new StudioAudio({onLevel:v=>level=v,onLimit:()=>finishAuto(),onError:e=>finishAuto(e)});
function release(){
    clearInterval(activityTimer);
    recording=false;waiting=false;dirty=false;pending=null;
    quiet();engine.dispose();cancelAnimationFrame(frame);
    state=current=null;
    document.body.replaceChildren();
}
const session=watchSession({mode,home:student?'/egunkaria/':home,onExit:release});
const finishAuto=e=>setTimeout(()=>{if(recording&&!waiting)run(async()=>{await endTake(true);if(e)warn(e);});},10);
function notice(message='',error=false){
    const box=modal.open?$('#dialog-status'):status;
    box.textContent=message;
    box.classList.toggle('error',error);
    clearTimeout(timer);
    if(!error) timer=setTimeout(()=>{box.textContent='';},3600);
}
function warn(e){notice(errorText(e),true);}
async function run(fn){
    if(waiting)return;
    waiting=true;
    document.body.classList.add('waiting');
    try{await fn();}catch(e){warn(e);}
    finally{waiting=false;document.body.classList.remove('waiting');}
}
async function request(payload=null,blob=null,coversPage=1,signal){
    const options={cache:'no-store',credentials:'same-origin',headers:{Accept:'application/json'}};
    if(signal)options.signal=signal;
    if(payload){
        options.method='POST';
        options.headers['X-CSRF']=state.csrf;
        if(!blob){
            options.headers['Content-Type']='application/json';
            options.body=JSON.stringify(payload);
        }
    }
    // A long take remains one editable unit even on hosts with small upload limits.
    const size=blob?.size??0, chunk=1048576;
    const upload=blob?Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join(''):'';
    if(blob&&!size)throw Error('empty');
    let res,result;
    for(let offset=0;offset<Math.max(1,size);offset+=chunk){
        if(blob){
            const form=new FormData();
            form.append('payload',JSON.stringify({...payload,upload,offset,size}));
            form.append('audio',blob.slice(offset,offset+chunk),'take.wav');
            options.body=form;
        }
        res=await fetch(endpoint+(coversPage>1?'&coversPage='+coversPage:''),options);
        result=await res.json().catch(()=>({}));
        if(state&&(res.status===401||result.error==='disabled'||(!reader&&result.csrf&&result.csrf!==state.csrf))){
            session.exit();
            throw Error('expired');
        }
        if(!res.ok)throw Error(res.status===401?'expired':result.error||'server');
        if(offset+chunk<size&&result.next!==offset+chunk)throw Error('server');
    }
    if(!Array.isArray(result.episodes))throw Error('server');
    album=result.album??{};
    state=result;
    session.touch(state.idleSeconds);
    return episode(state.selected);
}
// No renovar sesiones inactivas. Durante una toma larga se comprueba que la
// persona sigue siendo la misma y que el aula sigue abierta antes de guardar.
async function checkCapture(token){
    if(!recording||token!==visit||document.hidden)return;
    try{
        const res=await fetch(endpoint,{cache:'no-store',credentials:'same-origin'});
        const data=await res.json();
        if(!recording||token!==visit)return;
        if(res.status===401||res.status===403||(data.csrf&&data.csrf!==state.csrf))session.exit();
        else if(res.ok)session.touch(data.idleSeconds);
    }catch{
        // Un corte temporal mantiene los datos en esta pestaña hasta reintentar.
    }
}
function picture(id){
    if(id&&(Object.hasOwn(album,id)||id.startsWith('media:')||id.startsWith('school:'))){
        const src=endpoint+(reader?'?':'&')+'cover='+encodeURIComponent(id);
        return `<img alt="" loading="lazy" src="${h(src)}">`;
    }
    return Object.hasOwn(jacket,id)?art(id):padArt('studio');
}
function newDraft(){
    return {id:'',version:0,takes:[],seconds:0,lang:state.languages.includes(lang)?lang:state.languages[0],title:'',cover:'',role:mode,status:'draft'};
}
function header(){
    const schoolSkin=document.body.classList.contains('paper');
    const links=[];
    if(combined){
        const paper=reader?'/egunkaria/':student?home:base+'/schoolpress?lang='+lang;
        const label=t('Egunkarira itzuli','Volver al periódico');
        links.push(`<a class="paper-return" data-do="paper" href="${h(paper)}" aria-label="${label}">
            ${padArt('paper')}<span>${t('Egunkaria','Periódico')}</span></a>`);
    }
    if(!reader){
        const radio=schoolSkin?padArt('studio'):icon('headphones');
        links.push(btn('listen','',radio+t('Katalogoa','Catálogo'),'link catalogue'));
        if(!student){
            links.push(`<a class="panel-return" data-do="panel" href="${h(base)}">${teacher?padArt('panel'):icon('back')}
                ${t('Panelera itzuli','Volver al panel')}</a>`);
        }
    }else if(!combined){
        links.push(`<a href="${h(base)}/podcast">${icon('mic')}${L.login}</a>`);
    }
    const user=student&&state?.animal?`<span class="identity"><span class="portrait ${h(state.animal)}"></span>${h(animalName(state.animal))}</span>`:'';
    bar.innerHTML=`<div class="topline"><div class="brand">${schoolSkin?'<img src="/assets/egunkaria/art/mikroa.svg" alt="">':icon('mic')}<span>${h(document.title)}</span></div>
        <div class="links">${user}${links.join('')}</div></div>`;
}
bar.addEventListener('click',e=>{
    const link=e.target.closest('a[data-do]');
    if(!link||reader||e.ctrlKey||e.metaKey||e.shiftKey||e.altKey||e.button!==0)return;
    e.preventDefault();
    if(recording||pending||waiting)return;
    run(async()=>{
        if(dirty)await persist();
        if(student&&link.dataset.do==='paper'){
            try{sessionStorage.setItem('schoolpress-podcast-return','1');}catch{}
        }
        // El guardado ha terminado. beforeunload sigue protegiendo las tomas pendientes.
        waiting=false;
        location.assign(link.href);
    });
});
function navigation(){
    if(reader)return '';
    const tabs=[['studio','mic',0],['library','folder',state.episodes.filter(myRow).length]];
    if(combined&&!student)tabs.push(['inbox','check',state.episodes.filter(r=>r.status==='review').length]);
    return `<div class="navrow"><nav>${tabs.map(([name,key,n])=>btn(name,key,L[name]+(n?`<b>${n}</b>`:''),'tab',view===name?'aria-current="page"':'')).join('')}</nav>
    ${teacher?`<label class="switch"><input type="checkbox" role="switch" data-do="enable" ${state.enabled?'checked':''}>${t('Ikasleen estudioa','Estudio del alumnado')}<strong>${state.enabled?t('Irekita','Abierto'):t('Itxita','Cerrado')}</strong></label>`:''}</div>`;
}
function pulse(){
    const canvas=$('#meter');
    if(!canvas)return;
    const ctx=canvas.getContext('2d');
    ctx.clearRect(0,0,600,92);
    waves.push(recording?Math.min(1,level*1.6):0);
    if(waves.length>75)waves.shift();
    for(let i=0;i<75;i++){
        const placeholder=recording?2:3+Math.pow(Math.cos(i*.19),2)*(7+11*Math.pow(Math.sin(i*.93),2));
        const half=placeholder+(waves[i+waves.length-75]||0)*42;
        ctx.fillStyle=recording?'#8bf5c0':'#ffffff65';
        ctx.beginPath();ctx.roundRect(i*8+1,46-half,5,half*2,3);ctx.fill();
    }
    if(recording){
        $('#elapsed').textContent=clock(Math.min(state.limit,current.seconds+(performance.now()-start)/1000));
        frame=requestAnimationFrame(pulse);
    }
}
function pads(){
    const group=(keys,music)=>`<div class="pads ${music?'music':student?'child':'adult'}">${keys.map(key=>btn('cue','',padArt(key)+'<span>'+fx[key]+'</span>','pad','data-id="'+key+'"'+(music?' aria-pressed="false"':''))).join('')}</div>`;
    const gain=(key,text)=>`<label class="volume" title="${text}">${icon('sound')}<input type="range" min="0" max="100" aria-label="${text}" value="${Math.round(100*engine.volume[key])}" data-volume="${key}"></label>`;
    return `<aside class="card deck"><div class="line"><h2>${t('Soinuak','Efectos')}</h2>${gain('effects',t('Soinuen bolumena','Volumen de efectos'))}${btn('mute','stop',t('Gelditu','Parar todo'),'link')}</div>
    ${group(Object.keys(fx).slice(0,student?12:15),false)}
    <div class="line music-line"><h3>${t('Musika','Música de fondo')}</h3>${gain('music',t('Musikaren bolumena','Volumen de música'))}</div>${group(['news','warm','mystery'],true)}
    <p class="hint">${icon('headphones')}${t('Erabili entzungailuak. Sakatu berriro musika gelditzeko.','Usa auriculares. Pulsa de nuevo la música para detenerla.')}</p></aside>`;
}
function transport(){
    const full=current.seconds>=state.limit||current.takes.length>=100;
    const rec=recording?btn('pause','pause',t('Pausatu','Pausar'),'action light'):btn('record','rec',current.takes.length?(finished?t('Gehitu zatia','Añadir fragmento'):t('Jarraitu','Continuar')):t('Grabatu','Grabar'),'action light',full?'disabled':'');
    const controls=pending?btn('retry','upload',L.again,'action light')+btn('discard','bin',L.discard,'glass'):
        rec+(recording?btn('finish','stop',t('Amaitu','Terminar'),'glass'):student?'':btn('upload','upload',t('Igo audioa','Subir audio'),'glass',full?'disabled':''));
    return `<div class="display ${recording?'live':''}"><div class="line"><strong><i></i>${pending?t('Gorde gabe','Sin guardar'):recording?t('Grabatzen','Grabando'):full?t('Denbora amaitu da','Límite alcanzado'):current.takes.length?(finished?t('Gordeta','Grabación guardada'):t('Pausatuta','En pausa')):t('Prest?','Listo para grabar')}</strong>
    <div class="clock"><span id="elapsed">${clock(current.seconds)}</span> / ${clock(state.limit)}</div></div>
    <canvas id="meter" width="600" height="92" aria-hidden="true"></canvas>
    <div class="buttons">${controls}</div></div>`;
}
function edit(){
    const row=current;
    const langs=state.languages.length>1?`<select id="lang" aria-label="${t('Hizkuntza','Idioma')}">${state.languages.map(l=>`<option value="${h(l)}" ${l===row.lang?'selected':''}>${l==='eu'?'EU':l==='es'?'ES':h(l)}</option>`).join('')}</select>`:'';
    return `<div class="heading"><h1>${student?t('Gure irratia','Nuestra radio'):t('Grabazio estudioa','Estudio de grabación')}</h1>
        ${row.id?btn('new','plus',L.new,'link'):''}</div>
        ${row.note?`<p class="note"><strong>${t('Irakaslearen oharra','Nota del docente')}</strong> ${h(row.note)}</p>`:''}
        ${row.coverMissing?`<p class="note">${errorText(Error('cover'))}</p>`:''}
        <div class="columns"><section class="card recorder"><div class="meta">
        ${btn('cover','',`<span class="art">${picture(row.cover)}</span><small>${icon('camera')}${t('Azala','Portada')}</small>`,'cover','aria-label="'+L.cover+'"')}
        <div class="fields"><div class="line"><label for="title">${t('Saioaren izenburua','Título del episodio')}</label>${langs}</div>
        <input id="title" maxlength="150" value="${h(row.title)}" placeholder="${t('Idatzi hemen…','Escribe aquí…')}" autocomplete="off"></div></div>
        <div id="transport">${transport()}</div>
        <p class="tip">${t('Pausatzen duzun bakoitzean, zati bat gordeko da.','Cada pausa guarda un fragmento que podrás mover o borrar.')}</p>
        ${student?'':'<input type="file" id="file" accept="audio/*" hidden>'}</section>${pads()}</div>
        <section class="card timeline"><div class="line"><h2>${t('Zatiak','Montaje')} <b>${row.takes.length}</b></h2>
        ${row.seconds?btn('play','play',t('Entzun dena','Escuchar todo'),'link'):''}</div>
        ${row.takes.length?`<ol>${row.takes.map(takeItem).join('')}</ol>`:`<p class="empty">${t('Hemen agertuko dira zure grabazioak.','Aquí aparecerán tus fragmentos en el orden de reproducción.')}</p>`}
        <div class="actions">${!student&&row.id?btn('delete','bin',L.delete,'danger'):''}
        ${btn('save','save',L.save,'secondary')}${btn(student?'submit':'publish','sent',student?L.submit:L.publish,'primary',row.seconds?'':'disabled')}</div></section>`;
}
function takeItem(take,i){
    const label=t((i+1)+'. zatia','Fragmento '+(i+1));
    const control=(name,key,text,disabled=false)=>btn(name,key,'','solo',`aria-label="${text} · ${label}" title="${text}" ${disabled?'disabled':''}`);
    return `<li class="take" data-id="${take.id}"><span class="handle" draggable="true">${icon('drag')}</span>${btn('play','play',label,'link')}
    <time>${duration(take.seconds)}</time><div class="tools">${control('up','up',t('Gora','Subir'),!i)}${control('down','down',t('Behera','Bajar'),i===current.takes.length-1)}${control('remove','bin',L.remove)}</div></li>`;
}
function library(){
    const records=reader?state.episodes:state.episodes.filter(row=>view==='inbox'?canReview(row):myRow(row));
    if(view==='inbox')records.sort((a,b)=>Number(b.status==='review')-Number(a.status==='review'));
    return `<div class="heading"><h1>${L[view]}</h1>${view==='library'?btn('new','plus',L.new,'primary'):''}</div>
    ${records.length?`<div class="episodes">${records.map(row=>`<article class="card episode"><span class="art">${picture(row.cover)}</span><div>
    <p>${reader?'':tag(row.status)} ${!reader&&canReview(row)?h(animalName(row.owner)):''} · ${row.lang.toUpperCase()} · ${duration(row.seconds)}</p>
    <h2>${titleOf(row)}</h2>${reader?playBar(row):btn('open',editable(row)?'edit':'headphones',editable(row)?t('Editatu','Editar'):t('Ireki','Abrir'),'link','data-id="'+row.id+'"')}</div></article>`).join('')}</div>`:
    `<div class="card blank">${padArt('studio')}<p>${reader?t('Oraindik ez dago saiorik argitaratuta.','Todavía no hay episodios publicados.'):view==='inbox'?t('Oraindik ez dago bidalketarik.','Aún no se han recibido episodios.'):t('Oraindik ez duzu saiorik gorde.','Todavía no has guardado ningún episodio.')}</p></div>`}`;
}


function clearMusic(){
    musicKey=null;
    $$('.music .pad').forEach(el=>{clearTimeout(el.activeTimer);el.classList.remove('sounding');el.setAttribute('aria-pressed','false');});
}
function silence(){
    clearMusic();
    engine.stopCues();
    $$('.pad.sounding').forEach(el=>el.classList.remove('sounding'));
}
function quiet(){
    silence();
    if(play){play.pause();play=null;}
    $$('audio').forEach(el=>el.pause());
    $$('[data-do=play].playing').forEach(btn=>{btn.classList.remove('playing');btn.querySelector('svg').outerHTML=icon('play');});
}
function controls(){
    for(const link of $$('#bar a[data-do]')){
        if(recording||pending)link.setAttribute('aria-disabled','true');
        else link.removeAttribute('aria-disabled');
    }
    document.body.classList.toggle("on-air",recording);
    document.body.classList.toggle('locked',recording||!!pending);
    for(const node of $$('#workspace button:not(.display button,.deck button),#bar button,#workspace select,#title,[data-do=enable]')){
        if(recording||pending){
            if(!node.disabled){node.setAttribute('data-temporary','');node.disabled=true;}
        }else if(node.hasAttribute('data-temporary')){
            node.removeAttribute('data-temporary');node.disabled=false;
        }
    }
    cancelAnimationFrame(frame);
    pulse();
}
function render(){
    quiet();
    hide();
    header();
    content.innerHTML=navigation()+(view==='studio'?edit():library());
    content.ariaBusy='false';
    controls();
}
function hide(){
    if(modal.open)modal.close();
    modal.innerHTML='';
    modalAction=null;modalBack=null;
}
function dialog(title,html,footer='',back=null){
    quiet();
    modal.innerHTML=`<div class="line"><h2 id="modal-heading">${title}</h2>${btn('close','close','','solo','aria-label="'+L.close+'"')}</div>
    <div id="dialog-status" role="alert"></div>${html}<div class="actions">${footer}</div>`;
    modalBack=back;
    if(!modal.open)modal.showModal();
    else $('#modal [data-do=close]').focus();
}
function close(){
    const back=modalBack;
    quiet();
    if(back)back();else hide();
}
function covers(page=1){
    const cells=state.covers.filter(id=>Object.hasOwn(album,id)||Object.hasOwn(jacket,id));
    const paging=page>1||state.moreCovers?
        btn('cover-page','back',t('Aurrekoa','Anterior'),'link',`data-id="${page-1}" ${page===1?'disabled':''}`)+
        btn('cover-page','right',t('Hurrengoa','Siguiente'),'link',`data-id="${page+1}" ${state.moreCovers?'':'disabled'}`):'';
    dialog(L.cover,`<div class="covers">${cells.map(id=>{
        const title=Object.hasOwn(album,id)?album[id]:jacket[id][t(0,1)];
        return btn('pick','',`<span class="art">${picture(id)}</span><span>${h(title||id)}</span>`,'choice',`data-id="${h(id)}" aria-pressed="${id===current.cover}"`);
    }).join('')}</div>`,btn('pick','',t('Azalik gabe','Sin portada'),'link','data-id=""')+paging);
}
function inspect(row){
    const studentWork=canReview(row), options=[];
    if(!student){
        options.push(btn('delete','bin',L.delete,'danger'));
        if(row.status==='published')options.push(btn('withdraw','back',L.withdraw,'secondary'));
        if(['review','withdrawn'].includes(row.status)){
            if(studentWork)options.push(btn('return','back',L.return,'secondary'));
            options.push(btn('publish','check',studentWork?L.approve:L.publish,'primary'));
        }
    }
    dialog(titleOf(row),`<div class="details" data-id="${row.id}"><span class="art">${picture(row.cover)}</span>
        <div>${tag(row.status)} ${h(animalName(row.owner))} · ${duration(row.seconds)} ${playBar(row)}</div></div>
        ${row.note?'<p class="note">'+h(row.note)+'</p>':''}${row.coverMissing?'<p class="note">'+errorText(Error('cover'))+'</p>':''}`,options.join(''));
}
function ask(op,row,take){
    if(['publish','submit'].includes(op)&&!row.title.trim()){if(!modal.open)$('#title').focus();throw Error('title');}
    const title=op==='publish'&&canReview(row)?L.approve:L[op];
    dialog(title,`<p>${prompts[op]}</p>${op==='return'?'<textarea id="note" aria-labelledby="modal-heading" maxlength="1000" rows="4"></textarea>':''}`,
        btn('close','',L.cancel,'secondary')+btn('confirm','check',title,['delete','discard','remove'].includes(op)?'destructive':'primary'),view==='studio'?null:()=>inspect(row));
    modalAction=async()=>{
        if(op==='remove'){await saveOrder(current.takes.filter(t=>t.id!==take));return;}
        if(op==='discard'){pending=null;render();return;}
        const note=$('#note')?.value.trim();
        if(op==='return'&&!note){$('#note').focus();throw Error('note');}
        if(view==='studio'&&dirty) row=await persist();
        await request({op,id:row.id,version:row.version,note});
        if(view==='studio')view='library';
        current=null;dirty=false;
        render();
        notice({submit:t('Irakasleari bidalita','Enviado a revisión'),publish:L.published,withdraw:L.withdrawn,
            return:t('Egileari itzulita','Devuelto al autor'),delete:t('Ezabatuta','Episodio eliminado')}[op]);
    };
    $('#note')?.focus();
}
async function persist(blob=null,order=current.takes){
    const {id,version,cover,title,lang}=current;
    const saved=await request({id,version,title,cover,lang,op:blob?'append':'save',takes:blob?undefined:order.map(r=>r.id)},blob);
    current=saved;
    dirty=false;
    pending=null;
    return saved;
}
async function saveOrder(order){
    quiet();
    await persist(null,order);
    render();
    notice(t('Gordeta','Guardado'));
}
async function move(id,to){
    const takes=current.takes.slice(), at=takes.findIndex(item=>item.id===id);
    if(at<0||to<0||to>=takes.length||at===to)return;
    takes.splice(to,0,takes.splice(at,1)[0]);
    await saveOrder(takes);
    $('.take[data-id="'+id+'"] button')?.focus({preventScroll:true});
}
async function begin(){
    const restart=musicKey;
    quiet();notice();
    await request();
    if(current.id&&episode(current.id)?.version!==current.version)throw Error('conflict');
    await engine.start(state.limit-current.seconds);
    finished=false;recording=true;start=performance.now();waves=[];
    const token=++visit;
    activityTimer=setInterval(()=>checkCapture(token),student?15000:60000);
    $('#transport').innerHTML=transport();controls();
    $('[data-do=pause]').focus({preventScroll:true});
    if(restart)act($('.music [data-id="'+restart+'"]')).catch(warn);
}
async function uploadTake(blob,done=false){
    if(!blob){render();throw Error('empty');}
    finished=done;
    pending=blob;
    try{await persist(blob);}
    finally{render();}
    notice(t('Zatia gordeta','Fragmento guardado'));
    if(done){$('.timeline').scrollIntoView({block:'nearest'}); $('[data-do=play]').focus({preventScroll:true});}
}
async function endTake(done){
    clearInterval(activityTimer);
    recording=false;cancelAnimationFrame(frame);
    const blob=await engine.stop();
    silence();
    await uploadTake(blob,done);
}
async function go(where,row){
    quiet();
    if(dirty)await persist();
    if(where==='library'||where==='inbox')await request();
    view=where==='new'?'studio':where;
    finished=!!row;waves=[];
    current=view==='studio'?(row||newDraft()):null;
    render();
    window.scrollTo(0,0);
}
async function act(button){
    const {do:name,id}=button.dataset;
    const take=button.closest('.take')?.dataset.id;
    if((recording||pending)&&!['finish','pause','mute','cue','retry','discard','confirm','close'].includes(name))return;
    if(name==='mute')return silence();
    if(name==='cue'){
        if(!recording&&play)quiet();
        const music=!!button.closest('.music');
        if(music&&musicKey===id){engine.stopMusic();clearMusic();return;}
        const loop=music&&recording;
        const length=await engine.cue(id,loop);
        if(!length)return;
        if(music){clearMusic();musicKey=id;button.setAttribute('aria-pressed','true');}
        clearTimeout(button.activeTimer);
        button.classList.add('sounding');
        if(!loop)button.activeTimer=setTimeout(()=>music?clearMusic():button.classList.remove('sounding'),length*1000);
        return;
    }
    if(name==='close')return close();
    if(name==='confirm')return modalAction?.();
    if(name==='listen'){
        const res=await fetch('/podcast/feed',{cache:'no-store'});
        if(!res.ok)throw Error('server');
        const {episodes}=await res.json();
        dialog(L.public,episodes.length?episodes.map(row=>`<article class="details public"><span class="art">${picture(row.cover)}</span>
            <div><h3>${titleOf(row)}</h3><audio controls preload="none" src="/podcast/feed?episode=${row.id}"></audio></div></article>`).join(''):
            '<p>'+t('Oraindik ez dago saiorik argitaratuta.','Todavía no hay episodios publicados.')+'</p>',
            `<a href="/podcast/?lang=${lang}" target="_blank" rel="noopener">${t('Ireki katalogoa beste fitxa batean','Abrir el catálogo en otra pestaña')} ${icon('right')}</a>`);
        return;
    }
    if(name==='open'){
        const row=episode(id);
        return editable(row)?go('studio',row):inspect(row);
    }
    if(name===view&&view==='studio')return;
    if(['studio','library','inbox','new'].includes(name))return go(name);
    if(name==='cover'||name==='cover-page'){
        const page=name==='cover'?1:Number(id);
        if(mode==='admin'&&!combined)await request(null,null,page);
        return covers(page);
    }
    if(name==='pick'){current.cover=id;current.coverMissing=false;dirty=true;render();return;}
    if(name==='record')return begin();
    if(name==='pause'||name==='finish')return endTake(name==='finish');
    if(name==='retry')return uploadTake(pending,finished);
    if(name==='upload')return $('#file').click();
    if(name==='save')return saveOrder(current.takes);
    if(name==='play'){
        const playing=button.classList.contains('playing');
        quiet();if(playing)return;
        play=new Audio(playback(current,take));
        play.onended=quiet;
        button.classList.add('playing');
        button.querySelector('svg').outerHTML=icon('stop');
        try{await play.play();}catch(e){quiet();throw e;}
        return;
    }
    if(name==='up'||name==='down')return move(take,current.takes.findIndex(r=>r.id===take)+(name==='up'?-1:1));
    if(Object.hasOwn(prompts,name))return ask(name,current||episode($('.details').dataset.id),take);
}
document.addEventListener('click',event=>{
    const button=event.target.closest('button[data-do]');
    if(!button)return;
    if(button.dataset.do==='cue'||button.dataset.do==='mute')act(button).catch(warn);
    else run(()=>act(button));
});
document.addEventListener('input',e=>{
    if(e.target.dataset.volume)engine.setVolume(e.target.dataset.volume,Number(e.target.value)/100);
    if(e.target.matches('#title,#lang')){current[e.target.id]=e.target.value;dirty=true;}
});
document.addEventListener('change',e=>{
    const input=e.target;
    if(input.matches('[data-do=enable]')){
        const enabled=input.checked;
        input.checked=state.enabled;
        if(waiting)return;
        run(async()=>{
            await request({op:'enable',enabled});
            $('.navrow').outerHTML=navigation();
            notice(enabled?t('Estudioa irekita','Estudio abierto al alumnado'):t('Estudioa itxita','Estudio cerrado al alumnado'));
        });
    }
    if(input.id==='file'&&input.files.length&&!student&&!recording&&!pending){
        const file=input.files[0];input.value='';
        run(async()=>{quiet();await uploadTake(await engine.importFile(file,state.limit-current.seconds));});
    }
});
content.addEventListener('dragstart',e=>{
    if(!e.target.matches('.handle')||recording||pending||waiting){e.preventDefault();return;}
    dragged=e.target.closest('.take').dataset.id;
    e.dataTransfer.effectAllowed='move';e.dataTransfer.setData('text/plain',dragged);
});
function clearDrop(){$$('.take.over').forEach(e=>e.classList.remove('over','after'));}
content.addEventListener('dragover',e=>{
    if(!dragged)return;
    const row=e.target.closest('.take');
    clearDrop();
    if(!row||row.dataset.id===dragged)return;
    e.preventDefault();row.classList.add('over');
    row.classList.toggle('after',current.takes.findIndex(t=>t.id===dragged)<$$('.take').indexOf(row));
});
content.addEventListener('drop',e=>{
    const to=e.target.closest('.take'),id=dragged;
    if(!id||!to)return;
    e.preventDefault();clearDrop();dragged=null;run(()=>move(id,$$('.take').indexOf(to)));
});
content.addEventListener('dragend',()=>{dragged=null;clearDrop();});
modal.addEventListener('cancel',e=>{e.preventDefault();if(!waiting)close();});
document.addEventListener('play',e=>{$$('audio').forEach(a=>{if(a!==e.target)a.pause();});},true);
window.addEventListener('beforeunload',event=>{
    if(recording||pending||dirty||waiting){event.preventDefault();event.returnValue=true;}
});
window.addEventListener('pagehide',()=>{clearInterval(activityTimer);quiet();engine.dispose();});
window.addEventListener('pageshow',e=>{if(e.persisted)location.reload();});
async function init(){
    const opening=new AbortController();
    const deadline=setTimeout(()=>opening.abort(),15000);
    try{
        await request(null,null,1,opening.signal);
        if(!reader)current=newDraft();
        render();
    }catch(e){
        header();
        const message=opening.signal.aborted
            ? t('Konexioa motel doa.','La conexión está tardando demasiado.')
            : errorText(e);
        const retry=!['expired','disabled','forbidden'].includes(e.message);
        content.innerHTML=`<section class="card blank">${padArt('studio')}<p role="alert">${h(message)}</p>
          ${retry?`<button type="button" class="primary" data-reopen>${L.again}</button>`:''}</section>`;
        content.querySelector('[data-reopen]')?.addEventListener('click',()=>location.reload());
        content.ariaBusy='false';
    }finally{
        clearTimeout(deadline);
    }
}
init();
