<?php

declare(strict_types=1);

namespace App\Core\Modules\WebAdmin;

use App\Core\Modules\Migrations\MigrationPostconditionVerifierInterface;
use App\Core\Modules\Migrations\MigrationScope;
use PDO;
use Throwable;

final class WebAdminDelegatedAdminMigrationVerifier implements MigrationPostconditionVerifierInterface
{
    public function contractVersion(): string
    {
        return 'webadmin-delegated-admin-v1';
    }

    public function verify(PDO $pdo, MigrationScope $scope): bool
    {
        if ($scope->moduleId() !== 'webadmin') {
            return false;
        }

        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $roles = $scope->quotedTable('roles', $driver);
            $grants = $scope->quotedTable('role_capabilities', $driver);
            $capabilities = $scope->quotedTable('capabilities', $driver);
            $expected = WebAdminDelegatedAdminMigrationProvider::CAPABILITIES;

            // Include unexpected grants from any module and orphaned edges.
            $query = $pdo->prepare(
                'SELECT r.code, r.label_key, r.is_protected, r.is_delegable, '
                    . 'c.code AS capability, c.module_id '
                    . "FROM {$roles} AS r LEFT JOIN {$grants} AS rc ON rc.role_id = r.id "
                    . "LEFT JOIN {$capabilities} AS c ON c.id = rc.capability_id "
                    . 'WHERE r.code = :role ORDER BY c.code LIMIT ' . (count($expected) + 1)
            );
            $query->execute(['role' => WebAdminDelegatedAdminMigrationProvider::ROLE]);
            $actual = [];
            foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ($row['code'] !== WebAdminDelegatedAdminMigrationProvider::ROLE
                    || $row['label_key'] !== WebAdminDelegatedAdminMigrationProvider::LABEL
                    || !in_array($row['is_protected'], [0, '0'], true)
                    || !in_array($row['is_delegable'], [0, '0'], true)
                    || $row['module_id'] !== 'webadmin'
                ) {
                    return false;
                }
                $actual[] = $row['capability'];
            }

            return $actual === $expected;
        } catch (Throwable) {
            return false;
        }
    }
}
