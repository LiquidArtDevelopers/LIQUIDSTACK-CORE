import gsap from 'gsap';
import ScrollTrigger from 'gsap/ScrollTrigger';
import ScrollSmoother from 'gsap/ScrollSmoother';
import { photoFrame, pointerRatio } from './_photoFrame.mjs';

const clamp = (value, min, max) => Math.min(max, Math.max(min, value));

const parseFloatSafe = (value, fallback) => {
  const parsed = Number.parseFloat(value);
  return Number.isFinite(parsed) ? parsed : fallback;
};

function initSkew(section) {
  const mediaButtons = Array.from(section.querySelectorAll('[data-skew-open]'));
  if (mediaButtons.length === 0) {
    return;
  }

  const targets = mediaButtons;
  const maxSkew = clamp(parseFloatSafe(section.dataset.skewMax, 20), 2, 40);
  const ease = clamp(parseFloatSafe(section.dataset.skewEase, 0.12), 0.02, 0.4);
  const returnEase = clamp(parseFloatSafe(section.dataset.skewReturn, 0.22), 0.02, 0.6);
  const factor = clamp(parseFloatSafe(section.dataset.skewFactor, 10), 6, 30);
  const direction = clamp(parseFloatSafe(section.dataset.skewDirection, -1), -1, 1) || -1;
  const inputIdleDelay = 120;

  const setters = targets.map((el) => gsap.quickSetter(el, 'skewY', 'deg'));
  gsap.set(targets, {
    transformOrigin: 'center',
    force3D: true,
    willChange: 'transform',
  });

  let currentSkew = 0;
  let targetSkew = 0;
  const smoother = ScrollSmoother.get && ScrollSmoother.get();
  const getScroll = smoother
    ? () => smoother.scrollTop()
    : ScrollTrigger.getScrollFunc
      ? ScrollTrigger.getScrollFunc(window)
      : () => window.pageYOffset || document.documentElement.scrollTop || 0;

  const isSectionVisible = () => {
    const rect = section.getBoundingClientRect();
    return rect.bottom > 0 && rect.top < window.innerHeight;
  };
  let lastScroll = getScroll();
  let lastTime = performance.now();
  let lastInputAt = lastTime;

  const markInput = () => {
    lastInputAt = performance.now();
  };

  const onKey = (event) => {
    const keys = ['ArrowDown', 'ArrowUp', 'PageDown', 'PageUp', 'Home', 'End', 'Space', ' '];
    if (keys.includes(event.key)) {
      markInput();
    }
  };

  const inputTarget = smoother && smoother.wrapper ? smoother.wrapper() : window;
  inputTarget.addEventListener('wheel', markInput, { passive: true });
  inputTarget.addEventListener('touchmove', markInput, { passive: true });
  inputTarget.addEventListener('touchstart', markInput, { passive: true });
  window.addEventListener('keydown', onKey);

  const tick = () => {
    const now = performance.now();
    const scrollPos = getScroll();
    const dt = Math.max(16, now - lastTime);
    const velocity = ((scrollPos - lastScroll) / dt) * 1000;
    lastScroll = scrollPos;
    lastTime = now;

    const inputIdle = now - lastInputAt > inputIdleDelay;

    if (isSectionVisible()) {
      if (inputIdle) {
        targetSkew = 0;
      } else {
        const next = clamp((velocity / factor) * direction, -maxSkew, maxSkew);
        targetSkew = next;
      }
    } else {
      targetSkew = 0;
    }

    const easing = targetSkew === 0 ? returnEase : ease;
    currentSkew += (targetSkew - currentSkew) * easing;
    setters.forEach((set) => set(currentSkew));
  };

  gsap.ticker.add(tick);
  return () => {
    gsap.ticker.remove(tick);
    inputTarget.removeEventListener('wheel', markInput);
    inputTarget.removeEventListener('touchmove', markInput);
    inputTarget.removeEventListener('touchstart', markInput);
    window.removeEventListener('keydown', onKey);
    setters.forEach(set => set(0));
  };
}

function initLightbox(section) {
  const lightbox = section.querySelector('[data-skew-lightbox]');
  const media = section.querySelector('[data-skew-lightbox-media]');
  const image = section.querySelector('[data-skew-lightbox-img]');
  const cursor = section.querySelector('[data-skew-cursor]');
  const openButtons = Array.from(section.querySelectorAll('[data-skew-open]'));

  if (!lightbox || !media || !image || !cursor || openButtons.length === 0) {
    return;
  }

  const parent = lightbox.parentNode;
  const next = lightbox.nextSibling;
  const controller = new AbortController();
  const options = { signal: controller.signal };
  const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
  if (!lightbox.dataset.portalized) {
    document.body.appendChild(lightbox);
    lightbox.dataset.portalized = 'true';
  }

  const zoom = clamp(parseFloatSafe(section.dataset.skewZoom, 1.1), 1, 1.3);
  let isOpen = false;
  let frame;
  let x = 0.5;
  let y = 0.5;
  let drag;
  let dragged = false;
  media.style.touchAction = 'none';
  Object.assign(image.style, {
    position: 'absolute', top: '0', left: '0', maxWidth: 'none', maxHeight: 'none', objectFit: 'cover',
  });

  const cursorX = gsap.quickTo(cursor, 'x', { duration: 0.18, ease: 'power3.out' });
  const cursorY = gsap.quickTo(cursor, 'y', { duration: 0.18, ease: 'power3.out' });
  const imageX = gsap.quickTo(image, 'x', { duration: 0.35, ease: 'power3.out' });
  const imageY = gsap.quickTo(image, 'y', { duration: 0.35, ease: 'power3.out' });

  const pan = (left, top, animate = true) => {
    x = clamp(left, 0, 1);
    y = clamp(top, 0, 1);
    if (!frame) return;
    if (animate && !reduced.matches) {
      imageX(-frame.dx * x);
      imageY(-frame.dy * y);
    } else {
      imageX.tween.pause();
      imageY.tween.pause();
      gsap.set(image, { x: -frame.dx * x, y: -frame.dy * y });
    }
  };

  // Dimensionar el elemento con el tamaño real de la foto en cover. Si se
  // recorta antes de desplazarlo, se pierden los extremos en el eje largo.
  const syncBounds = () => {
    if (!isOpen || !image.complete || !image.naturalWidth || !image.naturalHeight) return;
    const { width, height } = media.getBoundingClientRect();
    if (!width || !height) return;
    frame = photoFrame(width, height, image.naturalWidth, image.naturalHeight, zoom);
    image.style.width = frame.width + 'px';
    image.style.height = frame.height + 'px';
    pan(x, y, false);
  };

  const onPointerMove = event => {
    if (!isOpen) return;
    if (event.pointerType === 'mouse') {
      const rect = media.getBoundingClientRect();
      if (!rect.width || !rect.height) return;
      pan(pointerRatio(event.clientX - rect.left, rect.width), pointerRatio(event.clientY - rect.top, rect.height));
      cursorX(event.clientX);
      cursorY(event.clientY);
    } else if (frame && drag?.id === event.pointerId) {
      const dx = drag.left - event.clientX;
      const dy = drag.top - event.clientY;
      if (!dragged && Math.hypot(dx, dy) < 5) return;
      dragged = true;
      pan(frame.dx ? drag.x + dx / frame.dx : x, frame.dy ? drag.y + dy / frame.dy : y, false);
    }
  };

  const openLightbox = (button) => {
    const src = button.dataset.skewSrcFull || button.dataset.skewSrc || '';
    if (!src) {
      return;
    }
    const alt = button.dataset.skewAlt || '';
    const title = button.dataset.skewTitle || '';
    image.src = src;
    image.alt = alt || title;
    frame = null;
    x = y = 0.5;
    dragged = false;
    isOpen = true;
    lightbox.classList.add('is-open');
    lightbox.setAttribute('aria-hidden', 'false');
    document.body.classList.add('is-skew-gallery-open');
    gsap.set(cursor, { scale: 1, opacity: 1 });
    syncBounds();
  };

  const closeLightbox = (withShrink = false) => {
    if (!isOpen) {
      return;
    }
    isOpen = false;
    drag = null;
    const finalize = () => {
      lightbox.classList.remove('is-open');
      lightbox.setAttribute('aria-hidden', 'true');
      document.body.classList.remove('is-skew-gallery-open');
      gsap.set(cursor, { scale: 1 });
    };

    if (withShrink) {
      gsap.to(cursor, { scale: 0.6, duration: 0.15, ease: 'power2.out', onComplete: finalize });
      return;
    }
    finalize();
  };

  openButtons.forEach(button => {
    button.addEventListener('click', () => openLightbox(button), options);
  });

  lightbox.addEventListener('click', event => {
    const onCursor = cursor.contains(event.target);
    if (!onCursor && dragged) return;
    closeLightbox(onCursor && !reduced.matches);
  }, options);

  lightbox.addEventListener('pointerdown', event => {
    if (!event.isPrimary) return;
    dragged = false;
    if (event.pointerType === 'mouse' || !media.contains(event.target)) return;
    drag = { id: event.pointerId, left: event.clientX, top: event.clientY, x, y };
    media.setPointerCapture(event.pointerId);
  }, options);
  media.addEventListener('lostpointercapture', event => {
    if (drag?.id === event.pointerId) drag = null;
  }, options);
  lightbox.addEventListener('pointermove', onPointerMove, options);
  image.addEventListener('load', syncBounds, options);
  const resize = new ResizeObserver(syncBounds);
  resize.observe(media);
  window.addEventListener('keydown', event => {
    if (!isOpen) return;
    switch (event.key) {
      case 'Escape': closeLightbox(); break;
      case 'ArrowLeft': pan(x - 0.125, y); break;
      case 'ArrowRight': pan(x + 0.125, y); break;
      case 'ArrowUp': pan(x, y - 0.125); break;
      case 'ArrowDown': pan(x, y + 0.125); break;
      default: return;
    }
    event.preventDefault();
  }, options);

  return () => {
    controller.abort();
    resize.disconnect();
    gsap.killTweensOf([cursor, image]);
    if (lightbox.classList.contains('is-open')) {
      lightbox.classList.remove('is-open');
      lightbox.setAttribute('aria-hidden', 'true');
      document.body.classList.remove('is-skew-gallery-open');
    }
    parent.insertBefore(lightbox, next?.parentNode === parent ? next : null);
    delete lightbox.dataset.portalized;
  };
}

export default function initSectionSkewGallery01() {
  gsap.registerPlugin(ScrollTrigger, ScrollSmoother);
  const sections = Array.from(document.querySelectorAll('[data-skew-gallery]'));
  if (sections.length === 0) {
    return;
  }

  const prefersReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  const disposers = [];
  sections.forEach((section) => {
    if (section.dataset.skewInit === 'true') {
      return;
    }
    section.dataset.skewInit = 'true';

    const stopSkew = prefersReducedMotion ? null : initSkew(section);
    const stopLightbox = initLightbox(section);
    disposers.push(() => {
      stopSkew?.();
      stopLightbox?.();
      delete section.dataset.skewInit;
    });
  });
  return () => disposers.splice(0).forEach(dispose => dispose());
}
