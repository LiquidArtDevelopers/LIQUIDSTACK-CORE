import { mediaAllowed } from './_mediaConsent.js';

const ROOT_SELECTOR = '.moduleVideo01';
const SLOT_SELECTOR = '[data-module-video-youtube]';
const LOCAL_SELECTOR = '[data-module-video-local]';
const CONSENT_SELECTOR = '[data-module-video-consent]';
const PLAY_SELECTOR = '[data-module-video-play]';
const THUMBNAIL_SELECTOR = '[data-module-video-thumbnail]';
const CONSENT_EVENT = 'cookielad:consent-change';
const LANGUAGE_EVENT = 'app:languagechange';
const TRACK_KINDS = [
  'captions',
  'subtitles',
  'descriptions',
  'chapters',
  'metadata',
];

const activeInstances = new Map();
let consentController = null;
let languageRequestController = null;
const backgroundPauseKey = Symbol.for('liquidstack.moduleVideo01.backgroundPaused');

function readCookie(name) {
  const prefix = `${encodeURIComponent(name)}=`;
  const cookie = document.cookie
    .split(';')
    .map((part) => part.trim())
    .find((part) => part.startsWith(prefix));

  if (!cookie) {
    return '';
  }

  return decodeURIComponent(cookie.slice(prefix.length));
}

function hasSocialConsent(slot) {
  if (slot?.dataset.videoConsentPolicy === 'social_and_marketing') return mediaAllowed();
  return readCookie('cookie_social') === 'true';
}

function normalizeYoutubeUrl(input = '') {
  const value = String(input).trim();
  if (!value) {
    return '';
  }

  let videoId = /^[A-Za-z0-9_-]{11}$/.test(value) ? value : '';

  if (!videoId) {
    let candidate = value;
    if (candidate.startsWith('//')) {
      candidate = `https:${candidate}`;
    } else if (!/^https?:\/\//i.test(candidate)) {
      candidate = `https://${candidate.replace(/^\/+/, '')}`;
    }

    let url;
    try {
      url = new URL(candidate);
    } catch {
      return '';
    }

    if (
      url.protocol !== 'https:'
      || url.username
      || url.password
      || url.port
    ) {
      return '';
    }

    let host = url.hostname.toLowerCase().replace(/\.$/, '');
    host = host.replace(/^(www|m)\./, '');

    const segments = url.pathname.split('/').filter(Boolean);

    if (host === 'youtu.be') {
      [videoId = ''] = segments;
    } else if (['youtube.com', 'youtube-nocookie.com'].includes(host)) {
      if (segments[0] === 'watch') {
        videoId = url.searchParams.get('v') || '';
      } else if (['embed', 'shorts', 'live'].includes(segments[0])) {
        videoId = segments[1] || '';
      }
    }
  }

  if (!/^[A-Za-z0-9_-]{11}$/.test(videoId)) {
    return '';
  }

  return `https://www.youtube-nocookie.com/embed/${videoId}`;
}

function normalizeLocalAssetUrl(input = '', allowedExtensions = []) {
  const value = String(input).trim();
  if (!value) {
    return '';
  }

  let decoded = value;
  try {
    for (let pass = 0; pass < 5; pass += 1) {
      const next = decodeURIComponent(decoded);
      if (next === decoded) {
        break;
      }
      decoded = next;
    }
  } catch {
    return '';
  }

  if (
    /[\u0000-\u001F\u007F\\]/.test(decoded)
    || decoded.includes('..')
    || decoded.startsWith('//')
    || /^[a-z][a-z0-9+.-]*:/i.test(decoded)
  ) {
    return '';
  }

  const path = decoded.replace(/^\/+/, '');
  const extension = path.split(/[?#]/, 1)[0].split('.').pop()?.toLowerCase() || '';
  if (!allowedExtensions.includes(extension)) {
    return '';
  }

  return `${window.location.origin}/${path}`;
}

function createIframe(src, title) {
  const playbackUrl = new URL(src);
  playbackUrl.searchParams.set('autoplay', '1');

  const iframe = document.createElement('iframe');
  iframe.src = playbackUrl.toString();
  iframe.title = title;
  iframe.allow = 'autoplay; encrypted-media; picture-in-picture; web-share';
  iframe.referrerPolicy = 'strict-origin-when-cross-origin';
  iframe.setAttribute('allowfullscreen', '');
  iframe.setAttribute('data-module-video-iframe', '');
  iframe.setAttribute('data-module-video-source', src);
  return iframe;
}

function youtubeThumbnailUrl(src) {
  const normalized = normalizeYoutubeUrl(src);
  const videoId = normalized.split('/').pop() || '';

  return /^[A-Za-z0-9_-]{11}$/.test(videoId)
    ? `https://i.ytimg.com/vi/${videoId}/hqdefault.jpg`
    : '';
}

function collectRoots(scope) {
  const roots = [];

  if (scope?.matches?.(ROOT_SELECTOR)) {
    roots.push(scope);
  }

  scope?.querySelectorAll?.(ROOT_SELECTOR).forEach((root) => roots.push(root));
  return roots;
}

function syncInstance(instance) {
  if (instance.isBackground) {
    instance.syncLabels();
    return;
  }
  const {
    root,
    slot,
    consent,
    localVideo,
    playButton,
    thumbnail,
  } = instance;
  const type = root.dataset.videoType === 'local' ? 'local' : 'youtube';
  const youtubeIsActive = type === 'youtube';

  if (root.dataset.videoType !== type) {
    root.dataset.videoType = type;
  }
  root.classList.toggle('moduleVideo01--youtube', youtubeIsActive);
  root.classList.toggle('moduleVideo01--local', !youtubeIsActive);

  if (slot) {
    slot.hidden = !youtubeIsActive;
  }

  if (localVideo) {
    const wasHidden = localVideo.hidden;
    localVideo.hidden = youtubeIsActive;

    if (youtubeIsActive) {
      localVideo.pause();
      localVideo.preload = 'none';
    } else if (wasHidden || localVideo.preload !== 'metadata') {
      localVideo.preload = 'metadata';
      localVideo.load();
    }
  }

  const currentIframe = slot?.querySelector('[data-module-video-iframe]');
  if (!youtubeIsActive || !slot) {
    currentIframe?.remove();
    if (playButton) {
      playButton.hidden = true;
    }
    thumbnail?.removeAttribute('src');
    delete root.dataset.videoMounted;
    return;
  }

  const src = normalizeYoutubeUrl(slot.dataset.videoSrc || '');
  const title = String(slot.getAttribute('title') || '').trim();
  const playLabel = String(slot.dataset.videoPlayLabel || '').trim();
  const canPreview = hasSocialConsent(slot)
    && src !== ''
    && title !== ''
    && playLabel !== '';

  if (!canPreview) {
    currentIframe?.remove();
    if (consent) {
      consent.hidden = false;
    }
    if (playButton) {
      playButton.hidden = true;
    }
    thumbnail?.removeAttribute('src');
    delete root.dataset.videoMounted;
    return;
  }

  if (
    currentIframe
    && currentIframe.dataset.moduleVideoSource === src
  ) {
    if (currentIframe.getAttribute('title') !== title) currentIframe.setAttribute('title', title);
    if (consent) {
      consent.hidden = true;
    }
    if (playButton) {
      playButton.hidden = true;
    }
    thumbnail?.removeAttribute('src');
    root.dataset.videoMounted = 'true';
    return;
  }

  currentIframe?.remove();
  if (consent) {
    consent.hidden = true;
  }
  if (playButton) {
    playButton.hidden = false;
    playButton.setAttribute('aria-label', `${playLabel}: ${title}`);
  }
  if (thumbnail) {
    setOptionalAttribute(thumbnail, 'src', youtubeThumbnailUrl(src));
  }
  delete root.dataset.videoMounted;
}

function mountYoutubeIframe(instance) {
  const {
    root,
    slot,
    consent,
    playButton,
    thumbnail,
  } = instance;

  if (
    !slot
    || root.dataset.videoType !== 'youtube'
    || !hasSocialConsent(slot)
  ) {
    syncInstance(instance);
    return;
  }

  const src = normalizeYoutubeUrl(slot.dataset.videoSrc || '');
  const title = String(slot.getAttribute('title') || '').trim();
  const playLabel = String(slot.dataset.videoPlayLabel || '').trim();
  if (!src || !title || !playLabel) {
    syncInstance(instance);
    return;
  }

  slot.querySelector('[data-module-video-iframe]')?.remove();
  slot.appendChild(createIframe(src, title));
  if (consent) {
    consent.hidden = true;
  }
  if (playButton) {
    playButton.hidden = true;
  }
  thumbnail?.removeAttribute('src');
  root.dataset.videoMounted = 'true';
}

function initInstance(root) {
  const existing = activeInstances.get(root);
  if (existing) {
    return existing;
  }

  if (root.hasAttribute('data-module-video-background')) {
    return initBackgroundInstance(root);
  }

  const slot = root.querySelector(SLOT_SELECTOR);

  const instance = {
    root,
    slot,
    consent: slot?.querySelector(CONSENT_SELECTOR) || null,
    playButton: slot?.querySelector(PLAY_SELECTOR) || null,
    thumbnail: slot?.querySelector(THUMBNAIL_SELECTOR) || null,
    localVideo: root.querySelector(LOCAL_SELECTOR),
    observer: null,
    interactionController: new AbortController(),
    destroy() {
      this.observer?.disconnect();
      this.interactionController.abort();
      this.slot?.querySelector('[data-module-video-iframe]')?.remove();
      this.thumbnail?.removeAttribute('src');
      delete this.root.dataset.videoMounted;
      activeInstances.delete(this.root);
    },
  };

  instance.playButton?.addEventListener(
    'click',
    (event) => {
      if (!event.ctrlKey) {
        mountYoutubeIframe(instance);
      }
    },
    { signal: instance.interactionController.signal },
  );
  instance.observer = new MutationObserver(() => syncInstance(instance));
  instance.observer.observe(root, {
    attributes: true,
    subtree: true,
    attributeFilter: [
      'data-video-type',
      'data-video-src',
      'data-video-consent-policy',
      'data-video-play-label',
      'title',
    ],
  });

  activeInstances.set(root, instance);
  syncInstance(instance);
  return instance;
}

function syncAllInstances() {
  activeInstances.forEach(syncInstance);
}

function readCatalogEntry(catalog, element) {
  const key = element?.getAttribute?.('data-lang') || '';
  const entry = key && catalog && typeof catalog === 'object'
    ? catalog[key]
    : null;

  return entry && typeof entry === 'object' && !Array.isArray(entry)
    ? entry
    : null;
}

function setOptionalAttribute(element, name, value) {
  if (!element) {
    return;
  }

  const normalized = String(value ?? '').trim();
  if (normalized) {
    element.setAttribute(name, normalized);
  } else {
    element.removeAttribute(name);
  }
}

function updateLocalSources(video, catalog) {
  let changed = false;
  video?.querySelectorAll('source[data-lang]').forEach(source => {
    const entry = readCatalogEntry(catalog, source);
    if (!entry || typeof entry.src !== 'string') return;
    const next = normalizeLocalAssetUrl(entry.src, source.type === 'video/webm' ? ['webm'] : ['mp4']);
    if (source.src === next || (source.getAttribute('src') || '') === next) return;
    setOptionalAttribute(source, 'src', next);
    changed = true;
  });
  return changed;
}

function applyLanguageCatalog(instance, catalog) {
  if (instance.root.closest('[data-language-inactive]')) return;
  if (instance.isBackground) {
    instance.applyLanguageCatalog(catalog);
    return;
  }
  const {
    root,
    slot,
    consent,
    localVideo,
  } = instance;
  const localWasVisible = Boolean(
    localVideo
    && root.dataset.videoType === 'local'
    && !localVideo.hidden,
  );

  const settings = readCatalogEntry(catalog, root);
  const nextType = String(settings?.type ?? '').toLowerCase();
  if (['youtube', 'local'].includes(nextType)) {
    root.dataset.videoType = nextType;
  }

  const youtube = readCatalogEntry(catalog, slot);
  if (youtube) {
    slot.setAttribute('data-video-src', normalizeYoutubeUrl(youtube.src));
    setOptionalAttribute(slot, 'data-video-play-label', youtube.playLabel);
    setOptionalAttribute(slot, 'title', youtube.title);
  }

  const consentCopy = readCatalogEntry(catalog, consent?.querySelector('[data-lang]'));
  if (consentCopy && Object.prototype.hasOwnProperty.call(consentCopy, 'text')) {
    consent.querySelector('[data-lang]').innerHTML = String(consentCopy.text ?? '');
  }

  const video = readCatalogEntry(catalog, localVideo);
  if (video) {
    setOptionalAttribute(
      localVideo,
      'poster',
      normalizeLocalAssetUrl(
        video.poster,
        ['avif', 'gif', 'jpeg', 'jpg', 'png', 'webp'],
      ),
    );
    setOptionalAttribute(localVideo, 'title', video.title);
  }

  const sourceChanged = updateLocalSources(localVideo, catalog);

  localVideo?.querySelectorAll('track[data-lang]').forEach((track) => {
    const trackEntry = readCatalogEntry(catalog, track);
    if (!trackEntry) {
      return;
    }

    const trackKind = String(trackEntry.kind ?? '').toLowerCase();
    const trackLang = String(trackEntry.srclang ?? '').trim();
    setOptionalAttribute(
      track,
      'src',
      normalizeLocalAssetUrl(trackEntry.src, ['vtt']),
    );
    track.setAttribute(
      'kind',
      TRACK_KINDS.includes(trackKind) ? trackKind : 'captions',
    );
    track.setAttribute(
      'srclang',
      /^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/.test(trackLang)
        ? trackLang
        : (document.documentElement.lang || 'es'),
    );
    setOptionalAttribute(track, 'label', trackEntry.label);
  });

  syncInstance(instance);
  if (sourceChanged && root.dataset.videoType === 'local' && localWasVisible) {
    localVideo.load();
  }
}

function initBackgroundInstance(root) {
  const video = root.querySelector(LOCAL_SELECTOR);
  const toggle = root.querySelector('[data-module-video-toggle]');
  if (!video || !toggle) return null;

  const controller = new AbortController();
  const options = { signal: controller.signal };
  const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
  let disposed = false;
  let visible = !('IntersectionObserver' in window);
  let observer = null;
  let playRequest = null;
  const failedSources = new Set();

  const syncLabels = () => {
    for (const name of ['play', 'pause']) {
      const label = root.querySelector(`[data-module-video-label="${name}"]`);
      if (label) toggle.dataset[`${name}Label`] = label.textContent;
    }
    const playing = !video.paused;
    toggle.textContent = playing ? toggle.dataset.pauseLabel : toggle.dataset.playLabel;
    toggle.dataset.lang = playing ? toggle.dataset.pauseKey : toggle.dataset.playKey;
    toggle.setAttribute('aria-pressed', String(playing));
  };
  const play = () => {
    if (disposed) return;
    if (video.networkState === HTMLMediaElement.NETWORK_NO_SOURCE) {
      failedSources.clear();
      video.load();
    }
    video.muted = true;
    const request = video.play();
    playRequest = request;
    request?.catch(() => {
      if (!disposed && playRequest === request) {
        video.pause();
        syncLabels();
      }
    });
  };
  const syncPlayback = () => {
    if (disposed) return;
    if (!visible || document.hidden || motion.matches || root[backgroundPauseKey] === true) {
      video.pause();
    } else {
      play();
    }
    syncLabels();
  };
  const onToggle = () => {
    if (video.paused) {
      root[backgroundPauseKey] = false;
      // An explicit play action is permitted even with reduced motion enabled.
      play();
    } else {
      root[backgroundPauseKey] = true;
      video.pause();
    }
    syncLabels();
  };

  video.muted = true;
  toggle.hidden = false;
  video.addEventListener('play', syncLabels, options);
  video.addEventListener('pause', syncLabels, options);
  video.addEventListener('error', () => { video.pause(); syncLabels(); }, options);
  video.addEventListener('loadeddata', () => failedSources.clear(), options);
  video.querySelectorAll('source').forEach(source => {
    source.addEventListener('error', () => {
      failedSources.add(source);
      if ([...video.querySelectorAll('source')].every(candidate => failedSources.has(candidate))) {
        video.pause();
        syncLabels();
      }
    }, options);
  });
  toggle.addEventListener('click', onToggle, options);
  document.addEventListener('visibilitychange', syncPlayback, options);
  if (typeof motion.addEventListener === 'function') motion.addEventListener('change', syncPlayback, options);
  else motion.addListener(syncPlayback);
  if ('IntersectionObserver' in window) {
    observer = new IntersectionObserver((entries) => {
      visible = entries.some(entry => entry.isIntersecting);
      syncPlayback();
    }, { threshold: 0.01 });
    observer.observe(root);
  }

  const instance = {
    root,
    localVideo: video,
    isBackground: true,
    syncLabels,
    refreshInline() {
      failedSources.clear();
      syncPlayback();
    },
    applyLanguageCatalog(catalog) {
      for (const name of ['play', 'pause']) {
        const entry = catalog?.[toggle.dataset[`${name}Key`]];
        if (entry && typeof entry.text === 'string') toggle.dataset[`${name}Label`] = entry.text;
      }
      const videoEntry = readCatalogEntry(catalog, video);
      if (videoEntry) {
        setOptionalAttribute(video, 'poster', normalizeLocalAssetUrl(videoEntry.poster, ['avif', 'gif', 'jpeg', 'jpg', 'png', 'webp']));
        setOptionalAttribute(video, 'title', videoEntry.title);
      }
      if (updateLocalSources(video, catalog)) {
        failedSources.clear();
        video.load();
        syncPlayback();
      } else {
        syncLabels();
      }
    },
    destroy() {
      if (disposed) return;
      disposed = true;
      observer?.disconnect();
      controller.abort();
      if (typeof motion.removeEventListener !== 'function') motion.removeListener(syncPlayback);
      video.pause();
      toggle.hidden = true;
      activeInstances.delete(root);
    },
  };
  activeInstances.set(root, instance);
  syncPlayback();
  return instance;
}

async function syncLanguage(event) {
  const detail = event?.detail && typeof event.detail === 'object'
    ? event.detail
    : {};
  languageRequestController?.abort();
  if (detail.catalog && typeof detail.catalog === 'object' && !Array.isArray(detail.catalog)) {
    // The reactive loader already merged global and route catalogues.
    activeInstances.forEach(instance => applyLanguageCatalog(instance, detail.catalog));
    return;
  }
  const lang = String(
    detail.lang
    || window.__APP_CONFIG__?.lang
    || document.documentElement.lang
    || '',
  ).trim();
  const route = String(
    detail.route
    || window.__APP_CONFIG__?.route
    || '',
  ).trim();

  if (
    !/^[A-Za-z0-9_-]+$/.test(lang)
    || !/^[A-Za-z0-9_-]+$/.test(route)
  ) {
    return;
  }

  const requestController = new AbortController();
  languageRequestController = requestController;

  try {
    const response = await fetch('/languages', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded; charset=utf-8',
      },
      body: new URLSearchParams({ route, lang }),
      signal: requestController.signal,
    });

    if (!response.ok) {
      throw new Error(`No se pudo cargar el idioma del vídeo (${response.status}).`);
    }

    const catalog = await response.json();
    if (
      requestController.signal.aborted
      || !catalog
      || typeof catalog !== 'object'
      || Array.isArray(catalog)
    ) {
      return;
    }

    activeInstances.forEach((instance) => {
      applyLanguageCatalog(instance, catalog);
    });
  } catch (error) {
    if (error?.name !== 'AbortError') {
      console.error(error);
    }
  } finally {
    if (languageRequestController === requestController) {
      languageRequestController = null;
    }
  }
}

function ensureConsentListener() {
  if (consentController) {
    return;
  }

  consentController = new AbortController();
  const options = { signal: consentController.signal };
  document.addEventListener(CONSENT_EVENT, syncAllInstances, options);
  window.addEventListener(CONSENT_EVENT, syncAllInstances, options);
  window.addEventListener('pageshow', syncAllInstances, options);
  window.addEventListener('focus', syncAllInstances, options);
  document.addEventListener('visibilitychange', syncAllInstances, options);
  window.cookieStore?.addEventListener('change', syncAllInstances, options);
  window.addEventListener(LANGUAGE_EVENT, syncLanguage, options);
  document.addEventListener('liquidstack:inlineupdated', (event) => {
    activeInstances.forEach((instance) => {
      if (!event.detail?.elements?.some(element => instance.root === element || instance.root.contains(element))) return;
      // Source projection schedules a load microtask. Restore the existing
      // playback preference only after that load, preserving reduced motion.
      queueMicrotask(() => {
        if (activeInstances.get(instance.root) !== instance) return;
        if (instance.isBackground) instance.refreshInline();
        else syncInstance(instance);
      });
    });
  }, options);
}

export default function initModuleVideo01(scope = document) {
  ensureConsentListener();
  return collectRoots(scope)
    .map(initInstance)
    .filter(Boolean);
}

if (import.meta.hot) {
  import.meta.hot.dispose(() => {
    activeInstances.forEach((instance) => instance.destroy());
    activeInstances.clear();
    consentController?.abort();
    consentController = null;
    languageRequestController?.abort();
    languageRequestController = null;
  });
}
