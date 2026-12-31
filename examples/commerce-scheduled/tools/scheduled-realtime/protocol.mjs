import {createHmac, timingSafeEqual} from 'node:crypto';
import {isAbsolute} from 'node:path';

export const WS_PATH = '/scheduled/ws';
export const POST_PATH = '/scheduled/publish';
export const validId = value => Number.isSafeInteger(value) && value > 0;
const validTime = value => validId(value) && value <= 9999999999;

function origin(value, protocol) {
  const url = new URL(value);
  if (value !== url.origin || (url.protocol !== protocol &&
      !(url.protocol === protocol.replace('s:', ':') && ['127.0.0.1', 'localhost'].includes(url.hostname)))) {
    throw Error('Expected an exact TLS origin (HTTP only on loopback)');
  }
  return value;
}

function localTarget(value) {
  const match = /^http:\/\/127\.0\.0\.1:([1-9]\d{0,4})$/.exec(value);
  if (match && +match[1] <= 65535) return {host: '127.0.0.1', port: +match[1]};
  if (/^unix:\/\/\/[A-Za-z0-9_./-]+\.sock$/.test(value) && !value.includes('..')) {
    return {path: value.slice('unix://'.length)};
  }
  throw Error('Expected private loopback or Unix publisher endpoint');
}

export function readConfig(env = process.env) {
  const value = key => (env['SCHEDULED_WS_' + key] ?? '').trim();
  const secret = value('SECRET');
  const port = Number(value('PORT'));
  const state = value('STATE');
  const url = value('URL');
  const origins = new Set(value('ORIGINS').split(',').map(o => origin(o.trim(), 'https:')));
  const remote = value('REMOTE_PUBLISH') === '1';
  if (Buffer.byteLength(secret) < 32 || !validId(port) || port > 65535 || !isAbsolute(state)
      || !state.endsWith('.json') || !url.endsWith(WS_PATH)) throw Error('Invalid scheduled WS configuration');
  const endpoint = origin(url.slice(0, -WS_PATH.length), 'wss:');
  if (remote && (!endpoint.startsWith('wss://') || value('PUBLISH') !== endpoint.replace('wss:', 'https:'))) {
    throw Error('Remote publication must share the WSS authority via HTTPS');
  }
  const publisher = remote ? null : localTarget(value('PUBLISH'));
  if (publisher?.port === port) throw Error('The publication listener must be private');
  return {secret, port, origins, remote, publisher, state};
}

function signed(scope, secret, value, signature) {
  if (typeof signature !== 'string' || !/^[0-9a-f]{64}$/.test(signature)) return false;
  const expected = createHmac('sha256', secret).update('scheduled-v1:' + scope + ':').update(value).digest();
  return timingSafeEqual(expected, Buffer.from(signature, 'hex'));
}

function readEnvelope(purpose, value, signature, secret, supportsSimulation) {
  // Live keeps its original signature and has no scope field. Only a second
  // signature domain can authorize a simulation. An old binary rejects it.
  const live = signed(purpose, secret, value, signature);
  if (!live && (supportsSimulation !== true || !signed('simulation:' + purpose, secret, value, signature))) return null;
  let obj;
  try { obj = JSON.parse(purpose === 'client' ? Buffer.from(value, 'base64url') : value); } catch { return null; }
  if (!obj || (live ? Object.hasOwn(obj, 'scope') : obj.scope !== 'simulation')) return null;
  const now = Math.floor(Date.now() / 1000);
  if (!validTime(obj?.issuedAt) || obj.issuedAt > now + 5 || obj.issuedAt < now - 30
      || typeof obj.nonce !== 'string' || !/^[0-9a-f]{32}$/.test(obj.nonce)) return null;
  return obj;
}

// One-use connection grants. The browser has no operation to choose its room.
export function readGrant(message, secret, used, supportsSimulation = false) {
  let ticket;
  try { ticket = JSON.parse(message)?.token; } catch { return null; }
  if (typeof ticket !== 'string' || !/^[a-zA-Z0-9_-]+\.[a-f0-9]{64}$/.test(ticket)) return null;
  const [claims, signature] = ticket.split('.');
  const grant = readEnvelope('client', claims, signature, secret, supportsSimulation);
  if (!grant || (grant.userId !== null && !validId(grant.userId))
      || typeof grant.admin !== 'boolean') return null;
  const replayKey = grant.scope ? 'simulation:' + grant.nonce : grant.nonce;
  if (used.has(replayKey)) return null;
  used.set(replayKey, grant.issuedAt + 31);
  return {userId: grant.userId, admin: grant.admin, scope: grant.scope};
}

// Only authenticated, narrowly typed invalidations can be published. Never
// forward a request object, a client-selected payload, an account ID or a count.
export function readPublication(body, signature, secret, supportsSimulation = false) {
  const event = readEnvelope('publish', body, signature, secret, supportsSimulation);
  if (!event) return null;
  switch (event.type) {
    case 'health': return event;
    case 'account': return validId(event.userId) ? event : null;
    case 'availability':
      return validId(event.groupId) && Array.isArray(event.expiries)
        && event.expiries.length <= 2048 && event.expiries.every(validTime) ? event : null;
    case 'restore':
      return Array.isArray(event.deadlines) && event.deadlines.length <= 512
        && event.deadlines.every(row => Array.isArray(row) && row.length === 2
          && validId(row[0]) && validTime(row[1])) ? event : null;
    default: return null;
  }
}
