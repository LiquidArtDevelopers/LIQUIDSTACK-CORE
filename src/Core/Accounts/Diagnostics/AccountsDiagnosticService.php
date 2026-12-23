<?php
declare(strict_types=1);
namespace App\Core\Accounts\Diagnostics;

use App\Core\Accounts\AccountsSchemaInspector;
use App\Core\Accounts\Configuration\AccountsConfig;
use App\Core\Accounts\Configuration\AccountsConfigLoader;
use PDO;

/** Read-only diagnostics; never load the project factory or invoke an API/mail. */
final class AccountsDiagnosticService
{
    /** @param array<string,mixed> $environment @return array<string,mixed> */
    public function inspect(string $projectRoot, #[\SensitiveParameter] array $environment, bool $inspectDatabase, ?PDO $connection): array
    {
        $issues = [];
        $safeConfig = null;
        $schemaReady = null;
        $rolesSchemaReady = null;
        $profileReady = false;
        try { \App\Core\Environment\ProjectRuntimeProfile::fromEnvironment($environment); $profileReady = true; }
        catch (\Throwable) { $issues[] = 'accounts.runtime_profile_invalid'; }
        try {
            $config = (new AccountsConfigLoader())->load($projectRoot, $environment);
            $safeConfig = $config->toSafeArray();
            if ($config->locales() === []) $issues[] = 'accounts.public_paths_missing';
            if ($inspectDatabase) {
                $rolesSchemaReady = $connection !== null && (new \App\Core\Accounts\RoleSchemaInspector())->isReady($connection, $config->tablePrefix());
                // 0002 already validates 0001. Inspect the base separately only to distinguish a partial installation.
                $schemaReady = $rolesSchemaReady || ($connection !== null && (new AccountsSchemaInspector())->isReady($connection, $config->tablePrefix()));
                if (!$schemaReady) $issues[] = 'accounts.database_not_ready';
                if (!$rolesSchemaReady) $issues[] = 'accounts.roles_schema_not_ready';
            }
        } catch (\Throwable) {
            $issues[] = 'accounts.configuration_invalid';
        }
        $key = $environment[AccountsConfig::SECURITY_KEY_ENV] ?? null;
        $decoded = is_string($key) ? base64_decode(strtr($key, '-_', '+/') . '=', true) : false;
        $keyReady = is_string($key) && preg_match('/\A[A-Za-z0-9_-]{43}\z/', $key) === 1
            && is_string($decoded) && strlen($decoded) === 32
            && rtrim(strtr(base64_encode($decoded), '+/', '-_'), '=') === $key;
        if (!$keyReady) $issues[] = 'accounts.security_key_missing_or_invalid';
        foreach (['App/app/accounts-providers.php'] as $file) {
            $path = rtrim($projectRoot, '/\\') . '/' . $file;
            if (!is_file($path) || is_link($path) || !is_readable($path)) $issues[] = 'accounts.runtime_files_missing';
        }
        return ['configuration' => $safeConfig, 'issues' => array_values(array_unique($issues)),
            'readiness' => ['runtime_ready' => $issues === [] ? ($inspectDatabase ? $schemaReady === true : null) : false, 'schema_ready' => $schemaReady, 'security_key_ready' => $keyReady,
                'roles_schema_ready' => $rolesSchemaReady,
                'runtime_profile_ready' => $profileReady, 'providers_contract' => 'not_executed',
                'database_connection' => !$inspectDatabase ? 'not_checked' : ($connection === null ? 'unavailable' : 'available')]];
    }
}
