<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Authorization;

use App\Core\WebAdmin\UserManagement\UserManagementRepository;

/** Validates the original, non-delegable assignment, independent of direct grants. */
final class ProtectedAdminRole
{
    /** @param array<string,mixed> $role */
    public static function code(array $role): ?string
    {
        return in_array($role['is_protected'] ?? null, [1, '1'], true)
            && in_array($role['is_delegable'] ?? null, [0, '0'], true)
            && ($role['source'] ?? null) === 'bootstrap'
            && array_key_exists('assigned_by_user_id', $role)
            && $role['assigned_by_user_id'] === null
            && in_array($role['code'] ?? null, ['system_superadmin', 'site_admin'], true)
            ? $role['code'] : null;
    }

    /**
     * The caller authenticates the user and, on writes, owns the transaction.
     * Keep locks until the mutation finishes and never open a nested transaction.
     */
    public static function isSystemSuperadmin(UserManagementRepository $users, int $userId): bool
    {
        $user = $users->lockUsers([$userId])[$userId] ?? null;
        if ($user === null || !array_key_exists('created_by_user_id', $user) || $user['created_by_user_id'] !== null) {
            return false;
        }
        $roles = $users->lockRoleAssignments($userId);

        return count($roles) === 1 && self::code($roles[0]) === 'system_superadmin';
    }
}
