<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class AccountPrincipal
{
    public function __construct(
        private readonly string $id,
        private readonly string $email,
        private readonly string $displayName,
        private readonly array $permissions,
        private readonly array $roles = []
    ) {}
    public function id(): string { return $this->id; }
    public function email(): string { return $this->email; }
    public function displayName(): string { return $this->displayName; }
    public function permissions(): array { return $this->permissions; }
    public function hasPermission(string $permission): bool { return in_array($permission, $this->permissions, true); }
    public function roles():array{return $this->roles;}
    public function hasRole(string $role):bool{return in_array($role,$this->roles,true);}
    public function __debugInfo(): array { return ['identity' => '[redacted]', 'permissions' => $this->permissions]; }
}
