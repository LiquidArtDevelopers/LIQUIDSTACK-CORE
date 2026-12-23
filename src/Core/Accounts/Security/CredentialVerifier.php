<?php
declare(strict_types=1);
namespace App\Core\Accounts\Security;
interface CredentialVerifier
{
    /** Only explicitly imported credentials may use legacy bcrypt verification. */
    public function verify(#[\SensitiveParameter] string $password, #[\SensitiveParameter] string $hash, bool $legacyBcrypt = false): CredentialCheck;
    public function hash(#[\SensitiveParameter] string $password): string;
    public function rehashVerified(#[\SensitiveParameter] string $password): string;
    public function validateNewPassword(#[\SensitiveParameter] string $password): void;
}
