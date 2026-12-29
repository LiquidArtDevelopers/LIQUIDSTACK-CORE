<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\CredentialAction;

use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Security\EmailAddress;
use App\Core\WebAdmin\Security\InvalidEmailAddress;
use DateTimeImmutable;
use PDO;

/** Shared by the read-only onboarding check and the locked reset flow. */
final class InitialPasswordEligibility
{
    public static function allows(
        PDO $pdo,
        WebAdminTableNames $tables,
        int $userId,
        DateTimeImmutable $now,
        bool $lock = false
    ): bool {
        if ($userId < 1) {
            return false;
        }
        $suffix = $lock && $tables->driver() === 'mysql' ? ' FOR UPDATE' : '';
        $assignments = $tables->table('user_roles');
        // Keep every assignment in the result. A second role, even editor, disqualifies this identity.
        $query = $pdo->prepare(
            'SELECT u.public_id, u.email_canonical, u.invited_at, ur.role_id, ur.source, '
            . 'ur.assigned_by_user_id, r.code, r.label_key, r.is_protected, r.is_delegable '
            . 'FROM ' . $tables->table('users') . ' u '
            . 'JOIN ' . $tables->table('credentials') . ' c ON c.user_id = u.id '
            . "JOIN $assignments ur ON ur.user_id = u.id "
            . 'JOIN ' . $tables->table('roles') . ' r ON r.id = ur.role_id '
            . 'JOIN ' . $tables->table('state') . " s ON s.state_key = 'bootstrap.initial_accounts' "
            . "WHERE u.id = :id AND s.value_text = 'completed' AND u.status = 'invited' "
            . 'AND u.auth_version = 1 AND u.created_by_user_id IS NULL AND u.activated_at IS NULL '
            . 'AND u.suspended_at IS NULL AND u.last_login_at IS NULL '
            . 'AND c.password_hash IS NULL AND c.password_set_at IS NULL' . $suffix
        );
        $query->execute(['id' => $userId]);
        $roles = $query->fetchAll(PDO::FETCH_ASSOC);
        if (count($roles) !== 1) {
            return false;
        }
        $row = $roles[0];
        if (!in_array($row['code'], ['system_superadmin', 'site_admin'], true)
            || $row['label_key'] !== 'webadmin.roles.' . $row['code']
            || !in_array($row['is_protected'], [1, '1'], true)
            || !in_array($row['is_delegable'], [0, '0'], true)
            || $row['source'] !== 'bootstrap' || $row['assigned_by_user_id'] !== null
            || !is_string($row['email_canonical']) || !is_string($row['public_id'])
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $row['public_id']) !== 1) {
            return false;
        }
        try {
            if (EmailAddress::fromString($row['email_canonical'])->value() !== $row['email_canonical']
                || CredentialActionRepository::parseTimestamp($row['invited_at']) > $now) {
                return false;
            }
        } catch (InvalidEmailAddress | CredentialActionStorageException) {
            return false;
        }
        $owners = $pdo->prepare("SELECT user_id FROM $assignments WHERE role_id = :role_id" . $suffix);
        $owners->execute(['role_id' => $row['role_id']]);
        $ids = $owners->fetchAll(PDO::FETCH_COLUMN);

        return count($ids) === 1 && (int) $ids[0] === $userId;
    }
}
