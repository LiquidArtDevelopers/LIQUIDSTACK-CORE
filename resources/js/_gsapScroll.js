import gsap from 'gsap';
import ScrollTrigger from 'gsap/ScrollTrigger';
import ScrollSmoother from 'gsap/ScrollSmoother';

gsap.registerPlugin(ScrollTrigger, ScrollSmoother);

// Impide el salto nativo antes de que ScrollSmoother controle la posición.
// La URL se restaura en cuanto el smoother existe; el scroll espera al layout.
const initialHash = window.location.hash;

if (initialHash) {
  window.history.replaceState(
    window.history.state,
    "",
    `${window.location.pathname}${window.location.search}`,
  );
}

const reducedMotionQuery = window.matchMedia("(prefers-reduced-motion: reduce)");
const defaultSmoothDuration = 2;

// 1. Inicialización de ScrollSmoother
const smoother = ScrollSmoother.create({
  // smooth: 0.8,
  // speed: 0,
  // effects: true
  wrapper: "#smooth-wrapper",
  content: "#smooth-content",
  smooth: reducedMotionQuery.matches ? 0 : defaultSmoothDuration,
  effects: true,
});

if (initialHash) {
  window.history.replaceState(
    window.history.state,
    '',
    `${window.location.pathname}${window.location.search}${initialHash}`,
  );
}

/**
 * Evita que el navegador y ScrollSmoother suavicen el mismo scroll a la vez.
 */
function disableNativeSmoothScroll() {
  const scrollingElements = [
    document.documentElement,
    document.body,
    smoother.wrapper(),
  ];

  scrollingElements.forEach((element) => {
    element.style.setProperty("scroll-behavior", "auto", "important");
  });
}

// Keep native scroll immediate when reduced motion is enabled, including later changes.
const syncReducedMotion = () => {
  // smooth() changes only the scrub duration. Switch the wrapper between
  // fixed and flow layout too, otherwise an anchor can scroll twice or freeze.
  const y = window.scrollY;
  const duration = reducedMotionQuery.matches || ScrollTrigger.isTouch === 1 ? 0 : defaultSmoothDuration;
  smoother.smooth(duration);
  smoother.wrapper(smoother.wrapper());
  if (!duration) gsap.set(smoother.content(), {clearProps: 'transform'});
  ScrollTrigger.refresh();
  smoother.scrollTo(y, false);
};
if (typeof reducedMotionQuery.addEventListener === 'function') {
  reducedMotionQuery.addEventListener('change', syncReducedMotion);
} else {
  reducedMotionQuery.addListener(syncReducedMotion);
}
if (import.meta.hot) {
  import.meta.hot.dispose(() => {
    if (typeof reducedMotionQuery.removeEventListener === 'function') {
      reducedMotionQuery.removeEventListener('change', syncReducedMotion);
    } else {
      reducedMotionQuery.removeListener(syncReducedMotion);
    }
  });
}

/**
 * Busca el elemento indicado por un hash, incluido un identificador codificado.
 * Si el hash no es válido, devuelve null.
 */
function getHashTarget(hash) {
  if (!hash || hash === "#") {
    return null;
  }

  const rawId = hash.slice(1);
  let decodedId = rawId;

  try {
    decodedId = decodeURIComponent(rawId);
  } catch {
    //Si no encontramos hash solo atrapamos la excepción
  }

  return document.getElementById(decodedId) ?? document.getElementById(rawId);
}

/** Devuelve el hash únicamente cuando el enlace pertenece a esta misma página. */
function getSamePageHash(link) {
  const destination = new URL(link.href, window.location.href);
  const isSamePage =
    destination.origin === window.location.origin
    && destination.pathname === window.location.pathname
    && destination.search === window.location.search;

  return isSamePage ? destination.hash : null;
}

/** Indica si el usuario pretende abrir el enlace de otra forma. */
function isModifiedClick(event) {
  return event.button !== 0
    || event.metaKey
    || event.ctrlKey
    || event.shiftKey
    || event.altKey;
}

function scrollToAnchor(target, initial = false) {
  if (!smoother) return;
  disableNativeSmoothScroll();
  if (initial) ScrollTrigger.refresh();

  // El índice de lectura reserva espacio para la cabecera fija en CSS.
  const margin = target.closest('.artBlogArticle01-reading')
    ? Number.parseFloat(window.getComputedStyle(target).scrollMarginTop)
    : 0;
  const offset = Number.isFinite(margin) && margin > 0 ? margin : 0;
  if (initial && Math.abs(target.getBoundingClientRect().top - offset) <= 1) return;

  if (offset && reducedMotionQuery.matches) {
    // Sin suavizado, el salto nativo ya tiene en cuenta scroll-margin-top.
    target.scrollIntoView({ block: 'start', behavior: 'instant' });
    return;
  }
  smoother.scrollTo(target, !reducedMotionQuery.matches, offset ? `top ${offset}px` : 'top top');
}

/** Manejador unificado para los clics en los enlaces/botones internos con '#' */
function handleAnchorClick(event) {
  if (event.defaultPrevented || isModifiedClick(event)) {
    return;
  }

  const link = event.target.closest?.('a[href*="#"]');

  // Las descargas y las nuevas pestañas conservan su comportamiento nativo.
  if (
    !link
    || link.hasAttribute("download")
    || (link.target && link.target !== "_self")
  ) {
    return;
  }

  const hash = getSamePageHash(link);
  const target = getHashTarget(hash);

  if (!target) {
    return;
  }

  event.preventDefault();

  // Actualiza la URL sin provocar un desplazamiento nativo.
  if (window.location.hash !== hash) {
    window.history.pushState(null, "", hash);
  }

  scrollToAnchor(target);
}

/** Coloca una sola vez la página en el hash recibido al abrir la URL. */
function handleInitialHashLoad() {
  if (!initialHash || window.location.hash !== initialHash) {
    return;
  }

  const target = getHashTarget(initialHash);

  if (target) scrollToAnchor(target, true);
}

// Event listeners centralizados
document.addEventListener("click", handleAnchorClick);

// Espera a que el layout tenga sus medidas definitivas.
window.addEventListener("load", handleInitialHashLoad, { once: true });

// Maneja cambios posteriores en el hash mediante la barra de direcciones o historial
window.addEventListener("hashchange", () => {
  const target = getHashTarget(window.location.hash);
  if (target) scrollToAnchor(target);
});
