<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class LegacyImportResult
{
    public function __construct(private readonly string $fingerprint,private readonly int $created,private readonly int $reused,private readonly int $excludedAdmins){}
    public function fingerprint():string{return $this->fingerprint;}
    public function created():int{return $this->created;}
    public function reused():int{return $this->reused;}
    public function excludedAdmins():int{return $this->excludedAdmins;}
    public function toArray():array{return ['fingerprint'=>$this->fingerprint,'created'=>$this->created,'reused'=>$this->reused,'excluded_admin'=>$this->excludedAdmins];}
}
