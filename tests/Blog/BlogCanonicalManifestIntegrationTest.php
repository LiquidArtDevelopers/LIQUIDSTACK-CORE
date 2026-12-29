<?php

declare(strict_types=1);

use App\Core\Modules\Blog\BlogMigrationProvider;
use App\Core\Modules\Blog\BlogMediaUsageModuleProvider;
use App\Core\Modules\Blog\BlogAnalyticsRouteProvider;
use App\Core\Modules\Blog\BlogCategoryWebAdminNavigationProvider;
use App\Core\Modules\Blog\BlogEditorPreferencesWebAdminNavigationProvider;
use App\Core\Modules\Blog\BlogCategoryRouteProvider;
use App\Core\Modules\Blog\BlogPublicRouteProvider;
use App\Core\Modules\Blog\BlogRouteProvider;
use App\Core\Modules\Blog\BlogTagRouteProvider;
use App\Core\Modules\Blog\BlogWebAdminNavigationProvider;
use App\Core\Modules\Migrations\MigrationCatalog;
use App\Core\Modules\Migrations\MigrationScopeCollection;
use App\Core\Modules\Migrations\MigrationProviderInterface;
use App\Core\Modules\ModuleProviderInterface;
use App\Core\Modules\ModulePublicRouteProviderInterface;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRouteProviderInterface;
use App\Core\Modules\ModuleWebAdminNavigationProviderInterface;
use App\Core\Modules\WebAdmin\WebAdminMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminMediaNavigationProvider;
use App\Core\Modules\WebAdmin\WebAdminMediaRouteProvider;
use App\Core\Modules\WebAdmin\WebAdminRouteProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarRouteProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarPublicRouteProvider;
use App\Core\Modules\WebAdmin\WebAdminFormsRouteProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarNavigationProvider;
use App\Core\Modules\WebAdmin\WebAdminFormsNavigationProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminFormsMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarEndMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarDayMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminDelegatedAdminMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarMediaUsageModuleProvider;
use App\Core\WebAdmin\Media\Usage\MediaUsageModuleProviderInterface;
use App\Core\WebAdmin\Media\Usage\MediaUsageProviderRegistryFactory;
use App\Core\WebAdmin\Media\Usage\MediaUsageStatus;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class BlogCanonicalManifestIntegrationTest extends TestCase
{
    private string $projectRoot;
    private string $coreRoot;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->projectRoot = sys_get_temp_dir()
            . '/liquidstack-blog-canonical-manifest-'
            . bin2hex(random_bytes(8));
        $this->filesystem->mkdir($this->projectRoot);
        $this->coreRoot = dirname(__DIR__, 2);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->projectRoot);
    }

    public function testCanonicalBlogRequirementSelectsExactTypedProviders(): void
    {
        $this->writeComposer(['liquidstack/blog' => '*']);
        $registry = $this->registry();

        self::assertSame(['blog'], $registry->selection()->requestedIds());
        self::assertSame(
            ['webadmin', 'blog'],
            $registry->selection()->enabledIds()
        );
        self::assertSame(
            ['webadmin', 'blog'],
            array_map(
                static fn ($definition): string => $definition->id(),
                $registry->selection()->enabledDefinitions()
            )
        );
        self::assertSame(
            [
                ['id' => 'webadmin', 'package' => 'liquidstack/webadmin',
                    'requires' => []],
                ['id' => 'blog', 'package' => 'liquidstack/blog',
                    'requires' => ['webadmin']],
            ],
            array_map(
                static fn ($definition): array => [
                    'id' => $definition->id(),
                    'package' => $definition->packageName(),
                    'requires' => $definition->dependencies(),
                ],
                $registry->selection()->enabledDefinitions()
            )
        );

        $privateRoutes = [
            [
                'module' => 'webadmin',
                'class' => WebAdminRouteProvider::class,
            ],
            [
                'module' => 'webadmin',
                'class' => WebAdminMediaRouteProvider::class,
            ],
            ['module' => 'webadmin', 'class' => WebAdminCalendarRouteProvider::class],
            ['module' => 'webadmin', 'class' => WebAdminFormsRouteProvider::class],
            [
                'module' => 'blog',
                'class' => BlogRouteProvider::class,
            ],
            [
                'module' => 'blog',
                'class' => BlogCategoryRouteProvider::class,
            ],
            [
                'module' => 'blog',
                'class' => BlogTagRouteProvider::class,
            ],
            [
                'module' => 'blog',
                'class' => BlogAnalyticsRouteProvider::class,
            ],
        ];
        $publicRoutes = [
            ['module' => 'webadmin', 'class' => WebAdminCalendarPublicRouteProvider::class],
            [
            'module' => 'blog',
            'class' => BlogPublicRouteProvider::class,
        ]];
        $navigation = [
            [
                'module' => 'webadmin',
                'class' => WebAdminMediaNavigationProvider::class,
            ],
            ['module' => 'webadmin', 'class' => WebAdminCalendarNavigationProvider::class],
            ['module' => 'webadmin', 'class' => WebAdminFormsNavigationProvider::class],
            [
                'module' => 'blog',
                'class' => BlogWebAdminNavigationProvider::class,
            ],
            [
                'module' => 'blog',
                'class' => BlogCategoryWebAdminNavigationProvider::class,
            ],
            [
                'module' => 'blog',
                'class' =>
                    BlogEditorPreferencesWebAdminNavigationProvider::class,
            ],
        ];
        $migrations = [
            [
                'module' => 'webadmin',
                'class' => WebAdminMigrationProvider::class,
            ],
            ['module' => 'webadmin', 'class' => WebAdminCalendarMigrationProvider::class],
            ['module' => 'webadmin', 'class' => WebAdminFormsMigrationProvider::class],
            ['module' => 'webadmin', 'class' => WebAdminCalendarEndMigrationProvider::class],
            ['module' => 'webadmin', 'class' => WebAdminCalendarDayMigrationProvider::class],
            ['module' => 'webadmin', 'class' => WebAdminDelegatedAdminMigrationProvider::class],
            [
                'module' => 'blog',
                'class' => BlogMigrationProvider::class,
            ],
        ];
        $services = [
            ['module' => 'webadmin', 'class' => WebAdminCalendarMediaUsageModuleProvider::class],
            [
            'module' => 'blog',
            'class' => BlogMediaUsageModuleProvider::class,
        ]];

        self::assertSame($privateRoutes, $registry->routeProviders());
        self::assertSame($publicRoutes, $registry->publicRouteProviders());
        self::assertSame(
            // Calendar/Forms are intrinsic Admin features. Preserve manifest
            // order while checking the public/private typed partition too.
            array_merge(array_slice($privateRoutes, 0, 3), [$publicRoutes[0]], array_slice($privateRoutes, 3), [$publicRoutes[1]]),
            $registry->providers('routes')
        );
        self::assertSame(
            $navigation,
            $registry->webAdminNavigationProviders()
        );
        self::assertSame(
            $migrations,
            $registry->providers('migrations')
        );
        self::assertSame($services, $registry->providers('services'));
        foreach ([
            'middleware',
            'capabilities',
            'sitemap',
        ] as $type) {
            self::assertSame([], $registry->providers($type), $type);
        }

        foreach ($privateRoutes as $provider) {
            $this->assertProvider(
                $provider['class'],
                $provider['module'],
                ModuleRouteProviderInterface::class
            );
        }
        foreach ($publicRoutes as $provider) {
            $this->assertProvider(
                $provider['class'],
                $provider['module'],
                ModulePublicRouteProviderInterface::class
            );
        }
        foreach ($navigation as $provider) {
            $instance = $this->assertProvider(
                $provider['class'],
                $provider['module'],
                ModuleWebAdminNavigationProviderInterface::class
            );
            self::assertInstanceOf(
                ModuleWebAdminNavigationProviderInterface::class,
                $instance
            );
            self::assertSame(
                $provider['module'],
                $instance->webAdminNavigationItem()->module()
            );
        }
        foreach ($migrations as $provider) {
            $this->assertProvider(
                $provider['class'],
                $provider['module'],
                MigrationProviderInterface::class
            );
        }
        foreach ($services as $provider) {
            $this->assertProvider(
                $provider['class'],
                $provider['module'],
                MediaUsageModuleProviderInterface::class
            );
        }

        $catalog = MigrationCatalog::fromRegistry($registry);
        self::assertSame(
            ['webadmin', 'blog'],
            $catalog->activeModuleIds()
        );
        self::assertSame([
            [
                'module' => 'webadmin',
                'provider' => WebAdminMigrationProvider::class,
                'migration' => '0001_webadmin_identity_and_access',
            ],
            [
                'module' => 'webadmin',
                'provider' => WebAdminMigrationProvider::class,
                'migration' => '0002_webadmin_media_library',
            ],
            [
                'module' => 'webadmin',
                'provider' => WebAdminMigrationProvider::class,
                'migration' => '0003_webadmin_media_avif_source',
            ],
            [
                'module' => 'webadmin',
                'provider' => WebAdminMigrationProvider::class,
                'migration' => '0004_webadmin_profile_preferences',
            ],
            [
                'module' => 'webadmin',
                'provider' => WebAdminMigrationProvider::class,
                'migration' => '0005_webadmin_media_quarantine',
            ],
            ['module' => 'webadmin', 'provider' => WebAdminCalendarMigrationProvider::class, 'migration' => '0006_webadmin_calendar'],
            ['module' => 'webadmin', 'provider' => WebAdminFormsMigrationProvider::class, 'migration' => '0007_webadmin_forms'],
            ['module' => 'webadmin', 'provider' => WebAdminCalendarEndMigrationProvider::class, 'migration' => '0008_webadmin_calendar_end'],
            ['module' => 'webadmin', 'provider' => WebAdminCalendarDayMigrationProvider::class, 'migration' => '0009_webadmin_calendar_days'],
            ['module' => 'webadmin', 'provider' => WebAdminDelegatedAdminMigrationProvider::class, 'migration' => '0010_webadmin_delegated_admin'],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0001_blog_posts',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0002_blog_capabilities',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0003_blog_categories',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0004_blog_category_capabilities',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0005_blog_structured_content',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0006_blog_sitemap_publication_state',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0007_blog_post_tombstones',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0008_blog_article_delete_capability',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0009_blog_analytics',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0010_blog_analytics_view_capability',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0011_blog_layout_editor_v2',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0012_blog_editor_preferences',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0013_blog_settings_manage_capability',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0014_blog_private_draft_publication',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0015_blog_robots_preferences',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0016_blog_url_history',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0017_blog_dummy_category',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0018_blog_dummy_category_normalization',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0019_blog_copy_operation_idempotency',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0020_blog_tags',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0021_blog_localization_tags',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0022_blog_tag_assignment_heads',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0023_blog_tag_assignment_workspaces',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0024_blog_tag_assignment_workspace_items',
            ],
            [
                'module' => 'blog',
                'provider' => BlogMigrationProvider::class,
                'migration' => '0025_blog_tag_capabilities',
            ],
        ], array_map(
            static fn (array $entry): array => [
                'module' => $entry['module'],
                'provider' => $entry['provider'],
                'migration' => $entry['migration']->id(),
            ],
            $catalog->entries()
        ));
    }

    public function testCoreOnlyProjectRegistersNoOptionalModuleProviders(): void
    {
        $this->writeComposer(['liquidstack/core' => '^1.9']);
        $registry = $this->registry();

        self::assertSame([], $registry->selection()->requestedIds());
        self::assertSame([], $registry->selection()->enabledIds());
        self::assertSame([], $registry->selection()->enabledDefinitions());
        self::assertSame([], $registry->routeProviders());
        self::assertSame([], $registry->publicRouteProviders());
        self::assertSame([], $registry->webAdminNavigationProviders());
        foreach ([
            'routes',
            'middleware',
            'services',
            'navigation',
            'capabilities',
            'migrations',
            'sitemap',
        ] as $type) {
            self::assertSame([], $registry->providers($type), $type);
        }

        $catalog = MigrationCatalog::fromRegistry($registry);
        self::assertSame([], $catalog->activeModuleIds());
        self::assertSame([], $catalog->entries());
    }

    public function testMediaUsageProviderFailsClosedWhileBlogSchemaIsPending(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_sqlite es necesario.');
        }
        $this->writeComposer(['liquidstack/blog' => '*']);
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $registry = (new MediaUsageProviderRegistryFactory())->create(
            $pdo,
            $this->registry(),
            MigrationScopeCollection::fromTablePrefixes([
                'webadmin' => 'ls_webadmin_',
                'blog' => 'ls_blog_',
            ])
        );
        $publicId = '10000000-0000-4000-8000-000000000001';

        self::assertSame(
            MediaUsageStatus::Unknown,
            $registry->statuses([$publicId])[$publicId]
        );
    }

    /**
     * @param class-string<ModuleProviderInterface> $provider
     * @param class-string<ModuleProviderInterface> $contract
     */
    private function assertProvider(
        string $provider,
        string $module,
        string $contract
    ): ModuleProviderInterface {
        self::assertTrue(class_exists($provider), $provider);
        self::assertTrue(is_subclass_of($provider, $contract), $provider);
        self::assertSame($module, $provider::moduleId(), $provider);
        $reflection = new ReflectionClass($provider);
        self::assertTrue($reflection->isInstantiable(), $provider);
        self::assertLessThanOrEqual(
            0,
            $reflection->getConstructor()?->getNumberOfRequiredParameters()
                ?? 0,
            $provider
        );
        $instance = $reflection->newInstance();
        self::assertInstanceOf($contract, $instance);
        self::assertInstanceOf(ModuleProviderInterface::class, $instance);

        return $instance;
    }

    private function registry(): ModuleRegistry
    {
        return ModuleRegistry::forProject(
            $this->projectRoot,
            $this->coreRoot
        );
    }

    /** @param array<string, string> $requirements */
    private function writeComposer(array $requirements): void
    {
        $this->filesystem->dumpFile(
            $this->projectRoot . '/composer.json',
            json_encode(
                ['require' => $requirements],
                JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
            ) . PHP_EOL
        );
    }
}
