<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class LegacyImportPlan
{
    public function __construct(private readonly string $fingerprint,private readonly int $createCount,private readonly int $reuseCount,private readonly int $excludedAdminCount){}
    public function fingerprint():string{return $this->fingerprint;}
    public function createCount():int{return $this->createCount;}
    public function reuseCount():int{return $this->reuseCount;}
    public function excludedAdminCount():int{return $this->excludedAdminCount;}
    public function toArray():array{return ['fingerprint'=>$this->fingerprint,'create'=>$this->createCount,'reuse'=>$this->reuseCount,'excluded_admin'=>$this->excludedAdminCount];}
}
