import {h,icon,imageOptions,L,locale,picture,stateLabel} from './text.js';
import {cultureBody} from './culture.js';

const drawing='<img class="book-art" alt="" src="/assets/egunkaria/art/storybook.svg">';
const caption=(i,code)=>L(`${i+1}. kapitulua`,`Capítulo ${i+1}`,code);
const canWrite=ctx=>!ctx.publicView && !ctx.teacher();
const drafts=(ctx,book)=>canWrite(ctx)?ctx.data.stories.filter(s=>s.owner===ctx.data.actor && s.bookId===book.id && s.status!=='approved'):[];
const number=i=>String(i+1).padStart(2,'0');

export function chapterText(s,lang=locale) {
  return `<div class="book-ribbon">${drawing}<strong>${h(s.bookTitle)}</strong></div>
    <h2>${h(s.title.trim() || L('Izenbururik gabe','Sin título',lang))}</h2>
    ${chapterPage(s,lang)}`;
}

function chapterPage(s,lang) {
  return `${s.lead?`<p class="lead">${h(s.lead)}</p>`:''}${picture(s,lang)}
    ${cultureBody(s,lang,illuminate)}`;
}

// La primera letra sigue siendo texto seleccionable. Solo la orla es decorativa.
function illuminate(line) {
  const start=line.match(/^([«“"¿¡—…'‘(\-\s]{0,3})([\p{L}\p{N}]\p{M}*)/u);
  if(!start) return h(line);
  const opening=start[1]?`<span>${h(start[1])}</span>`:'';
  return `<span class="book-initial">${border}${opening}<b>${h(start[2])}</b></span>${h(line.slice(start[0].length))}`;
}

const border=`<svg viewBox="0 0 100 100" aria-hidden="true" focusable="false" fill="none" stroke-linecap="round" stroke-linejoin="round">
      <path d="M12 9 Q52 7 89 10 L91 86 Q47 90 10 87Z" fill="#ffefbf" opacity=".8"/>
      <g stroke="#b48536">
        <path stroke-width="1.7" d="M15 74 Q11 47 14 15 Q45 12 77 13 M84 29 Q88 53 85 83 L37 85"/>
        <path d="M17 49 L18 19 52 16 M82 55 L81 79 Q61 81 48 81"/>
      </g>
      <g stroke="#23614f" stroke-width="1.8">
        <path d="M5 93 Q21 77 9 54 M12 86 Q28 91 45 89 M69 8 Q91 8 93 31"/>
        <path fill="#79a672" d="M14 78 Q1 74 4 63 Q14 68 14 78Z M16 86 Q20 73 32 76 Q23 86 16 86Z M25 89 Q37 88 41 96 Q30 96 25 89Z M79 9 Q84 0 94 4 Q87 11 79 9Z M92 27 Q89 17 98 14 Q98 22 92 27Z"/>
        <path fill="#447a5b" d="M9 85 Q1 84 1 77 Q7 76 9 85Z M17 88 Q19 96 26 96 Q25 91 17 88ZM87 14 Q78 12 75 20 Q86 20 87 14Z"/>
      </g>
      <path fill="#e1a436" d="M12 3 Q13 12 22 13 Q13 15 13 23 Q11 15 4 14 Q12 12 12 3 M87 73 Q88 83 98 83 Q89 85 87 95 Q86 86 77 84 Q86 83 87 73"/>
    </svg>`.replace(/>\s+</g,'><');

function nameBook(ctx) {
  const d=ctx.modal(`<form class="name-book">${drawing}
    <h2 id="modal-heading">${L('Liburu berria','Nuevo libro')}</h2>
    <label>${L('Zein da liburuaren izenburua?','¿Cómo se llama el libro?')}
      <input name="name" maxlength="140" autofocus required pattern=".*\\S.*"></label>
    <div class="book-tools"><button type="button" class="text-btn" data-back>${icon('back')} ${L('Liburuak','Libros')}</button>
      <button class="primary">${L('Hasi idazten','Empezar a escribir')} ${icon('pen')}</button>
    </div></form>`,'library-dialog');
  d.querySelector('[data-back]').onclick=()=>openLibrary(ctx);
  ctx.onForm(d,fields=>ctx.go('edit',{kind:'chapter',bookId:'',bookTitle:fields.get('name').trim()}));
}

export function mountLibrary(ctx,root) {
  const books=ctx.data.books ?? [];
  root.innerHTML=`<div class="book-shelf">${books.map((book,i)=>{
    const total=book.chapters.length;
    const draft=drafts(ctx,book)[0];
    const hint=total?L(total===1?'Kapitulu bat':`${total} kapitulu`,total===1?'1 capítulo':`${total} capítulos`):stateLabel(draft?.status)||L('Berrikusteko','En revisión');
    const cover=imageOptions()[book.chapters[0]?.image];
    return `<button data-volume="${i}" aria-haspopup="dialog">
      <span class="book-cover"><b>${h(book.title)}</b>${cover?`<img class="book-plate" alt="" data-school-photo src="${h(cover[0])}">`:drawing}</span>
      <span>${hint} ${icon('arrow')}</span></button>`;
  }).join('')}</div>`;
  root.querySelectorAll('[data-volume]').forEach(button=>button.onclick=()=>{
    const book=books[+button.dataset.volume];
    if(book.chapters.length)return openBook(ctx,book);
    const draft=drafts(ctx,book)[0] || ctx.data.stories.find(s=>s.bookId===book.id);
    if(!draft)return;
    if(canWrite(ctx) && ['draft','returned'].includes(draft.status))ctx.go('edit',{...draft});
    else ctx.read(draft);
  });
}

export function openLibrary(ctx) {
  const d=ctx.modal(`<div class="book-tools">
    <h2 id="modal-heading">${L('Gure liburuak','Nuestros libros')}</h2>
    ${canWrite(ctx)?`<button class="primary" data-start-book>${icon('plus')} ${L('Liburu berria','Nuevo libro')}</button>`:''}
    </div>
    ${!ctx.data.books?.length?`<div class="first-book">${drawing}
       <p>${L('Hasi lehenengo istorioa! Irakasleak onartutakoan, lagunek ere idatzi ahal izango dute hurrengo kapitulua.',
        '¡Empieza el primer relato! Cuando lo apruebe tu profe, tus compañeros también podrán escribir el siguiente capítulo.')}</p></div>`:
    `<p>${canWrite(ctx)?L('Aukeratu liburu bat irakurtzeko edo istorioa jarraitzeko.','Elige un libro para leerlo o continuar la historia.'):
        L('Aukeratu liburu bat irakurtzeko edo kapituluak ordenatzeko.','Elige un libro para leerlo u ordenar sus capítulos.')}</p>`}
    <div data-library></div>`,'library-dialog');
  if(canWrite(ctx))d.querySelector('[data-start-book]').onclick=()=>nameBook(ctx);
  mountLibrary(ctx,d.querySelector('[data-library]'));
}

export function openBook(ctx,book,chapterId,back) {
  const {chapters}=book;
  const start=Math.max(0,chapters.findIndex(item=>item.id===chapterId));
  const canOrder=!ctx.publicView && !back && (ctx.teacher() || !!ctx.data.layoutVersion) && chapters.length>1;
  const write=canWrite(ctx) && !back;
  const draft=write && drafts(ctx,book).find(s=>['draft','returned'].includes(s.status));
  const d=ctx.modal(`<div class="book-tools">
      <button class="text-btn" data-close-book>${icon('back')} ${back?L('Atzera','Volver'):L('Liburuak','Libros')}</button>
      ${write?`<button class="primary" data-new-chapter>${icon('pen')} ${draft?L('Jarraitu idazten','Seguir escribiendo'):L('Kapitulu berria','Nuevo capítulo')}</button>`:''}
    </div>
    <div class="book-spread">
      <div class="contents">
        ${drawing}<h2 id="modal-heading">${h(book.title)}</h2>
        <div class="book-tools"><h3>${L('Aurkibidea','Índice')}</h3>
        ${canOrder?`<button class="text-btn" data-sort-book>${icon('move')} ${L('Ordenatu','Ordenar')}</button>`:''}</div>
        <ol>${chapters.map((s,i)=>`<li><button data-read-chapter="${i}"><span>${number(i)}</span> ${h(s.title)}</button></li>`).join('')}</ol>
      </div>
      <article class="story" tabindex="-1" aria-labelledby="chapter-name"></article>
    </div>`,'book-dialog');
  d.querySelector('[data-close-book]').onclick=()=>back?back():ctx.publicView?d.close():openLibrary(ctx);
  if(write)d.querySelector('[data-new-chapter]').onclick=()=>ctx.go('edit',draft?{...draft}:{kind:'chapter',bookId:book.id,bookTitle:book.title});
  const page=d.querySelector('article');
  const links=d.querySelectorAll('[data-read-chapter]');
  let current=start;
  if(canOrder)d.querySelector('[data-sort-book]').onclick=()=>sortBook(ctx,book,chapters[current].id,back);
  function turn(i,initial=false) {
    current=i;
    const s=chapters[i];
    links.forEach((b,k)=>{if(k===i)b.setAttribute('aria-current','page');else b.removeAttribute('aria-current');});
    page.innerHTML=`<div class="book-tools">
      <small>${caption(i)} · ${i+1} / ${chapters.length}</small>
      <button class="text-btn" data-index>${L('Aurkibidea','Índice')}</button></div>
      <h3 id="chapter-name">${h(s.title)}</h3>${chapterPage(s,locale)}
      <div class="book-tools page-turn">
        <button class="text-btn" data-turn="-1" ${!i?'disabled':''}>${icon('back')} ${L('Aurrekoa','Anterior')}</button>
        ${i<chapters.length-1?`<button class="text-btn" data-turn="1">${L('Hurrengoa','Siguiente')} ${icon('arrow')}</button>`:
          `<span>${L('Amaiera','Fin')}</span>`}
      </div>`;
    page.querySelectorAll('[data-turn]').forEach(button=>button.onclick=()=>turn(i+Number(button.dataset.turn)));
    page.querySelector('[data-index]').onclick=()=>{d.scrollTop=0;links[i].focus();};
    if(!initial) {
      page.focus({preventScroll:true});
      d.scrollTop=matchMedia('(max-width:740px)').matches ? page.getBoundingClientRect().top-d.getBoundingClientRect().top+d.scrollTop : 0;
      if(window.gsap && !matchMedia('(prefers-reduced-motion: reduce)').matches)
        gsap.fromTo(page.children,{x:10,opacity:.6},{x:0,opacity:1,duration:.23,clearProps:'transform,opacity'});
    }
  }
  links.forEach((b,i)=>b.onclick=()=>turn(i));
  turn(start,true);
}

function sortBook(ctx,book,current,back) {
  const order=[...book.chapters];
  const d=ctx.modal(`<form class="sort-book">
    <h2 id="modal-heading">${h(book.title)}</h2>
    <p>${L('Ordenatu kapituluak geziekin.','Usa las flechas para ordenar los capítulos.')}</p>
    <ol></ol>
    <div class="book-tools">
      <button type="button" class="text-btn" data-cancel>${icon('back')} ${L('Atzera','Volver')}</button>
      <button class="primary">${icon('save')} ${L('Gorde ordena','Guardar orden')}</button>
    </div></form>`,'library-dialog');
  const list=d.querySelector('ol');
  function paint() {
    list.innerHTML=order.map((s,i)=>`<li><span>${number(i)}</span><strong>${h(s.title)}</strong>
      ${[-1,1].map(delta=>`<button type="button" class="round" data-shift="${delta}" ${order[i+delta]?'':'disabled'}
      aria-label="${delta===-1?L('Igo','Subir'):L('Jaitsi','Bajar')} · ${h(s.title)}">${icon(delta===-1?'back':'arrow')}</button>`).join('')}</li>`).join('');
    [...list.children].forEach((item,i)=>item.querySelectorAll('button').forEach(button=>button.onclick=()=>{
      const next=i+Number(button.dataset.shift);
      [order[i],order[next]]=[order[next],order[i]];
      paint();
      const moved=list.children[next];
      (moved.querySelector(`[data-shift="${button.dataset.shift}"]:enabled`)||moved.querySelector(':enabled')).focus();
    }));
  }
  paint();
  d.querySelector('[data-cancel]').onclick=()=>openBook(ctx,book,current,back);
  ctx.onForm(d,async()=>{
    const result=await ctx.request({action:'orderChapters',bookId:book.id,ids:order.map(s=>s.id),version:book.version});
    if(d.contains(list) && d.open) openBook(ctx,result.books.find(b=>b.id===book.id),current,back);
    ctx.notify(L('Aurkibidea gordeta!','¡Índice guardado!'));
  });
}
