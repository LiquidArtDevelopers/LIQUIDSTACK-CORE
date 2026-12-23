<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
use InvalidArgumentException;
final class Admission
{
    public function __construct(
        private readonly string $provider,
        private readonly string $externalId,
        private readonly string $displayName,
        private readonly array $permissions = [],
        private readonly array $roles = []
    ) {
        if (preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/', $provider) !== 1
            || $externalId === '' || strlen($externalId) > 190
            || preg_match('/\A[\x21-\x7E]+\z/', $externalId) !== 1
            || strlen($displayName) > 240 || preg_match('//u', $displayName) !== 1) {
            throw new InvalidArgumentException('Invalid admission identity.');
        }
        foreach ($permissions as $permission) {
            if (!is_string($permission) || preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/', $permission) !== 1 || str_starts_with($permission,'webadmin.')) {
                throw new InvalidArgumentException('Invalid account permission.');
            }
        }
        foreach($roles as$role){if(!is_string($role)||preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/',$role)!==1){throw new InvalidArgumentException('Invalid admission role.');}}
    }
    public function provider(): string { return $this->provider; }
    public function externalId(): string { return $this->externalId; }
    public function displayName(): string { return $this->displayName; }
    public function permissions(): array { return array_values(array_unique($this->permissions)); }
    public function roles():array{return array_values(array_unique($this->roles));}
    public function __debugInfo(): array { return ['provider' => $this->provider, 'identity' => '[redacted]']; }
}
