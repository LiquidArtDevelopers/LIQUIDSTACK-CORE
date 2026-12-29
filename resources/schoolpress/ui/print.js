import {L,brand,kindLabel} from './text.js';
import {folio} from './folio.js';
import {storyText} from './desk.js';
import {widgetHTML} from './widgets.js';
import {fillForecast} from './forecast.js';

// Versión de lectura completa. Construir de nuevo los pasatiempos omite aciertos y anotaciones.
export async function printIssue(ctx,pages,lang,ink,button) {
  if(document.querySelector('.print-issue')) return;
  const print=document.createElement('main');
  print.className='print-issue'+(ink?' mono':'');
  print.lang=lang;
  print.inert=true;
  const stories=new Map(ctx.data.stories.filter(s=>ctx.publicView || s.status==='approved').map(s=>[s.id,s]));
  const t=(eu,es)=>L(eu,es,lang);
  const piece=id=>{
    if(id.startsWith('widget-'))return `<article class="widget-piece">${widgetHTML(id,lang)}</article>`;
    const story=stories.get(id);
    if(!story)throw Error('missing');
    return `<article class="story"><div class="kicker">${kindLabel(story.kind,lang)}</div>${storyText(story,lang,ctx)}</article>`;
  };
  const dispose=()=>{
    print.remove();
    window.removeEventListener('afterprint',dispose);
    if(button)button.disabled=false;
  };
  if(button)button.disabled=true;
  try {
    print.innerHTML=pages.map((ids,i)=>`<section class="leaf"><header>
      ${brand(ctx.data.identity)}${folio(ctx.data.issue,i,pages.length,lang,ctx.data.identity.school)}</header>
      ${ids.map(piece).join('')}</section>`).join('');
    print.querySelectorAll('article:has(.dialogue) .print').forEach(image=>image.closest('article').prepend(image));
    print.querySelectorAll('.ws-game .ws-title').forEach(title=>title.prepend(t('Hizki-zopa · ','Sopa de letras · ')));
    // El navegador puede reutilizar la imagen ya decodificada en pantalla incluso con no-store.
    // Una petición nueva obliga a comprobar la autorización vigente al imprimir.
    const stamp=String(Date.now());
    print.querySelectorAll('img[data-school-photo]').forEach(img=>{
      const url=new URL(img.src);
      url.searchParams.set('print',stamp);
      img.src=url.href;
    });
    document.body.append(print);
    await fillForecast(print);
    await document.fonts.ready;
    await Promise.all([...print.querySelectorAll('img')].map(async img=>{
      try { await img.decode(); }
      catch(error) {
        if(!img.hasAttribute('data-school-photo'))throw error;
        img.closest('figure.print')?.remove();
      }
    }));
    await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
    if(!button?.isConnected && button){dispose();return;}
    window.addEventListener('afterprint',dispose,{once:true});
    window.print();
    if(!window.matchMedia('print').matches) dispose();
  } catch {
    dispose();
    ctx.notify(t('Ezin izan dugu inprimatzeko bertsioa prestatu. Saiatu berriro.','No se ha podido preparar la impresión. Inténtalo otra vez.'),true);
  }
}
