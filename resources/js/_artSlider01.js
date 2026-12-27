import gsap from 'gsap';
import {Draggable, InertiaPlugin} from 'gsap/all';
import initGallery from './_artSlider01Gallery.js';

const instances = new WeakMap();

function initLoop(root, gallery = false) {
  const track = root.querySelector('.artSlider01-track');
  const slides = [...root.querySelectorAll('.artSlider01-card')];
  const prevButton = root.querySelector('.artSlider01-nav .prev');
  const nextButton = root.querySelector('.artSlider01-nav .next');
  if (!track || slides.length < 2 || !prevButton || !nextButton) return () => {};

  gsap.registerPlugin(Draggable, InertiaPlugin);

  // Original artSlider01 algorithm. Only DOM ownership and
  // teardown are scoped, since a global footer can coexist with another slider.
  const slideDelay = 6;
  const slideDuration = 2;
  const wrap = true;
  const progressWrap = gsap.utils.wrap(0, 1);
  const numSlides = slides.length;
  const originalTrackStyle = track.getAttribute('style');
  const originalStyles = slides.map(slide => slide.getAttribute('style'));
  const wasReady = root.hasAttribute('data-art-slider-ready');
  root.setAttribute('data-art-slider-ready', '');

  gsap.set(slides, {xPercent: i => i * 100});
  const wrapX = gsap.utils.wrap(-100, (numSlides - 1) * 100);
  const animation = gsap.to(slides, {
    xPercent: '+=' + (numSlides * 100),
    duration: 1,
    ease: 'none',
    paused: true,
    repeat: -1,
    modifiers: {xPercent: wrapX},
  });

  const proxy = document.createElement('div');
  let disposed = false;
  let slideAnimation = gsap.to({}, {});
  let slideWidth = 0;
  let wrapWidth = 0;

  const draggable = new Draggable(proxy, {
    trigger: track,
    ...(gallery ? { dragClickables: true, minimumMovement: 6 } : {}),
    inertia: true,
    type: 'x',
    onPress: updateDraggable,
    onDrag: updateProgress,
    onThrowUpdate: updateProgress,
    snap: {x: snapX},
  });

  const timer = gsap.delayedCall(slideDelay, autoPlay);
  const previous = () => animateSlides(1);
  const next = () => animateSlides(-1);
  prevButton.addEventListener('click', previous);
  nextButton.addEventListener('click', next);
  window.addEventListener('resize', resize);
  window.addEventListener('load', resize);
  resize();
  // Captions can change height after translation, inline editing or font load.
  // Updating only the height leaves the current drag and its inertia intact.
  const observer = typeof ResizeObserver === 'function' ? new ResizeObserver(() => {
    if (disposed) return;
    if (slideWidth !== slides[0].offsetWidth) resize();
    else syncHeight();
  }) : null;
  slides.forEach(slide => observer?.observe(slide));

  function autoPlay() {
    if (draggable.isPressed || draggable.isDragging || draggable.isThrowing) {
      timer.restart(true);
    } else {
      animateSlides(-1);
    }
  }

  function animateSlides(direction) {
    timer.restart(true);
    slideAnimation.kill();
    const x = snapX(gsap.getProperty(proxy, 'x') + direction * slideWidth);
    slideAnimation = gsap.to(proxy, {
      x,
      duration: slideDuration,
      onUpdate: updateProgress,
    });
  }

  function updateDraggable() {
    timer.restart(true);
    slideAnimation.kill();
    this.update();
  }

  function updateProgress() {
    const progress = (gsap.getProperty(proxy, 'x') / wrapWidth) || 0;
    animation.progress(progressWrap(progress));
  }

  function snapX(value) {
    const snapped = gsap.utils.snap(slideWidth, value);
    return wrap ? snapped : gsap.utils.clamp(-slideWidth * (numSlides - 1), 0, snapped);
  }

  function syncHeight() {
    const height = Math.max(...slides.map(slide => slide.offsetHeight));
    if (height && track.style.height !== height + 'px') track.style.height = height + 'px';
  }

  function resize() {
    syncHeight();
    if (!slides[0].offsetWidth) return;
    const norm = (gsap.getProperty(proxy, 'x') / wrapWidth) || 0;
    slideWidth = slides[0].offsetWidth;
    wrapWidth = slideWidth * numSlides;
    if (!wrap) draggable.applyBounds({minX: -slideWidth * (numSlides - 1), maxX: 0});
    gsap.set(proxy, {x: norm * wrapWidth});
    animateSlides(0);
    slideAnimation.progress(1);
  }

  const cleanup = () => {
    if (disposed) return;
    disposed = true;
    observer?.disconnect();
    prevButton.removeEventListener('click', previous);
    nextButton.removeEventListener('click', next);
    window.removeEventListener('resize', resize);
    window.removeEventListener('load', resize);
    timer.kill(); slideAnimation.kill(); animation.kill(); draggable.kill();
    gsap.killTweensOf(proxy);
    originalTrackStyle === null ? track.removeAttribute('style') : track.setAttribute('style', originalTrackStyle);
    slides.forEach((slide, index) => originalStyles[index] === null ? slide.removeAttribute('style') : slide.setAttribute('style', originalStyles[index]));
    if (!wasReady) root.removeAttribute('data-art-slider-ready');
  };
  return cleanup;
}

function initInstance(root) {
  instances.get(root)?.();
  const dispose = root.matches?.('.artSlider01--gallery')
    ? initGallery(root, () => initLoop(root, true))
    : initLoop(root);
  const cleanup = () => {
    if (instances.get(root) !== cleanup) return;
    instances.delete(root);
    dispose();
  };
  instances.set(root, cleanup);
  return cleanup;
}

export default function initArtSlider01(scope = document) {
  const roots = [...scope.querySelectorAll('.artSlider01')];
  if (scope.matches?.('.artSlider01')) roots.unshift(scope);
  const cleanups = roots.map(initInstance);
  return () => cleanups.forEach(cleanup => cleanup());
}
