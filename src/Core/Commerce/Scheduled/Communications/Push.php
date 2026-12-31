<?php

declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Communications;

use DomainException;
use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Web Push for account holders who have explicitly subscribed. Delivery is
 * coalesced per device and contains only a generic alert plus an unread count.
 */
final class Push
{
    private readonly Store $store;

    public function __construct(PDO $db, ?callable $clock = null, ?\Closure $authorize = null,
        private readonly ?Recipients $recipients = null)
    {
        $this->store = new Store($db, $clock, $authorize);
    }

    public function subscribe(int $userId, #[\SensitiveParameter] array $subscription, string $locale = 'es'): void
    {
        $endpoint = $subscription['endpoint'] ?? null;
        $p256dh = $subscription['keys']['p256dh'] ?? null;
        $auth = $subscription['keys']['auth'] ?? null;
        if ($userId < 1 || !self::endpoint($endpoint) || !in_array($locale, ['es', 'eu', 'en'], true)
            || !self::key($p256dh, 65) || !self::key($auth, 16)) {
            throw new InvalidArgumentException('push.subscription');
        }

        $s = $this->store;
        $s->locked('chat', function (int $now) use ($s, $userId, $endpoint, $p256dh, $auth, $locale): void {
            if ($this->recipients && !$this->recipients->active($userId)) {
                throw new DomainException('profile');
            }
            $key = hash('sha256', $endpoint);
            $found = $s->row('SELECT id,user_id FROM sc_push_devices WHERE fingerprint=?', [$key]);
            if ($found !== null) {
                if ((int) $found['user_id'] !== $userId) {
                    throw new DomainException('push.subscription_owner');
                }
                $s->sql('UPDATE sc_push_devices SET p256dh=?,auth=?,locale=?,updated_at=? WHERE id=?',
                    [$p256dh, $auth, $locale, $now, $found['id']]);
                return;
            }
            if ((int) $s->scalar('SELECT COUNT(*) FROM sc_push_devices WHERE user_id=?', [$userId]) >= 10) {
                throw new DomainException('push.devices_limit');
            }
            $s->sql('INSERT INTO sc_push_devices (user_id,fingerprint,endpoint,p256dh,auth,locale,updated_at)
                    VALUES (?,?,?,?,?,?,?)', [$userId, $key, $endpoint, $p256dh, $auth, $locale, $now]);
        });
    }

    public function subscribed(int $userId, #[\SensitiveParameter] string $endpoint): bool
    {
        if ($userId < 1 || !self::endpoint($endpoint)) {
            return false;
        }
        return (bool) $this->store->scalar('SELECT id FROM sc_push_devices WHERE user_id=? AND fingerprint=?',
            [$userId, hash('sha256', $endpoint)]);
    }

    public function unsubscribe(int $userId, #[\SensitiveParameter] string $endpoint): void
    {
        if ($userId < 1 || !self::endpoint($endpoint)) {
            throw new InvalidArgumentException('push.subscription');
        }
        $s = $this->store;
        $s->locked('chat', static function () use ($s, $userId, $endpoint): void {
            $id = $s->scalar('SELECT id FROM sc_push_devices WHERE user_id=? AND fingerprint=?',
                [$userId, hash('sha256', $endpoint)]);
            if ($id !== false) {
                self::removeDevice($s, (int) $id);
            }
        });
    }

    /** @internal Called inside the same transaction as the staff message. */
    public static function enqueue(Store $s, int $userId, int $messageId, int $now): void
    {
        // Replace a pending notification instead of multiplying alerts for a burst.
        $s->sql('DELETE FROM sc_push_jobs WHERE device_id IN (SELECT id FROM sc_push_devices WHERE user_id=?)', [$userId]);
        $s->sql('INSERT INTO sc_push_jobs (device_id,message_id,due_at)
                 SELECT id,?,? FROM sc_push_devices WHERE user_id=?', [$messageId, $now + 2, $userId]);
    }

    /** @param callable(array):string $deliver */
    public function dispatch(callable $deliver): string
    {
        $s = $this->store;
        $job = $s->locked('chat', static function (int $now) use ($s): ?array {
            $s->sql('DELETE FROM sc_push_jobs WHERE due_at<? OR (attempts>=5 AND lease_until<=?)', [$now - 86400, $now]);
            $row = $s->row('SELECT j.device_id,j.message_id,j.attempts,d.user_id,d.endpoint,d.p256dh,d.auth,d.locale
                             FROM sc_push_jobs j JOIN sc_push_devices d ON d.id=j.device_id
                            WHERE j.due_at<=? AND (j.lease_until IS NULL OR j.lease_until<=?)
                            ORDER BY j.due_at,j.device_id LIMIT 1', [$now, $now]);
            if (!$row) {
                return null;
            }
            $row['lease'] = bin2hex(random_bytes(16));
            $s->sql('UPDATE sc_push_jobs SET lease=?,lease_until=?,attempts=attempts+1 WHERE device_id=?',
                [$row['lease'], $now + 90, $row['device_id']]);
            $row['unread'] = (int) $s->scalar(
                'SELECT COUNT(*) FROM sc_chat_messages m LEFT JOIN sc_chat_cursors c ON c.user_id=m.user_id AND c.reader_id=0
                 WHERE m.user_id=? AND m.staff_id IS NOT NULL AND m.id>COALESCE(c.through_id,0)', [$row['user_id']]
            );
            return $row;
        });
        if (!$job) {
            return 'idle';
        }
        if ($this->recipients && !$this->recipients->active((int) $job['user_id'])) {
            // A previously queued device is no longer an eligible destination.
            $result = 'gone';
        } elseif ($job['unread'] === 0) {
            $result = 'read';
        } else {
            try {
                $result = $deliver([
                    'subscription' => ['endpoint' => $job['endpoint'], 'keys' => ['p256dh' => $job['p256dh'], 'auth' => $job['auth']]],
                    'locale' => $job['locale'],
                    'unread' => $job['unread'],
                ]);
                if (!in_array($result, ['sent', 'gone', 'retry'], true)) {
                    $result = 'retry';
                }
            } catch (Throwable) {
                $result = 'retry';
            }
        }
        return $s->locked('chat', static function (int $now) use ($s, $job, $result): string {
            // A new message, read or unsubscribe may have invalidated this lease.
            $params = [$job['device_id'], $job['lease']];
            $where = ' WHERE device_id=? AND lease=?';
            $backoff = [60, 300, 900, 3600][(int) $job['attempts']] ?? null;
            if ($result === 'retry' && $backoff !== null) {
                $s->sql('UPDATE sc_push_jobs SET lease=NULL,lease_until=NULL,due_at=?' . $where, [$now + $backoff, ...$params]);
                return 'retry';
            }
            $ack = $s->sql('DELETE FROM sc_push_jobs' . $where, $params);
            if ($result === 'gone' && $ack->rowCount() === 1) {
                self::removeDevice($s, (int) $job['device_id']);
            }
            return $result === 'retry' ? 'failed' : $result;
        });
    }

    private static function removeDevice(Store $s, int $id): void
    {
        $s->sql('DELETE FROM sc_push_jobs WHERE device_id=?', [$id]);
        $s->sql('DELETE FROM sc_push_devices WHERE id=?', [$id]);
    }

    private static function endpoint(#[\SensitiveParameter] mixed $endpoint): bool
    {
        return is_string($endpoint) && strlen($endpoint) <= 2048
            && preg_match('~\Ahttps://(?:fcm\.googleapis\.com|updates\.push\.services\.mozilla\.com|web\.push\.apple\.com|(?:[a-z0-9-]+\.)?notify\.windows\.com)/[a-zA-Z0-9._?=&:%/+-]+\z~D', $endpoint) === 1;
    }

    private static function key(#[\SensitiveParameter] mixed $value, int $length): bool
    {
        if (!is_string($value) || !preg_match('/^[a-zA-Z0-9_-]{20,96}$/D', $value)) {
            return false;
        }
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        return is_string($decoded) && strlen($decoded) === $length
            && ($length !== 65 || $decoded[0] === "\x04")
            && rtrim(strtr(base64_encode($decoded), '+/', '-_'), '=') === $value;
    }
}
