<?php

declare(strict_types=1);

namespace App\Core\Communications;

use App\Core\WebAdmin\Mail\WebAdminMailTransportInterface;
use App\Core\WebAdmin\Security\EmailAddress;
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
        #[SensitiveParameter] array $recipients
    ): int {
        self::text($requestId, 160);
        self::text($actorId, 160);
        $subject = self::text($campaign['subject'] ?? null, 255);
        $payload = json_encode($campaign, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 16);
        if (strlen($payload) > 131072 || !$recipients || count($recipients) > self::MAX_RECIPIENTS) {
            throw new InvalidArgumentException('Invalid campaign size.');
        }
        $request = hash('sha256', $actorId . "\0" . $requestId);
        return $this->write(function () use ($request, $actorId, $subject, $payload, $recipients): int {
            $previous = $this->db->prepare('SELECT id FROM campaigns WHERE request_hash = ?');
            $previous->execute([$request]);
            $existing = $previous->fetchColumn();
            if ($existing !== false) {
                return (int) $existing;
            }
            $now = time();
            $this->db->prepare(
                'INSERT INTO campaigns (request_hash, actor_id, subject, payload, created_at) VALUES (?, ?, ?, ?, ?)'
            )->execute([$request, $actorId, $subject, $payload, $now]);
            $id = (int) $this->db->lastInsertId();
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

    /** Includes waiting retries and interrupted deliveries that need reconciliation. */
    public function pending(): bool
    {
        return $this->db->query(
            "SELECT 1 FROM deliveries WHERE status IN ('pending', 'sending') LIMIT 1"
        )->fetchColumn() !== false;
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
                SELECT email, label, status, attempts, reason, updated_at AS updatedAt
                FROM deliveries WHERE campaign_id = ? ORDER BY id
                SQL);
            $items->execute([$id]);
            $summary['recipients'] = [];
            foreach ($items as $row) {
                $row['updatedAt'] = gmdate(DATE_ATOM, (int) $row['updatedAt']);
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
        $query = $this->db->prepare(<<<SQL
            SELECT c.id, c.actor_id AS actorId, c.subject, c.created_at AS createdAt,
                COUNT(*) AS total,
                SUM(d.status IN ('sending','pending')) AS pending,
                SUM(d.status = 'sending') AS sending,
                SUM(d.status = 'sent') AS sent,
                SUM(d.status = 'skipped') AS skipped,
                SUM(d.status = 'failed') AS failed,
                SUM(d.status = 'uncertain') AS uncertain
            FROM (SELECT id, actor_id, subject, created_at FROM campaigns $where ORDER BY id DESC LIMIT $limit) c
            JOIN deliveries d ON d.campaign_id = c.id
            GROUP BY c.id ORDER BY c.id DESC
            SQL);
        $query->execute($id === null ? [] : [$id]);
        $result = [];
        foreach ($query as $row) {
            $row['createdAt'] = gmdate(DATE_ATOM, (int) $row['createdAt']);
            $row['status'] = match (true) {
                $row['sending'] > 0 => 'sending',
                $row['pending'] > 0 => 'pending',
                $row['sent'] === $row['total'] => 'completed',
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
