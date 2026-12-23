<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
use App\Core\Accounts\Security\OpaqueSecret;

/** One-request credential envelope; it cannot be persisted or exported. */
final class PasswordProof implements AuthenticationProof
{
    private readonly OpaqueSecret $emailValue;
    private readonly OpaqueSecret $passwordValue;
    public function __construct(#[\SensitiveParameter] string $email, #[\SensitiveParameter] string $password)
    {
        $this->emailValue=OpaqueSecret::fromString($email);
        $this->passwordValue=OpaqueSecret::fromString($password);
    }
    public function email(): string { return $this->emailValue->reveal(); }
    public function password(): string { return $this->passwordValue->reveal(); }
    public function __debugInfo(): array { return ['proof'=>'[redacted]']; }
    public function __serialize(): array { throw new \LogicException('Password proofs cannot be serialized.'); }
    public function __unserialize(array $data): void { throw new \LogicException('Password proofs cannot be unserialized.'); }
}
