import {animal,face,h,icon,L,message} from './text.js';

// La llave de la pestaña se crea en go(). El resto de la clase solo recibe el turno público.
export function turnBar(turn){
  const who=turn.actor;
  const name=who==='teacher'?L('Irakaslea','Docente'):who?animal(who):'';
  const sign=who && who!=='teacher'?face(who):icon(who?'pen':'team');
  const label=turn.mine?L('Zure txanda da','Es tu turno'):who?
    L(`${name} maketatzen ari da`,`${name} está maquetando`):L('Nork jarraitu nahi du?','¿Quién quiere seguir?');
  const action=turn.mine?`<button class="secondary" data-release-turn>${icon('team')}${L('Txanda utzi','Ceder turno')}</button>`:
    who?'':`<button class="primary" data-take-turn>${icon('pen')}${L('Txanda hartu','Tomar el turno')}</button>`;
  return `<div class="layout-turn" data-turn="${turn.mine?'mine':who?'busy':'free'}">
    ${sign}<strong role="status">${h(label)}</strong>
    ${who?`<span>${turn.mine?L('Taldeak aldaketak ikusiko ditu.','El equipo verá tus cambios.'):
      L('Aldaketak hemen ikusiko dituzu.','Aquí verás los cambios.')}</span>`:''}
    ${action}<small class="sync-state" role="status"></small></div>`;
}

export function followTurn(ctx,issue,tab,ops) {
  const {main}=ctx;
  let timer,stopped=false,pending=false,polling=false,serial=0;
  let active=Date.now(),renewed=active;
  const touch=()=>{active=Date.now();};
  const command=(mode,keepalive=false)=>ctx.request({action:'layoutTurn',mode,issueId:issue.id,tab},{refreshState:false,keepalive});
  const alive=()=>!stopped && ctx.data.role!=='guest';
  const schedule=()=>{clearTimeout(timer);if(alive())timer=setTimeout(check,2000);};
  const feedback=lost=>{
    const span=main.querySelector('.sync-state');
    const text=lost?L('Konexioa berreskuratzen…','Reconectando…'):'';
    if(span && span.textContent!==text)span.textContent=text;
  };
  async function check() {
    if(!alive() || pending || polling)return;
    polling=true;
    const generation=serial;
    try{
      if(document.hidden)return;
      const mine=ops.turn().mine;
      const now=Date.now();
      // Solo la actividad renueva la reserva. El servidor decide su expiración
      // incluso si la pestaña queda suspendida y aquí se detienen los temporizadores.
      if(mine && active>renewed && now-renewed>=9500) {
        await command('renew');
        if(!alive() || generation!==serial)return;
        renewed=now;
      }
      if(ops.busy())return;
      const stamp=ops.stamp();
      const result=await ctx.request(null,{watch:{watch:issue.id,stamp},refreshState:false});
      if(!alive() || generation!==serial || pending)return;
      if(result.actor!==ctx.data.actor)return ctx.clearDesk();
      feedback(false);
      if(ops.busy() || stamp!==ops.stamp())return;
      if(result.phase!==issue.status){
        await ctx.go('edition',null,{refresh:true});
        return;
      }
      const turn=ops.turn();
      const changed=result.turn.ticket!==turn.ticket;
      if(changed || result.stamp!==stamp){
        ops.update({...result.turn,mine:!changed && turn.mine},result);
      }
    }catch(error){
      if(!alive() || generation!==serial)return;
      if(['forbidden','csrf','expired'].includes(error.message))return ctx.clearDesk();
      feedback(true);
    }finally{polling=false;schedule();}
  }
  async function switchTurn(mode){
    if(pending || !alive())return;
    serial++;pending=true;
    main.inert=true;
    try{
      if(mode==='release')await ops.flush();
      // Si recupera el turno desde la misma pestaña, descartar escrituras y
      // liberaciones tardías de su turno anterior, aunque la versión coincida.
      if(mode==='take'){
        tab=crypto.randomUUID().replaceAll('-','');
        ops.setTab(tab);
      }
      const result=await command(mode);
      if(!alive())return;
      if(result.issue.status!=='draft'){
        // go() debe poder cerrar esta vista si el equipo acaba de enviarla a revisión.
        pending=false;
        return await ctx.go('edition',null,{refresh:true});
      }
      active=renewed=Date.now();
      ops.update(result.turn,{...result,stories:result.stories.filter(s=>s.status==='approved'),
        stamp:result.layoutVersion+'-'+result.approvedStamp},true);
    }catch(error){if(alive())ctx.notify(message(error.message),true);}
    finally{main.inert=false;pending=false;schedule();}
  }
  const click=e=>{
    if(e.target.closest('[data-release-turn]'))switchTurn('release');
    if(e.target.closest('[data-take-turn]'))switchTurn('take');
  };
  const pagehide=()=>{if(alive() && ops.turn().mine && !ops.dirty())command('release',true).catch(()=>{});};
  const wake=()=>{if(!document.hidden){clearTimeout(timer);check();}};
  const events=[[main,'pointerdown',touch],[main,'keydown',touch],[main,'click',click],
    [window,'pagehide',pagehide],[document,'visibilitychange',wake]];
  events.forEach(([el,event,handler])=>el.addEventListener(event,handler));
  schedule();
  return {
    async release(){
      if(pending)throw Error('busy');
      if(!ops.turn().mine)return;
      serial++;
      await command('release');
    },
    destroy(){
      stopped=true;clearTimeout(timer);
      events.forEach(([el,event,handler])=>el.removeEventListener(event,handler));
    }
  };
}
