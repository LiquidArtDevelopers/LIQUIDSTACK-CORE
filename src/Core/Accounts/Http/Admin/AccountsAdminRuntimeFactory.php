<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http\Admin;
use App\Core\Accounts\AccountsCategories;
use App\Core\Accounts\Persistence\AccountsProfileRepository;
use App\Core\Accounts\AccountsRoleService;
use App\Core\Accounts\Configuration\AccountsConfigLoader;
use App\Core\Accounts\Http\{AccountsProjectLoader,AccountsProviderContext};
use App\Core\Accounts\Persistence\AccountsRepository;
use App\Core\Accounts\Persistence\AccountsRoleRepository;
use App\Core\Database\{ConfiguredPdoConnectionFactoryResolver,PdoConnectionFactoryInterface};
use App\Core\Modules\{ConfiguredModuleDatabaseConnectionResolver,ModuleRegistry,ModuleRuntimeContext};
use App\Core\Modules\Migrations\ConfiguredMigrationScopeFactory;
use App\Core\Modules\WebAdmin\WebAdminHttpSchemaGate;
use App\Core\WebAdmin\Authentication\{WebAdminAuthenticationRepository,WebAdminAuthenticationService};
use App\Core\WebAdmin\Authorization\{WebAdminAuthorizationService,WebAdminMutationActorGate};
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalogFactory;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Security\{ExceptionTraceGuard,PasswordHasher,SecurityKey};
use App\Core\WebAdmin\Support\{SystemClock,RandomUuidV4Generator};
use Closure;
use RuntimeException;
use Throwable;
final class AccountsAdminRuntimeFactory implements AccountsAdminRuntimeFactoryInterface
{
    private readonly Closure $connections;
    public function __construct(private readonly ?string $coreRoot = null, ?callable $connectionFactoryResolver = null)
    {
        $this->connections = $connectionFactoryResolver === null ? static fn(array $environment, string $connection): PdoConnectionFactoryInterface => (new ConfiguredPdoConnectionFactoryResolver())->resolve($connection, $environment) : Closure::fromCallable($connectionFactoryResolver);
    }
    public function create(ModuleRuntimeContext $context, WebAdminConfig $config): AccountsAdminRuntime
    {
        try {
            ExceptionTraceGuard::assertEnabled();
            if (!$context->environmentIsUsable() || !PasswordHasher::runtimeSupportsArgon2id()) throw new RuntimeException();
            $registry = ModuleRegistry::forProject($context->projectRoot(), $this->coreRoot ?? dirname(__DIR__, 5));
            if (!$registry->isEnabled('accounts') || !$registry->isEnabled('webadmin')) throw new RuntimeException();
            $scopes = (new ConfiguredMigrationScopeFactory())->create($registry, $context->projectRoot());
            $accounts = (new AccountsConfigLoader())->load($context->projectRoot(), $context->environment());
            $connection = (new ConfiguredModuleDatabaseConnectionResolver())->resolve($registry, $context->projectRoot());
            if ($connection !== $config->databaseConnection() || $connection !== $accounts->databaseConnection()) throw new RuntimeException();
            $catalog = (new AccountsAccessCatalogLoader())->load($context->projectRoot());
            $environment = $context->environment();
            $key = SecurityKey::fromBase64Url((string)($environment['LIQUIDSTACK_WEBADMIN_SECURITY_KEY'] ?? ''));
            $factory = ($this->connections)($environment, $connection);
            if (!$factory instanceof PdoConnectionFactoryInterface) throw new RuntimeException();
            $pdo = $factory->connect();
            if (!(new WebAdminHttpSchemaGate())->isReady($pdo, $registry, $scopes->get('webadmin'))) throw new RuntimeException();
            // The repository performs the complete Roles + base schema gate
            // once. Construct it before authentication and reuse that checked
            // instance instead of repeating its metadata audit in this factory.
            $roles = new AccountsRoleRepository($pdo, $accounts->tablePrefix());
            if ($accounts->tracksActivation()) $roles->requireActivationSchema();
            $tables = WebAdminTableNames::fromPdo($pdo, $config->tablePrefix()); $clock = new SystemClock(); $hasher = PasswordHasher::productive();
            $authentication = new WebAdminAuthenticationService(new WebAdminAuthenticationRepository($pdo, $tables), $config, $key, $clock, new RandomUuidV4Generator(), $hasher);
            $authorization = new WebAdminAuthorizationService($pdo, $tables, $clock, passwordHasher: $hasher);
            $mutationGate = new WebAdminMutationActorGate($pdo, $tables, $config, $key, $clock, passwordHasher: $hasher);
            $navigation = WebAdminNavigationCatalogFactory::fromRegistry($registry, $context);
            // Only a validated invitation POST needs the project's mail adapter.
            // Reuse the operator's PDO so the authorization gate and grant commit together.
            $invitations = null;
            if ($catalog->invitationPermissions() !== []) {
                $project = new AccountsProviderContext($context->projectRoot(), $environment, $accounts);
                $invitations = static function () use ($project, $pdo) {
                    $loader = new AccountsProjectLoader();
                    return $loader->service($project, new AccountsRepository($pdo, $project->config()->tablePrefix()), $loader->policy($project));
                };
            }
            $categories = new AccountsCategories(new AccountsProfileRepository($pdo, $accounts->tablePrefix(), $roles, $tables), $catalog->categories());
            return new AccountsAdminRuntime($config, $accounts, new AccountsRoleService($roles, $catalog->codes()), new WebAdminAccountsAccess($config, $authentication, $authorization, $mutationGate, $navigation), $catalog, $invitations, $categories, new \App\Core\Communications\MailActivity($pdo, $tables));
        } catch (Throwable) { throw new RuntimeException('accounts.admin.runtime_unavailable'); }
    }
}
