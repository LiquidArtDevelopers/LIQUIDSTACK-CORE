// La cuadrícula CSS define los huecos. El DOM conserva el orden de lectura.
(() => {
  'use strict';

  const mounted = new WeakMap();

  function mount(root, onChange) {
    mounted.get(root)?.();
    const { gsap, Draggable, InertiaPlugin, Flip } = window;
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
    const events = new AbortController();
    const { signal } = events;
    const pieces = () => Array.from(root.children).filter(el => el.hasAttribute('data-piece'));
    const drags = [];
    let active, candidate, glide, flip;

    function updateButtons() {
      const list = pieces();
      list.forEach((piece, index) => {
        piece.querySelector('[data-back]').disabled = index === 0;
        piece.querySelector('[data-next]').disabled = index === list.length - 1;
        piece.querySelector('[data-drag]').disabled = list.length < 2;
      });
    }

    function highlight(piece) {
      if (candidate === piece) return;
      candidate?.classList.remove('is-target');
      candidate = piece;
      candidate?.classList.add('is-target');
    }

    // Utilizar el puntero y no el centro de la tarjeta. La principal puede
    // ocupar el doble de espacio que el destino, sobre todo en una tableta.
    function targetAt(drag) {
      const x = drag.pointerX - window.scrollX;
      const y = drag.pointerY - window.scrollY;
      return pieces().find(piece => {
        if (piece === drag.target) return false;
        const rect = piece.getBoundingClientRect();
        return x >= rect.left && x < rect.right && y >= rect.top && y < rect.bottom;
      });
    }

    // En el borde la tarjeta puede quedar inmóvil mientras el puntero sigue
    // recorriendo destinos. Actualizar solo durante el gesto, incluso al hacer scroll.
    function trackPointer() {
      if (active) highlight(targetAt(active));
    }

    function place(piece, target, focus) {
      flip?.progress(1);
      const list = pieces();
      const from = list.indexOf(piece);
      const to = list.indexOf(target);
      const move = from >= 0 && to >= 0 && from !== to;
      const state = !reduced.matches && Flip && Flip.getState(move ? list : [piece]);
      highlight(null);
      if (piece.classList.contains('is-dragging')) {
        piece.classList.remove('is-dragging');
        gsap.set(piece, { clearProps: 'transform' });
      }
      if (move) {
        root.insertBefore(piece, from < to ? target.nextSibling : target);
        // La hoja puede recomponer las columnas al mover una pieza ancha.
        // Flip debe medir la geometría final, tras aplicar los nuevos tamaños.
        onChange(pieces().map(item => item.dataset.piece));
        updateButtons();
        if (focus) {
          const button = focus.disabled ? piece.querySelector('[data-drag]') : focus;
          button.focus({ preventScroll: true });
          button.scrollIntoView({ block: 'nearest', inline: 'nearest' });
        }
      }
      if (state) {
        flip = Flip.from(state, { duration: move ? .36 : .22, ease: 'power3.out', scale: true });
      }
    }

    function cancel() {
      if (!active) return;
      const drag = active;
      gsap.ticker.remove(trackPointer);
      active = null;
      glide?.kill();
      glide = null;
      if (drag.isPressed) drag.endDrag();
      if (drag.target.classList.contains('is-dragging')) place(drag.target, null);
    }

    function drop() {
      if (active !== this) return;
      gsap.ticker.remove(trackPointer);
      if (this.pointerEvent?.type.endsWith('cancel')) return cancel();
      const target = targetAt(this);
      highlight(target);
      const finish = () => {
        active = glide = null;
        place(this.target, target);
      };
      if (reduced.matches || !target || !InertiaPlugin) return finish();

      // Frenar dentro del destino elegido. La velocidad nunca salta a otra casilla.
      const vx = InertiaPlugin.getVelocity(this.target, 'x');
      const vy = InertiaPlugin.getVelocity(this.target, 'y');
      if (Math.hypot(vx, vy) < 120) return finish();
      const rect = target.getBoundingClientRect();
      const x = this.pointerX - window.scrollX;
      const y = this.pointerY - window.scrollY;
      const axis = (value, velocity, min, max, gridMin, gridMax) => ({
        velocity: gsap.utils.clamp(-850, 850, velocity),
        min: Math.max(gridMin, value + min, value - 28),
        max: Math.min(gridMax, value + max, value + 28),
      });
      glide = gsap.to(this.target, {
        inertia: {
          x: axis(this.x, vx, rect.left - x, rect.right - x, this.minX, this.maxX),
          y: axis(this.y, vy, rect.top - y, rect.bottom - y, this.minY, this.maxY),
          duration: .1,
          preventOvershoot: true,
        },
        onComplete: finish,
      });
    }

    function moveWithButton(button, key) {
      if (!button || button.disabled || active) return;
      const piece = button.closest('[data-piece]');
      const list = pieces();
      const from = list.indexOf(piece);
      const to = key === 'Home' ? 0 : key === 'End' ? list.length - 1
        : from + (key === 'ArrowLeft' || key === 'ArrowUp' ? -1 : 1);
      if (from >= 0 && list[to] && from !== to) place(piece, list[to], button);
    }

    root.addEventListener('click', event => {
      const button = event.target.closest('[data-back],[data-next]');
      if (!button) return;
      event.preventDefault();
      moveWithButton(button, button.hasAttribute('data-back') ? 'ArrowLeft' : 'ArrowRight');
    }, { signal });
    root.addEventListener('keydown', event => {
      const handle = event.target.closest('[data-drag]');
      if (!handle || !['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key)) return;
      event.preventDefault();
      moveWithButton(handle, event.key);
    }, { signal });
    window.addEventListener('keydown', event => {
      if (active && event.key === 'Escape') {
        event.preventDefault();
        cancel();
      }
    }, { signal });
    window.addEventListener('blur', cancel, { signal });
    window.addEventListener('resize', cancel, { signal });

    updateButtons();
    if (gsap && Draggable && pieces().length > 1) {
      gsap.registerPlugin(...[Draggable, InertiaPlugin, Flip].filter(Boolean));
      for (const piece of pieces()) {
        const [drag] = Draggable.create(piece, {
          type: 'x,y',
          trigger: piece.querySelector('[data-drag]'),
          dragClickables: true,
          minimumMovement: 5,
          autoScroll: 1,
          edgeResistance: 1,
          zIndexBoost: false,
          onPressInit() {
            cancel();
            flip?.progress(1);
            const grid = root.getBoundingClientRect();
            const card = piece.getBoundingClientRect();
            this.vars.bounds = {
              minX: grid.left - card.left, maxX: grid.right - card.right,
              minY: grid.top - card.top, maxY: grid.bottom - card.bottom,
            };
            active = this;
          },
          onDragStart() {
            piece.classList.add('is-dragging');
            gsap.ticker.add(trackPointer);
          },
          onRelease() {
            if (active === this && !piece.classList.contains('is-dragging')) active = null;
          },
          onDragEnd: drop,
        });
        drags.push(drag);
      }
    }

    function cleanup() {
      if (signal.aborted) return;
      events.abort();
      cancel();
      flip?.progress(1);
      drags.forEach(drag => drag.revert());
      mounted.delete(root);
    }
    mounted.set(root, cleanup);
    return cleanup;
  }

  // La bandeja es una fuente de piezas. No se mueve el botón original ni se
  // añade una copia al periódico hasta soltar sobre la hoja.
  function mountShelf(tray, page, insert, slide) {
    const events=new AbortController();
    const {signal}=events;
    const source=event=>event.target.closest('[data-story-add]:enabled,[data-widget-add]:enabled');
    const key=button=>button.dataset.storyAdd ?? button.dataset.widgetAdd;
    const unavailable=button=>button.disabled || !tray.contains(button) || button.closest('[hidden]');
    let active, ghost, frame, swallow=false;

    function destination() {
      const {x,y}=active;
      // Si la barra flotante tapa la hoja, soltar sobre la barra cancela el gesto.
      const inside=page.contains(document.elementFromPoint(x,y));
      page.classList.toggle('shelf-target',inside);
      if(!inside)return -1;
      const cards=page.querySelectorAll('[data-piece]');
      for(let i=0;i<cards.length;i++){
        const r=cards[i].getBoundingClientRect();
        if(y<r.top)return i;
        if(y<r.bottom && x<=r.right)return y<r.top+r.height/2 ? i : i+1;
      }
      return cards.length;
    }

    function track() {
      if(!ghost)return;
      if(unavailable(active.button))return cancel();
      const {x,y}=active;
      const step=y<40?-9:y>innerHeight-40?9:0;
      if(step)window.scrollBy(0,step);
      ghost.style.transform=`translate3d(${x}px,${y}px,0) translate(-50%,-50%) rotate(-5deg)`;
      const index=destination();
      if(index!==active.index){
        page.querySelector('.insert-here')?.classList.remove('insert-here');
        page.querySelectorAll('[data-piece]')[index]?.classList.add('insert-here');
        active.index=index;
      }
      frame=requestAnimationFrame(track);
    }

    function cancel() {
      if(!active)return;
      cancelAnimationFrame(frame);
      const {button,pointerId}=active;
      active=null;
      if(button.hasPointerCapture(pointerId))button.releasePointerCapture(pointerId);
      ghost?.remove();
      ghost=null;
      page.classList.remove('shelf-target');
      page.querySelector('.insert-here')?.classList.remove('insert-here');
    }

    tray.addEventListener('click',event=>{
      const button=source(event);
      if(button && !unavailable(button) && !(swallow && event.detail))insert(key(button));
    },{signal});
    // Impedir que el arrastre nativo de una miniatura se lleve el puntero.
    tray.addEventListener('dragstart',event=>{
      if(source(event))event.preventDefault();
    },{signal});
    tray.addEventListener('pointerdown',event=>{
      const button=source(event);
      if(!button || unavailable(button) || event.button!==0 || !event.isPrimary || active)return;
      swallow=false;
      active={button,start:event,pointerId:event.pointerId,x:event.clientX,y:event.clientY};
      button.setPointerCapture(event.pointerId);
    },{signal});
    tray.addEventListener('pointermove',event=>{
      if(active?.pointerId!==event.pointerId)return;
      const {clientX:x,clientY:y}=event;
      if(!ghost){
        if(Math.hypot(active.x-x,active.y-y)<7)return;
        swallow=true;
        // El gesto horizontal recorre fichas. Arrastrar hacia la hoja conserva
        // el gesto de colocación, incluso al pasar después por otra columna.
        if(Math.abs(active.x-x)>1.25*Math.abs(active.y-y) && slide?.(active.start,event))return cancel();
        ghost=document.createElement('span');
        ghost.className='shelf-dragging';
        if(active.button.hasAttribute('data-story-add'))ghost.classList.add('story-ghost');
        ghost.setAttribute('aria-hidden','true');
        ghost.append(...Array.from(active.button.children,child=>child.cloneNode(true)));
        tray.append(ghost);
        frame=requestAnimationFrame(track);
      }
      active.x=x;
      active.y=y;
    },{signal});
    tray.addEventListener('pointerup',event=>{
      if(active?.pointerId!==event.pointerId)return;
      const {button}=active;
      active.x=event.clientX;
      active.y=event.clientY;
      const index=ghost && !unavailable(button)?destination():-1;
      cancel();
      if(index>=0)insert(key(button),index);
    },{signal});
    for(const name of ['pointercancel','lostpointercapture']){
      tray.addEventListener(name,event=>{if(event.pointerId===active?.pointerId)cancel();},{signal});
    }
    window.addEventListener('keydown',event=>{if(event.key==='Escape')cancel();},{signal});
    window.addEventListener('blur',cancel,{signal});
    window.addEventListener('resize',cancel,{signal});
    return ()=>{events.abort();cancel();};
  }

  window.SchoolPressPuzzle = { mount, mountShelf };
})();
