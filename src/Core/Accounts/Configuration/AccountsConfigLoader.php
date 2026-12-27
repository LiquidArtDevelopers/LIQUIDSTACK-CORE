<?php
declare(strict_types=1);
namespace App\Core\Accounts\Configuration;

use App\Core\Environment\ProjectRuntimeProfile;

final class AccountsConfigLoader
{
    /** @param array<string,mixed>|null $environment */
    public function load(string $projectRoot, #[\SensitiveParameter] ?array $environment = null): AccountsConfig
    {
        $root = rtrim($projectRoot, '/\\');
        if ($root === '' || !is_dir($root)) throw new AccountsConfigException('project.root_missing');
        $developmentProjectId = $environment[AccountsConfig::DEVELOPMENT_PROJECT_ID_ENV] ?? null;
        if ($environment !== null && array_key_exists(AccountsConfig::DEVELOPMENT_PROJECT_ID_ENV, $environment)) {
            try {
                if (!is_string($developmentProjectId) || preg_match('/\A[a-f0-9]{24}\z/', $developmentProjectId) !== 1
                    || !ProjectRuntimeProfile::fromEnvironment($environment)->isDevelopmentLoopbackHttp()) {
                    throw new \InvalidArgumentException();
                }
            } catch (\InvalidArgumentException) {
                throw new AccountsConfigException('config.invalid_development_project_id', AccountsConfig::DEVELOPMENT_PROJECT_ID_ENV);
            }
        }
        $path = $root . '/' . AccountsConfig::PROJECT_CONFIG_PATH;
        if (!file_exists($path) && !is_link($path)) return AccountsConfig::defaults($developmentProjectId);
        if (!is_file($path) || is_link($path)) throw new AccountsConfigException('config.project_file_not_regular', AccountsConfig::PROJECT_CONFIG_PATH);
        $level = ob_get_level();
        ob_start();
        try {
            $raw = (static fn (string $file): mixed => require $file)($path);
            $output = ob_get_clean();
        } catch (\Throwable) {
            while (ob_get_level() > $level) ob_end_clean();
            throw new AccountsConfigException('config.project_file_load_failed', AccountsConfig::PROJECT_CONFIG_PATH);
        }
        if ($output !== '') throw new AccountsConfigException('config.project_file_emitted_output', AccountsConfig::PROJECT_CONFIG_PATH);
        $raw = $this->object($raw, 'config', ['path', 'database', 'session', 'actions', 'public_paths', 'registration_mode', 'acceptance_version', 'acceptance']);
        $db = $this->object($raw['database'] ?? [], 'database', ['connection', 'table_prefix']);
        $session = $this->object($raw['session'] ?? [], 'session', ['cookie_name', 'idle_ttl_seconds', 'absolute_ttl_seconds']);
        $actions = $this->object($raw['actions'] ?? [], 'actions', ['ttl_seconds', 'preauth_ttl_seconds']);
        try {
            return new AccountsConfig(
                basePath: $raw['path'] ?? AccountsConfig::DEFAULT_BASE_PATH,
                tablePrefix: $db['table_prefix'] ?? AccountsConfig::DEFAULT_TABLE_PREFIX,
                cookieName: $session['cookie_name'] ?? AccountsConfig::DEFAULT_COOKIE_NAME,
                idleTtlSeconds: $session['idle_ttl_seconds'] ?? AccountsConfig::DEFAULT_IDLE_TTL_SECONDS,
                absoluteTtlSeconds: $session['absolute_ttl_seconds'] ?? AccountsConfig::DEFAULT_ABSOLUTE_TTL_SECONDS,
                source: 'project', databaseConnection: $db['connection'] ?? 'shared', developmentProjectId: $developmentProjectId,
                actionTtlSeconds: $actions['ttl_seconds'] ?? AccountsConfig::DEFAULT_ACTION_TTL_SECONDS,
                preAuthenticationTtlSeconds: $actions['preauth_ttl_seconds'] ?? AccountsConfig::DEFAULT_PREAUTH_TTL_SECONDS,
                publicPaths: $raw['public_paths'] ?? [],
                registrationMode: $raw['registration_mode'] ?? null,
                acceptanceVersion: $raw['acceptance_version'] ?? null,
                acceptance: $raw['acceptance'] ?? [],
            );
        } catch (\TypeError) {
            throw new AccountsConfigException('config.invalid_type');
        }
    }
    /** @param list<string> $keys @return array<string,mixed> */
    private function object(mixed $value, string $path, array $keys): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) throw new AccountsConfigException('config.expected_object', $path);
        foreach ($value as $key => $item) {
            if (!is_string($key) || !in_array($key, $keys, true)) throw new AccountsConfigException('config.unknown_key', $path);
            if ($item === null) throw new AccountsConfigException('config.invalid_type', $path);
        }
        return $value;
    }
}
