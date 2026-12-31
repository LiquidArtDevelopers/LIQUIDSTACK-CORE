<?php

declare(strict_types=1);

namespace App\Core\Accounts;

/** Pending activations require the current terms. Existing accounts keep their original acceptance. */
final class DirectoryEligibility
{
    /** Callers must also verify the required portal permission and any role for the resource. */
    public static function active(array $row, bool $activation, ?string $acceptanceVersion): bool
    {
        return ($row['status'] ?? null) === 'active'
            && (!$activation || isset($row['password_set_at']))
            && ($acceptanceVersion === null || (isset($row['accepted_at']) && ($row['accepted_version'] ?? '') !== ''));
    }
}
