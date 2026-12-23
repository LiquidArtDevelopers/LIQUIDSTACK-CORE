<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http;
use App\Core\Accounts\AccountsService;
use App\Core\Accounts\Configuration\AccountsConfig;
use App\Core\Accounts\Domain\AccountsPolicy;
use App\Core\Accounts\Persistence\AccountsRepository;
use App\Core\Database\ConfiguredPdoConnectionFactoryResolver;
use App\Core\Database\PdoConnectionFactoryInterface;
use App\Core\Environment\ProjectRuntimeProfile;
use App\Core\Modules\ConfiguredModuleDatabaseConnectionResolver;
use App\Core\Modules\Migrations\ConfiguredMigrationScopeFactory;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use Closure;
use RuntimeException;
use Throwable;
final class AccountsHttpRuntimeFactory implements AccountsHttpRuntimeFactoryInterface
{
    private readonly Closure $connectionFactoryResolver;
    public function __construct(private readonly ?string $coreRoot = null, ?callable $connectionFactoryResolver = null)
    {
        $this->connectionFactoryResolver = $connectionFactoryResolver === null
            ? static fn(array $environment, string $connection): PdoConnectionFactoryInterface => (new ConfiguredPdoConnectionFactoryResolver())->resolve($connection, $environment)
            : Closure::fromCallable($connectionFactoryResolver);
    }
    public function create(ModuleRuntimeContext $context, AccountsConfig $config): AccountsHttpRuntime
    {
        try {
            if (!$context->environmentIsUsable() || !filter_var(ini_get('zend.exception_ignore_args'), FILTER_VALIDATE_BOOL)) throw new RuntimeException();
            $environment = $context->environment();
            $profile = ProjectRuntimeProfile::fromEnvironment($environment);
            $registry = ModuleRegistry::forProject($context->projectRoot(), $this->coreRoot ?? dirname(__DIR__, 4));
            if (!$registry->isEnabled('accounts') || (new ConfiguredModuleDatabaseConnectionResolver())->resolve($registry, $context->projectRoot()) !== $config->databaseConnection()) throw new RuntimeException();
            // All active namespaces must be disjoint before project providers
            // are instantiated or the configured connection is opened.
            (new ConfiguredMigrationScopeFactory())->create($registry, $context->projectRoot());
            $encoded = $environment[AccountsConfig::SECURITY_KEY_ENV] ?? null;
            if (!is_string($encoded) || preg_match('/\A[A-Za-z0-9_-]{43}\z/', $encoded) !== 1) throw new RuntimeException();
            $key = base64_decode(strtr($encoded, '-_', '+/') . '=', true);
            if (!is_string($key) || strlen($key) !== 32 || rtrim(strtr(base64_encode($key), '+/', '-_'), '=') !== $encoded) throw new RuntimeException();
            $loader = new AccountsProjectLoader();
            $factory = ($this->connectionFactoryResolver)($environment, $config->databaseConnection());
            if (!$factory instanceof PdoConnectionFactoryInterface) throw new RuntimeException();
            $pdo = $factory->connect();
            $repository = AccountsRepository::withRoles($pdo, $config->tablePrefix());
            $providers = $loader->providers($context->projectRoot())->create(new AccountsProviderContext($context->projectRoot(), $environment, $config));
            $service = new AccountsService(
                $repository,
                $providers->credentials, $providers->admission, $providers->mail,
                new AccountsPolicy($key, $config->idleTtlSeconds(), $config->absoluteTtlSeconds(), $config->preAuthenticationTtlSeconds(), $config->actionTtlSeconds()),
                authentication: $providers->authentication,
            );
            return new AccountsHttpRuntime($config, $service, $profile, $context->projectRoot(), $loader->files($context->projectRoot()));
        } catch (Throwable) {
            throw new RuntimeException('accounts.runtime_unavailable');
        }
    }
}
