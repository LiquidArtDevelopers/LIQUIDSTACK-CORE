<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Http;

use App\Core\Database\PdoConnectionFactoryInterface;
use App\Core\Database\ConfiguredPdoConnectionFactoryResolver;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\ConfiguredModuleDatabaseConnectionResolver;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\WebAdmin\WebAdminHttpSchemaGate;
use App\Core\Modules\WebAdmin\WebAdminProfileHttpSchemaGate;
use App\Core\Modules\Migrations\MigrationScopeCollection;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationRepository;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationService;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Authorization\WebAdminMutationActorGate;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\CredentialAction\CredentialActionRepository;
use App\Core\WebAdmin\CredentialAction\CredentialActionService;
use App\Core\WebAdmin\Mail\ImmediatePasswordResetMailSender;
use App\Core\WebAdmin\Mail\PasswordResetMailSenderInterface;
use App\Core\WebAdmin\Mail\WebAdminCredentialMailMessageFactory;
use App\Core\WebAdmin\Mail\WebAdminMailConfiguration;
use App\Core\WebAdmin\Mail\WebAdminMailConfigurationLoader;
use App\Core\WebAdmin\Mail\WebAdminMailTransportFactory;
use App\Core\WebAdmin\Mail\WebAdminMailTransportInterface;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalogFactory;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Profile\PdoWebAdminProfileRepository;
use App\Core\WebAdmin\Profile\WebAdminProfileService;
use App\Core\WebAdmin\Security\ExceptionTraceGuard;
use App\Core\WebAdmin\Security\InvalidSecurityKey;
use App\Core\WebAdmin\Security\PasswordHasher;
use App\Core\WebAdmin\Security\SecurityKey;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;
use App\Core\WebAdmin\Support\SystemClock;
use App\Core\WebAdmin\UserManagement\ActiveModuleSet;
use App\Core\WebAdmin\UserManagement\UserManagementRepository;
use App\Core\WebAdmin\UserManagement\UserManagementService;
use Closure;
use App\Core\WebAdmin\Dashboard\WebAdminDashboardService;
use App\Core\WebAdmin\Dashboard\CallbackDashboardProvider;
use App\Core\WebAdmin\Media\MediaCatalogRepositoryInterface;
use App\Core\WebAdmin\Media\PdoMediaRepository;
use App\Core\WebAdmin\Calendar\PdoCalendarDashboardProvider;
use App\Core\Blog\Dashboard\PdoBlogDashboardProvider;
use App\Core\Commerce\Dashboard\PdoCommerceDashboard;
use App\Core\Blog\Configuration\BlogConfigLoader;
use DateTimeImmutable;
use DateTimeZone;
use App\Core\Modules\Blog\BlogPostTombstoneSchemaGate;
use App\Core\Modules\Blog\BlogMigrationRequirements;
use App\Core\Modules\Migrations\MigrationFeatureGate;
use Throwable;

final class WebAdminHttpRuntimeFactory implements
    WebAdminHttpRuntimeFactoryInterface
{
    public const SECURITY_KEY_ENV = WebAdminConfig::SECURITY_KEY_ENV;

    /** @var Closure(array<string, mixed>, string): PdoConnectionFactoryInterface */
    private readonly Closure $connectionFactoryResolver;

    /** @var Closure(WebAdminMailConfiguration): WebAdminMailTransportInterface */
    private readonly Closure $mailTransportResolver;
    private readonly ConfiguredModuleDatabaseConnectionResolver $databaseConnectionResolver;

    /**
     * @param null|callable(array<string, mixed>, string): PdoConnectionFactoryInterface $connectionFactoryResolver
     * @param null|callable(WebAdminMailConfiguration): WebAdminMailTransportInterface $mailTransportResolver
     */
    public function __construct(
        private readonly ?string $coreRoot = null,
        ?callable $connectionFactoryResolver = null,
        ?ConfiguredModuleDatabaseConnectionResolver $databaseConnectionResolver = null,
        ?callable $mailTransportResolver = null
    ) {
        $this->connectionFactoryResolver = $connectionFactoryResolver === null
            ? static fn (
                array $environment,
                string $connection
            ): PdoConnectionFactoryInterface =>
                (new ConfiguredPdoConnectionFactoryResolver())->resolve(
                    $connection,
                    $environment
                )
            : Closure::fromCallable($connectionFactoryResolver);
        $this->databaseConnectionResolver = $databaseConnectionResolver
            ?? new ConfiguredModuleDatabaseConnectionResolver();
        $this->mailTransportResolver = $mailTransportResolver === null
            ? static fn (
                WebAdminMailConfiguration $configuration
            ): WebAdminMailTransportInterface =>
                (new WebAdminMailTransportFactory())->create($configuration)
            : Closure::fromCallable($mailTransportResolver);
    }

    public function create(
        ModuleRuntimeContext $context,
        WebAdminConfig $config
    ): WebAdminHttpRuntime {
        try {
            try {
                ExceptionTraceGuard::assertEnabled();
            } catch (\RuntimeException) {
                throw new WebAdminHttpRuntimeException(
                    'webadmin.security.exception_trace_arguments_enabled'
                );
            }
            if (!PasswordHasher::runtimeSupportsArgon2id()) {
                throw new WebAdminHttpRuntimeException(
                    'webadmin.password_policy_unsupported'
                );
            }
            $environment = $context->environment();
            $encodedKey = $environment[self::SECURITY_KEY_ENV] ?? null;
            if (!is_string($encodedKey) || $encodedKey === '') {
                throw new WebAdminHttpRuntimeException(
                    'webadmin.security_key_missing'
                );
            }
            try {
                $securityKey = SecurityKey::fromBase64Url($encodedKey);
            } catch (InvalidSecurityKey) {
                throw new WebAdminHttpRuntimeException(
                    'webadmin.security_key_invalid'
                );
            }
            $registry = ModuleRegistry::forProject(
                $context->projectRoot(),
                $this->coreRoot ?? dirname(__DIR__, 4)
            );
            if (!$registry->isEnabled('webadmin')) {
                throw new WebAdminHttpRuntimeException(
                    'webadmin.module_not_enabled'
                );
            }
            $databaseConnection = $this->databaseConnectionResolver->resolve(
                $registry,
                $context->projectRoot()
            );
            if ($databaseConnection !== $config->databaseConnection()) {
                throw new WebAdminHttpRuntimeException(
                    'webadmin.database_connection_mismatch'
                );
            }
            $connectionFactory = ($this->connectionFactoryResolver)(
                $environment,
                $databaseConnection
            );
            if (!$connectionFactory instanceof PdoConnectionFactoryInterface) {
                throw new WebAdminHttpRuntimeException(
                    'webadmin.connection_factory_invalid'
                );
            }
            $pdo = $connectionFactory->connect();

            $scope = MigrationScope::forTablePrefix(
                'webadmin',
                $config->tablePrefix()
            );
            if (!(new WebAdminHttpSchemaGate())->isReady(
                $pdo,
                $registry,
                $scope
            )) {
                throw new WebAdminHttpRuntimeException(
                    'webadmin.schema_not_ready'
                );
            }

            $tables = WebAdminTableNames::fromPdo(
                $pdo,
                $config->tablePrefix()
            );
            $navigation = WebAdminNavigationCatalogFactory::fromRegistry(
                $registry, $context
            );
            $clock = new SystemClock();
            $uuidGenerator = new RandomUuidV4Generator();
            $passwordHasher = PasswordHasher::productive();
            $authentication = new WebAdminAuthenticationService(
                new WebAdminAuthenticationRepository($pdo, $tables),
                $config,
                $securityKey,
                $clock,
                $uuidGenerator,
                $passwordHasher
            );
            $authorization = new WebAdminAuthorizationService(
                $pdo,
                $tables,
                $clock
            );
            $profileService = null;
            $scopes = MigrationScopeCollection::fromTablePrefixes([
                'webadmin' => $config->tablePrefix(),
            ]);
            if ((new WebAdminProfileHttpSchemaGate())->isReady(
                $pdo,
                $registry,
                $scopes
            )) {
                $profileService = new WebAdminProfileService(
                    new PdoWebAdminProfileRepository($pdo, $tables),
                    $authentication,
                    $authorization,
                    new WebAdminMutationActorGate(
                        $pdo,
                        $tables,
                        $config,
                        $securityKey,
                        $clock
                    ),
                    $clock,
                    $uuidGenerator
                );
            }

            return new WebAdminHttpRuntime(
                $config,
                $authentication,
                $authorization,
                new CredentialActionService(
                    new CredentialActionRepository($pdo, $tables),
                    $config,
                    $securityKey,
                    $clock,
                    $uuidGenerator,
                    $passwordHasher,
                    passwordResetMailSender:
                        $this->passwordResetMailSender(
                            $environment,
                            $config->basePath(),
                            $context
                        )
                ),
                new UserManagementService(
                    new UserManagementRepository($pdo, $tables),
                    ActiveModuleSet::fromRegistry($registry),
                    $config,
                    $securityKey,
                    $clock,
                    $uuidGenerator,
                    $passwordHasher
                ),
                $navigation,
                $profileService,
                new WebAdminDashboardService([
                    ...PdoCommerceDashboard::providers($pdo, $registry, $context, $config),
                    ...($registry->isEnabled('blog') ? [new CallbackDashboardProvider(
                        PdoBlogDashboardProvider::DEFINITION,
                        static function (DateTimeImmutable $now, DateTimeZone $zone, ?MediaCatalogRepositoryInterface $media = null) use ($pdo, $context, $registry, $config): array {
                            $blog = (new BlogConfigLoader())->load($context->projectRoot(), $context->languages(), $context->environment());
                            $dashboardScopes = MigrationScopeCollection::fromTablePrefixes(['webadmin'=>$config->tablePrefix(),'blog'=>$blog->tablePrefix()]);
                            $tombstones = (new BlogPostTombstoneSchemaGate())->isReady($pdo,$registry,$dashboardScopes)
                                && (new MigrationFeatureGate())->isReady($pdo,$registry,$dashboardScopes,BlogMigrationRequirements::editorialActions());
                            return (new PdoBlogDashboardProvider($pdo, MigrationScope::forTablePrefix('blog', $blog->tablePrefix()), $tombstones))->snapshot($now, $zone, $media);
                        }
                    )] : []),
                    new PdoCalendarDashboardProvider($pdo, $tables),
                ], static fn () => new PdoMediaRepository($pdo, $tables, true))
            );
        } catch (WebAdminHttpRuntimeException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new WebAdminHttpRuntimeException(
                'webadmin.runtime_unavailable'
            );
        }
    }

    /** @param array<string, mixed> $environment */
    private function passwordResetMailSender(
        array $environment,
        string $basePath,
        ModuleRuntimeContext $context
    ): ?PasswordResetMailSenderInterface {
        try {
            $mailConfiguration =
                (new WebAdminMailConfigurationLoader())->load($environment);
            $transport = ($this->mailTransportResolver)($mailConfiguration);
            if (!$transport instanceof WebAdminMailTransportInterface) {
                return null;
            }

            return new ImmediatePasswordResetMailSender(
                new WebAdminCredentialMailMessageFactory(
                    $mailConfiguration,
                    $basePath
                ),
                $transport, $context
            );
        } catch (Throwable) {
            // Invalid SMTP affects only an eligible recovery attempt. Login,
            // navigation and every unrelated WebAdmin capability stay usable.
            return null;
        }
    }

}
