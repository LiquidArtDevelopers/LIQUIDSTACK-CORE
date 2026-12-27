<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
use InvalidArgumentException;
use App\Core\Accounts\Security\OpaqueSecret;
final class AccountsPolicy
{
    private readonly OpaqueSecret $key;
    public function __construct(
        #[\SensitiveParameter] string $securityKey,
        public readonly int $idleTtlSeconds = 2592000,
        public readonly int $absoluteTtlSeconds = 2592000,
        public readonly int $preauthTtlSeconds = 1800,
        public readonly int $actionTtlSeconds = 172800,
        public readonly ?string $acceptanceVersion = null,
        public readonly bool $invitationOnly = false
    ) {
        if (strlen($securityKey) !== 32 || $idleTtlSeconds < 60 || $absoluteTtlSeconds < $idleTtlSeconds
            || $absoluteTtlSeconds > 2592000 || $preauthTtlSeconds < 60 || $preauthTtlSeconds > 3600
            || $actionTtlSeconds < 60 || $actionTtlSeconds > 172800
            || ($acceptanceVersion !== null && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/', $acceptanceVersion) !== 1)) {
            throw new InvalidArgumentException('Invalid Accounts security policy.');
        }
        $this->key=OpaqueSecret::fromString($securityKey);
    }
    public function digest(string $purpose,#[\SensitiveParameter]string $value):string
    {
        if(preg_match('/\A[a-z][a-z0-9_.:-]{0,63}\z/',$purpose)!==1){throw new InvalidArgumentException('Invalid Accounts digest purpose.');}
        return hash_hmac('sha256',$purpose."\0".$value,$this->key->reveal());
    }
    public function __debugInfo(): array { return ['securityKey' => '[redacted]']; }
    public function __serialize():array{throw new \LogicException('Accounts policy cannot be serialized.');}
    public function __unserialize(array $data):void{throw new \LogicException('Accounts policy cannot be unserialized.');}
}
