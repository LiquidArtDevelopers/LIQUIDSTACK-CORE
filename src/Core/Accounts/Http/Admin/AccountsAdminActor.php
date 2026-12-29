<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http\Admin;
use App\Core\Accounts\Security\OpaqueSecret;
final class AccountsAdminActor
{
    private readonly OpaqueSecret $session;
    private readonly OpaqueSecret $csrf;
    public function __construct(#[\SensitiveParameter] string $session, #[\SensitiveParameter] string $csrf, public readonly ?string $publicId = null)
    {
        $this->session = OpaqueSecret::fromString($session); $this->csrf = OpaqueSecret::fromString($csrf);
    }
    public function sessionToken(): string { return $this->session->reveal(); }
    public function csrfToken(): string { return $this->csrf->reveal(); }
    public function __debugInfo(): array { return ['actor' => '[redacted]']; }
    public function __serialize(): array { throw new \LogicException('Accounts admin actor cannot be serialized.'); }
    public function __unserialize(array $data): void { throw new \LogicException('Accounts admin actor cannot be unserialized.'); }
}
