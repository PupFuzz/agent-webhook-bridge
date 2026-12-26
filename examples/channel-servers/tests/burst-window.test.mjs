// The per-thread burst window in ../channel-lib.mjs: the pure key/shape helpers and the
// BurstWindow state machine, driven with an injected clock so no case waits on a real timer.
// The real-server legs (the held 202, the batch on the wire, the flush on SIGTERM) are in
// channel-event-contract.test.mjs.
//
// Run: `node --test examples/channel-servers/tests/`.
import './live-state-guard.mjs';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  BurstWindow,
  burstKey,
  burstWindowMs,
  batchNotification,
  BURST_WINDOW_DEFAULT_SECONDS,
  BURST_WINDOW_MAX_SECONDS,
} from '../channel-lib.mjs';

const VALID_META_KEY = /^[A-Za-z0-9_]+$/;

function body(kind, subjectId, extra = {}) {
  return JSON.stringify({ intent: { kind, subject_id: subjectId, provider: 'github', summary: `${kind} on ${subjectId}`, payload: { repo: 'acme/widgets', ...extra } } });
}

// A manual clock: `set` records a timer, `advance(ms)` fires every timer due by then, in order.
function fakeClock() {
  let now = 0;
  let nextId = 1;
  const timers = new Map();
  return {
    timers,
    get now() { return now; },
    setTimer(fn, ms) {
      const id = nextId++;
      timers.set(id, { at: now + ms, fn, unrefd: false });
      return { id, unref() { timers.get(id).unrefd = true; } };
    },
    clearTimer(handle) {
      timers.delete(handle.id);
    },
    advance(ms) {
      const until = now + ms;
      for (;;) {
        const due = [...timers.entries()].filter(([, t]) => t.at <= until).sort((a, b) => a[1].at - b[1].at)[0];
        if (!due) break;
        timers.delete(due[0]);
        now = due[1].at;
        due[1].fn();
      }
      now = until;
    },
  };
}

function harness(windowMs = 15000) {
  const clock = fakeClock();
  const emitted = [];
  const burst = new BurstWindow({
    windowMs,
    emit: (notification) => {
      emitted.push(notification);
      return Promise.resolve();
    },
    onError: (err) => assert.fail(`unexpected emit error: ${err}`),
    setTimer: clock.setTimer,
    clearTimer: clock.clearTimer,
    now: () => clock.now,
  });
  return { clock, emitted, burst };
}

// ---------------------------------------------------------------------------
// burstWindowMs — BRIDGE_CHANNEL_BURST_WINDOW_SECONDS
// ---------------------------------------------------------------------------

test('the window is on by default at the default seconds', () => {
  assert.deepEqual(burstWindowMs({}), { ms: BURST_WINDOW_DEFAULT_SECONDS * 1000, error: null });
  assert.deepEqual(burstWindowMs({ BRIDGE_CHANNEL_BURST_WINDOW_SECONDS: '' }), { ms: BURST_WINDOW_DEFAULT_SECONDS * 1000, error: null });
});

test('0 turns the window off, and the maximum is accepted', () => {
  assert.deepEqual(burstWindowMs({ BRIDGE_CHANNEL_BURST_WINDOW_SECONDS: '0' }), { ms: 0, error: null });
  assert.deepEqual(burstWindowMs({ BRIDGE_CHANNEL_BURST_WINDOW_SECONDS: String(BURST_WINDOW_MAX_SECONDS) }), { ms: BURST_WINDOW_MAX_SECONDS * 1000, error: null });
});

test('a value above the maximum, or not a whole number of seconds, is named and the default used', () => {
  for (const raw of [String(BURST_WINDOW_MAX_SECONDS + 1), '-1', '2.5', 'ten', ' 5']) {
    const out = burstWindowMs({ BRIDGE_CHANNEL_BURST_WINDOW_SECONDS: raw });
    assert.equal(out.ms, BURST_WINDOW_DEFAULT_SECONDS * 1000, raw);
    assert.match(out.error, /BRIDGE_CHANNEL_BURST_WINDOW_SECONDS/, raw);
    assert.ok(out.error.includes(JSON.stringify(raw)), `the error quotes the value it refused: ${raw}`);
  }
});

// ---------------------------------------------------------------------------
// burstKey — which thread an event belongs to, and which events are never held
// ---------------------------------------------------------------------------

test('kinds on one thread of one repo share a key; another repo or provider does not', () => {
  assert.equal(burstKey(body('coord_issue', '717')), burstKey(body('coord_comment', '717')));
  assert.notEqual(burstKey(body('coord_comment', '717')), burstKey(body('coord_comment', '718')));
  assert.notEqual(burstKey(body('coord_comment', '717')), burstKey(body('coord_comment', '717', { repo: 'acme/other' })));
  const kanban = JSON.stringify({ intent: { kind: 'card_comment', subject_id: '717', provider: 'kanban', payload: { board_id: 8 } } });
  assert.notEqual(burstKey(kanban), burstKey(body('coord_comment', '717')));
  assert.equal(typeof burstKey(kanban), 'string', 'an intent with no payload.repo still has a key');
});

test('an event with no subject_id, a non-JSON body, or no intent is never held', () => {
  for (const raw of ['not json', '{}', '{"intent": "x"}', JSON.stringify({ intent: { kind: 'new_card' } }), JSON.stringify({ intent: { kind: 'new_card', subject_id: '' } })]) {
    assert.equal(burstKey(raw), null, raw);
  }
});

test('request answers and push-only bridge intents are never held', () => {
  for (const kind of ['ci_settled', 'ci_await_expired', 'ci_await_overdue', 'ci_await_unreadable', 'ci_red', 'seat_idle_nudge', 'pm_standup']) {
    assert.equal(burstKey(body(kind, 'ci:acme/widgets@abc')), null, kind);
  }
  // Only the request-answer prefix is excluded, not every kind that mentions CI.
  assert.notEqual(burstKey(body('impl_ci_failed', '123')), null);
});

// ---------------------------------------------------------------------------
// BurstWindow
// ---------------------------------------------------------------------------

test('a single event is forwarded at once, and its window closes with nothing emitted', () => {
  const { clock, emitted, burst } = harness();
  assert.deepEqual(burst.offer(body('coord_comment', '717')), { held: false });
  assert.equal(burst.openKeys, 1);
  clock.advance(15000);
  assert.equal(emitted.length, 0);
  assert.equal(burst.openKeys, 0, 'the key is forgotten when its window closes');
  assert.equal(clock.timers.size, 0, 'and its timer is gone');
});

test('three events on one key: the first is forwarded, the other two arrive as one batch at window end', () => {
  const { clock, emitted, burst } = harness();
  const bodies = [body('coord_issue', '717'), body('coord_comment', '717'), body('coord_comment', '717', { comment_id: 2 })];
  assert.deepEqual(burst.offer(bodies[0]), { held: false });
  clock.advance(4000);
  assert.deepEqual(burst.offer(bodies[1]), { held: true, closesInMs: 11000 });
  clock.advance(1000);
  assert.deepEqual(burst.offer(bodies[2]), { held: true, closesInMs: 10000 });
  clock.advance(9999);
  assert.equal(emitted.length, 0, 'nothing before the window closes');
  clock.advance(1);
  assert.equal(emitted.length, 1);
  const { content, meta } = emitted[0];
  const parsed = JSON.parse(content);
  assert.deepEqual(parsed.events, [JSON.parse(bodies[1]), JSON.parse(bodies[2])], 'every held event, whole, in arrival order');
  assert.deepEqual(parsed.batch, { count: 2, window_seconds: 15 });
  assert.deepEqual(meta, { kind: 'coord_comment', target_id: '717', batch_count: '2' });
  assert.equal(burst.openKeys, 0);
});

test('a held event does not extend the window', () => {
  const { clock, emitted, burst } = harness();
  burst.offer(body('coord_comment', '717'));
  clock.advance(14000);
  burst.offer(body('coord_comment', '717'));
  clock.advance(1000);
  assert.equal(emitted.length, 1, 'the batch goes out 15 s after the FIRST event, not after the last');
});

test('events on different keys are independent', () => {
  const { clock, emitted, burst } = harness();
  assert.equal(burst.offer(body('coord_comment', '717')).held, false);
  clock.advance(5000);
  assert.equal(burst.offer(body('coord_comment', '718')).held, false, 'another thread opens its own window');
  assert.equal(burst.offer(body('coord_comment', '718')).held, true);
  clock.advance(10000);
  assert.equal(emitted.length, 0, "717's window closed with nothing held; 718's has 5 s to run");
  clock.advance(5000);
  assert.equal(emitted.length, 1);
  assert.equal(emitted[0].meta.target_id, '718');
});

test('an event after the window closes is forwarded at once and opens a new window', () => {
  const { clock, emitted, burst } = harness();
  burst.offer(body('coord_comment', '717'));
  burst.offer(body('coord_comment', '717'));
  clock.advance(15000);
  assert.equal(emitted.length, 1);
  assert.equal(burst.offer(body('coord_comment', '717')).held, false);
  assert.equal(burst.offer(body('coord_comment', '717')).held, true, 'the new window holds again');
});

test('excluded kinds are never held and do not open or join a window', () => {
  const { clock, emitted, burst } = harness();
  burst.offer(body('coord_comment', '717'));
  const settled = body('ci_settled', 'ci:acme/widgets@abc');
  assert.deepEqual(burst.offer(settled), { held: false });
  assert.deepEqual(burst.offer(settled), { held: false });
  assert.equal(burst.openKeys, 1, 'only the coord thread has a window');
  clock.advance(15000);
  assert.equal(emitted.length, 0);
});

test('window 0 passes every event through and keeps no state', () => {
  const { clock, burst } = harness(0);
  for (let i = 0; i < 3; i++) {
    assert.deepEqual(burst.offer(body('coord_comment', '717')), { held: false });
  }
  assert.equal(burst.openKeys, 0);
  assert.equal(clock.timers.size, 0);
});

test('every timer is unref\'d, so an open window never keeps the process alive', () => {
  const { clock, burst } = harness();
  burst.offer(body('coord_comment', '717'));
  burst.offer(body('coord_comment', '718'));
  assert.equal(clock.timers.size, 2, 'one timer per open key');
  for (const t of clock.timers.values()) {
    assert.equal(t.unrefd, true);
  }
});

test('flushAll emits every held batch now, clears every timer, and returns the writes', async () => {
  const { clock, emitted, burst } = harness();
  burst.offer(body('coord_comment', '717'));
  burst.offer(body('coord_comment', '717'));
  burst.offer(body('coord_comment', '718'));   // open, nothing held
  burst.offer(body('coord_comment', '719'));
  burst.offer(body('coord_comment', '719'));
  const writes = burst.flushAll();
  assert.equal(writes.length, 2, 'one write per key with something held');
  await Promise.all(writes);
  assert.deepEqual(emitted.map((n) => n.meta.target_id), ['717', '719']);
  assert.equal(burst.openKeys, 0);
  assert.equal(clock.timers.size, 0);
  clock.advance(30000);
  assert.equal(emitted.length, 2, 'a flushed window does not fire again');
});

test('a failed batch write is reported once through onError', async () => {
  const clock = fakeClock();
  const errors = [];
  const burst = new BurstWindow({
    windowMs: 15000,
    emit: () => Promise.reject(new Error('Not connected')),
    onError: (err, notification) => errors.push([err.message, notification.meta.batch_count]),
    setTimer: clock.setTimer,
    clearTimer: clock.clearTimer,
    now: () => clock.now,
  });
  burst.offer(body('coord_comment', '717'));
  burst.offer(body('coord_comment', '717'));
  clock.advance(15000);
  await new Promise((r) => setImmediate(r));
  assert.deepEqual(errors, [['Not connected', '1']]);
});

// ---------------------------------------------------------------------------
// batchNotification — the batch is still a valid channel notification
// ---------------------------------------------------------------------------

test('every meta key of a batch is a valid channel meta key, and every value a string', () => {
  const { meta } = batchNotification([body('coord_issue', '717'), body('coord_comment', '717')], 15000);
  assert.ok(Object.keys(meta).length > 0);
  for (const [key, value] of Object.entries(meta)) {
    assert.match(key, VALID_META_KEY);
    assert.equal(typeof value, 'string', key);
  }
});

test('a batch of mixed kinds names each kind once, in arrival order', () => {
  const { meta } = batchNotification([body('coord_issue', '717'), body('coord_comment', '717'), body('coord_issue', '717')], 15000);
  assert.equal(meta.kind, 'coord_issue,coord_comment');
});
