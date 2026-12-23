<?php
declare(strict_types=1);
namespace App\Core\Accounts\Security;
use App\Core\Accounts\Domain\InvalidPassword;
use Throwable;
final class LocalCredentialVerifier implements CredentialVerifier
{
    private const OPTIONS = ['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1];
    public function validateNewPassword(#[\SensitiveParameter] string $password): void
    {
        if (strlen($password) > 1024 || str_contains($password, "\0") || preg_match('//u', $password) !== 1
            || preg_match('/\A(?=.{8,}\z)(?=.*\p{Ll})(?=.*\p{Lu})(?=.*\p{N})(?=.*[\p{P}\p{S}]).*\z/us', $password) !== 1) {
            throw new InvalidPassword();
        }
    }
    public function hash(#[\SensitiveParameter] string $password): string
    {
        $this->validateNewPassword($password);
        if (!defined('PASSWORD_ARGON2ID')) { throw new InvalidPassword(); }
        try { return password_hash($password, PASSWORD_ARGON2ID, self::OPTIONS); }
        catch (Throwable) { throw new InvalidPassword(); }
    }
    public function verify(#[\SensitiveParameter] string $password, #[\SensitiveParameter] string $hash, bool $legacyBcrypt = false): CredentialCheck
    {
        if ($password === '' || strlen($password) > 1024 || str_contains($password, "\0") || preg_match('//u', $password) !== 1) {
            return new CredentialCheck(false);
        }
        $algorithm = password_get_info($hash)['algoName'] ?? 'unknown';
        if ($algorithm === 'bcrypt') {
            // Bcrypt ignores bytes after 72. Never turn an ambiguous prefix into
            // a new full-length password. Exactly 72 bytes is also ambiguous:
            // a historical longer password could have produced the same hash.
            if (!$legacyBcrypt || strlen($password) >= 72) { return new CredentialCheck(false); }
        } elseif ($algorithm !== 'argon2id') {
            return new CredentialCheck(false);
        }
        try {
            $valid = password_verify($password, $hash);
            return new CredentialCheck($valid, $valid && ($legacyBcrypt || password_needs_rehash($hash, PASSWORD_ARGON2ID, self::OPTIONS)));
        } catch (Throwable) { return new CredentialCheck(false); }
    }
    /** Upgrade an existing credential without imposing new composition rules. */
    public function rehashVerified(#[\SensitiveParameter] string $password): string
    {
        if ($password === '' || strlen($password) > 1024 || preg_match('//u', $password) !== 1 || str_contains($password, "\0")) {
            throw new InvalidPassword();
        }
        return password_hash($password, PASSWORD_ARGON2ID, self::OPTIONS);
    }
}
