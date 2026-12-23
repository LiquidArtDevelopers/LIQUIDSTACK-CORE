import gsap from 'gsap';
import ScrollTrigger from 'gsap/ScrollTrigger';

const ROOT = '[data-works-skew]';
const MOTION_QUERY = '(min-width: 800px) and (hover: hover) and (pointer: fine) and (prefers-reduced-motion: no-preference)';
const instances = new Map();
const clamp = (value, min, max) => Math.max(min, Math.min(max, value));
const number = (raw, fallback, min, max) => {
  const parsed = Number.parseFloat(raw);
  return Number.isFinite(parsed) ? clamp(parsed, min, max) : fallback;
};

function collectRoots(scope) {
  const result = [];
  if (scope?.matches?.(ROOT)) result.push(scope);
  scope?.querySelectorAll?.(ROOT).forEach(root => result.push(root));
  return [...new Set(result)];
}

function install(root) {
  const targets = [...root.querySelectorAll('[data-works-item]')].map(item => ({
    media: item.querySelector('[data-works-media]'),
    text: item.querySelector('[data-works-text]'),
  })).filter(item => item.media && item.text);
  if (!targets.length) return { destroy() {} };

  const matchMedia = gsap.matchMedia();
  const geometryListeners = new AbortController();
  let destroyed = false;
  let refreshFrame = null;
  const requestRefresh = () => {
    if (refreshFrame !== null || destroyed) return;
    refreshFrame = requestAnimationFrame(() => {
      refreshFrame = null;
      // A global refresh also remeasures the existing ScrollSmoother content height.
      if (!destroyed) ScrollTrigger.refresh();
    });
  };
  root.querySelectorAll('img').forEach(image => image.addEventListener('load', requestRefresh, { signal: geometryListeners.signal }));
  root.querySelectorAll('[data-works-services]').forEach(details => details.addEventListener('toggle', requestRefresh, { signal: geometryListeners.signal }));
  root.dataset.worksInit = 'true';
  root.dataset.worksMotion = 'static';

  matchMedia.add(MOTION_QUERY, () => {
    const all = targets.flatMap(item => [item.media, item.text]);
    const skewMax = number(root.dataset.worksSkewMax, 14, 0, 30);
    const factor = number(root.dataset.worksSkewFactor, 12, 6, 30);
    const textFactor = number(root.dataset.worksTextFactor, .5, 0, 1);
    const ease = number(root.dataset.worksEase, .12, .02, .4);
    const returnEase = number(root.dataset.worksReturn, .22, .02, .6);
    const mediaShift = number(root.dataset.worksMediaShift, 40, 0, 160);
    const textShift = number(root.dataset.worksTextShift, 220, 0, 500);
    const direction = number(root.dataset.worksDirection, -1, -1, 1);
    const listeners = new AbortController();
    let active = false;
    let tickInstalled = false;
    let lastInputAt = -Infinity;
    let skew = 0;
    let suppressTouch = false;
    let disposed = false;
    let trigger = null;
    root.dataset.worksMotion = 'active';
    gsap.set(all, { transformOrigin: 'center', force3D: true, willChange: 'transform' });
    const setters = targets.map(({ media, text }) => ({
      mediaSkew: gsap.quickSetter(media, 'skewY', 'deg'),
      textSkew: gsap.quickSetter(text, 'skewY', 'deg'),
      mediaY: gsap.quickSetter(media, 'y', 'px'),
      textY: gsap.quickSetter(text, 'y', 'px'),
    }));
    const setOffset = progress => {
      const shift = suppressTouch ? 0 : (progress - .5) * 2;
      setters.forEach(setter => {
        setter.mediaY(shift * mediaShift);
        setter.textY(shift * textShift);
      });
    };
    const tick = () => {
      if (disposed || !active) return;
      const hasRecentInput = performance.now() - lastInputAt < 180;
      const velocity = trigger?.getVelocity() || 0;
      const target = suppressTouch || !hasRecentInput ? 0 : clamp((velocity / factor) * direction, -skewMax, skewMax);
      skew += (target - skew) * (target === 0 ? returnEase : ease);
      if (Math.abs(skew) < .002 && target === 0) skew = 0;
      setters.forEach(setter => {
        setter.mediaSkew(skew);
        setter.textSkew(skew * textFactor);
      });
      if (skew === 0 && !hasRecentInput) stopTick();
    };
    const startTick = () => {
      if (active && !tickInstalled && !disposed) {
        tickInstalled = true;
        gsap.ticker.add(tick);
      }
    };
    const stopTick = () => {
      if (tickInstalled) {
        gsap.ticker.remove(tick);
        tickInstalled = false;
      }
    };
    const markInput = () => {
      suppressTouch = false;
      lastInputAt = performance.now();
      startTick();
    };
    const markKeyboard = event => {
      if (['ArrowDown', 'ArrowUp', 'PageDown', 'PageUp', 'Home', 'End', ' ', 'Space'].includes(event.key)) markInput();
    };
    const markTouch = () => {
      suppressTouch = true;
      skew = 0;
      stopTick();
      setters.forEach(setter => {
        setter.mediaSkew(0); setter.textSkew(0); setter.mediaY(0); setter.textY(0);
      });
    };
    window.addEventListener('wheel', markInput, { passive: true, signal: listeners.signal });
    window.addEventListener('keydown', markKeyboard, { signal: listeners.signal });
    window.addEventListener('touchstart', markTouch, { passive: true, signal: listeners.signal });
    trigger = ScrollTrigger.create({
      trigger: root,
      start: 'top bottom',
      end: 'bottom top',
      invalidateOnRefresh: true,
      onUpdate(self) { setOffset(self.progress); if (active) startTick(); },
      onRefresh(self) { setOffset(self.progress); },
      onToggle(self) {
        active = self.isActive;
        if (active) startTick(); else stopTick();
      },
    });
    active = trigger.isActive;
    setOffset(trigger.progress);
    if (active) startTick();

    return () => {
      disposed = true;
      listeners.abort();
      stopTick();
      trigger?.kill();
      root.dataset.worksMotion = 'static';
      // gsap.matchMedia reverts the animation context and restores preexisting styles.
    };
  });

  return {
    destroy() {
      if (destroyed) return;
      destroyed = true;
      geometryListeners.abort();
      if (refreshFrame !== null) cancelAnimationFrame(refreshFrame);
      matchMedia.revert();
      delete root.dataset.worksInit;
      delete root.dataset.worksMotion;
    },
  };
}

export default function initArtWorksSkew01(scope = document) {
  gsap.registerPlugin(ScrollTrigger);
  const roots = collectRoots(scope);
  const owned = roots.map(root => {
    let state = instances.get(root);
    if (!state) {
      state = install(root);
      instances.set(root, state);
    }
    return { root, state };
  });
  return () => {
    owned.forEach(({ root, state }) => {
      if (instances.get(root) !== state) return;
      state.destroy();
      instances.delete(root);
    });
  };
}

if (import.meta.hot) {
  import.meta.hot.dispose(() => {
    instances.forEach(state => state.destroy());
    instances.clear();
  });
}
