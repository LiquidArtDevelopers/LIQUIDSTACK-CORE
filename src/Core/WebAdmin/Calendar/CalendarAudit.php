<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Calendar;

use App\Core\WebAdmin\Authorization\WebAdminAuthorizedActor;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/** Record only identities, never event copy, day plans or their translations. */
final class CalendarAudit
{
    public static function saved(
        PDO $pdo,
        WebAdminTableNames $tables,
        WebAdminAuthorizedActor $actor,
        DateTimeImmutable $now,
        string $requestId,
        string $kind,
        string $id
    ): void {
        $statement = $pdo->prepare('INSERT INTO ' . $tables->table('audit_log')
            . ' (request_id,actor_user_id,actor_session_public_id,event_code,outcome,target_type,target_public_id,occurred_at)'
            . " VALUES (:request,:actor,:session,:event,'success',:type,:target,:at)");
        $statement->execute([
            'request' => $requestId,
            'actor' => $actor->userId(),
            'session' => $actor->sessionPublicId(),
            'event' => 'webadmin.calendar.' . $kind . '.saved',
            'type' => 'calendar_' . $kind,
            'target' => $id,
            'at' => $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
        ]);
    }
}
