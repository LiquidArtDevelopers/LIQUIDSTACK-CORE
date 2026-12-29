// A 30-day WebAdmin session exceeds the signed 32-bit delay of browser timers.
// Only a server response may move the deadline. Waking a tab just rechecks it.
export function createExpiryTimer(onExpire) {
  const maxDelay = 2_147_483_647;
  let deadline = 0;
  let timer;

  function check() {
    clearTimeout(timer);
    if (!deadline) return;
    const remaining = deadline - Date.now();
    if (remaining > 0) {
      timer = setTimeout(check, Math.min(remaining, maxDelay));
      return;
    }
    deadline = 0;
    onExpire();
  }

  return {
    check,
    reset(seconds) {
      deadline = seconds ? Date.now() + seconds * 1000 : 0;
      check();
    },
  };
}
