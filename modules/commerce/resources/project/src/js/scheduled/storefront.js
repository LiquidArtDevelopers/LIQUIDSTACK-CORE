import {availabilityLevel} from './availability.js';

// All user-supplied strings go through Text nodes or native DOM properties.
export function node(tag, cls, ...children) {
  const el=document.createElement(tag);
  if(cls) el.className=cls;
  el.append(...children.filter(child=>child!=null));
  return el;
}
export function button(text, onClick, cls='sc-btn') {
  const el=node('button',cls,text);
  el.type='button';
  el.addEventListener('click',onClick);
  return el;
}
const dateLabel=date=>date.split('-').reverse().join('/');
const euros=cents=>new Intl.NumberFormat('es-ES',{style:'currency',currency:'EUR'}).format(cents/100);
function localDate(time,zone) {
  const parts=new Intl.DateTimeFormat('sv-SE',{timeZone:zone,year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(new Date(time*1000));
  return parts.filter(p=>p.type!=='literal').map(p=>p.value).join('-');
}

export function storefront({root,config,t,perform,go,canReserve}) {
  const eu=config.locale==='eu';
  const days=eu?['Al','Ar','Az','Og','Or','Lr','Ig']:['Lun','Mar','Mié','Jue','Vie','Sáb','Dom'];
  const name=g=>eu&&g.title_alt?g.title_alt:g.title;
  const place=g=>[g.venue,g.room,g.teacher].filter(Boolean).join(' · ');
  const dates=g=>dateLabel(g.starts)+' – '+dateLabel(g.ends);
  const slotLabels=g=>g.slots.map(s=>days[s.day-1]+' '+s.from+'–'+s.to);
  const slots=g=>slotLabels(g).join('  ·  ');
  const fullDays=eu?['Astelehena','Asteartea','Asteazkena','Osteguna','Ostirala','Larunbata','Igandea']
    :['Lunes','Martes','Miércoles','Jueves','Viernes','Sábado','Domingo'];
  const slotLine=s=>fullDays[s.day-1]+' '+s.from+'–'+s.to;
  const schedule=g=>node('ul','sc-times',...g.slots.map(s=>node('li','',slotLine(s))));
  const find=(s,id)=>s.groups.find(g=>Number(g.id)===Number(id));
  const title=g=>node('div','sc-group',node('strong','',name(g)),node('span','',g.label),node('small','',place(g)),node('small','',dates(g)));
  // Controls belong to this mount. Keep the date input in place on live availability updates.
  let category='', date='', lastChannel='', layout=config.catalogView==='cards'?'cards':'week';
  let current, controlsKey='', results, viewButtons, dateInput, range, rangeText, filters;
  const headingLevel=Number(config.catalogHeadingLevel);
  const level=Number.isInteger(headingLevel)&&headingLevel>=2&&headingLevel<=5?headingLevel:2;
  const group=(cls,label)=>{
    const el=node('div',cls);
    el.setAttribute('role','group');
    el.setAttribute('aria-label',label);
    return el;
  };
  function controls(categories,today,last) {
    const toolbar=node('div','sc-toolbar');
    const switcher=group('sc-switch',t('Vista de cursos','Ikastaroen ikuspegia'));
    viewButtons=['week','cards'].map((mode,i)=>{
      const option=button(i?t('Fichas','Fitxak'):t('Semana','Astea'),()=>{
        layout=mode;
        draw();
      },'sc-switch__option');
      option.dataset.view=mode;
      option.dataset.focus='view-'+mode;
      switcher.append(option);
      return option;
    });
    dateInput=node('input','');
    Object.assign(dateInput,{type:'date',value:date,min:today,max:last});
    dateInput.dataset.focus='week';
    dateInput.addEventListener('change',()=>{
      if(!dateInput.reportValidity()) return;
      date=dateInput.value;
      draw();
    });
    rangeText=node('span','');
    range=node('div','sc-week__picked',rangeText,
      button(t('Todas las semanas','Aste guztiak'),()=>{
        date=dateInput.value='';
        draw();
        dateInput.focus({preventScroll:true});
      },'sc-week__clear'));
    const picker=node('div','sc-week',node('label','',t('Semana de','Aukeratu astea'),dateInput),range);
    toolbar.append(switcher,picker);
    filters=group('sc-filters',t('Categorías','Kategoriak'));
    if(categories.length>1) {
      for(const key of ['',...categories]) {
        const tab=button(key||t('Todas','Guztiak'),()=>{category=key;draw();},'sc-chip');
        tab.value=key;
        tab.dataset.focus='cat-'+key;
        filters.append(tab);
      }
    }
    results=node('div','sc-catalog__results');
    const catalog=node('div','sc-catalog',toolbar,filters,results);
    toolbar.hidden=!last;
    filters.hidden=categories.length<=1;
    root.replaceChildren(catalog);
  }
  function availability(g,booking,held) {
    const count=Math.max(0,Number(g.free)||0);
    const capacity=Number(g.capacity);
    // Seat availability and personal enrolment are independent. Never offer a
    // second booking just because a place has become available in this group.
    const seatStatus=availabilityLevel(g);
    const warning=seatStatus==='low'?t(count===1?'Última plaza':'Últimas plazas',count===1?'Azken lekua':'Azken lekuak'):'';
    const freeLabel=count+(count===1?t(' plaza libre',' leku libre'):t(' plazas libres',' leku libre'));
    let status='closed', label=t('Cerrado','Itxita');
    if(booking?.status==='capturing'||held?.status==='capturing') {
      status='pending'; label=t('Confirmando pago','Ordainketa egiaztatzen');
    } else if(booking?.status==='refunding') {
      status='pending'; label=t('Devolución en curso','Itzulketa abian');
    } else if(booking?.status==='offered') {
      status='pending'; label=t('Traslado pendiente','Talde aldaketa zain');
    } else if(booking) {
      status='enrolled'; label=t('Inscrito','Izena emanda');
    } else if(held) {
      status='held';
      label=current.cartEnabled?t('En el carrito','Saskian'):t('Tu plaza está reservada','Zure lekua gordeta dago');
    } else if(g.active) {
      status=count?'open':'full';
      label=count?freeLabel:t('Completo','Beteta');
    } else if(Number(g.opens)>current.now && g.state==='open') {
      label=t('Abre el ','Hasiera ')+dateLabel(g.opens_local.slice(0,10))+' · '+g.opens_local.slice(11);
    }
    const spot=node(layout==='week'?'td':'div','sc-spot');
    spot.dataset.availability=seatStatus;
    const badge=node('span','sc-spot__state',label);
    badge.tabIndex=-1;
    spot.append(node('div','sc-spot__heading',badge,
      warning&&status==='open'?node('span','sc-spot__warning',warning):null));
    if(capacity>0&&Number.isFinite(Number(g.free))) {
      // Occupied includes temporary holds and pending moves. It must not be presented as sales.
      const used=Math.max(0,capacity-count);
      const usage=node('meter','sc-usage');
      Object.assign(usage,{min:0,max:capacity,value:used});
      usage.setAttribute('aria-hidden','true');
      const detail=t('Ocupación '+used+' / '+capacity,used+' / '+capacity+' beteta');
      spot.append(usage,node('small','sc-usage__text',detail));
      if(booking||held) spot.append(node('small','sc-spot__remaining',freeLabel));
    }
    if(booking?.status==='offered'&&typeof go==='function') {
      const review=button(t('Ver propuesta','Ikusi proposamena'),()=>go('mine'),'sc-reserve');
      review.dataset.focus='group-'+g.id;
      review.setAttribute('aria-label',review.textContent+' · '+name(g)+' · '+g.label);
      spot.append(review);
    } else if(current.sales&&status==='open'&&current.canAdd) {
      const reserve=button(current.cartEnabled?t('Añadir al carrito','Gehitu saskira'):t('Reservar','Erreserbatu'),
        ()=>perform('hold',{group:Number(g.id)}),'sc-reserve');
      reserve.disabled=!canReserve();
      reserve.dataset.reserve='1';
      reserve.dataset.focus='group-'+g.id;
      reserve.setAttribute('aria-label',reserve.textContent+' · '+name(g)+' · '+g.label);
      reserve.setAttribute('aria-description',[freeLabel,warning,slots(g),place(g)].filter(Boolean).join(' · '));
      spot.append(reserve);
    } else badge.dataset.focus='group-'+g.id;
    return {spot,status};
  }
  function renderGroup(g,weekdays,held,booking) {
    const compact=layout==='cards';
    const {spot,status}=availability(g,booking,held);
    const price=node(compact?'div':'td','sc-price',node('strong','',euros(current.member?g.member_price:g.amount)));
    if(Number(g.member_price)!==Number(g.amount)) price.append(node('small','',current.member?t('Precio socio','Bazkide prezioa'):t('Socios ','Bazkideak ')+euros(g.member_price)));
    let item;
    if(compact) {
      const heading=node('h'+(level+1),'',name(g));
      const info=node('header','sc-group',heading,node('span','',g.label),node('small','',place(g)),node('small','',dates(g)));
      const list=node('ul','sc-card__times');
      for(const slot of g.slots) list.append(node('li','',node('span','',weekdays[slot.day-1]),slot.from+'–'+slot.to));
      item=node('article','sc-card',info,list,node('div','sc-card__footer',price,spot));
    } else {
      const head=node('th','',title(g)); head.scope='row';
      item=node('tr','',head);
      for(const [i,day] of weekdays.entries()) {
        const times=g.slots.filter(s=>s.day===i+1);
        const col=node('td','sc-day');
        col.dataset.day=day;
        if(times.length) for(const time of times) col.append(node('span','',time.from+'–'+time.to));
        else { col.classList.add('sc-blank'); col.append('—'); }
        item.append(col);
      }
      item.append(price,spot);
    }
    item.dataset.status=status;
    return item;
  }
  function draw() {
    const active=results.contains(document.activeElement)?document.activeElement?.dataset.focus:null;
    const picked=date?new Date(date+'T12:00:00Z'):null;
    const week=picked?days.map((_,i)=>new Date(+picked+(i-((picked.getUTCDay()+6)%7))*86400000).toISOString().slice(0,10)):null;
    range.hidden=!week;
    rangeText.textContent=week?dateLabel(week[0])+' – '+dateLabel(week[6]):'';
    for(const tab of viewButtons) tab.setAttribute('aria-pressed',String(tab.dataset.view===layout));
    for(const tab of filters.children) tab.setAttribute('aria-pressed',String(tab.value===category));
    const sections=new Map();
    for(const g of current.program) {
      if(category&&category!==g.category) continue;
      const visible=week?g.slots.filter(s=>week[s.day-1]>=g.starts&&week[s.day-1]<=g.ends):g.slots;
      if(!visible.length) continue;
      if(!sections.has(g.category)) sections.set(g.category,[]);
      sections.get(g.category).push({...g,slots:visible});
    }
    const fragment=document.createDocumentFragment();
    if(!sections.size) fragment.append(node('p','sc-empty',week?
      t('No hay clases con estos filtros esta semana. Prueba otra fecha.','Aste honetan ez dago eskolarik iragazki hauekin. Aukeratu beste data bat.'):
      t('Aún no se han publicado grupos para este programa.','Oraindik ez dago talderik programa honetan.')));
    if(sections.size&&!current.sales) fragment.append(node('p','sc-note',t('Consulta de horarios. La inscripción online todavía no está habilitada.','Ordutegiak kontsultatzeko. Oraindik ezin da izena eman sarean.')));
    if(current.sales&&current.cartFull) fragment.append(node('p','sc-note',t('El carrito está lleno. Finaliza la compra o quita un curso para añadir otro.','Saskia beteta dago. Amaitu erosketa edo kendu ikastaro bat beste bat gehitzeko.')));
    const reservations=new Map(current.cart.map(h=>[Number(h.group_id),h]));
    const memberships=new Map();
    for(const b of current.bookings) {
      if(['paid','capturing','refunding'].includes(b.status)) memberships.set(Number(b.group_id),b);
      // The target seat is already held for this person until they answer the transfer.
      if(b.status==='paid'&&b.destination) memberships.set(Number(b.destination),{status:'offered'});
    }
    for(const [categoryName,rows] of sections) {
      const lastDay=Math.max(5,...rows.flatMap(g=>g.slots.map(s=>s.day)));
      const weekdays=days.slice(0,lastDay).map((label,i)=>week?label+' '+week[i].slice(-2):label);
      let body;
      if(layout==='week') {
        const heading=node('tr','');
        for(const column of [t('Curso y grupo','Ikastaroa eta taldea'),...weekdays,t('Precio','Prezioa'),t('Plazas','Lekuak')]) {
          const th=node('th','',column); th.scope='col'; heading.append(th);
        }
        body=node('tbody','');
        const table=node('table','sc-table',node('caption','',categoryName),node('thead','',heading),body);
        const frame=node('div','sc-matrix',table);
        fragment.append(frame);
      } else {
        body=node('div','sc-cards__grid');
        fragment.append(node('section','sc-cards',node('h'+level,'sc-cards__title',categoryName),body));
      }
      for(const g of rows) body.append(renderGroup(g,weekdays,reservations.get(Number(g.id)),memberships.get(Number(g.id))));
    }
    if(current.sales&&sections.size&&!current.cart.length) fragment.append(node('p','sc-note',current.reservationOnly
      ? t('Puedes reservar una plaza durante cinco minutos y quitarla cuando quieras.','Bost minutuz lekua gorde dezakezu eta nahi duzunean askatu.')
      : current.cartEnabled
      ? t('Tienes 5 minutos desde que añades el primer curso para completar el pago.','Lehen ikastaroa saskira gehitu ondoren, 5 minutu dituzu ordainketa egiteko.')
      : t('Al reservar tendrás 5 minutos para identificarte y pagar. La inscripción se confirma con el pago.','Erreserba egin ondoren 5 minutu dituzu saioa hasi eta ordaintzeko. Ordainketak izen-ematea baieztatuko du.')));
    results.replaceChildren(fragment);
    if(active) Array.from(results.querySelectorAll('[data-focus]')).find(el=>el.dataset.focus===active)?.focus({preventScroll:true});
  }
  function calendar(state,channel) {
    const today=localDate(state.now,config.timeZone);
    const program=state.groups.filter(g=>g.channel===channel&&g.ends>=today);
    const last=program.map(g=>g.ends).sort().at(-1)||'';
    const categories=[...new Set(program.map(g=>g.category))];
    if(lastChannel!==channel||date<today||date>last) date='';
    if(lastChannel!==channel||!categories.includes(category)) category='';
    lastChannel=channel;
    const cartEnabled=state.cartEnabled===true;
    const cart=cartEnabled&&Array.isArray(state.cart)?state.cart:state.hold?[state.hold]:[];
    const cartFull=cartEnabled&&state.cartLimit>0&&cart.length>=state.cartLimit;
    const canAdd=cartEnabled?!cartFull&&!cart.some(h=>h.status==='capturing'):!state.hold;
    current={program,now:state.now,sales:state.sales,member:state.member,cartEnabled,cart,cartFull,canAdd,bookings:state.bookings||[],
      reservationOnly:config.stripeTest&&state.testPayments!==true};
    const key=JSON.stringify([today,last,channel,categories]);
    if(key!==controlsKey||!root.contains(results||null)) {
      controlsKey=key;
      controls(categories,today,last);
    }
    draw();
  }
  function mine(state) {
    const today=localDate(state.now,config.timeZone);
    const items=state.bookings.filter(b=>['refunded','paid','capturing','refunding','late_refund','withdrawn'].includes(b.status));
    const status={
      paid:t('Pagado','Ordainduta'),capturing:t('Confirmando pago','Ordainketa egiaztatzen'),
      refunded:t('Reembolsado','Itzulita'),refunding:t('Devolución en curso','Itzulketa abian'),late_refund:t('Devolución en curso','Itzulketa abian')
    };
    const content=document.createDocumentFragment();
    if(!items.length) content.append(node('p','sc-empty',state.hold&&config.stripeTest&&state.testPayments!==true
      ? t('Tienes una reserva de prueba. La plaza se liberará al terminar el plazo.','Probako erreserba bat duzu. Epea amaitzean lekua libre geratuko da.')
      : state.hold
      ? t('Tu inscripción se confirmará al completar el pago.','Ordainketa amaitutakoan baieztatuko da izen-ematea.')
      : t('Aún no tienes inscripciones.','Oraindik ez duzu izen-ematerik.')));
    for(const next of [true,false]) {
      const part=items.filter(b=>Boolean(find(state,b.group_id)?.ends>=today && ['paid','capturing'].includes(b.status))===next);
      if(!part.length) continue;
      content.append(node('h2','',next?t('Próximos cursos','Hurrengo ikastaroak'):t('Historial de pagos','Ordainketen historia')));
      const list=node('div','sc-bookings');
      content.append(list);
      for(const b of part) {
        const g=find(state,b.group_id);
        const proposed=b.status==='paid' && b.move_id;
        const card=node('article',proposed?'sc-booking sc-compare':'sc-booking');
        const current=proposed?node('div','sc-current'):card;
        if(proposed) card.append(current);
        if(proposed) current.append(node('h3','sc-original',t('Tu grupo actual','Zure oraingo taldea')));
        current.append(g?title(g):node('strong','',t('Curso','Ikastaroa')+' #'+b.group_id));
        if(g) current.append(proposed?schedule(g):node('p','sc-booking__slots',...slotLabels(g).map(slot=>node('span','',slot))));
        let label=status[b.status];
        if(b.status==='withdrawn') {
          label=t('Baja','Baja');
          if(b.refund_reason==='review') label+=t(' · Pago en revisión',' · Ordainketa aztertzen');
          else if(b.payment_status==='paid') label=t('Baja sin reembolso','Baja, dirua itzuli gabe');
          else if(status[b.payment_status]) label+=' · '+status[b.payment_status];
        }
        const receipt=node('div','sc-booking__receipt',node('strong','',label+' · '+euros(b.amount)));
        receipt.dataset.status=b.status;
        if(b.paid_at) receipt.append(node('small','',t('Pago del ','Ordainketa · ')+dateLabel(localDate(b.paid_at,config.timeZone))));
        if(b.status==='withdrawn'&&b.cancelled_at) receipt.append(node('small','',t('Baja del ','Baja · ')+dateLabel(localDate(b.cancelled_at,config.timeZone))));
        current.append(receipt);
        if(proposed) {
          const other=find(state,b.destination);
          const offer=node('section','sc-offer',node('h3','',t('Propuesta de cambio de grupo','Taldez aldatzeko proposamena')));
          if(other) {
            const target=node('div','sc-target',title(other),schedule(other));
            const choice=node('div','sc-choices');
            const refund=t('Cancelar y pedir reembolso','Ezeztatu eta dirua itzultzeko eskatu');
            const acceptText=t('Cambiar de grupo','Taldez aldatu');
            const decide=async accept=>{
              const amount=euros(b.amount);
              const question=accept
                ? t('¿Cambiar tu plaza a este grupo? Se conserva el pago de ','Talde honetara aldatu nahi duzu? Ordaindutakoa mantenduko da · ')
                  +amount+'\n\n'+[name(other),other.label,place(other),dates(other),other.slots.map(slotLine).join('\n')].join('\n')
                : t('¿Cancelar tu inscripción y solicitar la devolución de '+amount+'? Se liberarán las dos plazas.',
                  'Izen-ematea ezeztatu eta '+amount+' itzultzeko eskatu nahi duzu? Bi lekuak libre geratuko dira.');
              if(!window.confirm(question)) return;
              for(const btn of choice.children) btn.disabled=true;
              try { await perform('move',{id:b.move_id,accept}); }
              finally { for(const btn of choice.children) btn.disabled=false; }
            };
            choice.append(button(acceptText,()=>decide(true)),button(refund,()=>decide(false),'sc-btn sc-btn--remove'));
            offer.append(target,node('p','',t(
              'Tu plaza actual se mantiene mientras la propuesta esté pendiente. Si aceptas, cambias de grupo sin pagar de nuevo.',
              'Proposamena erabaki gabe dagoen bitartean, zure lekua gordeko dugu. Onartuz gero, taldez aldatuko zara berriro ordaindu gabe.')),choice);
          } else {
            offer.append(node('p','',t('Faltan los datos del nuevo grupo. Consulta con administración antes de decidir.',
              'Talde berriaren datuak falta dira. Galdetu administrazioan erabaki aurretik.')));
          }
          card.append(offer);
        }
        list.append(card);
      }
    }
    content.append(button(t('Ver horarios','Ordutegiak ikusi'),()=>go(),'sc-btn sc-btn--outline'));
    root.replaceChildren(content);
  }
  return {calendar,mine,find,title,slots,slotLabels,euros};
}

// The portal and embedded catalogues share one renderer and one availability contract.
export { storefront as initCourseCatalog };
