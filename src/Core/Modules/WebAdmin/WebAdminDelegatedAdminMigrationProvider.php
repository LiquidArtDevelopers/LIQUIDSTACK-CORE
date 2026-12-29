<?php

declare(strict_types=1);

namespace App\Core\Modules\WebAdmin;

use App\Core\Modules\Migrations\MigrationDefinition;
use App\Core\Modules\Migrations\MigrationProviderInterface;

/** Reserved for an explicit invitation. This migration never assigns a user. */
final class WebAdminDelegatedAdminMigrationProvider implements MigrationProviderInterface
{
    public const ID = '0010_webadmin_delegated_admin';
    public const ROLE = 'delegated_admin';
    public const LABEL = 'webadmin.roles.delegated_admin';
    public const CAPABILITIES = [
        'webadmin.access',
        'webadmin.profile.manage_self',
        'webadmin.users.invite',
        'webadmin.users.view',
    ];

    public static function moduleId(): string
    {
        return 'webadmin';
    }

    public static function migrations(): iterable
    {
        yield MigrationDefinition::sql(
            id: self::ID,
            description: 'Añade el rol de administrador delegado para invitaciones explícitas.',
            statementsByDriver: ['mysql' => self::statements('mysql'), 'sqlite' => self::statements('sqlite')],
            destructive: false,
            transactionalDrivers: ['sqlite'],
            retrySafe: true,
            postconditionVerifier: new WebAdminDelegatedAdminMigrationVerifier()
        );
    }

    /** @return list<string> */
    public static function statements(string $driver): array
    {
        $mysql = $driver === 'mysql';
        $insert = $mysql ? 'INSERT IGNORE INTO' : 'INSERT INTO';
        $role = self::ROLE;
        $label = self::LABEL;
        $codes = implode("', '", self::CAPABILITIES);

        // A retry can finish an empty seed. Never expand a role already in use
        // or with existing grants. The postcondition reports any collision.
        return [
            "{$insert} {{table:roles}} (code, label_key, is_protected, is_delegable) "
                . "VALUES ('{$role}', '{$label}', 0, 0)"
                . ($mysql ? '' : ' ON CONFLICT(code) DO NOTHING'),
            "{$insert} {{table:role_capabilities}} (role_id, capability_id) "
                . 'SELECT r.id, c.id FROM {{table:roles}} AS r '
                . 'CROSS JOIN {{table:capabilities}} AS c '
                . 'LEFT JOIN {{table:user_roles}} AS ur ON ur.role_id = r.id '
                . 'LEFT JOIN {{table:role_capabilities}} AS rc ON rc.role_id = r.id '
                . "WHERE r.code = '{$role}' AND r.label_key = '{$label}' "
                . 'AND r.is_protected = 0 AND r.is_delegable = 0 '
                . "AND c.module_id = 'webadmin' AND c.code IN ('{$codes}') "
                . 'AND ur.role_id IS NULL AND rc.role_id IS NULL'
                . ($mysql ? '' : ' ON CONFLICT(role_id, capability_id) DO NOTHING'),
        ];
    }
}
