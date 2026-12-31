<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Realtime;

use LogicException;
use PDO;

/**
 * Coalesced, at-least-once delivery of inventory invalidations. Cross-worker
 * retries are safe: the WS payload never adds or subtracts from a client count.
 */
final class Outbox
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @return list<string> Install only with the module's migration runner. */
    public function schema(): array
    {
        $suffix = $this->mysql() ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
        return [
            'CREATE TABLE IF NOT EXISTS sc_realtime_outbox (
                group_id BIGINT PRIMARY KEY, revision VARCHAR(32) NOT NULL, queued_at BIGINT NOT NULL
            )' . $suffix,
        ];
    }

    private function mysql(): bool
    {
        return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /** Use the *same* PDO transaction and connection as the inventory write. */
    public function availability(int $groupId): void
    {
        if (!$this->db->inTransaction() || $groupId < 1) {
            throw new LogicException('scheduled.outbox.transaction');
        }
        $revision = bin2hex(random_bytes(16));
        $sql = 'INSERT INTO sc_realtime_outbox(group_id,revision,queued_at) VALUES(?,?,?) ';
        // Keep the original queue time so a busy group cannot be starved.
        if ($this->mysql()) {
            $sql .= 'ON DUPLICATE KEY UPDATE revision=?';
            $params = [$groupId, $revision, time(), $revision];
        } else {
            $sql .= 'ON CONFLICT(group_id) DO UPDATE SET revision=excluded.revision';
            $params = [$groupId, $revision, time()];
        }
        $this->db->prepare($sql)->execute($params);
    }

    /**
     * Call once after commit and again in a recovery job after interruptions.
     * A failed delivery retains the row. A simultaneous new reservation changes
     * the revision so that an earlier publisher cannot delete its notification.
     *
     * @param Hub|callable(int, list<int>):bool $target
     * @param callable(int):list<int> $deadlines
     */
    public function flush(Hub|callable $target, callable $deadlines, int $limit = 40): int
    {
        if ($this->db->inTransaction() || $limit < 1 || $limit > 200) {
            throw new LogicException('scheduled.outbox.flush');
        }
        if ($target instanceof Hub && !$target->enabled()) {
            return 0;
        }
        $publish = $target instanceof Hub ? $target->publish(...) : $target;
        $tasks = $this->db->query(
            'SELECT group_id,revision FROM sc_realtime_outbox ORDER BY queued_at,group_id LIMIT ' . $limit
        )->fetchAll(PDO::FETCH_ASSOC);
        $ack = $this->db->prepare('DELETE FROM sc_realtime_outbox WHERE group_id=? AND revision=?');
        $delivered = 0;
        foreach ($tasks as $task) {
            $groupId = (int)$task['group_id'];
            if (!$publish($groupId, $deadlines($groupId))) {
                break;
            }
            $ack->execute([$groupId, $task['revision']]);
            $delivered++;
        }
        return $delivered;
    }
}
