import assert from 'node:assert/strict';
import test from 'node:test';
import { createExpiryTimer } from '../../resources/schoolpress/ui/expiry.js';

const day = 86_400;
const limit = 2_147_483_647;

function fixture(t) {
  let now = 1_800_000_000_000;
  let calls = 0;
  let pending;
  t.mock.method(Date, 'now', () => now);
  t.mock.method(globalThis, 'setTimeout', (callback, delay) => {
    assert.ok(delay > 0 && delay <= limit);
    assert.equal(pending, undefined);
    pending = {callback, delay};
    return pending;
  });
  t.mock.method(globalThis, 'clearTimeout', id => {
    if (pending === id) pending = undefined;
  });
  return {
    timer: createExpiryTimer(() => calls++),
    get calls() { return calls; },
    get delay() { return pending?.delay; },
    advance(ms) { now += ms; },
    fire() {
      now += pending.delay;
      const callback = pending.callback;
      pending = undefined;
      callback();
    },
  };
}

test('a fresh WebAdmin session expires after all 30 days', t => {
  const f = fixture(t);
  f.timer.reset(30 * day);
  assert.equal(f.delay, limit);
  f.fire();
  assert.equal(f.calls, 0);
  assert.equal(f.delay, 30 * day * 1000 - limit);
  f.fire();
  assert.equal(f.calls, 1);
  f.timer.check();
  assert.equal(f.calls, 1);
});

test('showing the tab does not extend the deadline and detects sleep past it', t => {
  const f = fixture(t);
  f.timer.reset(30 * day);
  f.advance(29 * day * 1000);
  f.timer.check();
  assert.equal(f.delay, day * 1000);
  f.advance(2 * day * 1000);
  f.timer.check();
  assert.equal(f.calls, 1);
  assert.equal(f.delay, undefined);
});

test('new responses replace the timer and guest mode cancels it', t => {
  const f = fixture(t);
  f.timer.reset(60);
  f.timer.reset(30 * day);
  f.timer.reset(900);
  assert.equal(f.delay, 900_000);
  f.fire();
  assert.equal(f.calls, 1);
  f.timer.reset(900);
  f.timer.reset(undefined);
  assert.equal(f.delay, undefined);
});
