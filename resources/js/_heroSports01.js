import gsap from 'gsap';
import ScrollTrigger from 'gsap/ScrollTrigger';

const cleanupKey = Symbol.for('liquidstack.heroSports01.motionCleanup');
const playedKey = Symbol.for('liquidstack.heroSports01.motionPlayed');

function initHero(hero) {
  hero[cleanupKey]?.();
  const copy = hero.querySelector('.heroSports01-copy');
  const media = hero.querySelector('.heroSports01-media');
  const video = hero.querySelector('[data-hero-video]');
  const videoToggle = hero.querySelector('[data-hero-video-toggle]');
  if (!copy || typeof window.matchMedia !== 'function') return () => {};

  const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const desktopPhoto = window.matchMedia('(min-width: 800px) and (hover: hover) and (pointer: fine)');
  let context = null;
  let disposed = false;
  let releaseCurtain;

  const restore = () => {
    context?.revert();
    context = null;
  };
  const start = () => {
    restore();
    if (disposed || reducedMotion.matches || hero[playedKey]) return;
    hero[playedKey] = true;
    context = gsap.context(() => {
      const entrance = gsap.timeline();
      entrance.fromTo(copy, { y: 16, opacity: 0 }, {
        y: 0, opacity: 1, duration: 0.6, ease: 'power2.out',
      }, 0);
      if (media && !video && desktopPhoto.matches) {
        entrance.fromTo(media, { scale: 1.03, transformOrigin: '50% 0%' }, {
          scale: 1, duration: 0.9, ease: 'power2.out',
        }, 0);
      }
    }, hero);
  };
  // A focused CTA must never remain visually faded while somebody uses it.
  const onFocus = () => { hero[playedKey] = true; restore(); };
  const listen = (query, handler) => {
    if (typeof query.addEventListener === 'function') {
      query.addEventListener('change', handler);
      return () => query.removeEventListener('change', handler);
    }
    query.addListener(handler);
    return () => query.removeListener(handler);
  };
  const unlistenMotion = listen(reducedMotion, start);
  const unlistenDesktop = listen(desktopPhoto, start);
  hero.addEventListener('focusin', onFocus);
  const syncVideoLabel = () => {
    if (!videoToggle || !video) return;
    // A media element with <source> children can exhaust every candidate
    // without setting video.error. An inline replacement may recover later.
    videoToggle.hidden = Boolean(video.error) ||
      (video.networkState != null && video.networkState === video.NETWORK_NO_SOURCE);
    for (const kind of ['play', 'pause']) {
      const label = hero.querySelector(`[data-hero-video-label="${kind}"]`);
      if (label) videoToggle.dataset[kind + 'Label'] = label.textContent;
    }
    const paused = video.paused;
    videoToggle.textContent = paused ? videoToggle.dataset.playLabel : videoToggle.dataset.pauseLabel;
    videoToggle.dataset.lang = paused ? videoToggle.dataset.playKey : videoToggle.dataset.pauseKey;
    videoToggle.setAttribute('aria-pressed', String(!paused));
  };
  const playVideo = () => {
    if (!video || disposed) return;
    video.muted = true;
    const result = video.play();
    result?.catch(() => { if (!disposed) syncVideoLabel(); });
  };
  let pausedByUser = false;
  const onVideoToggle = () => {
    pausedByUser = !video.paused;
    if (pausedByUser) video.pause();
    else playVideo();
  };
  const syncVideoMotion = () => {
    if (reducedMotion.matches || pausedByUser) video?.pause();
    else playVideo();
  };
  const sourceUrls = () => video ? Array.from(video.querySelectorAll('source'), source => source.src).join('\n') : '';
  let currentSources = sourceUrls();
  const syncPoster = () => {
    if (!video || !media) return;
    const poster = media.getAttribute('src');
    if (video.getAttribute('poster') === poster) return;
    if (poster) video.setAttribute('poster', poster);
    else video.removeAttribute('poster');
  };
  const onLanguageChange = event => {
    if (!video || !videoToggle || hero.closest('[data-language-inactive]')) return;
    syncPoster();
    const nextSources = sourceUrls();
    if (nextSources !== currentSources) {
      const wasPlaying = !video.paused;
      currentSources = nextSources;
      video.load();
      if (wasPlaying) playVideo();
    }
    for (const type of ['play', 'pause']) {
      const key = videoToggle.dataset[type + 'Key'];
      const label = event.detail?.catalog?.[key]?.text;
      if (typeof label === 'string') videoToggle.dataset[type + 'Label'] = label;
    }
    syncVideoLabel();
  };
  window.addEventListener('app:languagechange', onLanguageChange);
  const onInlineUpdated = event => {
    if (!event.detail?.elements?.some(element => hero.contains(element))) return;
    // The inline editor schedules its own load when it changes the sources.
    currentSources = sourceUrls();
    syncPoster();
    syncVideoLabel();
  };
  document.addEventListener('liquidstack:inlineupdated', onInlineUpdated);
  const unlistenVideoMotion = video ? listen(reducedMotion, syncVideoMotion) : () => {};
  if (video && videoToggle) {
    video.addEventListener('error', syncVideoLabel, true);
    video.addEventListener('loadedmetadata', syncVideoLabel);
    video.addEventListener('play', syncVideoLabel); video.addEventListener('pause', syncVideoLabel);
    videoToggle.addEventListener('click', onVideoToggle);
    syncVideoLabel(); syncVideoMotion();
    if (video.dataset?.heroCurtain) {
      // Loading an optional effect must never block the native media or editor.
      import('./_heroVideoCurtain.mjs').then(({default: mount}) => {
        if (!disposed) releaseCurtain = mount(hero, video, gsap, ScrollTrigger, playVideo);
      }).catch(error => {
        if (!disposed) console.warn('heroSports01: video curtain unavailable', error);
      });
    }
  }

  const cleanup = () => {
    if (disposed) return;
    disposed = true;
    releaseCurtain?.();
    unlistenMotion();
    unlistenDesktop();
    unlistenVideoMotion();
    window.removeEventListener('app:languagechange', onLanguageChange);
    document.removeEventListener('liquidstack:inlineupdated', onInlineUpdated);
    if (video && videoToggle) {
      video.removeEventListener('error', syncVideoLabel, true);
      video.removeEventListener('loadedmetadata', syncVideoLabel);
      video.removeEventListener('play', syncVideoLabel); video.removeEventListener('pause', syncVideoLabel);
      videoToggle.removeEventListener('click', onVideoToggle); video.pause(); videoToggle.hidden = true;
    }
    hero.removeEventListener('focusin', onFocus);
    restore();
    if (hero[cleanupKey] === cleanup) delete hero[cleanupKey];
  };
  hero[cleanupKey] = cleanup;
  start();
  return cleanup;
}

/** Optional one-shot entrance. The server-rendered resource is visible without this import. */
export default function initHeroSports01(root = document) {
  const heroes = [];
  if (root?.matches?.('.heroSports01')) heroes.push(root);
  heroes.push(...(root?.querySelectorAll?.('.heroSports01') ?? []));
  const cleanups = heroes.map(initHero);
  return () => cleanups.forEach(cleanup => cleanup());
}
