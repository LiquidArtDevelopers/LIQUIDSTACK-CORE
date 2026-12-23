<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class AccountRoleState
{
    public function __construct(private readonly string $id,private readonly int $authVersion,private readonly array $roles,private readonly array $directPermissions=[],private readonly array $effectivePermissions=[]){}
    public function id():string{return $this->id;}
    public function authVersion():int{return $this->authVersion;}
    public function roles():array{return $this->roles;}
    public function directPermissions():array{return $this->directPermissions;}
    public function effectivePermissions():array{return $this->effectivePermissions;}
}
