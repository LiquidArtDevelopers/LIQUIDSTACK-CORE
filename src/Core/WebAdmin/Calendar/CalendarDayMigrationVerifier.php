<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Calendar;

use App\Core\Modules\Migrations\MigrationPostconditionVerifierInterface;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\WebAdmin\WebAdminCalendarDayMigrationProvider;
use PDO;
use Throwable;

final class CalendarDayMigrationVerifier implements MigrationPostconditionVerifierInterface
{
    public const TABLES = [
        'calendar_days' => ['scope_key', 'public_id', 'payload_json', 'lock_version', 'created_at', 'updated_at'],
    ];

    public function contractVersion(): string
    {
        return 'webadmin-calendar-days-v1';
    }

    public function verify(PDO $pdo, MigrationScope $scope): bool
    {
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            return (new CalendarSchemaInspector())->verify(
                $pdo, $scope, $driver, WebAdminCalendarDayMigrationProvider::statements($driver)
            );
        } catch (Throwable) {
            return false;
        }
    }
}
