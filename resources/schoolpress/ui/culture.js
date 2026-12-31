import {h, L, icon, imageOptions} from './text.js';
import {album, bindAlbum} from './album.js';

const limit = 3;
const maxText = 6000;
const positions = {
  left: ['Ezkerrean', 'Izquierda'],
  top: ['Gainean', 'Encima'],
  center: ['Azpian', 'Debajo'],
  right: ['Eskuinean', 'Derecha']
};
const split = text => (text || '').split(/\r\n?|\n/);
const filledRows = lines => lines.flatMap((line, i) => line.trim() ? [i] : []);

// El servidor numera los párrafos con texto. En el cuaderno también hay renglones vacíos.
function restore(s, lines, catalog) {
  const rows = filledRows(lines);
  if (!Array.isArray(s.inlineImages)) return [];
  return s.inlineImages.filter(item => item && Object.hasOwn(catalog, item.image))
    .slice(0, limit).map(({image, after, align}) => ({
      image, row: rows[after] ?? rows.at(-1) ?? 0,
      align: Object.hasOwn(positions, align) ? align : 'center'
    }));
}

function photoMarkup(photo, catalog, slot, selected) {
  const [file, alt] = catalog[photo.image];
  const img = `<img data-school-photo src="${h(file)}" alt="${h(alt)}" draggable="false">`;
  if (slot === undefined) return `<figure class="culture-photo">${img}</figure>`;
  return `<button type="button" class="culture-photo" data-culture-photo="${slot}" aria-expanded="${selected}"
    aria-label="${L('Argazkia kokatu edo aldatu', 'Colocar o cambiar la foto')} · ${h(alt)}">
    ${img}<span>${icon('pen')}</span></button>`;
}

// Se utiliza el mismo flujo al escribir, revisar, leer e imprimir.
function compose(lines, photos, catalog, {editing = false, selected = -1, initial} = {}) {
  return lines.map((line, i) => {
    const group = photos.filter(photo => photo.row === i);
    const at = align => group.filter(photo => photo.align === align).map(photo => {
      const slot = editing ? photos.indexOf(photo) : undefined;
      return photoMarkup(photo, catalog, slot, selected === slot);
    }).join('');
    const side = align => {
      const strip = at(align);
      return strip ? `<div class="culture-${align}">${strip}</div>` : '';
    };
    const number = L(`${i+1}. paragrafoa`, `Párrafo ${i+1}`);
    const field = editing ? ` data-culture-text="${i}" contenteditable="plaintext-only" role="textbox"
      aria-label="${number}" aria-multiline="true" spellcheck="false"` : '';
    const photo = photos[selected];
    const controls = photo?.row === i ? photoTools(photo, selected, lines) : '';
    const below = photo?.align === 'center';
    const text = initial && i === 0 ? initial(line) : h(line);
    return `<div class="culture-paragraph">${below?'':controls}${at('top')}${side('left')}${side('right')}<p${field}>${text}</p>${at('center')}${below?controls:''}</div>`;
  }).join('');
}

export function cultureBody(s, lang, initial) {
  const catalog = imageOptions(lang);
  const lines = split(s.body).map(line => line.trim()).filter(Boolean);
  if (!lines.length) lines.push('');
  return `<div class="${initial?'tale':'culture-body'} prose">${compose(lines, restore(s, lines, catalog), catalog, {initial})}</div>`;
}

export function cultureEditor(s) {
  const chapter = s.kind === 'chapter';
  const hint = chapter ? L('Nor agertuko da? Zer gertatuko zaio?', '¿Quién aparece? ¿Qué le ocurre?') :
    L('Zer gustatu zaizu gehien? Nori gomendatuko zenioke?', '¿Qué te ha gustado más? ¿A quién se lo recomendarías?');
  return `<div class="culture-editor${chapter?' chapter-editor':''}">
    <h2>${chapter ? L('Idatzi kapitulua','Escribe el capítulo') : L('Zer iruditu zaizu?', '¿Qué te ha parecido?')}</h2>
    <div class="culture-tools">
      <button type="button" class="secondary" data-culture-add aria-haspopup="dialog">
        <img src="/assets/egunkaria/art/camera.svg" width="38" alt="">${L('Gehitu argazkia', 'Añadir foto')}
      </button>
      <span class="culture-count" aria-live="polite"></span>
      <small>${L('Sakatu paragrafo bat eta gehitu argazkia. Arrastatu edo sakatu mugitzeko.', 'Elige un párrafo y añade la foto. Arrástrala o tócala para moverla.')}</small>
    </div>
    <div class="culture-canvas" data-hint="${h(hint)}"></div>
  </div>`;
}

function positionIcon(align) {
  const side = align === 'left' || align === 'right';
  const picture = side ? 'M2 5 17 4 17 20 2 21Z' : 'M11 1 29 1 28 13 11 13Z';
  const text = side ? 'M22 6 38 6M22 12 35 12M22 18 38 18' : 'M3 17 37 17M3 22 32 22';
  return `<svg aria-hidden="true" viewBox="0 0 40 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8">
    <g transform="${align==='right'?'translate(40 0) scale(-1 1)':align==='center'?'translate(0 24) scale(1 -1)':''}">
      <path d="${picture}" fill="#f3be42"/><path d="${text}"/>
    </g></svg>`;
}

function neighbor(lines, row, direction) {
  for (let i=row+direction; i>=0 && i<lines.length; i+=direction) {
    if (lines[i].trim()) return i;
  }
  return row;
}

function photoTools(photo, index, lines) {
  const {row, align} = photo;
  const number = Math.max(1, filledRows(lines.slice(0,row+1)).length);
  return `<div class="culture-tool" data-culture-slot="${index}">
    <div class="culture-location">
      <button type="button" data-culture-action="previous" aria-label="${L('Aurreko paragrafora','Al párrafo anterior')}"
        ${neighbor(lines,row,-1)===row?'disabled':''}>${icon('down')}</button>
      <strong>${L(`${number}. paragrafoa`, `Párrafo ${number}`)}</strong>
      <button type="button" data-culture-action="next" aria-label="${L('Hurrengo paragrafora','Al párrafo siguiente')}"
        ${neighbor(lines,row,1)===row?'disabled':''}>${icon('down')}</button>
      <button type="button" data-culture-action="swap" aria-haspopup="dialog"><img src="/assets/egunkaria/art/camera.svg" width="26" alt=""> ${L('Aldatu','Cambiar')}</button>
      <button type="button" data-culture-action="remove">${icon('close')} ${L('Kendu','Quitar')}</button>
      <button type="button" data-culture-action="done">${icon('tick')} ${L('Egina','Listo')}</button>
    </div>
    <div class="culture-positions" role="group" aria-label="${L('Argazkiaren kokapena','Posición de la foto')}">
      ${Object.entries(positions).map(([key, label])=>`<button type="button" data-culture-action="${key}"
        aria-pressed="${align===key}">${positionIcon(key)}${L(...label)}</button>`).join('')}
    </div>
  </div>`;
}

// Los rangos del navegador usan unidades UTF-16, como slice y el límite de la noticia.
function offsets(field) {
  const selection = getSelection();
  if (!selection.rangeCount || !field.contains(selection.anchorNode)) return [0,0];
  const range = selection.getRangeAt(0);
  const prefix = range.cloneRange();
  prefix.selectNodeContents(field);
  prefix.setEnd(range.startContainer, range.startOffset);
  const start = prefix.toString().length;
  return [start, start + range.toString().length];
}

// Chrome usa un div con un br de relleno para las líneas vacías en ciertas inserciones.
// innerText contaría dos veces esa línea. Solo extraemos texto, nunca marcado.
function plainText(field) {
  if (!field.childElementCount) return field.textContent;
  return Array.from(field.childNodes, (node, i) => {
    if (node.nodeName==='BR') return node.nextSibling ? '\n' : '';
    const line = i && ['DIV','P'].includes(node.nodeName);
    return (line ? '\n' : '') + plainText(node);
  }).join('');
}

// Ensayar sobre la hoja real. El borrador y su autoguardado solo cambian al soltar.
function bindPhotoDrag(pad, lines, photos, commit, restore) {
  const bar = pad.parentElement.querySelector('.culture-tools');
  let gesture, tap;
  // En pantalla táctil el clic sintetizado puede perderse justo después de arrastrar
  // o alcanzar otra herramienta. Solo activar un toque que terminó sobre su propia foto.
  pad.addEventListener('touchend', e => {
    const picture = e.target.closest('[data-culture-photo]');
    if (!picture || !e.cancelable) return;
    e.preventDefault();
    if (tap===picture && !e.touches.length) picture.click();
    tap=null;
  }, {passive:false});
  pad.addEventListener('pointerdown', event => {
    tap=null;
    const picture = event.target.closest('[data-culture-photo]');
    if (!picture || !event.isPrimary || event.button !== 0 || gesture) return;
    const {pointerId:id, clientX:startX, clientY:startY} = event;
    const slot = Number(picture.dataset.culturePhoto);
    const controller = new AbortController();
    const {signal} = controller;
    gesture = controller;
    const startScroll = scrollY;
    const origin = photos[slot];
    let x=startX, y=startY, badge, target, frame, rows, fields;

    // Los párrafos no se reconstruyen mientras se arrastra. Mover la foto hace que
    // el navegador recomponga las líneas y deja su posición exacta a la vista.
    function preview(index, align) {
      if (target?.index===index && target.align===align) return;
      const field = fields[rows[index]];
      const line = field.parentElement;
      const oldTop = line.getBoundingClientRect().top;
      const previous = picture.parentElement;
      let box = line;
      const side = align==='left' || align==='right';
      if (side) {
        box = line.querySelector('.culture-'+align);
        if (!box) {
          box = document.createElement('div');
          box.className = 'culture-'+align;
          const right = align==='left' && line.querySelector('.culture-right');
          line.insertBefore(box, right || field);
        }
      }
      // Si hay más fotos en el mismo sitio, mantener el orden de lectura al recargar.
      const next = [...box.children].find(el => {
        const n = Number(el.dataset.culturePhoto);
        return n > slot && photos[n].align===align;
      });
      const before = !side && align==='top' ? line.querySelector('.culture-left,.culture-right,p') : null;
      box.insertBefore(picture, next || before);
      if (previous.matches('.culture-left,.culture-right') && !previous.children.length) previous.remove();
      pad.querySelector('.culture-target')?.classList.remove('culture-target');
      line.classList.add('culture-target');
      target = {index, row:rows[index], align};
      const number = L(`${index+1}. paragrafoa`, `Párrafo ${index+1}`);
      badge.lastChild.textContent = number+' · '+L(...positions[align]);
      // Quitar la foto de una línea anterior no debe desplazar el destino bajo el dedo.
      const shift = line.getBoundingClientRect().top - oldTop;
      if (shift) window.scrollBy(0, shift);
    }

    function update() {
      if (!pad.isConnected) return finish(false);
      const rect = pad.getBoundingClientRect();
      const edge = bar.getBoundingClientRect().bottom;
      const bottom = pad.lastElementChild.getBoundingClientRect().bottom;
      const inside = x>=rect.left-24 && x<=rect.right+24 && y>=Math.max(edge-8,rect.top-36) && y<=bottom+36;
      badge.classList.toggle('outside', !inside);
      if (!inside) {
        badge.lastChild.textContent = L('Askatu bertan behera uzteko','Suelta para cancelar');
        if (target) {
          pad.querySelector('.culture-target')?.classList.remove('culture-target');
          target = null;
        }
      } else {
        // Buscar la fila visible sin recorrer todo el cuaderno en cada fotograma.
        let lo=0, hi=rows.length-1;
        while (lo<hi) {
          const mid = (lo+hi)>>1;
          const a = fields[rows[mid]].parentElement.getBoundingClientRect();
          const b = fields[rows[mid+1]].parentElement.getBoundingClientRect();
          if (y < (a.bottom+b.top)/2) hi=mid;
          else lo=mid+1;
        }
        const text = fields[rows[lo]].getBoundingClientRect();
        const relative = (x-rect.left)/rect.width;
        const align = relative<.31?'left':relative>.69?'right':y<text.top+text.height/2?'top':'center';
        preview(lo,align);
      }
      const left = Math.max(6,Math.min(x-badge.offsetWidth/2,innerWidth-badge.offsetWidth-6));
      const top = y>edge+82 ? y-badge.offsetHeight-25 : y+25;
      badge.style.transform = `translate3d(${left}px,${top}px,0)`;
    }

    function scroll() {
      frame=0;
      if (!pad.isConnected) return finish(false);
      const rect = pad.getBoundingClientRect();
      const edge = bar.getBoundingClientRect().bottom;
      const speed = y>innerHeight-60 && pad.lastElementChild.getBoundingClientRect().bottom>innerHeight-12 ? y-innerHeight+60
        : y<edge+36 && rect.top<edge+12 ? y-edge-36 : 0;
      if (!speed || x<rect.left-24 || x>rect.right+24) return;
      const previous = scrollY;
      window.scrollBy(0, Math.sign(speed)*Math.min(14,Math.ceil(Math.abs(speed)/4)));
      if (scrollY!==previous) {
        update();
        frame=requestAnimationFrame(scroll);
      }
    }

    function move(e) {
      if (e.pointerId!==id) return;
      x=e.clientX;
      y=e.clientY;
      if (!badge) {
        if (Math.hypot(x-startX,y-startY)<(e.pointerType==='touch'?10:6)) return;
        pad.setPointerCapture(id);
        rows=filledRows(lines);
        if (!rows.length) rows.push(origin.row);
        fields=pad.querySelectorAll('[data-culture-text]');
        badge=document.createElement('div');
        badge.className='culture-drag-badge';
        badge.setAttribute('aria-hidden','true');
        badge.append(picture.querySelector('img').cloneNode(), document.createElement('span'));
        document.body.append(badge);
        // Evita saltos del documento cuando una imagen ancha pasa a ser lateral al final de la hoja.
        pad.style.minHeight=pad.offsetHeight+'px';
        picture.classList.add('culture-moving');
        pad.classList.add('culture-dragging');
      }
      update();
      if (!frame) frame=requestAnimationFrame(scroll);
    }

    function finish(apply) {
      controller.abort();
      gesture=null;
      cancelAnimationFrame(frame);
      if (!badge) return;
      badge.remove();
      pad.classList.remove('culture-dragging');
      picture.classList.remove('culture-moving');
      pad.querySelector('.culture-target')?.classList.remove('culture-target');
      pad.style.removeProperty('min-height');
      if (!pad.isConnected) return;
      if (apply && target) commit(slot, target);
      else {
        restore();
        window.scrollTo(0,startScroll);
      }
      pad.querySelector(`[data-culture-photo="${slot}"]`)?.focus({preventScroll:true});
    }

    window.addEventListener('pointermove', move, {signal});
    window.addEventListener('pointerup', e => {
      if (e.pointerId!==id) return;
      if (!badge && e.pointerType==='touch') tap=picture;
      if (badge && (e.clientX!==x || e.clientY!==y)) move(e);
      finish(true);
    }, {signal});
    window.addEventListener('pointercancel', e => { if (e.pointerId===id) finish(false); }, {signal});
    pad.addEventListener('lostpointercapture', e => {
      if (e.target===pad && e.pointerId===id) finish(false);
    }, {signal});
    window.addEventListener('blur', () => finish(false), {signal});
    window.addEventListener('keydown', e => {
      if (!badge) return;
      if (e.key==='Escape') finish(false);
      e.stopPropagation();
      e.preventDefault();
    }, {signal,capture:true});
  });
}

export function bindCulture(content, s, mark, ctx) {
  const editor = content.querySelector('.culture-editor');
  const pad = editor.querySelector('.culture-canvas');
  const add = editor.querySelector('[data-culture-add]');
  const count = editor.querySelector('.culture-count');
  const catalog = imageOptions();
  const lines = split(s.body);
  const photos = restore(s, lines, catalog);
  let row = 0;
  let selected = -1;

  function save() {
    const rows = filledRows(lines);
    s.body = lines.join('\n');
    s.inlineImages = photos.map(({image, row, align}) => ({
      image, after:Math.max(0, rows.findLastIndex(i=>i<=row)), align
    }));
    mark();
  }

  function render() {
    add.disabled = photos.length >= limit || !Object.keys(catalog).length;
    const total = `${photos.length} / ${limit}`;
    if (count.textContent !== total) count.textContent = total;
    pad.innerHTML = compose(lines, photos, catalog, {editing:true, selected});
    if (!lines[0]) pad.querySelector('[data-culture-text]').dataset.placeholder = pad.dataset.hint;
  }

  function setCaret(index, offset) {
    const field = pad.querySelector(`[data-culture-text="${index}"]`);
    field.focus({preventScroll:true});
    getSelection().collapse(field.firstChild || field, offset);
    const rect = getSelection().getRangeAt(0).getBoundingClientRect();
    const y = rect.height ? rect.top : field.getBoundingClientRect().top;
    const top = editor.querySelector('.culture-tools').getBoundingClientRect().bottom + 12;
    if (y < top || y > innerHeight - 36) window.scrollBy(0, y - Math.max(top, innerHeight/2));
  }

  function hideTools() {
    selected = -1;
    pad.querySelector('.culture-tool')?.remove();
    pad.querySelector('[aria-expanded=true]')?.setAttribute('aria-expanded','false');
  }

  function select(index, action) {
    selected = index;
    row = photos[index].row;
    render();
    const tools = pad.querySelector('.culture-tool');
    const control = tools.querySelector(`[data-culture-action="${action}"]:enabled`) || tools.querySelector('[aria-pressed=true]');
    control.focus({preventScroll:true});
    const target = pad.querySelector('[aria-expanded=true]');
    function reveal() {
      if (!target.isConnected || !tools.isConnected || !tools.contains(document.activeElement)) return;
      const view = target.getBoundingClientRect();
      const panel = tools.getBoundingClientRect();
      const top = Math.min(panel.top, view.top);
      const bottom = Math.max(panel.bottom, view.bottom);
      const bar = editor.querySelector('.culture-tools');
      const edge = parseFloat(getComputedStyle(bar).top) + bar.offsetHeight + 12;
      if (bottom-top > innerHeight-edge-12) {
        // En apaisado o con varias fotos, enseñar la imagen aunque no quepa toda la fila.
        if (view.bottom > innerHeight-12 || view.top < edge) window.scrollBy(0,view.top-edge);
      } else if (bottom > innerHeight-12) window.scrollBy(0, bottom-innerHeight+12);
      else if (top < edge) window.scrollBy(0, top-edge);
    }
    reveal();
    const image = target.querySelector('img');
    if (!image.complete) image.addEventListener('load', reveal, {once:true});
  }

  function choose(index) {
    const current = photos[index];
    const view = {};
    const dialog = ctx.modal(`<h2 id="modal-heading">${L('Aukeratu argazki bat','Elige una foto')}</h2>${album()}`, 'culture-gallery');
    bindAlbum(dialog, view, current?.image || '', 'culture', image => {
      if (!Object.hasOwn(catalog, image)) return;
      if (current) current.image = image;
      else if (photos.length < limit) {
        // Al pulsar una línea de separación, la foto queda entre los dos párrafos.
        const rows = filledRows(lines);
        const target = rows.findLast(i=>i<=row) ?? rows[0] ?? row;
        photos.push({image, row:target, align:target>row?'top':'center'});
      }
      dialog.close();
      select(index);
      save();
    });
  }

  add.onclick = () => choose(photos.length);
  bindPhotoDrag(pad, lines, photos, (index, target) => {
    const photo = photos[index];
    const changed = photo.row!==target.row || photo.align!==target.align;
    hideTools();
    row=photo.row=target.row;
    photo.align=target.align;
    if (changed) save();
  }, render);
  pad.addEventListener('focusin', e => {
    if (!e.target.hasAttribute('data-culture-text')) return;
    row = Number(e.target.dataset.cultureText);
    if (selected !== -1) {
      // Ocultar el panel no debe mover la línea que acaba de tocarse.
      const top = e.target.getBoundingClientRect().top;
      hideTools();
      window.scrollBy(0, e.target.getBoundingClientRect().top-top);
    }
  });
  pad.onclick = event => {
    const image = event.target.closest('[data-culture-photo]');
    if (image) {
      const index = Number(image.dataset.culturePhoto);
      if (index === selected) hideTools();
      else select(index);
      return;
    }
    const button = event.target.closest('[data-culture-action]');
    if (!button || button.disabled) return;
    const action = button.dataset.cultureAction;
    const photo = photos[selected];
    if (action === 'swap') return choose(selected);
    if (action === 'done') {
      hideTools();
      setCaret(row, lines[row].length);
      return;
    }
    if (action === 'remove') {
      photos.splice(selected, 1);
      selected = -1;
      render();
      setCaret(row, lines[row].length);
    } else {
      if (Object.hasOwn(positions, action)) photo.align = action;
      else photo.row = neighbor(lines, row, action === 'next' ? 1 : -1);
      select(selected, action);
    }
    save();
  };

  function full() {
    ctx.notify(L('Testua luzeegia da. Gehienez 6.000 karaktere.', 'El texto supera el límite de 6000 caracteres.'), true);
  }

  // Las inserciones y uniones conservan el anclaje de las fotos. Al escribir, el cursor es nativo.
  function insert(text, start, end) {
    const original = lines[row];
    const parts = split(text);
    const shift = parts.length - 1;
    if (lines.join('\n').length - (end-start) + text.length > maxText) return full();
    parts[0] = original.slice(0,start) + parts[0];
    const offset = parts.at(-1).length;
    parts[shift] += original.slice(end);
    lines.splice(row, 1, ...parts);
    for (const photo of photos) {
      if (photo.row > row || (photo.row === row && !start && original.slice(end).trim())) photo.row += shift;
    }
    render();
    setCaret(row + shift, offset);
    save();
  }

  function join(index) {
    const offset = lines[index-1].length;
    lines[index-1] += lines[index];
    lines.splice(index, 1);
    photos.forEach(photo => { if (photo.row >= index) photo.row--; });
    render();
    setCaret(index-1, offset);
    save();
  }

  // Deja que el navegador se mueva dentro del párrafo y conecta solo sus extremos.
  function vertical(field, direction) {
    const target = field.parentElement[direction<0?'previousElementSibling':'nextElementSibling']
      ?.querySelector('[data-culture-text]');
    if (!target) return false;
    const line = parseFloat(getComputedStyle(field).lineHeight);
    const box = field.getBoundingClientRect();
    const caret = getSelection().getRangeAt(0).getBoundingClientRect();
    if (caret.height && (direction<0 ? caret.top-box.top : box.bottom-caret.bottom) >= line) return false;
    const next = target.getBoundingClientRect();
    const y = direction<0 ? next.bottom-line/2 : next.top+line/2;
    const point = document.caretPositionFromPoint?.(caret.x, y);
    const offset = point && target.contains(point.offsetNode) ? point.offset :
      (direction<0 ? lines[row-1].length : 0);
    setCaret(row+direction, offset);
    return true;
  }

  function editKey(event, key) {
    const field = event.target;
    if (!field.hasAttribute('data-culture-text') || event.isComposing) return;
    const [start,end] = offsets(field);
    if (key === 'Enter') {
      event.preventDefault();
      insert('\n', start, end);
      return;
    }
    if (start!==end || event.shiftKey) return;
    if (key==='ArrowUp' || key==='ArrowDown') {
      if (vertical(field, key==='ArrowUp' ? -1 : 1)) event.preventDefault();
    } else if (row && !start && ['Backspace','ArrowLeft'].includes(key)) {
      event.preventDefault();
      if (key==='Backspace') join(row);
      else setCaret(row-1, lines[row-1].length);
    } else if (row < lines.length-1 && end===lines[row].length && ['Delete','ArrowRight'].includes(key)) {
      event.preventDefault();
      if (key==='Delete') join(row+1);
      else setCaret(row+1, 0);
    }
  }

  pad.onkeydown = event => {
    if (event.key === 'Escape' && selected >= 0) {
      const image = pad.querySelector('[aria-expanded=true]');
      hideTools();
      image.focus();
    } else if (['Enter','Backspace','Delete','ArrowLeft','ArrowRight','ArrowUp','ArrowDown'].includes(event.key)) {
      editKey(event, event.key);
    }
  };

  // Los teclados virtuales pueden emitir beforeinput sin enviar antes una tecla.
  pad.onbeforeinput = event => {
    const key = {insertParagraph:'Enter', insertLineBreak:'Enter', deleteContentBackward:'Backspace', deleteContentForward:'Delete'}[event.inputType];
    if (key) editKey(event, key);
  };
  pad.onpaste = event => {
    event.preventDefault();
    const text = event.clipboardData?.getData('text/plain');
    if (text && event.target.hasAttribute('data-culture-text')) insert(text.replace(/\r\n?/g,'\n'), ...offsets(event.target));
  };
  pad.ondrop = event => event.preventDefault();
  pad.oninput = event => {
    const field = event.target;
    if (!field.hasAttribute('data-culture-text')) return;
    const text = plainText(field);
    if (lines.join('\n').length - lines[row].length + text.length > maxText) {
      const [end] = offsets(field);
      field.textContent = lines[row];
      setCaret(row, Math.min(end, lines[row].length));
      return full();
    }
    if (/[\r\n]/.test(text)) return insert(text,0,lines[row].length);
    lines[row] = text;
    if (text) delete field.dataset.placeholder;
    else if (!row) field.dataset.placeholder = pad.dataset.hint;
    save();
  };
  render();
}
