<?php

declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Communications;

use App\Core\WebAdmin\Security\EmailAddress;
use DomainException;
use InvalidArgumentException;
use PDO;

/**
 * One thread per shopper, shared by authorised operators. IDs and audience
 * must come from the server's Accounts/WebAdmin and enrollment adapters.
 * Request handlers do not accept role, address or sender headers from users.
 */
final class Communications
{
    private readonly Store $store;

    public function __construct(
        PDO $db,
        ?callable $clock = null,
        private readonly string $countryCode = '',
        ?\Closure $authorize = null,
        private readonly ?Recipients $recipients = null
    ) {
        $this->store = new Store($db, $clock, $authorize);
        if ($countryCode !== '' && !preg_match('/^[1-9][0-9]{0,2}$/D', $countryCode)) {
            throw new InvalidArgumentException('communications.country_code');
        }
    }

    public function notices(PDO $owner, callable $work): mixed
    {
        return $this->store->notices($owner, $work);
    }

    /** @return list<string> */
    public function schema(): array
    {
        return $this->store->schema();
    }

    /** Call only from the migration process, not on page requests. */
    public function install(): void
    {
        foreach ($this->schema() as $sql) {
            $this->store->sql($sql);
        }
    }

    public function send(
        int $userId,
        ?int $staffId,
        #[\SensitiveParameter] string $body,
        ?string $token = null
    ): array {
        self::identity($userId, $staffId);
        $body = self::text($body, 4000);
        $key = $token === null ? null : self::key("chat:$userId:" . ($staffId ?? 0), $token);
        $s = $this->store;
        return $s->locked('chat', function (int $now) use ($s, $userId, $staffId, $body, $key): array {
            $this->requireActive($userId);
            if ($key !== null) {
                $row = $s->row('SELECT id,user_id,staff_id,body,sent_at FROM sc_chat_messages WHERE request_key=?', [$key]);
                if ($row !== null) {
                    if ($row['body'] !== $body) {
                        throw new DomainException('chat.idempotency_conflict');
                    }
                    return self::message($row, $staffId !== null);
                }
            }

            $author = $staffId === null ? 'staff_id IS NULL' : 'staff_id = ?';
            $params = [$userId, $now - 60];
            if ($staffId !== null) {
                $params[] = $staffId;
            }
            if ((int) $s->scalar("SELECT COUNT(*) FROM sc_chat_messages WHERE user_id=? AND sent_at>? AND $author", $params) >= 20) {
                throw new DomainException('chat.rate_limited');
            }

            $s->sql('INSERT INTO sc_chat_messages (user_id,staff_id,body,sent_at,request_key) VALUES (?,?,?,?,?)',
                [$userId, $staffId, $body, $now, $key]);
            $id = $s->id();
            if ($staffId !== null) {
                Push::enqueue($s, $userId, $id, $now);
            }
            return self::message([
                'id' => $id,
                'user_id' => $userId,
                'staff_id' => $staffId,
                'body' => $body,
                'sent_at' => $now,
            ], $staffId !== null);
        });
    }

    public function thread(int $userId, bool $isAdmin, int $after = 0, ?int $staffId = null, int $before = 0): array
    {
        $reader = self::reader($userId, $isAdmin, $staffId);
        $this->requireActive($userId);
        if ($after < 0 || $before < 0 || ($before && $after)) {
            throw new InvalidArgumentException('chat.cursor');
        }
        $s = $this->store;
        $rows = $s->rows(
            'SELECT id,user_id,staff_id,body,sent_at FROM sc_chat_messages WHERE user_id=? AND id'
            . ($before ? '<? ORDER BY id DESC' : '>? ORDER BY id') . ' LIMIT 101',
            [$userId, $before ?: $after]
        );
        $more = count($rows) > 100;
        if ($more) {
            array_pop($rows);
        }
        if ($before) {
            $rows = array_reverse($rows);
        }
        $read = (int) $s->scalar('SELECT through_id FROM sc_chat_cursors WHERE user_id=? AND reader_id=?', [$userId, $reader]);
        $peer = (int) $s->scalar('SELECT MAX(through_id) FROM sc_chat_cursors WHERE user_id=? AND reader_id '
            . ($isAdmin ? '= 0' : '<> 0'), [$userId]);
        $messages = [];
        foreach ($rows as $row) {
            $m = self::message($row, $isAdmin);
            $m['read'] = $m['id'] <= ($m['from_staff'] === $isAdmin ? $peer : $read);
            $messages[] = $m;
        }

        return [
            'messages' => $messages,
            'more' => !$before && $more,
            'before' => $before && $more ? (int) $rows[0]['id'] : 0,
            'through' => $messages === [] ? $after : end($messages)['id'],
            'read_through' => $read,
            'unread' => $this->countUnread($userId, $reader),
        ];
    }

    /** Never advance the cursor into a different thread or into future messages. */
    public function read(int $userId, bool $isAdmin, int $through, ?int $staffId = null): int
    {
        $reader = self::reader($userId, $isAdmin, $staffId);
        if ($through < 1) {
            throw new InvalidArgumentException('chat.cursor');
        }
        $s = $this->store;
        return $s->locked('chat', function () use ($s, $userId, $reader, $through): int {
            $this->requireActive($userId);
            if (!$s->scalar('SELECT id FROM sc_chat_messages WHERE id=? AND user_id=?', [$through, $userId])) {
                throw new DomainException('chat.cursor');
            }
            $current = $s->scalar('SELECT through_id FROM sc_chat_cursors WHERE user_id=? AND reader_id=?', [$userId, $reader]);
            if ($current === false) {
                $s->sql('INSERT INTO sc_chat_cursors (user_id,reader_id,through_id) VALUES (?,?,?)',
                    [$userId, $reader, $through]);
            } elseif ((int) $current < $through) {
                $s->sql('UPDATE sc_chat_cursors SET through_id=? WHERE user_id=? AND reader_id=?',
                    [$through, $userId, $reader]);
            }
            if ($reader === 0) {
                $s->sql('DELETE FROM sc_push_jobs WHERE message_id<=? AND device_id IN (SELECT id FROM sc_push_devices WHERE user_id=?)',
                    [$through, $userId]);
            }
            return $this->countUnread($userId, $reader);
        });
    }

    public function unread(?int $userId, ?int $staffId = null): int
    {
        $reader = self::reader($userId ?? 1, $userId === null, $staffId);
        return $this->countUnread($userId, $reader);
    }

    /** Null staffId opts into the shared team cursor. Positive IDs keep a separate cursor per operator. */
    public function inbox(?int $staffId = null, int $limit = 100, int $offset = 0): array
    {
        $reader = self::reader(1, true, $staffId);
        if ($limit < 1 || $limit > 250 || $offset < 0) {
            throw new InvalidArgumentException('chat.page');
        }
        $active = $this->recipients ? 'WHERE a.user_id IN (' . $this->recipients->activeIds() . ')' : '';
        $data = $this->store->rows(
            "SELECT m.user_id,m.body,m.staff_id,m.id AS last_id,m.sent_at AS last_at,t.unread
               FROM sc_chat_messages m JOIN (
                   SELECT a.user_id,MAX(a.id) AS last_id,
                          SUM(CASE WHEN a.staff_id IS NULL AND a.id>COALESCE(c.through_id,0) THEN 1 ELSE 0 END) AS unread
                     FROM sc_chat_messages a
                     LEFT JOIN sc_chat_cursors c ON c.user_id=a.user_id AND c.reader_id=?
                    $active
                    GROUP BY a.user_id
               ) t ON t.last_id=m.id
              ORDER BY m.id DESC LIMIT $limit OFFSET $offset", [$reader]
        );
        return array_map(static function (array $row): array {
            foreach (['user_id','last_id','last_at','staff_id','unread'] as $column) {
                if ($row[$column] !== null) {
                    $row[$column] = (int) $row[$column];
                }
            }
            return $row;
        }, $data);
    }

    /**
     * Receive only server-authorised records, including any membership and segment filters.
     * One normalised mailbox per campaign, even if an account attends several groups.
     */
    public function audience(#[\SensitiveParameter] array $recipients): array
    {
        $audience = [];
        foreach ($recipients as $row) {
            if (!is_array($row) || !is_string($row['email'] ?? null)
                || !is_int($row['id'] ?? null) && !is_string($row['id'] ?? null)) {
                throw new InvalidArgumentException('mail.recipient');
            }
            $id = filter_var($row['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                throw new InvalidArgumentException('mail.recipient');
            }
            $email = EmailAddress::fromString($row['email'])->value();
            $phone = is_string($row['phone'] ?? null) ? trim($row['phone']) : '';
            $audience[$email] ??= [
                'id' => $id, 'email' => $email,
                'name' => is_string($row['name'] ?? null) ? trim($row['name']) : '',
                'phone' => $phone, 'whatsapp' => $this->whatsapp($phone),
                'locale' => in_array($row['locale'] ?? null, ['es','eu','en'], true) ? $row['locale'] : 'es',
            ];
        }
        ksort($audience);
        return array_values($audience);
    }

    public function whatsapp(string $phone): ?string
    {
        if (!preg_match('/^(\+|00)?[0-9 ()\-.]{6,30}$/D', $phone)) {
            return null;
        }
        $digits = preg_replace('/[^0-9]/', '', $phone);
        if (str_starts_with($phone, '00')) {
            $digits = substr($digits, 2);
        } elseif (!str_starts_with($phone, '+')) {
            if ($this->countryCode === '') {
                return null;
            }
            $digits = $this->countryCode . $digits;
        }
        return preg_match('/^[1-9][0-9]{7,14}$/D', $digits) ? 'https://wa.me/' . $digits : null;
    }

    public function queue(
        int $staffId,
        string $token,
        #[\SensitiveParameter] array $recipients,
        #[\SensitiveParameter] string $subject,
        #[\SensitiveParameter] string $body
    ): array {
        self::identity($staffId);
        $key = self::key("mail:$staffId", $token);
        if (preg_match('/[\x00-\x1F\x7F]/', $subject)) {
            throw new InvalidArgumentException('mail.subject');
        }
        $subject = self::text($subject, 255);
        $body = self::text($body, 32000);
        $rows = $this->audience($recipients);
        if (!$rows) {
            throw new InvalidArgumentException('mail.empty');
        }
        $list = array_map(static fn (array $row): array => [$row['email'], $row['id'], $row['locale']], $rows);
        $fingerprint = hash('sha256', json_encode([$subject, $body, $list], JSON_THROW_ON_ERROR));
        $s = $this->store;
        $id = $s->locked('campaign', function (int $now) use ($s, $staffId, $key, $fingerprint, $subject, $body, $rows): int {
            $found = $s->row('SELECT id,fingerprint FROM sc_mail_campaigns WHERE request_key=?', [$key]);
            if ($found !== null) {
                if (!hash_equals($found['fingerprint'], $fingerprint)) {
                    throw new DomainException('mail.idempotency_conflict');
                }
                return (int) $found['id'];
            }
            $s->sql('INSERT INTO sc_mail_campaigns (staff_id,request_key,fingerprint,subject,body,created_at) VALUES (?,?,?,?,?,?)',
                [$staffId, $key, $fingerprint, $subject, $body, $now]);
            $id = $s->id();
            foreach ($rows as $row) {
                $s->sql("INSERT INTO sc_mail_jobs (campaign_id,user_id,email,locale,state,due_at) VALUES (?,?,?,?,'pending',?)",
                    [$id, $row['id'], $row['email'], $row['locale'], $now]);
            }
            return $id;
        });
        return $this->campaigns($id)[0];
    }

    public function campaigns(?int $onlyId = null): array
    {
        $data = $this->store->rows(
            "SELECT c.id,c.created_at,c.subject,COUNT(*) AS total,
                    SUM(CASE WHEN j.state='sent' THEN 1 ELSE 0 END) AS sent,
                    SUM(CASE WHEN j.state='failed' THEN 1 ELSE 0 END) AS failed
               FROM sc_mail_campaigns c JOIN sc_mail_jobs j ON j.campaign_id=c.id"
            . ($onlyId === null ? '' : ' WHERE c.id=?')
            . ' GROUP BY c.id,c.created_at,c.subject ORDER BY c.id DESC LIMIT 50',
            $onlyId === null ? [] : [$onlyId]
        );
        return array_map(static function (array $row): array {
            foreach (['id','created_at','total','sent','failed'] as $key) {
                $row[$key] = (int) $row[$key];
            }
            $row['pending'] = $row['total'] - $row['sent'] - $row['failed'];
            $row['status'] = $row['pending'] > 0 ? 'pending' : ($row['failed'] > 0 ? 'failed' : 'sent');
            return $row;
        }, $data);
    }

    /** A single delivery or an explicit idle/throttle result. */
    public function dispatch(callable $deliver): array
    {
        return (new MailQueue($this->store, $this->recipients))->dispatch($deliver);
    }

    private function requireActive(int $userId): void
    {
        if ($this->recipients && !$this->recipients->active($userId)) {
            throw new DomainException('profile');
        }
    }

    private function countUnread(?int $userId, int $reader): int
    {
        return (int) $this->store->scalar(
            'SELECT COUNT(*) FROM sc_chat_messages m LEFT JOIN sc_chat_cursors c ON c.user_id=m.user_id AND c.reader_id=?
              WHERE m.id>COALESCE(c.through_id,0) AND m.staff_id IS '
            . ($reader === 0 ? 'NOT NULL' : 'NULL')
            . ($userId === null && $this->recipients ? ' AND m.user_id IN (' . $this->recipients->activeIds() . ')' : '')
            . ($userId === null ? '' : ' AND m.user_id=?'),
            $userId === null ? [$reader] : [$reader, $userId]
        );
    }

    private static function message(array $row, bool $isAdmin): array
    {
        $staff = $row['staff_id'] !== null;
        return [
            'id' => (int) $row['id'], 'user_id' => (int) $row['user_id'],
            'from_staff' => $staff, 'staff_id' => $staff ? ($isAdmin ? (int) $row['staff_id'] : true) : null,
            'body' => $row['body'], 'sent_at' => (int) $row['sent_at'],
        ];
    }

    private static function identity(int $userId, ?int $staffId = null): void
    {
        if ($userId < 1 || ($staffId !== null && $staffId < 1)) {
            throw new InvalidArgumentException('chat.identity');
        }
    }

    private static function reader(int $userId, bool $isAdmin, ?int $staffId): int
    {
        self::identity($userId, $staffId);
        if (!$isAdmin && $staffId !== null) {
            throw new InvalidArgumentException('chat.reader');
        }
        return $isAdmin ? ($staffId ?? -1) : 0;
    }

    private static function text(#[\SensitiveParameter] string $value, int $limit): string
    {
        $value = trim(str_replace(["\r\n", "\r"], "\n", $value), " \t\n");
        if ($value === '' || strlen($value) > $limit || !preg_match('//u', $value)
            || preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $value)) {
            throw new InvalidArgumentException('communications.text');
        }
        return $value;
    }

    private static function key(string $scope, string $token): string
    {
        if (!preg_match('/^[a-zA-Z0-9_.:-]{8,160}$/D', $token)) {
            throw new InvalidArgumentException('communications.request_id');
        }
        return hash('sha256', "$scope:$token");
    }
}
