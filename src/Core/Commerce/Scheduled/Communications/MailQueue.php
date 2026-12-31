<?php

declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Communications;

use Throwable;

final class MailQueue
{
    private const RETRY_SECONDS = [60, 300, 900, 3600];
    private const SPACING = 10;
    private const WINDOW = 3600;
    private const HOURLY_LIMIT = 180;
    private const LEASE = 300;

    public function __construct(private readonly Store $store, private readonly ?Recipients $recipients = null)
    {
    }

    /**
     * All campaigns and all CLI processes share one gate. A failed SMTP attempt
     * consumes quota too. Delayed retries never block a different ready job.
     *
     * @param callable(array{email:string,subject:string,body:string,locale:string}):mixed $deliver
     * @return array{status:string,wait:int}
     */
    public function dispatch(callable $deliver): array
    {
        $s = $this->store;
        $job = $s->locked('mail', function (int $now) use ($s): array {
            $s->sql("UPDATE sc_mail_jobs
                        SET state=CASE WHEN attempts>=? THEN 'failed' ELSE 'pending' END,
                            due_at=?, lease=NULL,lease_until=NULL
                      WHERE state='sending' AND lease_until<=?",
                [count(self::RETRY_SECONDS) + 1, $now, $now]);
            $busy = $s->scalar("SELECT MAX(lease_until) FROM sc_mail_jobs WHERE state='sending'");
            if ($busy !== null) {
                return ['status' => 'busy', 'wait' => max(1, (int) $busy - $now)];
            }
            $row = $s->row(
                "SELECT j.id,j.user_id,j.email,j.locale,j.attempts,j.due_at,c.subject,c.body
                   FROM sc_mail_jobs j JOIN sc_mail_campaigns c ON c.id=j.campaign_id
                  WHERE j.state='pending' ORDER BY j.due_at,j.id LIMIT 1"
            );
            if (!$row) {
                return ['status' => 'idle', 'wait' => 0];
            }
            if ((int) $row['due_at'] > $now) {
                return ['status' => 'delayed', 'wait' => (int) $row['due_at'] - $now];
            }
            if ($this->recipients && !$this->recipients->active((int) $row['user_id'], $row['email'])) {
                // Terminal failure in the campaign totals, without consuming an SMTP attempt.
                $s->sql("UPDATE sc_mail_jobs SET state='failed' WHERE id=?", [$row['id']]);
                return ['status' => 'skipped', 'wait' => 1];
            }

            $s->sql('DELETE FROM sc_mail_attempts WHERE claimed_at<=?', [$now - self::WINDOW]);
            $window = $s->row('SELECT COUNT(*) AS used, MAX(claimed_at) AS recent, MIN(claimed_at) AS oldest FROM sc_mail_attempts');
            if ($window['used'] > 0) {
                $next = (int) $window['recent'] + self::SPACING;
                if ($window['used'] >= self::HOURLY_LIMIT) {
                    $next = max($next, (int) $window['oldest'] + self::WINDOW);
                }
                if ($next > $now) {
                    return ['status' => 'throttled', 'wait' => $next - $now];
                }
            }

            $row['lease'] = bin2hex(random_bytes(16));
            $s->sql("UPDATE sc_mail_jobs SET state='sending',lease=?,lease_until=?,attempts=attempts+1 WHERE id=?",
                [$row['lease'], $now + self::LEASE, $row['id']]);
            $s->sql('INSERT INTO sc_mail_attempts (claimed_at) VALUES (?)', [$now]);
            $row['slot'] = $s->id();
            return $row;
        });
        if (isset($job['status'])) {
            return $job;
        }

        // Check the committed identity again outside the claim transaction before any transport I/O.
        $eligible = !$this->recipients || $this->recipients->active((int) $job['user_id'], $job['email']);
        try {
            $sent = $eligible && $deliver(array_intersect_key($job, array_flip(['email', 'locale', 'subject', 'body']))) !== false;
        } catch (Throwable) {
            // Never store exception messages from transports, they can disclose credentials or recipients.
            $sent = false;
        }

        return $s->locked('mail', function (int $now) use ($s, $job, $sent, $eligible): array {
            $delay = $eligible ? (self::RETRY_SECONDS[(int) $job['attempts']] ?? null) : null;
            $state = $sent ? 'sent' : ($delay === null ? 'failed' : 'pending');
            $ack = $s->sql(
                "UPDATE sc_mail_jobs SET state=?,due_at=?,lease=NULL,lease_until=NULL,sent_at=?
                  WHERE id=? AND state='sending' AND lease=?",
                [$state, $now + ($delay ?? 0), $sent ? $now : null, $job['id'], $job['lease']]
            );
            if ($ack->rowCount() !== 1) {
                return ['status' => 'lost_lease', 'wait' => self::SPACING];
            }
            // Conservative spacing from end of the actual call, including slow transports.
            $s->sql('UPDATE sc_mail_attempts SET claimed_at=? WHERE id=?', [$now, $job['slot']]);
            return ['status' => $state === 'pending' ? 'retry' : $state, 'wait' => self::SPACING];
        });
    }
}
