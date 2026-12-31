import {node,button} from './storefront.js';

function practiceGuest({el,config,perform,t,state}) {
  const choices=node('div','sc-practice-guest__choices');
  const status=node('p','sc-practice-guest__status');
  status.setAttribute('role','status');
  const panel=node('section','sc-practice-guest',
    node('h2','',t('Elige un perfil de prueba','Aukeratu probako profil bat')),
    node('p','',config.stripeTest&&state.testPayments!==true?t(
      'Usarás una cuenta ficticia. Puedes probar las reservas sin pagar.',
      'Fikziozko kontu bat erabiliko duzu. Erreserbak ordaindu gabe proba ditzakezu.'):config.stripeTest?t(
      'Usarás una cuenta ficticia. Para pagar, utiliza solo una tarjeta de prueba de Stripe.',
      'Fikziozko kontu bat erabiliko duzu. Erabili Stripe-ren probako txartela soilik.'):t(
      'No necesitas correo ni tarjeta. No se hará ningún cobro.',
      'Ez duzu helbide elektronikorik edo txartelik behar. Ez zaizu ezer kobratuko.')),
    choices,status);
  const prices=new Intl.NumberFormat(config.locale==='eu'?'eu-ES':'es-ES',{
    style:'currency',currency:state.hold?.currency?.toUpperCase()||'EUR'
  });
  async function enter(member) {
    if(choices.hasAttribute('aria-busy')) return;
    choices.setAttribute('aria-busy','true');
    const buttons=choices.querySelectorAll('button');
    for(const btn of buttons) btn.disabled=true;
    status.textContent=t('Abriendo tu perfil de prueba…','Probako profila irekitzen…');
    try { await perform('practice-login',{member}); }
    finally {
      choices.removeAttribute('aria-busy');
      for(const btn of buttons) btn.disabled=false;
      status.textContent='';
    }
  }
  for(const member of [false,true]) {
    const label=member?t('Probar como socio','Probatu bazkide gisa'):t('Probar como alumno','Probatu ikasle gisa');
    const option=node('div','sc-practice-guest__option');
    // Both quotes belong to the hold. A group edit must not change this price.
    const lines=state.cartEnabled?state.cart:state.hold?[state.hold]:[];
    const amount=lines.length?lines.reduce((sum,h)=>sum+Number(member?h.member_amount??h.amount:h.amount),0):null;
    if(amount!=null) {
      option.append(node('span','',member?t('Tarifa de socio','Bazkideen tarifa'):t('Tarifa general','Tarifa orokorra')),
        node('strong','',prices.format(amount/100)));
    }
    option.append(button(label,()=>enter(member)));
    choices.append(option);
  }
  el.replaceChildren(panel);
}

export function account({el,config,perform,t,state,mode,change,code}) {
  if(config.publicPractice||config.stripeTest) return practiceGuest({el,config,perform,t,state});
  const title={
    verify:t('Crea tu contraseña','Sortu pasahitza'),
    register:t('Registro o recuperación','Izen-ematea edo berreskuratzea'),
    login:t('Accede a tu cuenta','Hasi saioa'),
    profile:t('Datos de contacto','Harremanetarako datuak'),
    sent:config.simulation?t('Verificación de prueba','Probako egiaztapena'):t('Revisa tu correo','Egiaztatu posta elektronikoa')
  };
  const form=node('form','sc-auth',node('h2','',title[mode]));
  // Native constraints and password managers work even while the seat clock ticks.
  form.method='post';
  if(mode==='sent') {
    if(config.simulation && !code) {
      form.append(node('p','',t('No se pudo generar el enlace. Comprueba el correo de prueba y espera un momento antes de repetir.',
        'Ezin izan da esteka sortu. Egiaztatu probako helbidea eta itxaron une bat berriro saiatu aurretik.')),
        button(t('Volver','Itzuli'),()=>change('register'),'sc-btn sc-btn--outline'));
    } else if(config.simulation && code) {
      form.append(node('p','',t('Este enlace sustituye al correo de verificación. Solo funciona en las pruebas.',
        'Esteka honek egiaztapen-mezua ordezten du. Probetan baino ez du balio.')),
        button(t('Abrir enlace de prueba','Ireki probako esteka'),()=>change('verify',code)));
    } else form.append(node('p','',t('Si la dirección es válida recibirás un enlace para crear tu contraseña. Ábrelo en este navegador para conservar tu reserva.','Helbidea baliozkoa bada, pasahitza sortzeko esteka jasoko duzu. Ireki nabigatzaile honetan erreserba gordetzeko.')),
      button(t('Ya tengo contraseña','Badut pasahitza'),()=>change('login'),'sc-btn sc-btn--outline'));
    form.onsubmit=e=>e.preventDefault();
    el.replaceChildren(form);
    return;
  }
  function field(name,label,type,auto,value='') {
    const input=node('input','');
    Object.assign(input,{name,type,required:true,autocomplete:auto,value,maxLength:type==='password'?512:type==='tel'?30:type==='email'?254:120});
    if(config.simulation) {
      input.autocomplete='off';
      if(type==='email') {
        input.placeholder='alumno@example.test';
        input.value=config.practiceEmail||'';
      }
      if(type==='tel') input.placeholder='600000000';
    }
    form.append(node('label','sc-field',label,input));
  }
  if(config.simulation && mode!=='profile') form.append(node('p','',t(
    'Usa alumno@example.test o socio@example.test para probar la tarifa de socio. Elige una contraseña ficticia.',
    'Erabili alumno@example.test edo socio@example.test bazkidearen tarifa probatzeko. Erabili fikziozko pasahitza.')));
  if(mode==='profile') {
    field('name',t('Nombre y apellidos','Izen-abizenak'),'text','name',state.profile?.name||state.name);
    field('phone',t('Teléfono','Telefonoa'),'tel','tel',state.profile?.phone||'');
  } else {
    field('email',t('Correo electrónico','Helbide elektronikoa'),'email','username');
    if(mode!=='register') field('password',t('Contraseña','Pasahitza'),'password',mode==='login'?'current-password':'new-password');
    if(mode==='verify') {
      form.append(node('small','',t('Usa al menos 8 caracteres, con mayúscula, minúscula, número y símbolo.','Erabili gutxienez 8 karaktere, letra larria, xehea, zenbakia eta ikurra barne.')));
      field('repeat',t('Repite la contraseña','Errepikatu pasahitza'),'password','new-password');
    }
  }
  if(['profile','register'].includes(mode)) {
    const consent=node('input','');
    Object.assign(consent,{name:'consent',type:'checkbox',required:true});
    const link=node('a','sc-btn sc-btn--outline',t('política de privacidad','pribatutasun-politika'));
    Object.assign(link,{href:config.privacy,target:'_blank',rel:'noopener'});
    form.append(node('label','sc-check',consent,node('span','',t('Acepto la ',''),link,t('',' onartzen dut'))));
  }
  const main=node('button','sc-btn',mode==='register'?t('Enviar enlace','Bidali esteka'):mode==='profile'?t('Guardar y continuar','Gorde eta jarraitu'):
    mode==='verify'?t('Guardar contraseña y entrar','Gorde pasahitza eta sartu'):t('Entrar','Sartu'));
  main.type='submit'; form.append(main);
  function switchTo(next) {
    const address=form.elements.namedItem('email')?.value;
    change(next);
    // Keep only the address in the replacement form. The one-use code and
    // any password previously entered must not follow the user to login.
    const email=el.querySelector('input[name=email]');
    if(email) { email.value=address||''; email.focus(); }
  }
  if(mode==='login') form.append(button(t('Crear cuenta o recuperar contraseña','Kontua sortu edo pasahitza berreskuratu'),()=>switchTo('register'),'sc-btn sc-btn--outline'));
  if(mode==='register') form.append(button(t('Ya tengo cuenta','Badut kontua'),()=>switchTo('login'),'sc-btn sc-btn--outline'));
  if(mode==='verify') form.append(
    button(t('Solicitar otro enlace','Beste esteka bat eskatu'),()=>switchTo('register'),'sc-btn sc-btn--outline'),
    button(t('Ya tengo contraseña','Badut pasahitza'),()=>switchTo('login'),'sc-btn sc-btn--outline'));
  form.addEventListener('submit',async e=>{
    e.preventDefault();
    const input=new FormData(form);
    const data=Object.fromEntries(input);
    if(input.has('consent')) data.consent=true;
    if(mode==='verify') data.code=code;
    if(config.simulation && mode==='register' && data.email) config.practiceEmail=data.email;
    const buttons=form.querySelectorAll('button');
    for(const btn of buttons) btn.disabled=true;
    try {
      const ok=await perform(mode,data);
      if(ok&&mode==='register') change('sent',ok.verification);
    } finally { for(const btn of buttons) btn.disabled=false; }
  });
  el.replaceChildren(form);
}
