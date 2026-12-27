<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http;
use App\Core\Accounts\Configuration\AccountsConfig;
use App\Core\Accounts\Domain\AccountPrincipal;
final class AccountsPageState
{
    /** @param list<string> $cookieHeaders */
    public function __construct(private readonly AccountsConfig $config, private readonly string $locale, private readonly string $kind, #[\SensitiveParameter] private readonly string $csrfToken = '', private readonly string $email = '', private readonly string $feedback = '', private readonly string $status = '', private readonly bool $canSubmit = true, private readonly ?AccountPrincipal $principal = null, private readonly array $cookieHeaders = [], private readonly ?string $acceptanceVersion = null) {}
    public function acceptanceVersion(): ?string { return $this->acceptanceVersion; }
    public function config(): AccountsConfig { return $this->config; }
    public function locale(): string { return $this->locale; }
    public function kind(): string { return $this->kind; }
    public function csrfToken(): string { return $this->csrfToken; }
    public function email(): string { return $this->email; }
    public function feedback(): string { return $this->feedback; }
    public function status(): string { return $this->status; }
    public function canSubmit(): bool { return $this->canSubmit; }
    public function principal(): ?AccountPrincipal { return $this->principal; }
    /** @return list<string> */
    public function cookieHeaders(): array { return $this->cookieHeaders; }
    public function path(string $name): string
    {
        if (in_array($name, ['logout', 'file', 'change-password'], true)) return $this->config->backendPath() . '/' . $name;
        return $this->config->publicPath($this->locale, match ($name) { 'area' => 'home', 'recovery' => 'recover', default => $name });
    }
    public function action(): string { return $this->config->backendPath() . '/' . match ($this->kind) { 'recovery', 'recover' => 'recover', 'reset' => 'reset', 'change-password' => 'change-password', default => 'login' }; }
    public function passwordChangeForm(): string
    {
        if ($this->kind !== 'private' || $this->principal === null || !$this->canSubmit || $this->csrfToken === '') return '';
        return (new self($this->config, $this->locale, 'change-password', $this->csrfToken, principal: $this->principal))->form();
    }
    public function form(): string { return (new AccountsAuthHtmlRenderer())->form($this); }
    public function __debugInfo(): array { return ['locale' => $this->locale, 'kind' => $this->kind, 'authenticated' => $this->principal !== null]; }
}
