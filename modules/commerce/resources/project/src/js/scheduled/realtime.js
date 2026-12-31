// The ticket lives in memory for one WebSocket handshake. Every delivery is
// an invalidation; prices, messages and seats must be read from the PHP API.
function acceptableEndpoint(value) {
  const url = new URL(value);
  return (url.protocol === 'wss:' || (url.protocol === 'ws:' && ['localhost', '127.0.0.1'].includes(url.hostname)))
    && url.pathname === '/scheduled/ws' && !url.search && !url.hash && !url.username && !url.password;
}

/**
 * getConfig() must request a new no-store grant, not reuse an SSR ticket.
 * Resolve onChange only after the authoritative refresh has completed.
 * Keep the reservation button disabled until onStatus('online').
 */
export function connectRealtime({getConfig, onChange, onStatus = () => {}}) {
  let socket;
  let generation = 0;
  let tries = 0;
  let retry, watchdog;
  let stopped = false;
  let suspended = false;
  let disabled = false;
  let status;
  function setStatus(value) {
    if (status === value) return;
    status = value;
    onStatus(value);
  }

  function disconnect() {
    generation++;
    clearTimeout(watchdog);
    clearTimeout(retry);
    if (socket) {
      socket.onopen = socket.onmessage = socket.onerror = socket.onclose = null;
      socket.close();
      socket = undefined;
    }
  }

  function failed() {
    disconnect();
    setStatus('offline');
    if (!stopped && !suspended && navigator.onLine !== false) {
      const ms = Math.min(30000, 500 * (2 ** Math.min(tries++, 6)));
      retry = setTimeout(connect, Math.round(ms * (0.8 + Math.random() * 0.4)));
    }
  }

  async function connect() {
    if (stopped || suspended || disabled) return;
    disconnect();
    if (navigator.onLine === false) return setStatus('offline');
    const current = generation;
    setStatus('connecting');
    watchdog = setTimeout(failed, 12000);

    // Batch bursts per group and serialize refreshes so a slow response cannot
    // replace a newer snapshot after two commits in quick succession.
    const pending = new Map();
    let draining = false;
    let authenticated = false;
    async function flush() {
      if (draining) return;
      draining = true;
      try {
        while (generation === current && pending.size) {
          const [key, event] = pending.entries().next().value;
          pending.delete(key);
          await onChange(event);
        }
        if (generation === current) {
          tries = 0;
          setStatus('online');
        }
      } catch {
        if (generation === current) failed();
      } finally { draining = false; }
    }

    try {
      const grant = await getConfig();
      if (generation !== current) return;
      if (!grant?.url || !grant.token || !acceptableEndpoint(grant.url) || !window.WebSocket) {
        clearTimeout(watchdog);
        disabled = true;
        return setStatus('disabled');
      }
      socket = new WebSocket(grant.url);
      socket.onopen = () => socket.send(JSON.stringify({token: grant.token}));
      socket.onmessage = ({data}) => {
        let event;
        try { event = JSON.parse(data); } catch { return failed(); }
        if (!event || (!authenticated && event.type !== 'sync')) return failed();
        authenticated = true;
        clearTimeout(watchdog);
        watchdog = setTimeout(failed, 50000);
        if (event.type === 'heartbeat') return;
        if (!['sync', 'account', 'admin', 'availability'].includes(event.type)) return failed();
        const change = {type: event.type};
        if (event.type === 'availability') {
          if (!Number.isSafeInteger(event.groupId) || event.groupId <= 0) return failed();
          change.groupId = event.groupId;
        }
        pending.set(change.groupId ?? change.type, change);
        void flush();
      };
      socket.onerror = failed;
      socket.onclose = failed;
    } catch {
      if (generation === current) failed();
    }
  }

  function offline() {
    if (stopped || disabled) return;
    disconnect();
    setStatus('offline');
  }
  function hide() { suspended = true; offline(); }
  function show() { if (suspended) { suspended = false; void connect(); } }
  window.addEventListener('online', connect);
  window.addEventListener('offline', offline);
  window.addEventListener('pagehide', hide);
  window.addEventListener('pageshow', show);
  void connect();

  return function close() {
    stopped = true;
    disconnect();
    window.removeEventListener('online', connect);
    window.removeEventListener('offline', offline);
    window.removeEventListener('pagehide', hide);
    window.removeEventListener('pageshow', show);
    setStatus('closed');
  };
}

export const init = connectRealtime;
