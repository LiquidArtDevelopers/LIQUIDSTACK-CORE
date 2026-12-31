import {node,button} from './storefront.js';
import {account} from './account.js';
import {renderPayment} from './payment.js';

// The strip and dialog share a single deadline. Catalog redraws must not restart it.
export function mountCart({root,config,state,t,schedule,api,refresh,perform,remaining,canReserve,isOnline,warn,go,show}) {
  const lines=state.cart;
  const total=lines.reduce((sum,line)=>sum+Number(line.amount),0);
  const label=t('Tu carrito','Zure saskia');
  const count=lines.length+(lines.length===1?t(' curso',' ikastaro'):t(' cursos',' ikastaro'));
  const clock=node('strong','sc-cart__clock');
  const miniClock=node('strong','sc-cart__clock');
  const openButton=button(t('Ver carrito','Saskia ikusi'),open);
  openButton.setAttribute('aria-haspopup','dialog');
  const strip=node('div','sc-cart-bar',node('strong','',count+' · '+schedule.euros(total)),miniClock,openButton);
  const title=node('h2','',label);
  title.tabIndex=-1;
  const close=button('×',hide,'sc-cart__close');
  close.setAttribute('aria-label',t('Cerrar carrito','Itxi saskia'));
  const items=node('ul','sc-cart__items');
  const controls=node('div','sc-cart__next');
  const add=button(t('Añadir otro curso','Gehitu beste ikastaro bat'),()=>{
    hide();
    if(location.hash==='#mine') go();
    requestAnimationFrame(()=>{
      const target=document.querySelector('[data-panel] [data-reserve]:enabled, [data-panel] [data-view][aria-pressed=true]');
      target?.focus({preventScroll:true});
      document.querySelector('[data-panel]')?.scrollIntoView({block:'start'});
    });
  },'sc-btn sc-btn--outline sc-cart__add');
  add.hidden=lines.length>=state.cartLimit;
  const summary=node('div','sc-cart__summary',
    node('p','sc-cart__hint',t('La reserva termina al llegar a cero.','Kontagailua zerora iristean amaituko da erreserba.')),
    items,node('div','sc-cart__sum',node('span','',t('Total','Guztira')),node('strong','',schedule.euros(total))),add);
  const feedback=node('p','sc-cart__error');
  feedback.setAttribute('role','alert');
  const dialog=node('dialog','sc-cart',
    node('header','sc-cart__top',title,clock,close),feedback,node('div','sc-cart__body',summary,controls));
  dialog.setAttribute('aria-label',label);
  for(const line of lines) {
    const group=schedule.find(state,line.group_id);
    const remove=button(t('Quitar','Kendu'),()=>perform('release',{id:line.id}),'sc-btn sc-btn--remove');
    remove.dataset.removeSeat='';
    if(group) remove.setAttribute('aria-label',remove.textContent+' · '+(config.locale==='eu'&&group.title_alt||group.title)+' · '+group.label);
    items.append(node('li','sc-cart__item',
      node('div','',group?schedule.title(group):t('Curso','Ikastaroa'),
        group?node('p','sc-cart__times',...schedule.slotLabels(group).map(slot=>node('span','',slot))):null),
      node('div','sc-cart__line',node('strong','',schedule.euros(line.amount)),remove)));
  }
  root.replaceChildren(strip,dialog);
  let stopPayment;
  if(state.userId) {
    const payment=node('div','');
    controls.append(node('p','sc-cart__profile',state.profile?.name||t('Perfil de prueba','Probako profila'),
      node('small','',state.member?t('Tarifa de socio','Bazkideen tarifa'):t('Tarifa general','Tarifa orokorra'))),payment);
    stopPayment=renderPayment(payment,{api,locale:config.locale,refresh,hold:{...lines[0],amount:total},
      config:{...config,remaining:remaining(),cartIds:lines.map(line=>line.id)}});
  } else account({el:controls,config,t,state,perform});
  const connection=node('p','sc-cart__connection',t('Esperando conexión para continuar…','Konexioaren zain…'));
  connection.setAttribute('role','status');
  controls.prepend(connection);
  function open() {
    if(!dialog.isConnected||dialog.open||remaining()<=0) return;
    strip.hidden=true;
    miniClock.removeAttribute('role');
    clock.setAttribute('role','timer');
    dialog.showModal();
    title.focus({preventScroll:true});
  }
  function hide() { dialog.close(); }
  dialog.addEventListener('close',()=>{
    if(!dialog.isConnected||dialog.open) return;
    clock.removeAttribute('role');
    miniClock.setAttribute('role','timer');
    strip.hidden=false;
    openButton.focus({preventScroll:true});
  });
  function sync() {
    const blocked=!canReserve()||remaining()<=0;
    for(const action of controls.children) if(action!==connection) action.inert=blocked;
    // Saving a line disables actions too, but does not indicate a lost socket.
    connection.hidden=isOnline();
    for(const btn of items.querySelectorAll('button')) btn.disabled=blocked;
  }
  function tick() {
    const seconds=Math.ceil(remaining());
    const time=Math.floor(seconds/60)+':'+String(seconds%60).padStart(2,'0');
    if(clock.textContent!==time) {
      clock.textContent=miniClock.textContent=time;
      for(const timer of [clock,miniClock]) timer.dataset.urgent=String(seconds<=60);
    }
    if(!seconds) {
      clearInterval(timer);
      stopPayment?.();
      dialog.close();
      root.hidden=true;
      void refresh().catch(warn);
    }
  }
  const timer=setInterval(tick,500);
  sync();
  tick();
  if(show) open();
  else miniClock.setAttribute('role','timer');
  return {open,sync,isOpen:()=>dialog.open,error:message=>{feedback.textContent=message||'';},
    destroy(){clearInterval(timer);stopPayment?.();dialog.close();dialog.remove();}};
}
