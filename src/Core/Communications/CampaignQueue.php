<?php

declare(strict_types=1);

namespace App\Core\Communications;

use App\Core\WebAdmin\Http\WebAdminUi;
use App\Core\WebAdmin\Mail\WebAdminMailTransportInterface;
use App\Core\WebAdmin\Security\EmailAddress;
use DomainException;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * One queue per site, in a persistent directory outside the document root.
 * The caller authorizes all reads, including recipient data in detail().
 */
final class CampaignQueue
{
    public const FILENAME = 'campaigns.sqlite';
    public const MAX_RECIPIENTS = 5000;
    private const VERSION = 1;
    private const APPLICATION_ID = 1279476557;
    /** A replay must be a recorded failure before acceptance, never an unknown SMTP outcome. */
    private const RETRYABLE = "status = 'failed' AND reason IN ('lookup_failed','compose_failed','invalid_recipient','transport_failed')";
    private readonly PDO $db;
    private readonly string $path;

    public function __construct(string $privateDirectory)
    {
        if ($privateDirectory === '' || is_link($privateDirectory)
            || (!is_dir($privateDirectory) && !@mkdir($privateDirectory, 0700, true) && !is_dir($privateDirectory))) {
            throw new RuntimeException('Invalid campaign storage directory.');
        }
        $directory = realpath($privateDirectory);
        $root = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');
        $public = $root === '' ? false : realpath($root);
        if ($directory === false || ($public !== false
            && str_starts_with(strtolower($directory . DIRECTORY_SEPARATOR), strtolower($public . DIRECTORY_SEPARATOR)))) {
            throw new RuntimeException('Campaign storage must be private.');
        }
        $this->path = $directory . DIRECTORY_SEPARATOR . self::FILENAME;
        if (is_link($this->path) || (file_exists($this->path) && !is_file($this->path))) {
            throw new RuntimeException('Invalid campaign database.');
        }
        if (!is_file($this->path)) {
            $handle = @fopen($this->path, 'xb');
            if ($handle !== false) {
                fclose($handle);
                if (!chmod($this->path, 0600)) {
                    throw new RuntimeException('Cannot protect campaign database.');
                }
            } elseif (!is_file($this->path)) {
                throw new RuntimeException('Cannot create campaign database.');
            }
        }
        $this->db = new PDO('sqlite:' . $this->path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->db->exec('PRAGMA busy_timeout = 3000; PRAGMA foreign_keys = ON; PRAGMA synchronous = FULL');
        if ((int) $this->db->query('PRAGMA user_version')->fetchColumn() === 0) {
            $this->write($this->install(...));
        }
        if ((int) $this->db->query('PRAGMA user_version')->fetchColumn() !== self::VERSION
            || (int) $this->db->query('PRAGMA application_id')->fetchColumn() !== self::APPLICATION_ID) {
            throw new RuntimeException('Unexpected campaign database schema.');
        }
        // Additive extension to v1. The original delivery CHECK and timestamps remain intact.
        $this->db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS campaign_controls (
                campaign_id INTEGER PRIMARY KEY REFERENCES campaigns(id),
                paused INTEGER NOT NULL CHECK (paused IN (0,1)),
                last_action TEXT NOT NULL,
                last_revision TEXT NOT NULL
            )
            SQL);
    }

    public function workspace(): CommunicationStore
    {
        return new CommunicationStore($this->db);
    }

    private function install(): void
    {
        // A concurrent first request may have finished setup before BEGIN IMMEDIATE.
        if ((int) $this->db->query('PRAGMA user_version')->fetchColumn() !== 0) {
            return;
        }
        if ((int) $this->db->query('PRAGMA application_id')->fetchColumn() !== 0
            || $this->db->query('SELECT 1 FROM sqlite_master LIMIT 1')->fetchColumn() !== false) {
            throw new RuntimeException('Campaign storage is not empty.');
        }
        $this->db->exec(<<<'SQL'
            CREATE TABLE campaigns (
                id INTEGER PRIMARY KEY,
                request_hash TEXT NOT NULL UNIQUE,
                actor_id TEXT NOT NULL,
                subject TEXT NOT NULL,
                payload TEXT NOT NULL,
                created_at INTEGER NOT NULL
            );
            CREATE TABLE deliveries (
                id INTEGER PRIMARY KEY,
                campaign_id INTEGER NOT NULL REFERENCES campaigns(id),
                account_id TEXT NOT NULL,
                email TEXT NOT NULL,
                label TEXT NOT NULL,
                eligibility TEXT,
                status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN
                    ('pending','sending','sent','failed','skipped','uncertain')),
                attempts INTEGER NOT NULL DEFAULT 0,
                reason TEXT NOT NULL DEFAULT '',
                due_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL,
                UNIQUE (campaign_id, account_id),
                UNIQUE (campaign_id, email)
            );
            CREATE INDEX delivery_schedule ON deliveries(status, due_at, id);
            CREATE INDEX delivery_history ON deliveries(campaign_id, id);
            SQL);
        $this->db->exec('PRAGMA application_id = ' . self::APPLICATION_ID);
        $this->db->exec('PRAGMA user_version = ' . self::VERSION);
    }

    private function write(callable $action): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $action();
            $this->db->exec('COMMIT');
            return $result;
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * The preview supplies a stable per-form request ID, separate from CSRF.
     * Pass only message and audience settings, never request/session data.
     *
     * @param array{subject:string,...} $campaign
     * @param array<array{id:string|int,email:string,label?:string,eligibility?:string}> $recipients
     */
    public function enqueue(
        #[SensitiveParameter] string $requestId,
        string $actorId,
        #[SensitiveParameter] array $campaign,
        #[SensitiveParameter] array $recipients,
        bool $allowWait = true
    ): int {
        self::text($requestId, 160);
        self::text($actorId, 160);
        $subject = self::text($campaign['subject'] ?? null, 255);
        $payload = json_encode($campaign, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 16);
        if (strlen($payload) > (isset($campaign['versions']) ? 786432 : 131072) || !$recipients || count($recipients) > self::MAX_RECIPIENTS) {
            throw new InvalidArgumentException('Invalid campaign size.');
        }
        $request = hash('sha256', $actorId . "\0" . $requestId);
        return $this->write(function () use ($request, $actorId, $subject, $payload, $recipients, $allowWait): int {
            $previous = $this->db->prepare('SELECT id FROM campaigns WHERE request_hash = ?');
            $previous->execute([$request]);
            $existing = $previous->fetchColumn();
            if ($existing !== false) {
                return (int) $existing;
            }
            // Check under BEGIN IMMEDIATE. Another batch could fill the quota after preview.
            if (!$allowWait && $this->quotaResumesAt() !== null) {
                throw new DomainException(WebAdminUi::text(
                    'Se ha alcanzado el límite de envíos desde la revisión. Confirma si quieres dejar el comunicado en espera.',
                    'Berrikusi ondoren bidalketen mugara iritsi gara. Berretsi jakinarazpena zain utzi nahi baduzu.'
                ));
            }
            $now = time();
            $this->db->prepare(
                'INSERT INTO campaigns (request_hash, actor_id, subject, payload, created_at) VALUES (?, ?, ?, ?, ?)'
            )->execute([$request, $actorId, $subject, $payload, $now]);
            $id = (int) $this->db->lastInsertId();
            if (isset($campaign['assets'])) {
                $this->workspace()->link('campaign', (string)$id, array_keys($campaign['assets']));
            }
            $add = $this->db->prepare(<<<'SQL'
                INSERT INTO deliveries (campaign_id, account_id, email, label, eligibility, due_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?)
                ON CONFLICT(campaign_id, email) DO NOTHING
                SQL);
            foreach ($recipients as $recipient) {
                $account = $recipient['id'] ?? null;
                $account = self::text(is_int($account) ? (string) $account : $account, 160);
                $email = EmailAddress::fromString(self::text($recipient['email'] ?? null, 254))->value();
                $label = $recipient['label'] ?? '';
                $eligibility = $recipient['eligibility'] ?? null;
                if ($eligibility !== null && (!is_string($eligibility)
                    || preg_match('/\A[0-9a-fA-F]{64}\z/', $eligibility) !== 1)) {
                    throw new InvalidArgumentException('Invalid campaign eligibility.');
                }
                $add->execute([
                    $id, $account, $email, $label === '' ? '' : self::text($label, 512), $eligibility, $now, $now,
                ]);
            }
            return $id;
        });
    }

    /** First possible slot for the site, not a promise of delivery to any one person. */
    public function quotaResumesAt(): ?string
    {
        if (!$this->db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='reservations'")->fetchColumn()) {
            return null;
        }
        // Same rolling window as CampaignDispatcher. Ordinary ten-second spacing is not a quota warning.
        $slots = $this->db->prepare('SELECT reserved_at FROM reservations WHERE reserved_at > ? ORDER BY reserved_at DESC LIMIT 180');
        $slots->execute([time() - 3600]);
        $times = $slots->fetchAll(PDO::FETCH_COLUMN);
        if (count($times) < 180) return null;
        $first = max((float) $times[179] + 3600, (float) $times[0] + 10);
        return gmdate(DATE_ATOM, (int) ceil($first));
    }

    /** Compare immutable delivery snapshots without exposing account IDs or former addresses. */
    public function reuseChanges(int $id, array $recipients, ?array $sender): array
    {
        $original = $this->db->prepare('SELECT payload FROM campaigns WHERE id = ?');
        $original->execute([$id]);
        $previous = json_decode($original->fetchColumn(), true, 16, JSON_THROW_ON_ERROR)['sender'] ?? [];
        $items = $this->db->prepare('SELECT account_id, email FROM deliveries WHERE campaign_id = ?');
        $items->execute([$id]);
        $before = $items->fetchAll(PDO::FETCH_KEY_PAIR);
        $after = [];
        foreach ($recipients as $person) {
            $after[$person['id']] = EmailAddress::fromString($person['email'])->value();
        }
        ksort($before, SORT_STRING);
        ksort($after, SORT_STRING);
        // Saving a signature also rotates the sender's revision. Compare the visible fields separately.
        $fields = ['name', 'from', 'reply'];
        $identity = static fn(array $profile): array => array_map(static fn(string $field) => $profile[$field] ?? '', $fields);
        return [
            'recipients' => $before !== $after,
            'sender' => $identity($previous) !== $identity($sender ?? []),
            'signature' => ($previous['signature'] ?? '') !== ($sender['signature'] ?? ''),
        ];
    }

    private static function text(#[SensitiveParameter] mixed $value, int $maxBytes): string
    {
        if (!is_string($value) || trim($value) === '' || strlen($value) > $maxBytes
            || preg_match('/[\x00-\x1f\x7f]/u', $value) !== 0) {
            throw new InvalidArgumentException('Invalid campaign field.');
        }
        return $value;
    }

    public function recordEvent(string $kind, string $address, bool $sent): void
    {
        $this->write(function () use ($kind, $address, $sent): void {
            $this->db->exec("CREATE TABLE IF NOT EXISTS events (
                id INTEGER PRIMARY KEY, created_at INTEGER NOT NULL, kind TEXT NOT NULL, address TEXT NOT NULL, status TEXT NOT NULL
            )");
            $this->db->prepare('INSERT INTO events (created_at,kind,address,status) VALUES (?,?,?,?)')
                ->execute([time(), $kind, $address, $sent ? 'sent' : 'failed']);
            $this->db->prepare('DELETE FROM events WHERE created_at < ? OR id <= (SELECT MAX(id)-500 FROM events)')
                ->execute([time() - 90 * 86400]);
        });
    }

    public function recentEvents(): array
    {
        if (!$this->db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='events'")->fetchColumn()) return [];
        $q = $this->db->prepare("SELECT kind, address AS email, status, created_at AS createdAt
            FROM events WHERE created_at >= ? ORDER BY id DESC LIMIT 100");
        $q->execute([time() - 90 * 86400]);
        $entries = $q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($entries as &$row) $row['createdAt'] = gmdate(DATE_ATOM, (int) $row['createdAt']);
        return $entries;
    }

    /** Acquire the worker lock before SQLite, also covering the interval between claim and SMTP. */
    private function exclusive(callable $change): void
    {
        $lock = (new CampaignDispatcher($this->db, $this->path . '.lock'))->acquireLock();
        if ($lock === null) {
            throw new DomainException(WebAdminUi::text(
                'Hay un envío en curso. Espera unos segundos y vuelve a intentarlo.',
                'Bidalketa bat abian dago. Itxaron segundo batzuk eta saiatu berriro.'
            ));
        }
        try {
            $this->write($change);
        } finally {
            fclose($lock);
        }
    }

    /** Do not change the envelope of a queued delivery or an in-flight SMTP attempt. */
    public function changeSender(callable $change): void
    {
        $this->exclusive(function () use ($change): void {
            if ($this->pending()) throw new DomainException(WebAdminUi::text(
                'Espera a que terminen los envíos pendientes antes de cambiar el remitente.',
                'Itxaron zain dauden bidalketak amaitu arte bidaltzailea aldatu aurretik.'
            ));
            $change();
        });
    }

    /** Includes paused work, waiting retries and interrupted deliveries that need reconciliation. */
    public function pending(): bool
    {
        return $this->db->query(
            "SELECT 1 FROM deliveries WHERE status IN ('pending', 'sending') LIMIT 1"
        )->fetchColumn() !== false;
    }

    /** The caller verifies the operator's permissions and CSRF before changing the queue. */
    public function control(int $id, string $action, string $revision): void
    {
        if ($id < 1 || !in_array($action, ['pause', 'resume', 'cancel', 'retry'], true)
            || preg_match('/\A[0-9a-f]{64}\z/', $revision) !== 1) {
            self::conflict();
        }
        $this->exclusive(function () use ($id, $action, $revision): void {
            $last = $this->db->prepare('SELECT last_action, last_revision FROM campaign_controls WHERE campaign_id = ?');
            $last->execute([$id]);
            $previous = $last->fetch();
            if ($previous && $previous['last_action'] === $action && $previous['last_revision'] === $revision) {
                return; // A lost HTTP response must not enqueue a second manual attempt.
            }
            $row = $this->summaries(1, $id)[0] ?? null;
            if (!$row || $row['revision'] !== $revision || $row['status'] === 'sending') {
                self::conflict();
            }
            $allowed = match ($action) {
                'pause' => $row['pending'] && !$row['paused'],
                'resume' => $row['paused'],
                'cancel' => $row['pending'] > 0,
                'retry' => $row['retryable'] > 0,
            };
            if (!$allowed) {
                self::conflict();
            }
            if ($action === 'cancel') {
                // Use a distinct reason under the v1 CHECK. A cancellation is never retryable.
                $this->db->prepare("UPDATE deliveries SET status='skipped', reason='cancelled', updated_at=?
                    WHERE campaign_id=? AND status='pending'")->execute([time(), $id]);
            } elseif ($action === 'retry') {
                // Preserve lifetime attempts, reservations, email and eligibility. A manual retry
                // cannot reset the hourly quota or grant a fresh automatic retry budget.
                $now = time();
                $this->db->prepare("UPDATE deliveries SET status='pending', reason='', updated_at=?, due_at=?
                    WHERE campaign_id=? AND " . self::RETRYABLE)->execute([$now, $now, $id]);
            }
            $paused = $action === 'pause' || ($action === 'retry' && $row['paused']);
            $this->db->prepare(<<<'SQL'
                INSERT INTO campaign_controls (campaign_id, paused, last_action, last_revision) VALUES (?, ?, ?, ?)
                ON CONFLICT(campaign_id) DO UPDATE SET paused=excluded.paused,
                    last_action=excluded.last_action, last_revision=excluded.last_revision
                SQL)->execute([$id, (int) $paused, $action, $revision]);
        });
    }

    private static function conflict(): never
    {
        throw new DomainException(WebAdminUi::text(
            'La acción ya no está disponible. Actualiza el comunicado y revisa el estado de los envíos.',
            'Ekintza ez dago erabilgarri. Eguneratu oharra eta berrikusi bidalketen egoera.'
        ));
    }

    /** @return list<array<string,mixed>> */
    public function history(int $limit = 50): array
    {
        if ($limit < 1 || $limit > 200) {
            throw new InvalidArgumentException('Invalid campaign history limit.');
        }
        return $this->summaries($limit, null);
    }

    public function detail(int $id): ?array
    {
        $this->db->beginTransaction();
        try {
            $summary = $this->summaries(1, $id)[0] ?? null;
            if ($summary === null) {
                return null;
            }
            $payload = $this->db->prepare('SELECT payload FROM campaigns WHERE id = ?');
            $payload->execute([$id]);
            $summary['campaign'] = json_decode($payload->fetchColumn(), true, 16, JSON_THROW_ON_ERROR);
            $items = $this->db->prepare(<<<'SQL'
                SELECT account_id AS id, email, label, status, attempts, reason, updated_at AS updatedAt
                FROM deliveries WHERE campaign_id = ? ORDER BY id
                SQL);
            $items->execute([$id]);
            $summary['recipients'] = [];
            foreach ($items as $row) {
                $row['updatedAt'] = gmdate(DATE_ATOM, (int) $row['updatedAt']);
                if ($row['status'] === 'skipped' && $row['reason'] === 'cancelled') {
                    $row['status'] = 'cancelled';
                } elseif ($row['status'] === 'pending' && $summary['paused']) {
                    $row['status'] = 'paused';
                }
                $summary['recipients'][] = $row;
            }
            return $summary;
        } finally {
            $this->db->commit();
        }
    }

    private function summaries(int $limit, ?int $id): array
    {
        $where = $id === null ? '' : 'WHERE id = ?';
        $retryable = self::RETRYABLE;
        $query = $this->db->prepare(<<<SQL
            SELECT c.id, c.actor_id AS actorId, c.subject, c.created_at AS createdAt,
                COALESCE(p.paused, 0) AS paused, p.last_revision AS previous,
                SUM(d.attempts) AS attempts,
                COUNT(*) AS total,
                SUM(d.status IN ('sending','pending')) AS pending,
                SUM(d.status = 'sending') AS sending,
                SUM(d.status = 'sent') AS sent,
                SUM(d.status = 'skipped' AND d.reason <> 'cancelled') AS skipped,
                SUM(d.status = 'skipped' AND d.reason = 'cancelled') AS cancelled,
                SUM(d.status = 'failed') AS failed,
                SUM($retryable) AS retryable,
                SUM(d.status = 'uncertain') AS uncertain
            FROM (SELECT id, actor_id, subject, created_at FROM campaigns $where ORDER BY id DESC LIMIT $limit) c
            JOIN deliveries d ON d.campaign_id = c.id
            LEFT JOIN campaign_controls p ON p.campaign_id = c.id
            GROUP BY c.id ORDER BY c.id DESC
            SQL);
        $query->execute($id === null ? [] : [$id]);
        $result = [];
        foreach ($query as $row) {
            // A worker advances attempts/status; each operator action advances the revision chain.
            $row['revision'] = hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
            unset($row['previous'], $row['attempts']);
            $row['paused'] = (bool) $row['paused'];
            $row['createdAt'] = gmdate(DATE_ATOM, (int) $row['createdAt']);
            $row['status'] = match (true) {
                $row['sending'] > 0 => 'sending',
                $row['paused'] => 'paused',
                $row['pending'] > 0 => 'pending',
                $row['sent'] === $row['total'] => 'completed',
                $row['cancelled'] === $row['total'] => 'cancelled',
                $row['sent'] === 0 && $row['failed'] + $row['uncertain'] > 0 => 'failed',
                default => 'partial',
            };
            unset($row['sending']);
            $result[] = $row;
        }
        return $result;
    }

    /**
     * @param callable(string,array):?array $resolve Re-check current eligibility, null means excluded.
     * @param callable(array,array):\App\Core\WebAdmin\Mail\WebAdminMailMessage $compose
     */
    public function dispatch(
        WebAdminMailTransportInterface $transport,
        callable $resolve,
        callable $compose,
        int $limit = 10,
        int $seconds = 45,
        bool $paced = false
    ): array {
        return (new CampaignDispatcher($this->db, $this->path . '.lock'))
            ->dispatch($transport, $resolve, $compose, $limit, $seconds, $paced);
    }
}
