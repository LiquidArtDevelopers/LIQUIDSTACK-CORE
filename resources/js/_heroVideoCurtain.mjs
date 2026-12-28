// One decoded frame, one temporary surface and disjoint integer source windows.
// At each endpoint the lag vanishes. No scroll pin or cloned media are needed.
export function curtainBands(width, height, count, progress, stagger) {
  const centre = (count - 1) / 2;
  const delay = stagger * Math.sin(Math.PI * progress) ** 2;
  return Array.from({length: count}, (_, i) => {
    const left = Math.round(width * i / count);
    const right = Math.round(width * (i + 1) / count);
    const lag = Math.abs(i - centre) / centre;
    return {left, width: right - left, lift: Math.round(height * (progress - delay * lag))};
  });
}

export default function mountCurtain(hero, video, gsap, ScrollTrigger, playVideo) {
  gsap.registerPlugin(ScrollTrigger);
  const motion = gsap.matchMedia();
  motion.add('(prefers-reduced-motion: no-preference)', () => {
    const canvas = document.createElement('canvas');
    const ctx = canvas.getContext('2d');
    if (!ctx) return;
    canvas.className = 'heroSports01-curtain';
    canvas.setAttribute('aria-hidden', 'true');
    const stagger = Number(video.dataset.heroCurtainStagger);
    let count, crop, lastFrame;
    let progress = 0;
    let resume = false;

    function measure() {
      const w = hero.clientWidth;
      const h = hero.clientHeight;
      if (!w || !h || !video.videoWidth || !video.videoHeight || video.clientHeight !== h) return false;
      // Bound the extra texture by source resolution and one Full HD frame.
      const fit = Math.min(video.videoWidth / w, video.videoHeight / h);
      const scale = Math.min(window.devicePixelRatio || 1, fit, Math.sqrt(1920 * 1080 / (w * h)));
      const width = Math.max(1, Math.round(w * scale));
      const height = Math.max(1, Math.round(h * scale));
      if (canvas.width !== width) canvas.width = width;
      if (canvas.height !== height) canvas.height = height;
      const [x, y] = getComputedStyle(video).objectPosition.split(' ').map(value => parseFloat(value) / 100);
      crop = {
        x: (video.videoWidth - w * fit) * x,
        y: (video.videoHeight - h * fit) * y,
        scaleX: w * fit / width,
        scaleY: h * fit / height,
      };
      count = Number(w < 800 ? video.dataset.heroCurtainMobile : video.dataset.heroCurtain);
      return true;
    }

    function draw() {
      if (!canvas.isConnected || video.readyState < 2) return;
      lastFrame = video.getVideoPlaybackQuality?.().totalVideoFrames;
      const {width, height} = canvas;
      ctx.clearRect(0, 0, width, height);
      for (const band of curtainBands(width, height, count, progress, stagger)) {
        const visible = height - band.lift;
        if (!band.width || !visible) continue;
        ctx.drawImage(video,
          crop.x + band.left * crop.scaleX, crop.y + band.lift * crop.scaleY,
          band.width * crop.scaleX, visible * crop.scaleY,
          band.left, 0, band.width, visible);
      }
    }

    // When the scroll stops halfway through a transition, show new frames.
    function syncFilm() {
      if (document.hidden || video.paused) return;
      if (lastFrame === undefined || lastFrame !== video.getVideoPlaybackQuality().totalVideoFrames) draw();
    }

    function hide() {
      if (!canvas.isConnected) return;
      gsap.ticker.remove(syncFilm);
      hero.classList.remove('heroSports01--curtains');
      hero.style.removeProperty('--hero-curtain-progress');
      canvas.remove();
      canvas.width = canvas.height = 0;
    }

    function render(remeasure = false) {
      // Only resume playback we paused ourselves. The player owns the user's
      // choice, language changes, inline edits and the accessible toggle.
      if (progress === 1 && !video.paused) {
        resume = true;
        video.pause();
      } else if (progress < 1 && resume) {
        resume = false;
        playVideo();
      }
      if (!progress || progress === 1 || video.readyState < 2 || video.error) return hide();
      if ((!canvas.isConnected || remeasure) && !measure()) return hide();
      if (!canvas.isConnected) {
        hero.prepend(canvas);
        hero.classList.add('heroSports01--curtains');
        gsap.ticker.add(syncFilm);
      }
      hero.style.setProperty('--hero-curtain-progress', progress);
      canvas.style.transform = 'translateY(' + progress * 100 + '%)';
      draw();
    }

    function update(trigger, refresh = false) {
      // Smoother can settle a fraction of a pixel short of either endpoint.
      const tolerance = 2 / (trigger.end - trigger.start);
      progress = trigger.progress < tolerance ? 0 : trigger.progress > 1 - tolerance ? 1 : trigger.progress;
      render(refresh);
    }
    ScrollTrigger.create({
      trigger: hero,
      start: () => 'top ' + (hero.classList.contains('heroSports01--after-navigation')
        ? parseFloat(getComputedStyle(hero).marginTop) || 0 : 0),
      end: () => '+=' + hero.offsetHeight,
      onUpdate: update,
      onRefresh: trigger => update(trigger, true),
    });
    const abort = new AbortController();
    for (const event of ['playing', 'loadeddata', 'emptied', 'seeked', 'resize', 'error']) {
      video.addEventListener(event, () => render(true), {signal: abort.signal});
    }
    canvas.addEventListener('contextlost', hide, {signal: abort.signal});
    return () => {
      abort.abort();
      hide();
    };
  });
  return () => motion.revert();
}
