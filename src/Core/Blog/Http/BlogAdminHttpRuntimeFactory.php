<?php

declare(strict_types=1);

namespace App\Core\Blog\Http;

use App\Core\Blog\Admin\BlogArticleThumbnails;
use App\Core\Blog\Admin\BlogQuickEditService;
use App\Core\Blog\Categories\Audit\WebAdminBlogCategoryAuditAdapter;
use App\Core\Blog\Persistence\BlogWriteBatch;
use App\Core\Blog\Audit\WebAdminBlogMutationAuditAdapter;
use App\Core\Blog\Analytics\PdoBlogAnalyticsRepository;
use App\Core\Blog\BlogService;
use App\Core\Blog\Categories\BlogCategoryService;
use App\Core\Blog\Categories\Persistence\PdoBlogCategoryRepository;
use App\Core\Blog\Configuration\BlogConfig;
use App\Core\Blog\Configuration\BlogConfigLoader;
use App\Core\Blog\EditorPreferences\Audit\WebAdminBlogEditorPreferencesAuditAdapter;
use App\Core\Blog\EditorPreferences\BlogEditorPreferencesService;
use App\Core\Blog\EditorialWorkflow\Persistence\PdoBlogEditorialWorkspaceRepository;
use App\Core\Blog\EditorPreferences\Persistence\PdoBlogEditorPreferencesRepository;
use App\Core\Blog\Persistence\PdoBlogRepository;
use App\Core\Blog\PublicFeed\BlogPublicFeed;
use App\Core\Blog\PublicFeed\PdoBlogPublicCardMediaRepository;
use App\Core\Blog\PublicFeed\PdoBlogPublicCatalogRepository;
use App\Core\Blog\Sitemap\BlogSitemapPublicationCoordinatorFactory;
use App\Core\Blog\Sitemap\Cache\BlogSitemapCacheException;
use App\Core\Blog\Seo\BlogSeoAnalysisService;
use App\Core\Blog\Seo\BlogSeoAnalyzer;
use App\Core\Blog\Seo\BlogSeoCatalogProjectionService;
use App\Core\Blog\Seo\BlogSeoStaticPageInventory;
use App\Core\Blog\Seo\PdoBlogSeoCatalogSnapshotRepository;
use App\Core\Blog\Seo\PdoBlogSeoCandidateRepository;
use App\Core\Blog\Seo\PdoBlogUrlHistoryRepository;
use App\Core\Blog\StructuredContent\Editing\BlogStructuredEditorService;
use App\Core\Blog\StructuredContent\Categories\BlogCategoryEditorCatalogAdapter;
use App\Core\Blog\StructuredContent\Document\BlogDocumentV2Projector;
use App\Core\Blog\StructuredContent\Media\PdoWebAdminMediaAvailabilityAdapter;
use App\Core\Blog\StructuredContent\Media\PdoBlogEditorImageResolver;
use App\Core\Blog\StructuredContent\Media\WebAdminMediaCatalogAdapter;
use App\Core\Blog\StructuredContent\Persistence\BlogStructuredPlainDraftWriteGuard;
use App\Core\Blog\StructuredContent\Persistence\PdoBlogStructuredContentRepository;
use App\Core\Blog\Tags\BlogTagService;
use App\Core\Blog\Tags\Persistence\PdoBlogTagRepository;
use App\Core\Database\PdoConnectionFactoryInterface;
use App\Core\Database\ConfiguredPdoConnectionFactoryResolver;
use App\Core\Modules\Blog\BlogHttpSchemaGate;
use App\Core\Modules\Blog\BlogEditorPreferencesSchemaGate;
use App\Core\Modules\Blog\BlogCategoryHttpSchemaGate;
use App\Core\Modules\Blog\BlogPostTombstoneSchemaGate;
use App\Core\Modules\Blog\BlogMigrationRequirements;
use App\Core\Modules\Blog\BlogLayoutEditorSchemaGate;
use App\Core\Modules\Blog\BlogPrivateDraftPublicationSchemaGate;
use App\Core\Modules\Blog\BlogRobotsPreferencesSchemaGate;
use App\Core\Modules\Blog\BlogUrlHistorySchemaGate;
use App\Core\Modules\Blog\BlogTagSchemaGate;
use App\Core\Modules\Migrations\ConfiguredMigrationScopeFactory;
use App\Core\Modules\Migrations\MigrationFeatureGate;
use App\Core\Modules\Migrations\MigrationScopeCollection;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\WebAdmin\WebAdminHttpSchemaGate;
use App\Core\Modules\WebAdmin\WebAdminMediaHttpSchemaGate;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationRepository;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationService;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Authorization\WebAdminMutationActorGate;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalogFactory;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Profile\PdoWebAdminProfileRepository;
use App\Core\Modules\WebAdmin\WebAdminProfileHttpSchemaGate;
use App\Core\WebAdmin\Media\PdoMediaRepository;
use App\Core\WebAdmin\Security\ExceptionTraceGuard;
use App\Core\WebAdmin\Security\InvalidSecurityKey;
use App\Core\WebAdmin\Security\PasswordHasher;
use App\Core\WebAdmin\Security\SecureTokenGenerator;
use App\Core\WebAdmin\Security\SecurityKey;
use App\Core\WebAdmin\Support\ClockInterface;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;
use App\Core\WebAdmin\Support\SystemClock;
use App\Core\WebAdmin\Support\UuidGeneratorInterface;
use Closure;
use Throwable;

/** Composes Blog administration and WebAdmin over one shared PDO. */
final class BlogAdminHttpRuntimeFactory implements
    BlogAdminHttpRuntimeFactoryInterface
{
    public const SECURITY_KEY_ENV = WebAdminConfig::SECURITY_KEY_ENV;

    /** @var Closure(array<string, mixed>, string): PdoConnectionFactoryInterface */
    private readonly Closure $connectionFactoryResolver;
    private readonly BlogConfigLoader $blogConfigLoader;
    private readonly WebAdminConfigLoader $webAdminConfigLoader;
    private readonly ConfiguredMigrationScopeFactory $scopeFactory;
    private readonly BlogHttpSchemaGate $blogSchemaGate;
    private readonly BlogCategoryHttpSchemaGate $categorySchemaGate;
    private readonly WebAdminHttpSchemaGate $webAdminSchemaGate;
    private readonly WebAdminMediaHttpSchemaGate $webAdminMediaSchemaGate;
    private readonly BlogPostTombstoneSchemaGate $postTombstoneSchemaGate;
    private readonly ClockInterface $clock;
    private readonly UuidGeneratorInterface $uuidGenerator;
    private readonly SecureTokenGenerator $tokenGenerator;
    private readonly BlogSitemapPublicationCoordinatorFactory
        $sitemapCoordinatorFactory;
    private readonly MigrationFeatureGate $migrationFeatureGate;
    private readonly BlogEditorPreferencesSchemaGate
        $editorPreferencesSchemaGate;
    private readonly BlogRobotsPreferencesSchemaGate
        $robotsPreferencesSchemaGate;
    private readonly BlogTagSchemaGate $tagSchemaGate;

    /**
     * @param null|callable(array<string, mixed>, string): PdoConnectionFactoryInterface $connectionFactoryResolver
     */
    public function __construct(
        private readonly ?string $coreRoot = null,
        ?callable $connectionFactoryResolver = null,
        ?BlogConfigLoader $blogConfigLoader = null,
        ?WebAdminConfigLoader $webAdminConfigLoader = null,
        ?ConfiguredMigrationScopeFactory $scopeFactory = null,
        ?BlogHttpSchemaGate $blogSchemaGate = null,
        ?WebAdminHttpSchemaGate $webAdminSchemaGate = null,
        ?WebAdminMediaHttpSchemaGate $webAdminMediaSchemaGate = null,
        ?ClockInterface $clock = null,
        ?UuidGeneratorInterface $uuidGenerator = null,
        ?SecureTokenGenerator $tokenGenerator = null,
        ?BlogSitemapPublicationCoordinatorFactory
            $sitemapCoordinatorFactory = null,
        ?BlogCategoryHttpSchemaGate $categorySchemaGate = null,
        ?BlogPostTombstoneSchemaGate $postTombstoneSchemaGate = null,
        ?MigrationFeatureGate $migrationFeatureGate = null,
        ?BlogEditorPreferencesSchemaGate $editorPreferencesSchemaGate = null,
        ?BlogRobotsPreferencesSchemaGate $robotsPreferencesSchemaGate = null,
        ?BlogTagSchemaGate $tagSchemaGate = null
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
        $this->blogConfigLoader = $blogConfigLoader
            ?? new BlogConfigLoader();
        $this->webAdminConfigLoader = $webAdminConfigLoader
            ?? new WebAdminConfigLoader();
        $this->scopeFactory = $scopeFactory
            ?? new ConfiguredMigrationScopeFactory(
                $this->webAdminConfigLoader,
                $this->blogConfigLoader
            );
        $this->blogSchemaGate = $blogSchemaGate
            ?? new BlogHttpSchemaGate();
        $this->webAdminSchemaGate = $webAdminSchemaGate
            ?? new WebAdminHttpSchemaGate();
        $this->webAdminMediaSchemaGate = $webAdminMediaSchemaGate
            ?? new WebAdminMediaHttpSchemaGate();
        $this->clock = $clock ?? new SystemClock();
        $this->uuidGenerator = $uuidGenerator
            ?? new RandomUuidV4Generator();
        $this->tokenGenerator = $tokenGenerator
            ?? new SecureTokenGenerator();
        $this->sitemapCoordinatorFactory = $sitemapCoordinatorFactory
            ?? new BlogSitemapPublicationCoordinatorFactory();
        $this->categorySchemaGate = $categorySchemaGate
            ?? new BlogCategoryHttpSchemaGate();
        $this->postTombstoneSchemaGate = $postTombstoneSchemaGate
            ?? new BlogPostTombstoneSchemaGate();
        $this->migrationFeatureGate = $migrationFeatureGate
            ?? new MigrationFeatureGate();
        $this->editorPreferencesSchemaGate = $editorPreferencesSchemaGate
            ?? new BlogEditorPreferencesSchemaGate();
        $this->robotsPreferencesSchemaGate = $robotsPreferencesSchemaGate
            ?? new BlogRobotsPreferencesSchemaGate();
        $this->tagSchemaGate = $tagSchemaGate ?? new BlogTagSchemaGate();
    }

    public function create(
        ModuleRuntimeContext $context,
        WebAdminConfig $webAdminConfig
    ): BlogAdminHttpRuntime {
        try {
            $this->assertTraceSafety();
            if (!PasswordHasher::runtimeSupportsArgon2id()) {
                throw new BlogAdminHttpRuntimeException(
                    'blog.password_policy_unsupported'
                );
            }
            if (!$context->environmentIsUsable()) {
                throw new BlogAdminHttpRuntimeException(
                    'blog.environment_unusable'
                );
            }

            $projectRoot = $context->projectRoot();
            $registry = $this->registry($projectRoot);
            if (!$registry->isEnabled('blog')) {
                throw new BlogAdminHttpRuntimeException(
                    'blog.module_not_enabled'
                );
            }
            if (!$registry->isEnabled('webadmin')) {
                throw new BlogAdminHttpRuntimeException(
                    'blog.webadmin_dependency_not_enabled'
                );
            }

            $languages = $context->languages();
            $blogConfig = $this->loadBlogConfig(
                $projectRoot,
                $languages,
                $context->environment()
            );
            $canonicalWebAdminConfig = $this->loadWebAdminConfig(
                $projectRoot,
                $context->environment()
            );
            if (!$this->sameWebAdminConfig(
                $canonicalWebAdminConfig,
                $webAdminConfig
            )) {
                throw new BlogAdminHttpRuntimeException(
                    'blog.webadmin_config_mismatch'
                );
            }
            if (
                $blogConfig->databaseConnection()
                    !== $canonicalWebAdminConfig->databaseConnection()
            ) {
                throw new BlogAdminHttpRuntimeException(
                    'blog.database_connection_mismatch'
                );
            }

            $scopes = $this->configuredScopes($registry, $projectRoot);
            $blogScope = $scopes->get('blog');
            $webAdminScope = $scopes->get('webadmin');
            if (
                $blogScope === null
                || $webAdminScope === null
                || $blogScope->tablePrefix()
                    !== $blogConfig->tablePrefix()
                || $webAdminScope->tablePrefix()
                    !== $canonicalWebAdminConfig->tablePrefix()
            ) {
                throw new BlogAdminHttpRuntimeException(
                    'blog.scope_unavailable'
                );
            }

            $environment = $context->environment();
            $securityKey = $this->securityKey($environment);
            $connectionFactory = $this->connectionFactory(
                $environment,
                $blogConfig->databaseConnection()
            );
            try {
                $pdo = $connectionFactory->connect();
            } catch (Throwable) {
                throw new BlogAdminHttpRuntimeException(
                    'blog.connection_unavailable'
                );
            }
            if (!$this->webAdminSchemaGate->isReady(
                $pdo,
                $registry,
                $webAdminScope
            )) {
                throw new BlogAdminHttpRuntimeException(
                    'blog.webadmin_schema_not_ready'
                );
            }
            if (!$this->webAdminMediaSchemaGate->isReady(
                $pdo,
                $registry,
                $webAdminScope
            )) {
                throw new BlogAdminHttpRuntimeException(
                    'blog.webadmin_media_schema_not_ready'
                );
            }
            if (!$this->blogSchemaGate->isReady(
                $pdo,
                $registry,
                $scopes
            )) {
                throw new BlogAdminHttpRuntimeException(
                    'blog.schema_not_ready'
                );
            }

            $tables = WebAdminTableNames::fromPdo(
                $pdo,
                $canonicalWebAdminConfig->tablePrefix()
            );
            $passwordHasher = PasswordHasher::productive();
            $authentication = new WebAdminAuthenticationService(
                new WebAdminAuthenticationRepository($pdo, $tables),
                $webAdminConfig,
                $securityKey,
                $this->clock,
                $this->uuidGenerator,
                $passwordHasher,
                $this->tokenGenerator
            );
            $authorization = new WebAdminAuthorizationService(
                $pdo,
                $tables,
                $this->clock,
                $this->tokenGenerator,
                $passwordHasher
            );
            $mutationActorGate = new WebAdminMutationActorGate(
                $pdo,
                $tables,
                $webAdminConfig,
                $securityKey,
                $this->clock,
                $this->tokenGenerator,
                $passwordHasher
            );
            $profileRepository = (new WebAdminProfileHttpSchemaGate())->isReady(
                $pdo,
                $registry,
                $scopes
            ) ? new PdoWebAdminProfileRepository($pdo, $tables) : null;
            $postTombstonesReady = $this->postTombstoneSchemaGate->isReady(
                $pdo,
                $registry,
                $scopes
            ) && $this->migrationFeatureGate->isReady(
                $pdo,
                $registry,
                $scopes,
                BlogMigrationRequirements::editorialActions()
            );
            $layoutEditorReady = (new BlogLayoutEditorSchemaGate())->isReady(
                $pdo,
                $registry,
                $scopes
            );
            $editorPreferencesReady = $this->editorPreferencesSchemaGate
                ->isReady($pdo, $registry, $scopes);
            $privateDraftPublicationReady =
                (new BlogPrivateDraftPublicationSchemaGate())->isReady(
                    $pdo,
                    $registry,
                    $scopes
                );
            $robotsPreferencesReady = $this->robotsPreferencesSchemaGate
                ->isReady($pdo, $registry, $scopes);
            $categoryAdministrationReady = $this->categorySchemaGate
                ->isAdministrationReady($pdo, $registry, $scopes);
            $tagsPublicReady = $this->migrationFeatureGate->isReady(
                $pdo,
                $registry,
                $scopes,
                BlogMigrationRequirements::tagsPublic()
            );
            if (
                $tagsPublicReady
                && !$this->tagSchemaGate->isPublicReady(
                    $pdo,
                    $registry,
                    $scopes
                )
            ) {
                throw new BlogAdminHttpRuntimeException(
                    'blog.tags_schema_not_ready'
                );
            }
            $tagsAdministrationReady = $this->migrationFeatureGate->isReady(
                $pdo,
                $registry,
                $scopes,
                BlogMigrationRequirements::tagsAdministration()
            );
            if (
                $tagsAdministrationReady
                && !$this->tagSchemaGate->isAdministrationReady(
                    $pdo,
                    $registry,
                    $scopes
                )
            ) {
                throw new BlogAdminHttpRuntimeException(
                    'blog.tags_administration_not_ready'
                );
            }
            $urlHistory = (new BlogUrlHistorySchemaGate())->isReady(
                $pdo,
                $registry,
                $scopes
            ) ? new PdoBlogUrlHistoryRepository($pdo, $blogScope) : null;
            $batch = new BlogWriteBatch($pdo);
            $blogRepository = new PdoBlogRepository(
                $pdo,
                $blogScope,
                $postTombstonesReady,
                $robotsPreferencesReady,
                $webAdminScope,
                $categoryAdministrationReady,
                reservedCategoryPolicyEnabled: $categoryAdministrationReady,
                batch: $batch
            );
            $contentRepository = new PdoBlogStructuredContentRepository(
                $pdo,
                $blogScope,
                layoutReady: $layoutEditorReady,
                robotsSettingsReady: $robotsPreferencesReady
            );
            $mediaAvailability = new PdoWebAdminMediaAvailabilityAdapter(
                $pdo,
                $webAdminScope
            );
            $audit = new WebAdminBlogMutationAuditAdapter(
                $pdo,
                $tables,
                $this->uuidGenerator
            );
            $tagRepository = $tagsPublicReady
                ? new PdoBlogTagRepository($pdo, $blogScope)
                : null;
            $workflowRepository = $privateDraftPublicationReady
                ? new PdoBlogEditorialWorkspaceRepository(
                    $pdo,
                    $blogScope,
                    $robotsPreferencesReady
                )
                : null;
            $editorPreferences = $editorPreferencesReady
                ? new BlogEditorPreferencesService(
                    new PdoBlogEditorPreferencesRepository(
                        $pdo,
                        $blogScope
                    ),
                    $this->clock,
                    new WebAdminBlogEditorPreferencesAuditAdapter(
                        $pdo,
                        $tables,
                        $this->uuidGenerator
                    )
                )
                : null;
            try {
                $sitemapCoordinator =
                    $this->sitemapCoordinatorFactory->create(
                        $blogConfig,
                        $pdo,
                        $registry,
                        $scopes,
                        $blogScope,
                        $projectRoot,
                        $environment
                    );
            } catch (BlogSitemapCacheException $exception) {
                throw new BlogAdminHttpRuntimeException(
                    $exception->issueCode()
                );
            }
            $sitemapCoordinator = $sitemapCoordinator?->withBatch($batch);
            $service = new BlogService(
                $blogRepository,
                $this->uuidGenerator,
                $this->clock,
                $audit,
                new BlogStructuredPlainDraftWriteGuard(
                    $pdo,
                    $contentRepository
                ),
                sitemapPublicationCoordinator: $sitemapCoordinator,
                structuredContentRepository: $contentRepository,
                mediaAvailability: $mediaAvailability,
                editorialWorkflowRepository: $workflowRepository,
                urlHistory: $urlHistory,
                layoutProjector: $layoutEditorReady
                    ? new BlogDocumentV2Projector($this->uuidGenerator)
                    : null,
                tagRepository: $tagsAdministrationReady
                    ? $tagRepository
                    : null
            );
            $structuredEditor = new BlogStructuredEditorService(
                $blogRepository,
                $contentRepository,
                $mediaAvailability,
                $this->uuidGenerator,
                $this->clock,
                $audit,
                layoutReady: $layoutEditorReady,
                workflowRepository: $workflowRepository,
                sitemapPublicationCoordinator: $sitemapCoordinator,
                urlHistory: $urlHistory,
                tagRepository: $tagRepository
            );
            $mediaRepository = new PdoMediaRepository(
                $pdo,
                $tables,
                $this->webAdminMediaSchemaGate
                    ->supportsQuarantineDeletion($pdo, $registry, $webAdminScope)
            );
            $editorMediaCatalog = new WebAdminMediaCatalogAdapter($mediaRepository);
            $categoryService = $categoryAdministrationReady
                ? new BlogCategoryService(
                    new PdoBlogCategoryRepository($pdo, $blogScope, $privateDraftPublicationReady, $batch),
                    $this->uuidGenerator,
                    $this->clock,
                    new WebAdminBlogCategoryAuditAdapter($pdo, $tables, $this->uuidGenerator),
                    workflowRepository: $workflowRepository
                )
                : null;
            $editorCategoryCatalog = $categoryService === null ? null : new BlogCategoryEditorCatalogAdapter($categoryService);
            $tagService = $tagsAdministrationReady
                && $tagRepository !== null
                    ? new BlogTagService(
                        $tagRepository,
                        $this->uuidGenerator,
                        $this->clock,
                        $audit
                    )
                    : null;
            $seoCatalog = new BlogSeoCatalogProjectionService(
                new PdoBlogSeoCatalogSnapshotRepository(
                    $pdo,
                    $blogScope,
                    privateDraftPublicationReady:
                        $privateDraftPublicationReady,
                    layoutEditorReady: $layoutEditorReady
                )
            );

            $analyticsReport = $this->migrationFeatureGate->isReady(
                $pdo,
                $registry,
                $scopes,
                BlogMigrationRequirements::analyticsAdministration()
            )
                ? new PdoBlogAnalyticsRepository($pdo, $blogScope)
                : null;
            $runtimeClass = $analyticsReport === null
                ? BlogAdminHttpRuntime::class
                : BlogAnalyticsAdminHttpRuntime::class;

            return new $runtimeClass(
                $projectRoot,
                $languages,
                $blogConfig,
                $webAdminConfig,
                $service,
                $authentication,
                $authorization,
                $pdo,
                $mutationActorGate,
                $structuredEditor,
                $editorMediaCatalog,
                new PdoBlogEditorImageResolver(
                    $pdo,
                    $webAdminScope,
                    $canonicalWebAdminConfig->basePath()
                ),
                new BlogSeoAnalysisService(
                    new BlogSeoAnalyzer(),
                    new PdoBlogSeoCandidateRepository(
                        $pdo,
                        $blogScope,
                        $blogConfig->publicPaths()
                    ),
                    new BlogSeoStaticPageInventory($projectRoot)
                ),
                WebAdminNavigationCatalogFactory::fromRegistry($registry, $context),
                $editorCategoryCatalog,
                $analyticsReport,
                $layoutEditorReady,
                $editorPreferences,
                $privateDraftPublicationReady,
                $profileRepository,
                $tagService,
                $seoCatalog,
                new BlogArticleThumbnails($pdo, $blogScope, $mediaRepository),
                quickEdit: $workflowRepository !== null && $robotsPreferencesReady
                    ? new BlogQuickEditService(
                        $batch, $service, $structuredEditor, $workflowRepository, $categoryService, $tagRepository
                    ) : null,
                previewFeed: !$categoryAdministrationReady ? null : static function () use (
                    $pdo, $blogScope, $webAdminScope, $tagsPublicReady, $blogConfig, $service
                ): BlogPublicFeed {
                    $catalog = new PdoBlogPublicCatalogRepository($pdo, $blogScope, $tagsPublicReady);
                    return new BlogPublicFeed(
                        $blogConfig,
                        $service,
                        catalogRepository: $catalog,
                        discoveryRepository: $catalog,
                        mediaRepository: new PdoBlogPublicCardMediaRepository(
                            $pdo,
                            $blogScope,
                            $webAdminScope
                        )
                    );
                }
            );
        } catch (BlogAdminHttpRuntimeException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new BlogAdminHttpRuntimeException();
        }
    }

    private function assertTraceSafety(): void
    {
        try {
            ExceptionTraceGuard::assertEnabled();
        } catch (Throwable) {
            throw new BlogAdminHttpRuntimeException(
                'blog.exception_trace_guard_failed'
            );
        }
    }

    private function registry(string $projectRoot): ModuleRegistry
    {
        try {
            return ModuleRegistry::forProject(
                $projectRoot,
                $this->coreRoot ?? dirname(__DIR__, 4)
            );
        } catch (Throwable) {
            throw new BlogAdminHttpRuntimeException(
                'blog.registry_invalid'
            );
        }
    }

    /** @param list<string> $languages */
    private function loadBlogConfig(
        string $projectRoot,
        array $languages,
        array $environment
    ): BlogConfig {
        try {
            return $this->blogConfigLoader->load(
                $projectRoot,
                $languages,
                $environment
            );
        } catch (Throwable) {
            throw new BlogAdminHttpRuntimeException(
                'blog.config_invalid'
            );
        }
    }

    private function loadWebAdminConfig(
        string $projectRoot,
        array $environment
    ): WebAdminConfig {
        try {
            return $this->webAdminConfigLoader->load(
                $projectRoot,
                $environment
            );
        } catch (Throwable) {
            throw new BlogAdminHttpRuntimeException(
                'blog.webadmin_config_invalid'
            );
        }
    }

    private function configuredScopes(
        ModuleRegistry $registry,
        string $projectRoot
    ): MigrationScopeCollection {
        try {
            return $this->scopeFactory->create($registry, $projectRoot);
        } catch (Throwable) {
            throw new BlogAdminHttpRuntimeException(
                'blog.scope_unavailable'
            );
        }
    }

    /** @param array<string, mixed> $environment */
    private function securityKey(
        #[\SensitiveParameter] array $environment
    ): SecurityKey
    {
        $encoded = $environment[self::SECURITY_KEY_ENV] ?? null;
        if (!is_string($encoded) || $encoded === '') {
            throw new BlogAdminHttpRuntimeException(
                'blog.security_key_missing'
            );
        }
        try {
            return SecurityKey::fromBase64Url($encoded);
        } catch (InvalidSecurityKey) {
            throw new BlogAdminHttpRuntimeException(
                'blog.security_key_invalid'
            );
        }
    }

    /**
     * @param array<string, mixed> $environment
     */
    private function connectionFactory(
        #[\SensitiveParameter] array $environment,
        string $connection
    ): PdoConnectionFactoryInterface {
        try {
            $factory = ($this->connectionFactoryResolver)(
                $environment,
                $connection
            );
        } catch (Throwable) {
            throw new BlogAdminHttpRuntimeException(
                'blog.connection_unavailable'
            );
        }
        if (!$factory instanceof PdoConnectionFactoryInterface) {
            throw new BlogAdminHttpRuntimeException(
                'blog.connection_factory_invalid'
            );
        }

        return $factory;
    }

    private function sameWebAdminConfig(
        WebAdminConfig $first,
        WebAdminConfig $second
    ): bool {
        // The private route provider may resolve a different effective base
        // path after collision checks. Persistence and session invariants
        // must still match the canonical project configuration.
        return $first->tablePrefix() === $second->tablePrefix()
            && $first->databaseConnection()
                === $second->databaseConnection()
            && $first->cookieName() === $second->cookieName()
            && $first->preAuthenticationCookieName()
                === $second->preAuthenticationCookieName()
            && $first->actionCookieName() === $second->actionCookieName()
            && $first->idleTtlSeconds() === $second->idleTtlSeconds()
            && $first->absoluteTtlSeconds()
                === $second->absoluteTtlSeconds();
    }
}
