<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled;

use PDO;
use DomainException;
use Throwable;

/**
 * One database per installation. All inventory changes enter the same short
 * transaction before reading any seat count. No external I/O inside this lock.
 */
final class Store
{
    private array $dirty = [];
    public function __construct(
        public readonly PDO $db,
        private readonly ?\Closure $clock = null,
        private readonly ?\Closure $broadcast = null,
        private readonly ?\Closure $authorize = null,
        private readonly ?\Closure $queue = null
    ) {
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function mysql(): bool { return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'; }
    public function now(): int {
        if ($this->clock) return ($this->clock)();
        return $this->mysql() ? (int)$this->scalar('SELECT UNIX_TIMESTAMP()') : time();
    }
    public function run(string $sql, array $params = []): \PDOStatement {
        $q = $this->db->prepare($sql);
        $q->execute($params);
        return $q;
    }
    public function one(string $sql, array $params = []): ?array {
        return $this->run($sql, $params)->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    public function rows(string $sql, array $params = []): array {
        return $this->run($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    }
    public function scalar(string $sql, array $params = []): mixed {
        return $this->run($sql, $params)->fetchColumn();
    }
    public function mark(int $group): void { $this->dirty[$group] = $group; }
    public function transaction(callable $change, ?Communications\Communications $notices=null): mixed {
        if ($this->db->inTransaction()) throw new \LogicException('Nested inventory change');
        $this->dirty = [];
        $this->db->beginTransaction();
        try {
            // UPDATE acquires a current write lock even on SQLite in concurrency tests.
            if ($this->run('UPDATE sc_lock SET version=version+1 WHERE id=1')->rowCount() !== 1) {
                throw new \RuntimeException('scheduled.schema');
            }
            $apply = function () use ($change) {
                if ($this->authorize) ($this->authorize)();
                return $change($this->now());
            };
            $out = $notices ? $notices->notices($this->db,$apply) : $apply();
            if ($this->queue) foreach ($this->dirty as $g) ($this->queue)($g);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        foreach ($this->dirty as $g) {
            try {
                if ($this->broadcast) ($this->broadcast)($g, $this->deadlines($g));
                if ($this->queue) break; // shared transactional outbox flushes the whole batch
            } catch (Throwable) { error_log('scheduled.realtime.not_delivered'); }
        }
        return $out;
    }

    public function deadlines(int $id): array {
        $now = $this->now();
        $times = $this->run("SELECT expires_at FROM sc_holds WHERE group_id=? AND status='held' AND expires_at>?
            UNION SELECT opens FROM sc_groups WHERE id=? AND opens>? UNION SELECT closes FROM sc_groups WHERE id=? AND closes>?",
            [$id,$now,$id,$now,$id,$now])->fetchAll(PDO::FETCH_COLUMN);
        return array_map('intval',$times);
    }
    public function audit(int $actor, string $action, string $target, int $at): void {
        $this->run('INSERT INTO sc_audit(actor,action,target,created_at) VALUES (?,?,?,?)',[$actor,$action,$target,$at]);
    }

    /** Plan only. Never run DDL in a web request. */
    public function schema(bool $includeExistingIndexes = false): array {
        $id = $this->mysql() ? 'BIGINT PRIMARY KEY AUTO_INCREMENT' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $end = $this->mysql() ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
        $tables = [
            'lock' => 'id INTEGER PRIMARY KEY, version BIGINT NOT NULL',
            'users' => "id $id, account_id VARCHAR(64) NOT NULL UNIQUE, name VARCHAR(120) NOT NULL,
                phone VARCHAR(32) NOT NULL, consent_at BIGINT NOT NULL",
            'groups' => "id $id, request_id VARCHAR(80) UNIQUE, product_id VARCHAR(64) NOT NULL, title VARCHAR(180) NOT NULL, title_alt VARCHAR(180) NOT NULL,
                category VARCHAR(90) NOT NULL, channel VARCHAR(40) NOT NULL, venue VARCHAR(160) NOT NULL,
                room VARCHAR(100) NOT NULL, teacher VARCHAR(120) NOT NULL, label VARCHAR(100) NOT NULL,
                starts VARCHAR(10) NOT NULL, ends VARCHAR(10) NOT NULL, slots TEXT NOT NULL, opens BIGINT NOT NULL,
                closes BIGINT NOT NULL, capacity INTEGER NOT NULL, amount INTEGER NOT NULL, member_price INTEGER NOT NULL,
                currency VARCHAR(3) NOT NULL, state VARCHAR(16) NOT NULL, predecessor BIGINT UNIQUE, version INTEGER NOT NULL,
                FOREIGN KEY(predecessor) REFERENCES sc_groups(id)",
            'holds' => "id VARCHAR(64) PRIMARY KEY, group_id BIGINT NOT NULL, user_id BIGINT, owner_hash VARCHAR(64) NOT NULL,
                status VARCHAR(16) NOT NULL, created_at BIGINT NOT NULL, expires_at BIGINT NOT NULL,
                amount INTEGER NOT NULL, member_amount INTEGER NOT NULL, currency VARCHAR(3) NOT NULL, intent_id VARCHAR(150) UNIQUE,
                account_ref VARCHAR(120), paid_at BIGINT, refund_id VARCHAR(150) UNIQUE, refunded_at BIGINT,
                refund_reason VARCHAR(32), foreign key(group_id) references sc_groups(id), foreign key(user_id) references sc_users(id)",
            'taxonomy' => 'id VARCHAR(40) PRIMARY KEY, kind VARCHAR(16) NOT NULL, label VARCHAR(160) NOT NULL,
                parent_id VARCHAR(40), FOREIGN KEY(parent_id) REFERENCES sc_taxonomy(id), UNIQUE(kind,parent_id,label)',
            'group_types' => 'group_id BIGINT PRIMARY KEY, course_type VARCHAR(90) NOT NULL, FOREIGN KEY(group_id) REFERENCES sc_groups(id)',
            'cancellations' => 'hold_id VARCHAR(64) PRIMARY KEY, seat_action VARCHAR(8) NOT NULL, actor BIGINT NOT NULL,
                cancelled_at BIGINT NOT NULL, FOREIGN KEY(hold_id) REFERENCES sc_holds(id)',
            'events' => 'id VARCHAR(175) PRIMARY KEY, event_type VARCHAR(30) NOT NULL, received_at BIGINT NOT NULL',
            'moves' => "id $id, hold_id VARCHAR(64) NOT NULL, from_id BIGINT NOT NULL, to_id BIGINT NOT NULL,
                state VARCHAR(16) NOT NULL, created_at BIGINT NOT NULL, answered_at BIGINT,
                FOREIGN KEY(hold_id) REFERENCES sc_holds(id), FOREIGN KEY(to_id) REFERENCES sc_groups(id)",
            'audit' => "id $id, actor BIGINT NOT NULL, action VARCHAR(60) NOT NULL, target VARCHAR(80) NOT NULL, created_at BIGINT NOT NULL",
            'settings' => 'name VARCHAR(60) PRIMARY KEY, value VARCHAR(200) NOT NULL',
            'limits' => 'bucket VARCHAR(90) PRIMARY KEY, until_at BIGINT NOT NULL, attempts INTEGER NOT NULL',
        ];
        $plan = [];
        foreach ($tables as $table=>$definition) {
            $plan[] = "CREATE TABLE IF NOT EXISTS sc_{$table} ($definition)$end";
        }
        $plan[] = 'INSERT INTO sc_lock(id,version) SELECT 1,0 WHERE NOT EXISTS (SELECT 1 FROM sc_lock WHERE id=1)';
        foreach (['holds'=>['group_id,status,expires_at','owner_hash,status','user_id,status'], 'moves'=>['to_id,state','hold_id,state']] as $table=>$keys) {
            foreach ($keys as $i=>$cols) {
                $idx = "sc_{$table}_$i";
                if (!$includeExistingIndexes && $this->mysql() && $this->scalar('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?',["sc_$table",$idx])) continue;
                $plan[] = 'CREATE INDEX '.($this->mysql()?'':'IF NOT EXISTS ')."$idx ON sc_{$table} ($cols)";
            }
        }
        return $plan;
    }
}
