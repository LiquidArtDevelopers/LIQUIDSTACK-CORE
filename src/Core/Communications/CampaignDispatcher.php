<?php

declare(strict_types=1);

namespace App\Core\Communications;

use App\Core\WebAdmin\Mail\WebAdminMailMessage;
use App\Core\WebAdmin\Mail\WebAdminMailTransportException;
use App\Core\WebAdmin\Mail\WebAdminMailTransportInterface;
use App\Core\WebAdmin\Security\EmailAddress;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * @internal A single local worker owns the file lock during a batch. No SQLite
 * transaction is held across an audience lookup, message composition or SMTP.
 */
final class CampaignDispatcher
{
    private const RETRY_AFTER = [1 => 60, 2 => 300];

    public function __construct(private readonly PDO $db, private readonly string $lockPath)
    {
    }

    /** @return resource|null The caller must release the handle in a finally block. */
    public function acquireLock()
    {
        $lock = is_link($this->lockPath) ? false : @fopen($this->lockPath, 'c+b');
        if ($lock === false) {
            throw new RuntimeException('Cannot open campaign dispatch lock.');
        }
        if (flock($lock, LOCK_EX | LOCK_NB, $busy)) {
            return $lock;
        }
        fclose($lock);
        if ($busy) {
            return null;
        }
        throw new RuntimeException('Cannot acquire campaign dispatch lock.');
    }

    public function dispatch(
        WebAdminMailTransportInterface $transport,
        callable $resolve,
        callable $compose,
        int $limit,
        int $seconds,
        bool $paced = false
    ): array {
        if ($limit < 1 || $limit > 100 || $seconds < 1 || $seconds > 120) {
            throw new InvalidArgumentException('Invalid campaign batch limits.');
        }
        $counts = ['examined' => 0, 'sent' => 0, 'retry_scheduled' => 0,
            'failed' => 0, 'skipped' => 0, 'uncertain' => 0];
        $lock = $this->acquireLock();
        if ($lock === null) {
            return $counts;
        }
        try {
            $deadline = hrtime(true) + $seconds * 1_000_000_000;
            if ($paced) $this->db->exec('CREATE TABLE IF NOT EXISTS reservations (reserved_at REAL NOT NULL)');
            $started = time();
            // The previous worker might have died after SMTP accepted DATA.
            // Replaying these rows automatically could send a duplicate.
            $recover = $this->db->prepare(<<<SQL
                UPDATE deliveries SET status = 'uncertain', reason = 'interrupted', updated_at = ?
                WHERE id IN (SELECT id FROM deliveries WHERE status = 'sending' LIMIT $limit)
                SQL);
            $recover->execute([$started]);
            $counts['examined'] = $counts['uncertain'] = $recover->rowCount();
            $next = $this->db->prepare(<<<'SQL'
                SELECT d.id, d.account_id, d.email, d.eligibility, d.attempts, c.payload
                FROM deliveries d JOIN campaigns c ON c.id = d.campaign_id
                WHERE d.status = 'pending' AND d.due_at <= ?
                  AND NOT EXISTS (SELECT 1 FROM campaign_controls p WHERE p.campaign_id = c.id AND p.paused = 1)
                ORDER BY d.due_at, d.id LIMIT 1
                SQL);
            while ($counts['examined'] < $limit && hrtime(true) < $deadline) {
                $next->execute([$started]);
                $item = $next->fetch();
                $next->closeCursor();
                if ($item === false) {
                    break;
                }
                if ($paced && !$this->waitForSlot($deadline)) break;
                $outcome = $this->deliver($item, $transport, $resolve, $compose, $paced);
                ++$counts['examined'];
                ++$counts[$outcome];
            }
            return $counts;
        } finally {
            fclose($lock);
        }
    }

    /** One rolling quota across campaigns and operators under the worker's exclusive lock. */
    private function waitForSlot(int $deadline): bool
    {
        $now = time();
        $this->db->prepare('DELETE FROM reservations WHERE reserved_at<=?')->execute([$now - 3600]);
        [$count, $last] = $this->db->query('SELECT COUNT(*), MAX(reserved_at) FROM reservations')->fetch(PDO::FETCH_NUM);
        if ($count >= 180) return false;
        $delay = (int) ceil(max(0, (float) $last + 10 - microtime(true)));
        if (hrtime(true) + $delay * 1_000_000_000 >= $deadline) return false;
        return !$delay || sleep($delay) === 0;
    }

    private function deliver(
        #[SensitiveParameter] array $item,
        WebAdminMailTransportInterface $transport,
        callable $resolve,
        callable $compose,
        bool $paced
    ): string {
        $campaign = json_decode($item['payload'], true, 16, JSON_THROW_ON_ERROR);
        $id = (int) $item['id'];
        $attempt = (int) $item['attempts'] + 1;
        try {
            $current = $resolve($item['account_id'], $campaign);
        } catch (Throwable) {
            return $this->retry($id, $attempt, 'lookup_failed');
        }
        if ($current === null) {
            return $this->record($id, 'skipped', $attempt, 'ineligible');
        }
        if (!is_array($current) || !is_string($current['email'] ?? null)
            || (isset($current['id']) && (string) $current['id'] !== $item['account_id'])) {
            return $this->record($id, 'skipped', $attempt, 'invalid_recipient');
        }
        if ($item['eligibility'] !== null && $item['eligibility'] !== ($current['eligibility'] ?? null)) {
            return $this->record($id, 'skipped', $attempt, 'ineligible');
        }
        try {
            $email = EmailAddress::fromString($current['email'])->value();
        } catch (InvalidArgumentException) {
            return $this->record($id, 'skipped', $attempt, 'invalid_recipient');
        }
        if ($email !== $item['email']) {
            return $this->record($id, 'skipped', $attempt, 'address_changed');
        }
        $current['email'] = $email;
        try {
            $message = $compose($campaign, $current);
        } catch (Throwable) {
            return $this->record($id, 'failed', $attempt, 'compose_failed');
        }
        if (!$message instanceof WebAdminMailMessage || $message->recipientEmail() !== $email) {
            return $this->record($id, 'failed', $attempt, 'invalid_recipient');
        }

        // Persist the uncertainty boundary before the first SMTP side effect.
        if ($paced) $this->db->prepare('INSERT INTO reservations (reserved_at) VALUES (?)')->execute([microtime(true)]);
        $this->record($id, 'sending', $attempt);
        try {
            $transport->send($message);
        } catch (WebAdminMailTransportException) {
            if ($transport instanceof CampaignTransport && $transport->outcome() === 'rejected') {
                return $this->record($id, 'failed', $attempt, 'transport_failed');
            }
            return $this->retry($id, $attempt, 'transport_failed');
        } catch (Throwable) {
            return $this->record($id, 'uncertain', $attempt, 'transport_unknown');
        }
        return $this->record($id, 'sent', $attempt);
    }

    private function retry(int $id, int $attempt, string $reason): string
    {
        $delay = self::RETRY_AFTER[$attempt] ?? null;
        return $delay === null
            ? $this->record($id, 'failed', $attempt, $reason)
            : $this->record($id, 'pending', $attempt, $reason, $delay);
    }

    private function record(int $id, string $status, int $attempt, string $reason = '', int $delay = 0): string
    {
        $now = time();
        $update = $this->db->prepare(<<<'SQL'
            UPDATE deliveries SET status = ?, attempts = ?, reason = ?, updated_at = ?, due_at = ?
            WHERE id = ? AND status IN ('pending', 'sending')
            SQL);
        $update->execute([$status, $attempt, $reason, $now, $now + $delay, $id]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('Campaign delivery state changed.');
        }
        return $status === 'pending' ? 'retry_scheduled' : $status;
    }
}
