import gsap from 'gsap';
import { Draggable } from 'gsap/all';

// Al parar artSlider01 se destruye también su Draggable. En pausa usamos
// el patrón de moduleGlassCards01 para arrastrar la misma pista sin autoplay.
function enableManualDrag(track, reduced) {
  gsap.registerPlugin(Draggable);
  const proxy = document.createElement('div');
  let origin;
  const [drag] = Draggable.create(proxy, {
    type: 'x',
    trigger: track,
    dragClickables: true,
    minimumMovement: 6,
    onPress() { origin = track.scrollLeft; },
    onDragStart() { track.setAttribute('data-dragging', ''); },
    onDrag() { track.scrollLeft = origin + this.startX - this.x; },
    onDragEnd() {
      track.removeAttribute('data-dragging');
      const step = track.firstElementChild?.offsetWidth;
      if (!step) return;
      const distance = this.startX - this.x;
      const current = Math.round(origin / step);
      let destination = Math.round((origin + distance) / step);
      if (destination === current && Math.abs(distance) >= Math.min(60, step / 5)) {
        destination += Math.sign(distance);
      }
      track.scrollTo({ left: destination * step, behavior: reduced.matches ? 'instant' : 'smooth' });
    },
  });
  return () => {
    drag.kill();
    track.removeAttribute('data-dragging');
  };
}

export default function initGallery(root, startLoop) {
  const track = root.querySelector('.artSlider01-track');
  if (!track) return () => {};
  const slides = [...track.querySelectorAll('.artSlider01-card')];
  if (slides.length < 2) return initPhotoViewer(root, track);
  const playback = root.querySelector('.artSlider01-playback');
  const previous = root.querySelector('.artSlider01-nav .prev');
  const next = root.querySelector('.artSlider01-nav .next');
  const [pause, play] = playback?.querySelectorAll('span') ?? [];
  if (!play || !pause || !previous || !next) return initPhotoViewer(root, track);
  const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
  const controller = new AbortController();
  const options = { signal: controller.signal };
  let stopSlider;
  let stopManualDrag;
  let viewing = false;
  let paused = false;
  let resume = false;

  // GSAP mueve las fotos en bucle sin cambiar el orden del DOM. Conservamos
  // la primera foto visible al intercambiar GSAP y el desplazamiento nativo.
  function leadingPhoto() {
    const left = track.getBoundingClientRect().left;
    const distance = slide => Math.abs(slide.getBoundingClientRect().left - left);
    return slides.reduce((best, slide) => distance(slide) < distance(best) ? slide : best);
  }
  function startAt(photo) {
    if (track.firstElementChild !== photo) {
      const start = slides.indexOf(photo);
      track.append(...slides.slice(start), ...slides.slice(0, start));
    }
    track.scrollTo({ left: 0, behavior: 'instant' });
  }
  function setPlayback(active) {
    if (active && !stopSlider) {
      stopManualDrag?.();
      stopManualDrag = null;
      startAt(leadingPhoto());
      stopSlider = startLoop();
    } else if (!active && !stopManualDrag) {
      if (stopSlider) {
        const current = leadingPhoto();
        stopSlider();
        stopSlider = null;
        if (!track.contains(document.activeElement)) startAt(current);
      }
      stopManualDrag = enableManualDrag(track, reduced);
    }
    pause.hidden = !active;
    play.hidden = active;
    playback.hidden = reduced.matches;
  }
  function move(direction) {
    if (stopSlider) return;
    const last = track.scrollWidth - track.clientWidth;
    const position = track.scrollLeft;
    const target = direction > 0 && position >= last - 1 ? 0
      : direction < 0 && position <= 1 ? last
        : position + direction * slides[0].offsetWidth;
    track.scrollTo({ left: target, behavior: reduced.matches ? 'instant' : 'smooth' });
  }
  root.setAttribute('data-art-gallery-controls', '');
  const stopViewer = initPhotoViewer(root, track, open => {
    viewing = open;
    if (open) {
      resume = Boolean(stopSlider);
      setPlayback(false);
    } else if (resume && !reduced.matches) {
      setPlayback(true);
    }
  });
  previous.addEventListener('click', () => move(-1), options);
  next.addEventListener('click', () => move(1), options);
  playback.addEventListener('click', () => {
    paused = Boolean(stopSlider);
    setPlayback(!paused && !reduced.matches && !viewing);
  }, options);
  track.addEventListener('focusin', event => {
    if (viewing || !event.target.matches(':focus-visible')) return;
    paused = true;
    setPlayback(false);
    const card = event.target.closest('.artSlider01-card');
    if (card) track.scrollLeft = card.offsetLeft;
  }, options);
  reduced.addEventListener('change', () => setPlayback(!paused && !viewing && !reduced.matches), options);
  setPlayback(!reduced.matches);
  return () => {
    controller.abort();
    resume = false;
    stopViewer();
    stopSlider?.();
    stopManualDrag?.();
    startAt(slides[0]);
    playback.hidden = true;
    root.removeAttribute('data-art-gallery-controls');
  };
}

// El recorrido incluye todo el recorte de la foto, incluso con una foto
// vertical en una pantalla panorámica. El pequeño aumento permite mover ambos ejes.
export function photoFrame(width, height, photoWidth, photoHeight) {
  const scale = 1.08 * Math.max(width / photoWidth, height / photoHeight);
  const w = Math.ceil(photoWidth * scale);
  const h = Math.ceil(photoHeight * scale);
  return { width: w, height: h, dx: w - width, dy: h - height };
}

const clamp = value => Math.max(0, Math.min(1, value));
// Alcanzar el borde de la imagen antes de que el ratón salga del visor.
const pointerRatio = (value, size) => (value / size - .04) / .92;

export function initPhotoViewer(root, track, onChange = () => {}) {
  const dialog = root.querySelector('.artSlider01-viewer');
  const close = dialog?.querySelector('.artSlider01-close');
  if (!dialog?.showModal || !close) return () => {};
  const controller = new AbortController();
  const options = { signal: controller.signal };
  const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
  const photo = document.createElement('img');
  photo.draggable = false;
  dialog.prepend(photo);
  const tween = { duration: .3, ease: 'power3.out' };
  const moveX = gsap.quickTo(photo, 'x', tween);
  const moveY = gsap.quickTo(photo, 'y', tween);
  let opener, frame, touch;
  let x, y;

  function pan(left, top, animate = true) {
    x = clamp(left);
    y = clamp(top);
    const targetX = -x * frame.dx;
    const targetY = -y * frame.dy;
    if (animate && !reduced.matches) {
      moveX(targetX);
      moveY(targetY);
    } else {
      moveX.tween.pause();
      moveY.tween.pause();
      gsap.set(photo, { x: targetX, y: targetY });
    }
  }
  function fit() {
    if (!dialog.open || !opener) return;
    const thumb = opener.querySelector('img');
    if (!dialog.clientWidth || !dialog.clientHeight) return;
    frame = photoFrame(dialog.clientWidth, dialog.clientHeight,
      photo.naturalWidth || Number(thumb.getAttribute('width')),
      photo.naturalHeight || Number(thumb.getAttribute('height')));
    gsap.set(photo, { width: frame.width, height: frame.height });
    pan(x, y, false);
  }
  function restore() {
    if (!opener) return;
    moveX.tween.pause();
    moveY.tween.pause();
    photo.removeAttribute('src');
    opener.focus({ preventScroll: true });
    opener = touch = frame = null;
    onChange(false);
  }
  track.addEventListener('click', event => {
    if (event.defaultPrevented || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const link = event.target.closest('a[href]');
    const thumb = link?.querySelector('img');
    if (!thumb || Number(thumb.getAttribute('width')) <= 0 || Number(thumb.getAttribute('height')) <= 0) return;
    event.preventDefault();
    if (opener) return;
    opener = link;
    photo.alt = thumb.alt;
    photo.src = thumb.getAttribute('src') || link.href;
    x = y = .5;
    dialog.showModal();
    fit();
    onChange(true);
  }, options);
  close.addEventListener('click', () => dialog.close(), options);
  dialog.addEventListener('close', restore, options);
  photo.addEventListener('load', fit, options);
  window.addEventListener('resize', fit, options);
  dialog.addEventListener('pointerdown', event => {
    if (!frame || event.pointerType === 'mouse' || event.target !== photo || !event.isPrimary) return;
    touch = { id: event.pointerId, left: event.clientX, top: event.clientY, x, y };
    photo.setPointerCapture(event.pointerId);
  }, options);
  dialog.addEventListener('lostpointercapture', () => { touch = null; }, options);
  dialog.addEventListener('pointermove', event => {
    if (!frame) return;
    if (touch?.id === event.pointerId) {
      pan(touch.x + (touch.left - event.clientX) / frame.dx,
        touch.y + (touch.top - event.clientY) / frame.dy, false);
    } else if (event.pointerType === 'mouse' && !touch) {
      pan(pointerRatio(event.clientX, dialog.clientWidth), pointerRatio(event.clientY, dialog.clientHeight));
    }
  }, options);
  dialog.addEventListener('keydown', event => {
    const step = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[event.key];
    if (!frame || !step) return;
    event.preventDefault();
    pan(x + step[0] * .1, y + step[1] * .1);
  }, options);
  return () => {
    controller.abort();
    if (dialog.open) dialog.close();
    restore();
    moveX.tween.kill();
    moveY.tween.kill();
    photo.remove();
  };
}
