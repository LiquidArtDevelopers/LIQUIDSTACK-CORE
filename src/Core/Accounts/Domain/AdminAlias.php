<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;

/** Private operator label. It is never a display name or an admission grant. */
final class AdminAlias
{
    public static function normalize(string $label): string
    {
        if (preg_match('/\A[^\p{C}\p{Zl}\p{Zp}<>]{0,120}\z/u', $label) !== 1) {
            throw new InvalidAdminAlias();
        }
        return preg_replace('/\A\p{Z}+|\p{Z}+\z/u', '', $label);
    }
}
