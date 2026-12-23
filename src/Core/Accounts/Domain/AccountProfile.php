<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
use App\Core\Accounts\Security\OpaqueSecret;
use DateTimeImmutable;
final class AccountProfile
{
    private readonly OpaqueSecret $json;
    public function __construct(private readonly string $accountId,private readonly string $namespace,#[\SensitiveParameter]string $json,private readonly int $revision,private readonly DateTimeImmutable $updatedAt){$this->json=OpaqueSecret::fromString($json);}
    public function accountId():string{return $this->accountId;}
    public function namespace():string{return $this->namespace;}
    public function data():array{return json_decode($this->json->reveal(),true,64,JSON_THROW_ON_ERROR);}
    public function revision():int{return $this->revision;}
    public function updatedAt():DateTimeImmutable{return $this->updatedAt;}
    public function __debugInfo():array{return ['namespace'=>$this->namespace,'revision'=>$this->revision,'profile'=>'[redacted]'];}
    public function __serialize():array{throw new \LogicException('Account profiles cannot be serialized.');}
    public function __unserialize(array $data):void{throw new \LogicException('Account profiles cannot be unserialized.');}
}
