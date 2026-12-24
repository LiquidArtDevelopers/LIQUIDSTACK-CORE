// Optional release marker. In the showroom the component is a local preview.
const running = new WeakMap();

export default function initModuleReleaseNotice01({root = document, nonce = ''} = {}) {
  const cleanups = [];
  for (const host of root.querySelectorAll('.moduleReleaseNotice01')) {
    running.get(host)?.();
    const modal = host.querySelector('dialog');
    const refresh = host.querySelector('[data-release-refresh]');
    const later = host.querySelector('[data-release-later]');
    const changes = host.querySelector('[data-release-changes]');
    const count = host.querySelector('[data-release-count]');
    const launch = host.querySelector('[data-release-launch]');
    if (!modal?.showModal || !refresh || !later || !changes || !count) continue;
    const ctrl = new AbortController();
    const listen = (element, type, fn) => element.addEventListener(type, fn, {signal: ctrl.signal});
    let poll, retry, tick, pending;
    const cleanup = () => {
      if (ctrl.signal.aborted) return;
      ctrl.abort();
      clearTimeout(poll);
      clearTimeout(retry);
      clearInterval(tick);
      pending?.remove();
      if (modal.open) modal.close();
      running.delete(host);
    };
    running.set(host, cleanup);
    cleanups.push(cleanup);
    if (launch) {
      listen(launch, 'click', () => modal.showModal());
      listen(refresh, 'click', () => modal.close());
      listen(later, 'click', () => modal.close());
      continue;
    }

    const {releaseVersion: current, releaseMarker: marker} = host.dataset;
    if (!current || !/^\/(?:[\w-]+\/)*[\w-]+\.js$/.test(marker)) continue;
    const interval = 60000 + Math.floor(Math.random() * 15000);
    let last = 0, target = '', edited = false, postponed = 0;
    const record = e => {
      if (e.target.closest?.('input,textarea,select,[contenteditable]') && !host.contains(e.target)) edited = true;
    };
    listen(document, 'input', record);
    listen(document, 'change', record);

    function reload() {
      if (!target) return;
      clearInterval(tick);
      // Prevent a cached legacy response from causing an automatic reload loop.
      try { sessionStorage.setItem('ls.release.last', current + '/' + target); } catch { /* optional */ }
      location.reload();
    }
    function present() {
      if (!target || document.hidden || !navigator.onLine || modal.open) return;
      if (postponed > Date.now()) return;
      let attempted = true;
      try { attempted = sessionStorage.getItem('ls.release.last') === current + '/' + target; } catch { /* manual only */ }
      const dirty = edited || !!document.querySelector('[aria-busy="true"], [data-unsaved="true"], input[type=file]:valid:required');
      const auto = !dirty && !attempted;
      changes.hidden = !dirty;
      later.hidden = !dirty;
      count.textContent = '';
      modal.showModal();
      (dirty ? later : refresh).focus();
      if (auto) {
        let seconds = 30;
        count.textContent = '(' + seconds + ')';
        tick = setInterval(() => {
          if (document.hidden || !navigator.onLine) return;
          if (--seconds <= 0) reload();
          else count.textContent = '(' + seconds + ')';
        }, 1000);
      }
    }
    const postpone = () => {
      modal.close();
      clearInterval(tick);
      clearTimeout(poll);
      postponed = Date.now() + 120000;
      poll = setTimeout(present, 120000);
    };
    listen(modal, 'cancel', e => {
      e.preventDefault();
      if (!later.hidden) postpone();
    });
    listen(later, 'click', postpone);
    listen(refresh, 'click', reload);

    function check() {
      if (document.hidden || !navigator.onLine || pending) return;
      if (target) { present(); return; }
      clearTimeout(poll);
      const age = Date.now() - last;
      if (age < 15000) { poll = setTimeout(check, interval); return; }
      last = Date.now();
      // Same-origin JS also works in panels whose CSP forbids fetch. The marker
      // is a tiny static response with its own ETag, independent of the DB.
      const script = pending = document.createElement('script');
      script.src = marker;
      if (nonce) script.nonce = nonce;
      const finish = () => {
        if (pending !== script) return;
        clearTimeout(retry);
        pending = null;
        script.remove();
        if (!target && !ctrl.signal.aborted) poll = setTimeout(check, interval);
      };
      script.onload = script.onerror = finish;
      retry = setTimeout(finish, 12000);
      document.head.append(script);
    }
    listen(window, 'liquidstack:release', event => {
      if (document.currentScript !== pending || !pending || target
          || typeof event.detail !== 'string' || !/^[a-z0-9_-]{8,80}$/.test(event.detail)
          || event.detail === current) return;
      target = event.detail;
      present();
    });
    listen(document, 'visibilitychange', check);
    listen(window, 'online', check);
    listen(window, 'pageshow', event => { if (event.persisted) check(); });
    poll = setTimeout(check, interval);
  }
  return () => cleanups.forEach(dispose => dispose());
}
