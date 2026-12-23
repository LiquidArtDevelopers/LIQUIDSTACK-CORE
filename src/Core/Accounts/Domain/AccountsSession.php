<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
use DateTimeImmutable;
use App\Core\Accounts\Security\OpaqueSecret;
final class AccountsSession
{
    private readonly OpaqueSecret $rawToken;
    private readonly OpaqueSecret $rawCsrf;
    public function __construct(
        #[\SensitiveParameter] string $token,
        #[\SensitiveParameter] string $csrfToken,
        private readonly DateTimeImmutable $expiresAt,
        private readonly ?AccountPrincipal $principal
    ) {$this->rawToken=OpaqueSecret::fromString($token);$this->rawCsrf=OpaqueSecret::fromString($csrfToken);}
    public function token(): string { return $this->rawToken->reveal(); }
    public function csrfToken(): string { return $this->rawCsrf->reveal(); }
    public function expiresAt(): DateTimeImmutable { return $this->expiresAt; }
    public function principal(): ?AccountPrincipal { return $this->principal; }
    public function isAuthenticated(): bool { return $this->principal !== null; }
    public function __debugInfo(): array { return ['authenticated' => $this->isAuthenticated(), 'secrets' => '[redacted]']; }
    public function __serialize():array{throw new \LogicException('Accounts sessions cannot be serialized.');}
    public function __unserialize(array $data):void{throw new \LogicException('Accounts sessions cannot be unserialized.');}
}
