<?php
declare(strict_types=1);
namespace App\Core\Accounts\Configuration;

use App\Core\Database\DatabaseConnectionProfile;

/** Non-secret, project-owned configuration. No provider or transport is loaded here. */
final class AccountsConfig
{
    public const PROJECT_CONFIG_PATH = 'App/config/modules/accounts.php';
    public const SECURITY_KEY_ENV = 'LIQUIDSTACK_ACCOUNTS_SECURITY_KEY';
    public const DEVELOPMENT_PROJECT_ID_ENV = 'LIQUIDSTACK_DEV_PROJECT_ID';
    public const DEFAULT_BASE_PATH = '/_liquidstack/accounts';
    public const DEFAULT_TABLE_PREFIX = 'ls_accounts_';
    public const DEFAULT_COOKIE_NAME = 'LS_ACCOUNTS_SID';
    public const PREAUTH_COOKIE_NAME = 'LS_ACCOUNTS_PREAUTH';
    public const ACTION_COOKIE_NAME = 'LS_ACCOUNTS_ACTION';
    public const DEFAULT_IDLE_TTL_SECONDS = 2592000;
    public const DEFAULT_ABSOLUTE_TTL_SECONDS = 2592000;
    public const DEFAULT_ACTION_TTL_SECONDS = 3600;
    public const DEFAULT_PREAUTH_TTL_SECONDS = 1800;
    public const MAX_TABLE_PREFIX_LENGTH = 45;
    public const COOKIE_HTTP_ONLY = true;
    public const COOKIE_SECURE = true;
    public const COOKIE_HOST_ONLY = true;
    public const COOKIE_SAME_SITE = 'Strict';
    public const PREAUTH_COOKIE_SAME_SITE = 'Lax';
    public const ACTION_COOKIE_SAME_SITE = 'Lax';
    public const PUBLIC_PATH_NAMES = ['home', 'login', 'recover', 'reset', 'documents', 'communications'];

    /** @param array<string,array<string,string>> $publicPaths */
    public function __construct(
        private readonly string $basePath = self::DEFAULT_BASE_PATH,
        private readonly string $tablePrefix = self::DEFAULT_TABLE_PREFIX,
        private readonly string $cookieName = self::DEFAULT_COOKIE_NAME,
        private readonly int $idleTtlSeconds = self::DEFAULT_IDLE_TTL_SECONDS,
        private readonly int $absoluteTtlSeconds = self::DEFAULT_ABSOLUTE_TTL_SECONDS,
        private readonly string $source = 'defaults',
        private readonly string $databaseConnection = DatabaseConnectionProfile::SHARED,
        private readonly ?string $developmentProjectId = null,
        private readonly int $actionTtlSeconds = self::DEFAULT_ACTION_TTL_SECONDS,
        private readonly int $preAuthenticationTtlSeconds = self::DEFAULT_PREAUTH_TTL_SECONDS,
        private readonly array $publicPaths = [],
    ) {
        if (preg_match('#\A/(?:_[a-z0-9]+|[a-z0-9][a-z0-9-]*)(?:/[a-z0-9][a-z0-9-]*)*\z#', $basePath) !== 1) {
            throw new AccountsConfigException('config.invalid_base_path', 'path');
        }
        if (preg_match('/\A[a-z][a-z0-9_]+_\z/', $tablePrefix) !== 1 || strlen($tablePrefix) > self::MAX_TABLE_PREFIX_LENGTH) {
            throw new AccountsConfigException('config.invalid_table_prefix', 'database.table_prefix');
        }
        if (!DatabaseConnectionProfile::isSupported($databaseConnection)) {
            throw new AccountsConfigException('config.unsupported_database_connection', 'database.connection');
        }
        if (preg_match('/\A[A-Za-z][A-Za-z0-9_-]{2,63}\z/', $cookieName) !== 1
            || in_array(strtoupper($cookieName), ['PHPSESSID', self::PREAUTH_COOKIE_NAME, self::ACTION_COOKIE_NAME, 'LS_WEBADMIN_SID', 'LS_WEBADMIN_PREAUTH', 'LS_WEBADMIN_ACTION'], true)) {
            throw new AccountsConfigException('config.invalid_cookie_name', 'session.cookie_name');
        }
        if ($developmentProjectId !== null && preg_match('/\A[a-f0-9]{24}\z/', $developmentProjectId) !== 1) {
            throw new AccountsConfigException('config.invalid_development_project_id', self::DEVELOPMENT_PROJECT_ID_ENV);
        }
        if ($idleTtlSeconds < 300 || $absoluteTtlSeconds < $idleTtlSeconds || $absoluteTtlSeconds > 2592000) {
            throw new AccountsConfigException('config.invalid_ttl', 'session');
        }
        if ($actionTtlSeconds < 300 || $actionTtlSeconds > 172800 || $preAuthenticationTtlSeconds < 300 || $preAuthenticationTtlSeconds > 3600) {
            throw new AccountsConfigException('config.invalid_ttl', 'actions');
        }
        $used = [];
        foreach ($publicPaths as $locale => $paths) {
            if (!is_string($locale) || preg_match('/\A[a-z]{2}(?:-[a-z]{2})?\z/', $locale) !== 1 || !is_array($paths)
                || array_diff(self::PUBLIC_PATH_NAMES, array_keys($paths)) !== [] || array_diff(array_keys($paths), self::PUBLIC_PATH_NAMES) !== []) {
                throw new AccountsConfigException('config.invalid_public_paths', 'public_paths');
            }
            foreach ($paths as $path) {
                if (!self::isPublicPath($path) || str_starts_with(rtrim($path, '/') . '/', $basePath . '/')
                    || isset($used[rtrim($path, '/')])) {
                    throw new AccountsConfigException('config.invalid_public_paths', 'public_paths');
                }
                $used[rtrim($path, '/')] = true;
            }
        }
    }
    /** Preserve the exact spelling chosen by the project. Dispatch still requires an exact match. */
    public static function isPublicPath(mixed $path): bool
    {
        return is_string($path) && preg_match('#\A(?:/[a-z0-9][a-z0-9-]*)+/?\z#', $path) === 1;
    }

    public static function defaults(?string $developmentProjectId = null): self { return new self(developmentProjectId: $developmentProjectId); }
    public function basePath(): string { return $this->basePath; }
    public function backendPath(): string { return $this->basePath; }
    public function tablePrefix(): string { return $this->tablePrefix; }
    public function databaseConnection(): string { return $this->databaseConnection; }
    public function cookieName(): string { return $this->isolatedCookieName($this->cookieName); }
    public function cookiePath(): string { return '/'; }
    public function preAuthenticationCookieName(): string { return $this->isolatedCookieName(self::PREAUTH_COOKIE_NAME); }
    public function actionCookieName(): string { return $this->isolatedCookieName(self::ACTION_COOKIE_NAME); }
    public function idleTtlSeconds(): int { return $this->idleTtlSeconds; }
    public function absoluteTtlSeconds(): int { return $this->absoluteTtlSeconds; }
    public function actionTtlSeconds(): int { return $this->actionTtlSeconds; }
    public function preAuthenticationTtlSeconds(): int { return $this->preAuthenticationTtlSeconds; }
    public function source(): string { return $this->source; }
    /** @return list<string> */
    public function locales(): array { return array_keys($this->publicPaths); }
    /** @return array<string,string> */
    public function publicPaths(string $locale): array { return $this->publicPaths[$locale] ?? throw new AccountsConfigException('config.unsupported_locale', 'public_paths'); }
    public function publicPath(string $locale, string $name): string { return $this->publicPaths($locale)[$name] ?? throw new AccountsConfigException('config.unsupported_page', 'public_paths'); }
    /** @return array<string,mixed> */
    public function toSafeArray(): array
    {
        return ['source' => $this->source, 'path' => $this->basePath,
            'database' => ['connection' => $this->databaseConnection, 'table_prefix' => $this->tablePrefix, 'environment_names' => DatabaseConnectionProfile::environmentNames($this->databaseConnection)],
            'session' => ['cookie_name' => $this->cookieName(), 'cookie_path' => '/', 'preauth_cookie_name' => $this->preAuthenticationCookieName(), 'action_cookie_name' => $this->actionCookieName(), 'secure' => true, 'http_only' => true, 'host_only' => true, 'same_site' => self::COOKIE_SAME_SITE, 'idle_ttl_seconds' => $this->idleTtlSeconds, 'absolute_ttl_seconds' => $this->absoluteTtlSeconds, 'development_isolated' => $this->developmentProjectId !== null],
            'actions' => ['ttl_seconds' => $this->actionTtlSeconds, 'preauth_ttl_seconds' => $this->preAuthenticationTtlSeconds], 'public_paths' => $this->publicPaths];
    }
    private function isolatedCookieName(string $base): string
    {
        if ($this->developmentProjectId === null) return $base;
        $suffix = '_D_' . $this->developmentProjectId;
        return substr($base, 0, 64 - strlen($suffix)) . $suffix;
    }
}
