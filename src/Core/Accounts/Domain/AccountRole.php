<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class AccountRole
{
    public function __construct(private readonly string $code,private readonly string $label,private readonly array $permissions,private readonly int $revision,private readonly int $usageCount=0){}
    public function code():string{return $this->code;}
    public function label():string{return $this->label;}
    public function permissions():array{return $this->permissions;}
    public function revision():int{return $this->revision;}
    public function usageCount():int{return $this->usageCount;}
}
