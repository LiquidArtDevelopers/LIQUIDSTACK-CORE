<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
use DateTimeImmutable;
use App\Core\Accounts\Security\OpaqueSecret;
final class ResetMessage
{
    private readonly OpaqueSecret $rawToken;
    public function __construct(
        private readonly string $email,
        private readonly string $displayName,
        #[\SensitiveParameter] string $token,
        private readonly DateTimeImmutable $expiresAt,
        private readonly string $locale,
        private readonly bool $invitation = false
    ) {$this->rawToken=OpaqueSecret::fromString($token);}
    public function email(): string { return $this->email; }
    public function displayName(): string { return $this->displayName; }
    public function token(): string { return $this->rawToken->reveal(); }
    public function expiresAt(): DateTimeImmutable { return $this->expiresAt; }
    public function locale(): string { return $this->locale; }
    public function isInvitation(): bool { return $this->invitation; }
    public function __debugInfo(): array { return ['message' => '[redacted]', 'locale' => $this->locale]; }
    public function __serialize():array{throw new \LogicException('Accounts reset messages cannot be serialized.');}
    public function __unserialize(array $data):void{throw new \LogicException('Accounts reset messages cannot be unserialized.');}
}
