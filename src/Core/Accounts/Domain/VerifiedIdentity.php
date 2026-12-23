<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
use App\Core\Accounts\Security\OpaqueSecret;
use InvalidArgumentException;

/**
 * Trusted provider result. It identifies a subject, never grants permissions,
 * creates an account or associates accounts by email.
 */
final class VerifiedIdentity
{
    private readonly OpaqueSecret $subjectValue;
    private readonly ?OpaqueSecret $emailValue;
    private readonly ?OpaqueSecret $expectedHash;
    private readonly ?OpaqueSecret $upgradedHash;
    public function __construct(
        private readonly string $provider,
        #[\SensitiveParameter] string $stableSubject,
        private readonly ?int $observedAuthVersion=null,
        #[\SensitiveParameter] ?string $observedEmail=null,
        #[\SensitiveParameter] ?string $expectedLocalHash=null,
        #[\SensitiveParameter] ?string $upgradedLocalHash=null
    ) {
        if(preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/',$provider)!==1
            ||preg_match('/\A[\x21-\x7E]{1,190}\z/',$stableSubject)!==1
            ||($observedAuthVersion!==null&&$observedAuthVersion<1)
            ||($upgradedLocalHash!==null&&$expectedLocalHash===null)){
            throw new InvalidArgumentException('Invalid verified account identity.');
        }
        $this->subjectValue=OpaqueSecret::fromString($stableSubject);
        $this->emailValue=$observedEmail===null?null:OpaqueSecret::fromString($observedEmail);
        $this->expectedHash=$expectedLocalHash===null?null:OpaqueSecret::fromString($expectedLocalHash);
        $this->upgradedHash=$upgradedLocalHash===null?null:OpaqueSecret::fromString($upgradedLocalHash);
    }
    public function provider(): string { return $this->provider; }
    public function stableSubject(): string { return $this->subjectValue->reveal(); }
    public function observedAuthVersion(): ?int { return $this->observedAuthVersion; }
    public function observedEmail(): ?string { return $this->emailValue?->reveal(); }
    public function expectedLocalHash(): ?string { return $this->expectedHash?->reveal(); }
    public function upgradedLocalHash(): ?string { return $this->upgradedHash?->reveal(); }
    public function __debugInfo(): array { return ['provider'=>$this->provider,'identity'=>'[redacted]']; }
    public function __serialize(): array { throw new \LogicException('Verified identities cannot be serialized.'); }
    public function __unserialize(array $data): void { throw new \LogicException('Verified identities cannot be unserialized.'); }
}
