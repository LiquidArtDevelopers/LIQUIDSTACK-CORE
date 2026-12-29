<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Http;

use App\Core\Database\ConfiguredPdoConnectionFactoryResolver;
use App\Core\Database\PdoConnectionFactoryInterface;
use App\Core\Modules\ConfiguredModuleDatabaseConnectionResolver;
use App\Core\Modules\Migrations\MigrationScopeCollection;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\WebAdmin\WebAdminCalendarSchemaGate;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationRepository;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationService;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Authorization\WebAdminMutationActorGate;
use App\Core\WebAdmin\Calendar\CalendarService;
use App\Core\WebAdmin\Calendar\PdoCalendarRepository;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicCollectionRegistry;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicConfigLoader;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalogFactory;
use App\Core\WebAdmin\Media\PdoMediaRepository;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Security\ExceptionTraceGuard;
use App\Core\WebAdmin\Security\PasswordHasher;
use App\Core\WebAdmin\Security\SecurityKey;
use App\Core\WebAdmin\Support\SystemClock;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;
use Closure;
use RuntimeException;
use Throwable;

final class CalendarHttpRuntimeFactory implements CalendarHttpRuntimeFactoryInterface
{
    private readonly Closure $connectionFactoryResolver;
    public function __construct(private readonly ?string $coreRoot = null, ?callable $connectionFactoryResolver = null)
    {
        $this->connectionFactoryResolver = $connectionFactoryResolver === null
            ? static fn (array $environment, string $connection): PdoConnectionFactoryInterface => (new ConfiguredPdoConnectionFactoryResolver())->resolve($connection, $environment)
            : Closure::fromCallable($connectionFactoryResolver);
    }

    public function create(ModuleRuntimeContext $context, WebAdminConfig $config): CalendarHttpRuntime
    {
        try {
            ExceptionTraceGuard::assertEnabled();
            if (!$context->environmentIsUsable() || !PasswordHasher::runtimeSupportsArgon2id()) throw new RuntimeException();
            $registry = ModuleRegistry::forProject($context->projectRoot(), $this->coreRoot ?? dirname(__DIR__, 5));
            if (!$registry->isEnabled('webadmin')) throw new RuntimeException();
            $connection = (new ConfiguredModuleDatabaseConnectionResolver())->resolve($registry, $context->projectRoot());
            if ($connection !== $config->databaseConnection()) throw new RuntimeException();
            $environment = $context->environment();
            $key = SecurityKey::fromBase64Url((string) ($environment[WebAdminConfig::SECURITY_KEY_ENV] ?? ''));
            $factory = ($this->connectionFactoryResolver)($environment, $connection);
            if (!$factory instanceof PdoConnectionFactoryInterface) throw new RuntimeException();
            $pdo = $factory->connect();
            $scopes = MigrationScopeCollection::fromTablePrefixes(['webadmin' => $config->tablePrefix()]);
            $gate = new WebAdminCalendarSchemaGate();
            if (!$gate->isReady($pdo, $registry, $scopes)) throw new RuntimeException();
            $tables = WebAdminTableNames::fromPdo($pdo, $config->tablePrefix());
            $hasher = PasswordHasher::productive();
            $clock = new SystemClock(); $uuids = new RandomUuidV4Generator();
            $authentication = new WebAdminAuthenticationService(new WebAdminAuthenticationRepository($pdo, $tables), $config, $key, $clock, $uuids, $hasher);
            $authorization = new WebAdminAuthorizationService($pdo, $tables, $clock, passwordHasher: $hasher);
            $repository = new PdoCalendarRepository($pdo, $tables);
            $languages = $context->languages() ?: ['es'];
            $collections = null;
            if ($gate->dayPlansReady($pdo, $registry, $scopes)) {
                try {
                    $collections = CalendarPublicCollectionRegistry::forProject($context->projectRoot());
                } catch (Throwable) {
                    // Fail closed on ambiguous scopes without disabling the event editor.
                }
            }
            $service = new CalendarService($repository, new WebAdminMutationActorGate($pdo, $tables, $config, $key, $clock, passwordHasher: $hasher), $clock, $uuids, $collections, $languages);
            $public = null;
            try { $public = (new CalendarPublicConfigLoader())->load($context->projectRoot(), $languages, $environment); } catch (Throwable) { /* A public configuration failure must not hide the private editor. */ }
            return new CalendarHttpRuntime($config, $authentication, $authorization, $repository, $service,
                WebAdminNavigationCatalogFactory::fromRegistry($registry, $context), $languages, $public,
                new PdoMediaRepository($pdo, $tables, true), daysReady: $collections !== null, projectRoot: $context->projectRoot());
        } catch (Throwable) {
            throw new RuntimeException('webadmin.calendar.runtime_unavailable');
        }
    }
}
