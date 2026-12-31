import '../scss/scheduled.scss';
import {connectRealtime} from './scheduled/realtime.js';
import {renderChat,openChat} from './scheduled/chat.js';
import {renderPayment,renderConnect} from './scheduled/payment.js';
import {renderPlanner} from './scheduled/planner.js';
import {renderRoster} from './scheduled/roster.js';
import {button,node} from './scheduled/storefront.js';
import {initCourseCatalog} from './resources/_moduleCourseCatalog01.js';
import {account} from './scheduled/account.js';
import {mountCart} from './scheduled/cart.js';

const main=document.querySelector('[data-scheduled]');
if(main) init(main);

function init(main) {
  const config=JSON.parse(main.dataset.scheduled);
  const {locale,admin}=config;
  const stripeTest=config.stripeTest===true;
  const trialProfile=!admin&&(config.publicPractice||stripeTest);
  const firstChannel=Object.keys(config.channels)[0];
  const t=(es,eu)=>locale==='eu'?eu:es;
  const panel=main.querySelector('[data-panel]');
  const notice=main.querySelector('[data-alert]');
  const live=main.querySelector('[data-live]');
  const nav=main.querySelector('[data-nav]');
  const hold=main.querySelector('[data-hold]');
  const language=document.querySelector('[data-language]');
  const section=()=>location.hash.slice(1);
  let code=!trialProfile&&section().startsWith('verify=')?section().slice(7):'';
  if(code) history.replaceState(null,'',location.pathname+'#mine');
  if(admin && new URLSearchParams(location.search).has('stripe')) history.replaceState(null,'',location.pathname+'#stripe');
  let mode=code?'verify':'login', state, page='', online=false, pending=false, seq=0, syncTime=0;
  let disconnect, cleanup, timer, mounted='', lastHold='', paymentClean;
  let identity=0, locked=false, changingSession=false, channel;
  let suspended, latestRefresh, verifiedDeadline=null;
  const canReserve=()=>online&&!pending&&!locked&&!suspended;
  const usesCart=()=>config.publicPractice&&state?.cartEnabled===true;
  let cart;
  const sessionChanges=['login','verify','logout','practice-login'];
  const share=main.querySelector('[data-practice-share]');
  // A slow payment provider must never block the live roster or closing the test link.
  let testReady=null, statusRevision=0;
  const accessOpen=()=>stripeTest?state?.testOpen===true:state?.practiceOpen===true;
  const canPay=()=>!stripeTest||state?.testPayments===true;
  const testNotice=main.querySelector('[data-test-payments]');
  const reservationOnly=t('La pasarela de prueba aún no está activa. Puedes probar la reserva durante cinco minutos.',
    'Probako ordainketa-pasabidea ez dago aktibo oraindik. Bost minutuz proba dezakezu erreserba.');
  const alias=main.querySelector('[data-practice-name]');
  const memberHome=main.querySelector('[data-member-home]');
  const schedule=initCourseCatalog({root:panel,config,t,perform,go,canReserve});
  const errors={
    practice_closed:t('La simulación de inscripciones está cerrada.','Izen-emateen simulazioa itxita dago.'),
    stripe_test_closed:t('La prueba de Stripe está cerrada.','Stripe-ren proba itxita dago.'),
    RateLimitExceeded:t('Has alcanzado el límite de intentos. Prueba más tarde.','Saiakera muga gainditu duzu. Saiatu geroago.'),
    simulation_email:t('Utiliza un correo ficticio que termine en @example.test.','Erabili @example.test amaiera duen fikziozko helbidea.'),
    invalid:t('Comprueba los datos introducidos.','Egiaztatu sartutako datuak.'),
    csrf:t('Actualiza esta página para continuar.','Eguneratu orria jarraitzeko.'),
    phone:t('Revisa el teléfono.','Egiaztatu telefonoa.'),
    duplicate:t('Ya tienes una inscripción para este grupo.','Talde honetan izena eman duzu.'),
    existing:t('Ya hay una reserva en curso en este navegador.','Erreserba bat duzu nabigatzaile honetan.'),
    cart_changed:t('El carrito ha cambiado. Revisa las plazas antes de continuar.','Saskia aldatu da. Egiaztatu lekuak jarraitu aurretik.'),
    cart_limit:t('Quita un curso o completa la inscripción para poder añadir más.','Kendu ikastaro bat edo amaitu izen-ematea gehiago gehitzeko.'),
    full:t('Se acaba de ocupar la última plaza.','Azken lekua hartu berri dute.'),
    expired:t('El plazo terminó. Vuelve a elegir grupo.','Epea amaitu da. Aukeratu taldea berriro.'),
    limit:t('Has alcanzado el límite temporal de reservas.','Erreserben aldi baterako mugara iritsi zara.'),
    InvalidCredentials:t('Revisa tu correo y contraseña.','Egiaztatu helbidea eta pasahitza.'),
    InvalidPassword:t('Comprueba la longitud y que coincidan las contraseñas.','Egiaztatu pasahitzen luzera eta biak berdinak direla.'),
    InvalidActionToken:t('Usa la dirección donde recibiste el enlace. Si ya caducó, solicita otro.','Erabili esteka jaso duzun helbidea. Iraungi bada, eskatu beste bat.'),
    AdmissionUnavailable:t('El servicio de verificación no responde. Vuelve a intentarlo en unos minutos.','Egiaztapen zerbitzuak ez du erantzuten. Saiatu minutu batzuk barru.'),
    MailDeliveryFailed:t('El mensaje no ha podido salir. Vuelve a intentarlo.','Ezin izan dugu mezua bidali. Saiatu berriro.'),
    offline:t('No se puede confirmar la disponibilidad ahora.','Ezin da erabilgarritasuna baieztatu orain.'),
    admin:'Tu sesión no tiene acceso a esta operación. Vuelve a WebAdmin.'
  };
  function alert(message, tone='notice') {
    notice.hidden=!message;
    notice.dataset.tone=tone;
    notice.textContent=message||'';
    cart?.error(tone==='success'?'':message);
  }
  if(share) {
    const url=share.querySelector('[data-trial-link]').href;
    const feedback=share.querySelector('output');
    share.querySelector('[data-copy-trial]').onclick=async()=>{
      feedback.hidden=false;
      try { await navigator.clipboard.writeText(url); feedback.textContent='Enlace copiado. Ábrelo en otro dispositivo.'; }
      catch { feedback.textContent=url; }
    };
    const activate=share.querySelector('[data-activate-test-payments]');
    if(stripeTest&&activate) activate.onclick=async()=>{
      if(!state?.settings||pending||!accessOpen()||!testReady||canPay()) return;
      feedback.hidden=true;
      await perform('stripe-test-access',{open:true,payments:true});
    };
    share.querySelector('[data-toggle-trial]').onclick=async()=>{
      if(!state?.settings||pending) return;
      const open=accessOpen();
      if(open&&!window.confirm('Se cerrará la prueba en todos los dispositivos. Las reservas temporales caducarán en su plazo habitual. ¿Continuar?')) return;
      feedback.hidden=true;
      await perform(stripeTest?'stripe-test-access':'practice-access',{open:!open});
    };
  }
  function showAccess() {
    if(testNotice) {
      testNotice.hidden=false;
      testNotice.textContent=canPay()?t('Para pagar, utiliza solo tarjetas de prueba de Stripe.','Ordaintzeko, erabili Stripe-ren probako txartelak soilik.'):
        t('Solo se pueden probar las reservas, sin pago.','Erreserbak soilik proba daitezke, ordaindu gabe.');
    }
    if(memberHome) {
      memberHome.hidden=!state.memberHome;
      if(state.memberHome) memberHome.href=state.memberHome;
      else memberHome.removeAttribute('href');
    }
    if(alias) {
      alias.hidden=!state.profile;
      alias.textContent=state.profile?.name||'';
    }
    if(!share) return;
    if(stripeTest&&!state.settings) { share.hidden=true;return; }
    const open=accessOpen();
    if(stripeTest) {
      const ready=testReady===true;
      const status=share.querySelector('[data-test-status]');
      if(testReady===null) status.textContent='Comprobando Stripe… Puedes gestionar las reservas mientras tanto.';
      else if(!ready) status.textContent='Stripe aún no está listo. Puedes probar reservas de cinco minutos sin pago mientras completas la configuración.';
      else if(!open) status.textContent='Stripe está listo. Abre el enlace y después activa los pagos de prueba.';
      else status.textContent=canPay()?'Reservas y pagos de prueba activos. Cada navegador usa un perfil ficticio.':
        'El enlace solo permite reservar. Ya puedes activar los pagos de prueba sin cambiar el enlace.';
      share.querySelector('[data-test-setup]').hidden=ready;
      share.querySelector('[data-activate-test-payments]').hidden=!open||!ready||canPay();
    }
    const label=share.querySelector('[data-access-label]');
    label.textContent=open?'Enlace activo':'Enlace cerrado';
    label.dataset.open=String(open);
    share.querySelector('[data-trial-link]').hidden=!open;
    share.querySelector('[data-copy-trial]').hidden=!open;
    if(!open) share.querySelector('output').hidden=true;
    const toggle=share.querySelector('[data-toggle-trial]');
    toggle.hidden=!state.settings;
    toggle.textContent=open?'Cerrar enlace':'Abrir enlace';
    share.hidden=false;
  }
  function warn(e) {
    if(!locked && e.message!=='stale') alert(errors[e.message]||t('No se ha podido completar la operación. Vuelve a intentarlo.','Ezin izan da eragiketa burutu. Saiatu berriro.'));
  }
  // Keep the draft and payment iframe mounted but inaccessible until the
  // server accepts the same session token. Never persist them in storage.
  function suspendView() {
    if(locked) return;
    if(!suspended) {
      const retry=button(t('Reintentar','Saiatu berriro'),revalidate);
      const title=t('Conexión interrumpida','Konexioa eten da');
      const dialog=node('dialog','sc-reconnect',node('h2','',title),
        node('p','',t('Volveremos a comprobar tu sesión al recuperar la conexión.',
          'Konexioa berreskuratzean saioa egiaztatuko dugu berriro.')),
        state.hold?node('p','',t('El plazo de reserva sigue corriendo.','Erreserbaren epeak aurrera jarraitzen du.')):null,retry);
      dialog.setAttribute('aria-label',title);
      dialog.addEventListener('cancel',e=>e.preventDefault());
      suspended={dialog,retry,focus:document.activeElement};
      document.body.append(dialog);
      main.hidden=true;
      dialog.showModal();
    }
    suspended.retry.disabled=false;
  }
  function resumeView() {
    if(!suspended) return;
    const {dialog,focus}=suspended;
    suspended=null;
    main.hidden=false;
    dialog.close();
    dialog.remove();
    if(focus?.isConnected) focus.focus({preventScroll:true});
  }
  function clearPrivateView() {
    identity++; seq++;
    disconnect?.(); disconnect=null;
    cleanup?.(); cleanup=null;
    cart?.destroy(); cart=null;
    paymentClean?.(); paymentClean=null;
    clearInterval(timer);
    state=null; code=''; mounted=''; lastHold=''; mode='login'; verifiedDeadline=null;
    nav.replaceChildren(); hold.replaceChildren(); hold.hidden=true;
    panel.replaceChildren(); panel.className=''; live.textContent='';
    if(stripeTest) nav.hidden=panel.hidden=false;
    if(share) share.hidden=true;
    if(memberHome) {memberHome.hidden=true;memberHome.removeAttribute('href');}
    if(alias) {alias.textContent='';alias.hidden=true;}
    alert('');
    resumeView();
    if(!admin&&!config.simulation&&!stripeTest) void Promise.resolve().then(()=>navigator.clearAppBadge?.()).catch(()=>{});
  }
  function lock(message) {
    if(locked) return;
    locked=true;
    clearPrivateView();
    channel?.close();
    alert(errors[message]||errors.csrf);
    panel.append(button(t('Actualizar página','Eguneratu orria'),()=>location.reload()));
  }
  // Accounts sessions are shared across languages, but independent of WebAdmin.
  // Only announce that the session changed, never its cookie or request token.
  try {
    if(!admin && window.BroadcastChannel) {
      channel=new BroadcastChannel(stripeTest?'scheduled-stripe-test':config.publicPractice?'scheduled-practice-guest':config.simulation?'scheduled-simulation-account':'scheduled-account');
      channel.onmessage=()=>lock('csrf');
    }
  } catch { /* Restricted browser. Revalidate on focus and every API call. */ }
  async function api(action,data={}) {
    if(locked) throw new Error('stale');
    const requestIdentity=identity;
    const response=await fetch(location.pathname,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',
      signal:['ticket','state','chat.thread','chat.inbox','cancel-enrolment','delete-draft','options.save','options.delete'].includes(action)?AbortSignal.timeout(15000):undefined,
      headers:{'Content-Type':'application/json','Accept':'application/json','X-Scheduled-Csrf':config.csrf},
      body:JSON.stringify({...data,action})});
    if(requestIdentity!==identity) throw new Error('stale');
    if(response.status===404 && trialProfile) {
      lock(stripeTest?'stripe_test_closed':'practice_closed');
      throw new Error('stale');
    }
    if(response.status===401||response.status===403) {
      if(!changingSession || sessionChanges.includes(action)) lock(admin?'admin':'csrf');
      throw new Error('stale');
    }
    const result=await response.json();
    if(requestIdentity!==identity) throw new Error('stale');
    if(!response.ok||result.ok!==true) throw new Error(result.error||'service');
    return result.result;
  }
  async function connectApi(action,data) {
    if(!stripeTest||action!=='connect-status') return api(action,data);
    const revision=++statusRevision;
    let result;
    try {
      result=await api(action,data);
      return result;
    } finally {
      if(revision===statusRevision&&!locked&&state?.settings) {
        testReady=result?.ready===true&&result.mode==='test'&&result.inventory_mode==='test';
        showAccess();
      }
    }
  }
  function updateReservations() {
    cart?.sync();
    for(const btn of panel.querySelectorAll('[data-reserve]')) btn.disabled=!canReserve();
  }
  function setStatus(s) {
    online=s==='online';
    live.dataset.live=s;
    live.textContent=online?t('En directo','Zuzenean'):s==='connecting'?t('Conectando…','Konektatzen…'):t('Sin conexión en directo','Zuzeneko konexiorik gabe');
    updateReservations();
  }
  function listen() {
    disconnect?.();
    disconnect=connectRealtime({getConfig:()=>api('ticket'),onChange:refresh,onStatus:setStatus});
  }
  function go(id=firstChannel) {
    if(section()!==id) location.hash=id;
    else render();
  }
  function refresh() {
    if(locked||changingSession) return Promise.resolve();
    latestRefresh=loadState(++seq,identity);
    return latestRefresh;
  }
  async function loadState(order,session) {
    let next;
    try { next=await api('state'); }
    catch(e) { if(order===seq) throw e; }
    // Focus and WS sync can overlap. Don't signal "online" until the latest
    // snapshot for this session has been applied, even if an older one arrived.
    if(session!==identity) return;
    if(order!==seq) return latestRefresh;
    const previous=state;
    const changedElsewhere=cart&&!pending&&Array.isArray(next.cart)
      && JSON.stringify(previous?.cart?.map(line=>line.id))!==JSON.stringify(next.cart.map(line=>line.id));
    if(suspended) {
      if(previous.userId!==next.userId||previous.authenticated!==next.authenticated) return lock('csrf');
      resumeView();
    }
    state=next;
    if(!previous&&stripeTest&&admin&&state.settings&&section()!=='stripe') {
      void connectApi('connect-status',{}).catch(()=>{ /* The link and roster stay available. */ });
    }
    syncTime=performance.now();
    if(previous?.hold&&!next.hold) {
      const booking=next.bookings.find(b=>b.id===previous.hold.id);
      if(booking?.status==='paid') {
        alert(previous.cart?.length>1?t('Inscripciones de prueba confirmadas.','Probako izen-emateak baieztatuta.'):
          trialProfile?t('Inscripción de prueba confirmada.','Probako izen-ematea baieztatuta.'):t('Inscripción confirmada.','Izen-ematea baieztatuta.'),'success');
        history.replaceState(null,'','#mine');
      } else if(previous.hold.expires_at<=next.now) alert(errors.expired);
      else if(changedElsewhere) alert(t('Tu carrito está vacío.','Saskia hutsik dago.'));
    }
    if(!previous||previous.userId!==next.userId||previous.authenticated!==next.authenticated) listen();
    render();
    if(changedElsewhere&&next.cart.length) alert(errors.cart_changed);
    if(previous?.hold&&!next.hold&&!notice.hidden) notice.scrollIntoView({block:'nearest'});
  }
  async function perform(action,data={}) {
    if(pending||locked||suspended||(action==='hold'&&!canReserve())) return false;
    pending=true; alert('');
    updateReservations();
    changingSession=sessionChanges.includes(action);
    if(changingSession) {identity++; seq++;}
    main.setAttribute('aria-busy','true');
    try {
      const result=await api(action,data);
      if(changingSession) {
        const deadline=(action==='verify'||action==='practice-login')&&state?.hold?Number(state.hold.expires_at):action==='verify'?0:null;
        clearPrivateView();
        channel?.postMessage('changed');
        if(!result?.csrf) {lock('csrf'); return false;}
        delete config.practiceEmail;
        config.csrf=result.csrf;
        main.dataset.scheduled=JSON.stringify(config);
        verifiedDeadline=deadline;
        changingSession=false;
      }
      if(action==='profile') { mode='login'; code=''; mounted=''; }
      if(action==='register') return config.simulation ? result : true;
      if(action==='logout') history.replaceState(null,'','#'+firstChannel);
      if(action==='hold') verifiedDeadline=null;
      await refresh();
      if(action==='practice-login'&&verifiedDeadline!==null) {
        if(state&&!state.hold) alert(errors.expired);
        verifiedDeadline=null;
      }
      // The email may have opened in a different browser. Absence of a hold
      // does not prove expiry unless we saw its server deadline ourselves.
      if(state&&verifiedDeadline!==null&&(action==='verify'||action==='profile')) {
        if(!state.hold) {
          alert(verifiedDeadline>0&&state.now>=verifiedDeadline
            ?t('Contraseña guardada. La reserva ha caducado. Vuelve a elegir grupo para continuar.',
               'Pasahitza gorde da. Erreserba iraungi da. Aukeratu berriro taldea jarraitzeko.')
            :t('Contraseña guardada. No hay una reserva temporal en este navegador. Si querías inscribirte, vuelve a elegir grupo.',
               'Pasahitza gorde da. Ez dago aldi baterako erreserbarik nabigatzaile honetan. Izena emateko, aukeratu berriro taldea.'));
          const link=node('a','sc-btn sc-btn--outline',t('Ver horarios','Ordutegiak ikusi'));
          link.href='#'+firstChannel;
          notice.append(' ',link);
        }
        if(state.userId) verifiedDeadline=null;
      }
      if((action==='hold'||action==='practice-login') && state?.hold) {
        if(cart) {cart.open();return true;}
        const heading=hold.querySelector('h2');
        heading.tabIndex=-1;
        heading.focus({preventScroll:true});
        hold.scrollIntoView({block:'start'});
      } else if(action==='release' && !state?.hold) {
        nav.querySelector('[aria-current]')?.focus();
      }
      return true;
    } catch(e) {
      if(action==='logout'||(!state && sessionChanges.includes(action))) {
        lock('csrf');
        return false;
      }
      warn(e);
      if(['hold','release','move'].includes(action)) await refresh().catch(()=>{});
      return false;
    } finally {changingSession=false;pending=false;updateReservations();main.removeAttribute('aria-busy');}
  }
  function reservation() {
    const h=state.hold;
    if(usesCart()) {
      const key=h?JSON.stringify([state.cart,state.userId,state.member]):'';
      if(key===lastHold) {cart?.sync();return;}
      const show=!cart||cart.isOpen();
      cart?.destroy();cart=null;
      hold.replaceChildren(); hold.hidden=!h; lastHold=key;
      if(h) cart=mountCart({root:hold,config,state,t,schedule,api,refresh,perform,canReserve,isOnline:()=>online,warn,go,show,
        remaining:()=>Math.max(0,Number(h.expires_at)-state.now-(performance.now()-syncTime)/1000)});
      return;
    }
    // The guest hold still carries the public tariff until the server claims
    // it for the new member profile. Never calculate a price in the browser.
    const memberPending=state.authenticated&&state.member&&!state.userId;
    const key=h?[h.id,h.status,h.amount,state.userId,memberPending,canPay()].join('.'):'';
    if(key!==lastHold) {
      clearInterval(timer); paymentClean?.(); paymentClean=null;
      hold.replaceChildren(); hold.hidden=!h; lastHold=key;
      if(!h) return;
      const g=schedule.find(state,h.group_id);
      const clock=node('strong','sc-clock');
      clock.setAttribute('role','timer');
      const info=node('div','sc-held',node('h2','',t('Tu reserva','Zure erreserba')),clock,
        g?schedule.title(g):null,g?node('p','',schedule.slots(g)):null,node('strong','',memberPending
          ?t('Aplicaremos la tarifa de socio al completar tus datos.','Datuak osatutakoan bazkide tarifa aplikatuko dizugu.')
          :schedule.euros(h.amount)));
      const pay=node('div','sc-pay');
      hold.append(info,pay);
      const remaining=()=>Math.max(0,Number(h.expires_at)-state.now-(performance.now()-syncTime)/1000);
      if(h.status==='held') {
        const cancel=button(t('Quitar','Kendu'),()=>perform('release',{id:h.id}),'sc-btn sc-btn--remove');
        info.append(cancel);
        function tick() {
          const left=Math.ceil(remaining());
          clock.textContent=Math.floor(left/60)+':'+String(left%60).padStart(2,'0');
          if(left<=0) {
            clearInterval(timer);
            paymentClean?.(); paymentClean=null; pay.replaceChildren();
            cancel.disabled=true;
            void refresh().catch(warn);
          }
        }
        timer=setInterval(tick,250);
        tick();
      }
      if(!canPay()) {
        const note=node('p','sc-reservation-only',reservationOnly);
        note.setAttribute('role','status');
        pay.append(note);
      } else if(state.userId) paymentClean=renderPayment(pay,{api,locale,refresh,hold:h,config:{...config,remaining:remaining()}});
    }
  }
  function render() {
    if(!state||suspended) return;
    showAccess();
    // Keep an unfinished sign-in or verification form intact. Its only tab is
    // the current step until the user signs in or releases the seat.
    const signingIn=!admin && !state.userId && ((!usesCart()&&state.hold&&canPay())||code);
    // Keep the profile choice and Payment Element in the same step, beside the seat timer.
    const inlineProfile=stripeTest&&signingIn&&!!state.hold;
    if(stripeTest) nav.hidden=panel.hidden=inlineProfile;
    const tabs=admin?{plan:'Planificación',roster:'Inscripciones',chat:'Mensajes',...(state.settings&&!config.simulation?{stripe:'Stripe'}:{})}:
      signingIn?{mine:state.authenticated?t('Datos de contacto','Harremanetarako datuak'):t('Acceder','Sartu')}:
      {...config.channels,mine:state.authenticated?t('Mis cursos','Nire ikastaroak'):t('Acceder','Sartu'),...(state.userId&&!config.publicPractice?{chat:t('Mensajes','Mezuak')}:{})};
    page=Object.hasOwn(tabs,section())?section():Object.keys(tabs)[0];
    if(language) { language.hash=page; language.hidden=Boolean(code); }
    // Realtime invalidations must not replace the active keyboard target.
    const links=Object.entries(tabs);
    const logout=!admin&&state.authenticated;
    if(nav.childElementCount!==links.length+Number(logout)
      ||links.some(([id,label],i)=>nav.children[i].hash!=='#'+id||nav.children[i].firstChild?.textContent!==label)) {
      const active=nav.contains(document.activeElement)?document.activeElement.hash:null;
      nav.replaceChildren(...links.map(([id,label])=>{
        const link=node('a','',label);
        link.href='#'+id;
        return link;
      }));
      if(logout) nav.append(button(t('Salir','Irten'),()=>perform('logout'),'sc-btn sc-btn--outline'));
      if(active) Array.from(nav.children).find(link=>link.hash===active)?.focus({preventScroll:true});
    }
    for(const [i,[id]] of links.entries()) {
      const link=nav.children[i];
      if(page===id) link.setAttribute('aria-current','page');
      else link.removeAttribute('aria-current');
      if(id==='chat') {
        const badge=link.querySelector('.sc-badge');
        if(!state.unread) badge?.remove();
        else if(badge) badge.textContent=String(state.unread);
        else link.append(node('span','sc-badge',String(state.unread)));
      }
    }
    // Stripe Elements belongs to the hold, independently of the visible tab.
    reservation();
    const authNeeded=signingIn||(!admin&&page==='mine'&&!state.userId);
    const authStep=trialProfile?(state.hold?.id||'guest')+(stripeTest&&canPay()?'-payments':''):state.authenticated?'profile':mode;
    const id=authNeeded?'auth-'+authStep:page;
    const changed=id!==mounted;
    if(changed) {
      cleanup?.(); cleanup=null;
      panel.replaceChildren();
      panel.className='';
      mounted=id;
    }
    const options={...config,...state,api,refresh,openChat:id=>{
      history.pushState(null,'','#chat'); render(); openChat(panel,id);
    }};
    if(authNeeded&&cart) {
      if(changed) {
        panel.replaceChildren(button(t('Ver carrito','Saskia ikusi'),()=>cart.open()));
        cart.open();
      }
    } else if(authNeeded) {
      const el=inlineProfile?hold.querySelector('.sc-pay'):panel;
      if(changed||(inlineProfile&&!el.childElementCount)) account({el,config,t,state,perform,mode:state.authenticated?'profile':mode,code,
        change:(m,token='')=>{mode=m;code=config.simulation?token:'';alert('');render();}});
    } else if(id==='chat') cleanup=renderChat(panel,{admin,locale,api,refresh,config:options});
    else if(id==='stripe') { if(changed) cleanup=renderConnect(panel,{api:connectApi,stripeTest,refresh}); }
    else if(id==='plan'||id==='roster') {
      if(changed) panel.replaceChildren(node('div',''));
      (id==='plan'?renderPlanner:renderRoster)(panel.firstElementChild,options);
    }
    else if(id==='mine') schedule.mine(state);
    else schedule.calendar(state,id);
  }
  window.addEventListener('hashchange',()=>{if(!locked){alert('');render();}});
  function revalidate() {
    if(!state||pending||locked||suspended?.retry.disabled) return;
    if(suspended) suspended.retry.disabled=true;
    void refresh().catch(e=>{
      if(e.message==='stale') return;
      if(admin||state?.authenticated) suspendView();
      else warn(e);
    });
  }
  window.addEventListener('online',()=>{if(suspended) revalidate();});
  window.addEventListener('pageshow',e=>{if(e.persisted) revalidate();});
  window.addEventListener('focus',revalidate);
  document.addEventListener('visibilitychange',()=>{if(!document.hidden) revalidate();});
  refresh().catch(e=>{if(!locked && e.message!=='stale'){warn(e);panel.replaceChildren(button(t('Reintentar','Saiatu berriro'),()=>refresh().catch(warn)));}});
}
