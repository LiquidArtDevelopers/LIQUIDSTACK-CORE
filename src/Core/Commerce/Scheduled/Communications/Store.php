<?php

declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Communications;

use Closure;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

/**
 * Scoped to a single installation. Use a short-lived gate for writes, never
 * hold a transaction open during SMTP, HTTP or socket I/O.
 */
final class Store
{
    private readonly ?Closure $clock;

    public function __construct(
        private readonly PDO $db,
        ?callable $clock = null,
        private readonly ?Closure $authorize = null
    )
    {
        if (!in_array($db->getAttribute(PDO::ATTR_DRIVER_NAME), ['sqlite', 'mysql'], true)
            || $db->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new InvalidArgumentException('communications.database');
        }
        $this->clock = $clock === null ? null : Closure::fromCallable($clock);
    }

    public function now(): int
    {
        // Use the same clock across workers and hosts. Tests inject deterministic time.
        return $this->clock !== null
            ? ($this->clock)()
            : (int) $this->scalar($this->isSqlite() ? "SELECT strftime('%s','now')" : 'SELECT UNIX_TIMESTAMP()');
    }

    public function sql(string $sql, #[\SensitiveParameter] array $params = []): PDOStatement
    {
        $st = $this->db->prepare($sql);
        $st->execute($params);
        return $st;
    }

    public function scalar(string $sql, #[\SensitiveParameter] array $params = []): mixed
    {
        return $this->sql($sql, $params)->fetchColumn();
    }

    public function row(string $sql, #[\SensitiveParameter] array $params = []): ?array
    {
        return $this->sql($sql, $params)->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function rows(string $sql, #[\SensitiveParameter] array $params = []): array
    {
        return $this->sql($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function id(): int
    {
        return (int) $this->db->lastInsertId();
    }

    private bool $insideNotices = false;

    /** Only the inventory writer may join. Take gates before any snapshot read. */
    public function notices(PDO $owner, callable $work): mixed
    {
        if ($this->insideNotices || $this->db !== $owner || !$owner->inTransaction()) {
            throw new LogicException('communications.transaction');
        }
        foreach (['campaign','chat'] as $gate) {
            if ($this->sql('UPDATE sc_comm_gate SET tick = 1 - tick WHERE gate = ?', [$gate])->rowCount() !== 1) {
                throw new RuntimeException('communications.missing_gate');
            }
        }
        $this->insideNotices = true;
        try {
            if ($this->authorize !== null) ($this->authorize)();
            return $work();
        } finally {
            $this->insideNotices = false;
        }
    }

    public function locked(string $gate, callable $work): mixed
    {
        if ($this->insideNotices && $this->db->inTransaction() && in_array($gate,['chat','campaign'],true)) {
            return $work($this->now());
        }
        // Own the transaction: a fresh read view must follow the lock, not precede it.
        if ($this->db->inTransaction()) {
            throw new LogicException('communications.transaction');
        }
        $this->db->beginTransaction();
        try {
            $locked = $this->sql('UPDATE sc_comm_gate SET tick = 1 - tick WHERE gate = ?', [$gate]);
            if ($locked->rowCount() !== 1) {
                throw new RuntimeException('communications.missing_gate');
            }
            if ($this->authorize !== null) {
                ($this->authorize)();
            }
            $result = $work($this->now());
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** @return list<string> */
    public function schema(): array
    {
        $lite = $this->isSqlite();
        $auto = $lite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT PRIMARY KEY AUTO_INCREMENT';
        $tables = [
            'sc_comm_gate' => ['gate VARCHAR(16) PRIMARY KEY, tick INT NOT NULL'],
            'sc_chat_messages' => [
                "id $auto, user_id BIGINT NOT NULL, staff_id BIGINT, body TEXT NOT NULL,
                 sent_at BIGINT NOT NULL, request_key CHAR(64) UNIQUE",
                'sc_chat_user' => 'user_id, id',
                'sc_chat_recent' => 'user_id, staff_id, sent_at',
            ],
            'sc_chat_cursors' => [
                'user_id BIGINT NOT NULL, reader_id BIGINT NOT NULL, through_id BIGINT NOT NULL,
                 PRIMARY KEY (user_id, reader_id)',
            ],
            'sc_mail_campaigns' => [
                "id $auto, staff_id BIGINT NOT NULL, request_key CHAR(64) NOT NULL UNIQUE,
                 fingerprint CHAR(64) NOT NULL, subject VARCHAR(255) NOT NULL, body TEXT NOT NULL,
                 created_at BIGINT NOT NULL",
            ],
            'sc_mail_jobs' => [
                "id $auto, campaign_id BIGINT NOT NULL, user_id BIGINT NOT NULL,
                 email VARCHAR(254) NOT NULL, locale VARCHAR(8) NOT NULL,
                 state VARCHAR(12) NOT NULL, due_at BIGINT NOT NULL,
                 attempts INT NOT NULL DEFAULT 0, lease CHAR(32), lease_until BIGINT, sent_at BIGINT,
                 UNIQUE (campaign_id, email), FOREIGN KEY (campaign_id) REFERENCES sc_mail_campaigns(id)",
                'sc_mail_due' => 'state, due_at, id',
                'sc_mail_lease' => 'state, lease_until',
            ],
            'sc_mail_attempts' => [
                "id $auto, claimed_at BIGINT NOT NULL",
                'sc_mail_window' => 'claimed_at',
            ],
            'sc_push_devices' => [
                "id $auto, user_id BIGINT NOT NULL, fingerprint CHAR(64) NOT NULL UNIQUE,
                 endpoint TEXT NOT NULL, p256dh VARCHAR(96) NOT NULL, auth VARCHAR(32) NOT NULL,
                 locale VARCHAR(8) NOT NULL, updated_at BIGINT NOT NULL",
                'sc_push_owner' => 'user_id',
            ],
            'sc_push_jobs' => [
                'device_id BIGINT PRIMARY KEY, message_id BIGINT NOT NULL, due_at BIGINT NOT NULL,
                 attempts INT NOT NULL DEFAULT 0, lease CHAR(32), lease_until BIGINT,
                 FOREIGN KEY (device_id) REFERENCES sc_push_devices(id) ON DELETE CASCADE',
                'sc_push_due' => 'due_at',
            ],
        ];
        $plan = [];
        foreach ($tables as $table => $fields) {
            $sql = array_shift($fields);
            if (!$lite) {
                foreach ($fields as $index => $columns) {
                    $sql .= ", INDEX $index ($columns)";
                }
            }
            $plan[] = "CREATE TABLE IF NOT EXISTS $table ($sql)"
                . ($lite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
            if ($lite) {
                foreach ($fields as $index => $columns) {
                    $plan[] = "CREATE INDEX IF NOT EXISTS $index ON $table ($columns)";
                }
            }
        }
        $verb = $lite ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
        $plan[] = "$verb INTO sc_comm_gate (gate,tick) VALUES ('chat',0),('mail',0),('campaign',0)";
        return $plan;
    }

    private function isSqlite(): bool
    {
        return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }
}
