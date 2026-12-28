<?php

declare(strict_types=1);

namespace App\Core\Modules\WebAdmin;

use App\Core\Modules\Migrations\MigrationDefinition;
use App\Core\Modules\Migrations\MigrationProviderInterface;
use App\Core\WebAdmin\Calendar\CalendarDayMigrationVerifier;

/** Independent of the event tables. Existing calendars start without a plan. */
final class WebAdminCalendarDayMigrationProvider implements MigrationProviderInterface
{
    public const ID = '0009_webadmin_calendar_days';

    public static function moduleId(): string
    {
        return 'webadmin';
    }

    public static function migrations(): iterable
    {
        yield MigrationDefinition::sql(
            id: self::ID,
            description: 'Añade tipos de jornada y periodos propios de cada calendario.',
            statementsByDriver: ['mysql' => self::statements('mysql'), 'sqlite' => self::statements('sqlite')],
            destructive: false,
            transactionalDrivers: ['sqlite'],
            retrySafe: true,
            postconditionVerifier: new CalendarDayMigrationVerifier()
        );
    }

    public static function statements(string $driver): array
    {
        $mysql = $driver === 'mysql';
        $key = $mysql ? 'VARCHAR(180) CHARACTER SET ascii COLLATE ascii_bin' : 'TEXT COLLATE BINARY';
        $uuid = $mysql ? 'CHAR(36) CHARACTER SET ascii COLLATE ascii_bin' : 'TEXT COLLATE BINARY';
        $json = $mysql ? 'LONGTEXT' : 'TEXT';
        $version = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

        return ['CREATE TABLE IF NOT EXISTS {{table:calendar_days}} ('
            . 'scope_key ' . $key . ' NOT NULL PRIMARY KEY, public_id ' . $uuid . ' NOT NULL UNIQUE, '
            . 'payload_json ' . $json . ' NOT NULL, lock_version ' . $version . ' NOT NULL, '
            . 'created_at VARCHAR(32) NOT NULL, updated_at VARCHAR(32) NOT NULL, '
            . 'CONSTRAINT {{table:c_cal_days_lock}} CHECK(lock_version > 0))' . $suffix];
    }
}
