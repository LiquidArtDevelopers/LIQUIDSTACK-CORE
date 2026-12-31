import {closeSync, existsSync, fsyncSync, mkdirSync, openSync, readFileSync, renameSync, writeFileSync} from 'node:fs';
import {dirname} from 'node:path';
import {validId} from './protocol.mjs';

const now = () => Math.floor(Date.now() / 1000);

// One process owns the private state file. It stores only deadlines and signed
// request nonces. The SQL transaction, never this cache, allocates a seat.
export class Deadlines {
  static supportsSimulation = true;
  #file;
  #scope;
  #notify;
  #timer;
  #pending;
  #seen;

  constructor(file, notify, scope = undefined) {
    if (scope !== undefined && scope !== 'simulation') throw Error('Invalid scheduled WS scope');
    this.#file = file;
    this.#scope = scope;
    this.#notify = notify;
    mkdirSync(dirname(file), {recursive: true, mode: 0o700});
    const snapshot = existsSync(file)
      ? JSON.parse(readFileSync(file, 'utf8'))
      : {version: 1, scope, deadlines: [], seen: []};
    if (snapshot.version !== 1 || snapshot.scope !== scope || !Array.isArray(snapshot.deadlines) || !Array.isArray(snapshot.seen)) {
      throw Error('Invalid scheduled WS state');
    }
    const current = now();
    this.#seen = new Map(snapshot.seen.filter(([, end]) => end > current));
    this.#pending = new Map();
    for (const [group, end] of snapshot.deadlines) {
      if (!validId(group) || !validId(end)) throw Error('Invalid stored deadline');
      if (end > current) this.#pending.set(group + ':' + end, [group, end]);
    }
    this.#persist(this.#seen, this.#pending);
    this.#arm();
  }

  #persist(seen, pending) {
    const next = this.#file + '.tmp';
    const fd = openSync(next, 'w', 0o600);
    try {
      writeFileSync(fd, JSON.stringify({version: 1, scope: this.#scope, seen: [...seen], deadlines: [...pending.values()]}));
      fsyncSync(fd);
    } finally { closeSync(fd); }
    renameSync(next, this.#file);
  }

  accept(event) {
    if (event.scope !== this.#scope) throw Error('Scheduled WS scope mismatch');
    const current = now();
    if (this.#seen.has(event.nonce)) return false;
    const seen = new Map([...this.#seen].filter(([, end]) => end > current));
    seen.set(event.nonce, event.issuedAt + 31);
    const pending = new Map(this.#pending);
    const entries = event.type === 'availability'
      ? event.expiries.map(end => [event.groupId, end])
      : event.type === 'restore' ? event.deadlines : [];
    // Late or reordered messages cannot cancel a more recent deadline.
    // Early cancellation can produce one harmless extra cache invalidation.
    for (const [group, end] of entries) {
      if (end > current) pending.set(group + ':' + end, [group, end]);
    }
    this.#persist(seen, pending);
    this.#pending = pending;
    this.#seen = seen;
    this.#arm();
    return true;
  }

  #arm() {
    clearTimeout(this.#timer);
    if (!this.#pending.size) return;
    let first = Infinity;
    for (const [, end] of this.#pending.values()) first = Math.min(first, end);
    const delay = Math.min(2147483647, Math.max(0, first * 1000 + 200 - Date.now()));
    this.#timer = setTimeout(() => this.#expire(), delay);
    this.#timer.unref();
  }

  #expire() {
    const current = now();
    const groups = new Set();
    for (const [key, [group, end]] of this.#pending) {
      if (end > current) continue;
      this.#pending.delete(key);
      groups.add(group);
    }
    for (const groupId of groups) this.#notify({type: 'availability', groupId, scope: this.#scope});
    // A restart discards deadlines in the past. Avoid an unnecessary disk
    // write here. The next accepted publication compacts the snapshot.
    this.#arm();
  }

  close() {
    clearTimeout(this.#timer);
  }
}
