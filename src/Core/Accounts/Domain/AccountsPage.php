<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class AccountsPage
{
    /** @param list<array{id:string,email:string,display_name:string,status:string,auth_version:int,roles:list<string>}> $items */
    public function __construct(private readonly array $items,private readonly int $total,private readonly int $page,private readonly int $perPage){}
    public function items():array{return $this->items;}
    public function total():int{return $this->total;}
    public function page():int{return $this->page;}
    public function perPage():int{return $this->perPage;}
}
