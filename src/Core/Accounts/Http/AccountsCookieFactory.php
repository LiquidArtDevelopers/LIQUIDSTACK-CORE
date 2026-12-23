<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http;
use App\Core\Accounts\Configuration\AccountsConfig;
use App\Core\Accounts\Domain\AccountsSession;
use DateTimeImmutable;
final class AccountsCookieFactory
{
    public function __construct(private readonly AccountsConfig $config, private readonly bool $secure = true) {}
    public function authenticated(AccountsSession $session): string { return $this->make($this->config->cookieName(), $session->token(), $session->expiresAt(), AccountsConfig::COOKIE_SAME_SITE); }
    public function preauth(AccountsSession $session): string { return $this->make($this->config->preAuthenticationCookieName(), $session->token(), $session->expiresAt(), AccountsConfig::PREAUTH_COOKIE_SAME_SITE); }
    public function action(#[\SensitiveParameter] string $token): string { return $this->make($this->config->actionCookieName(), $token, new DateTimeImmutable('+' . $this->config->actionTtlSeconds() . ' seconds'), AccountsConfig::ACTION_COOKIE_SAME_SITE); }
    public function expire(string $name): string { return $this->make($name, '', new DateTimeImmutable('@1'), 'Lax'); }
    private function make(string $name, #[\SensitiveParameter] string $value, DateTimeImmutable $expires, string $sameSite): string
    {
        if (!in_array($name, [$this->config->cookieName(), $this->config->preAuthenticationCookieName(), $this->config->actionCookieName()], true) || ($value !== '' && preg_match('/\A[A-Za-z0-9_-]{43}\z/', $value) !== 1)) throw new \InvalidArgumentException('Invalid Accounts cookie.');
        return $name . '=' . rawurlencode($value) . '; Expires=' . $expires->setTimezone(new \DateTimeZone('GMT'))->format('D, d M Y H:i:s') . ' GMT; Max-Age=' . max(0, $expires->getTimestamp() - time()) . '; Path=' . $this->config->cookiePath() . '; HttpOnly; SameSite=' . $sameSite . ($this->secure ? '; Secure' : '');
    }
}
