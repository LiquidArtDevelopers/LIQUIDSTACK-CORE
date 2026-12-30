<?php

declare(strict_types=1);

use App\Core\Blog\Configuration\BlogPublicOrigin;
use App\Core\Blog\Diagnostics\BlogDiagnosticService;
use App\Core\Composer\MigrationCommandRuntime;
use App\Core\Composer\MigrationCommandRuntimeFactoryInterface;
use App\Core\Modules\Diagnostics\ModuleDoctor;
use App\Core\Modules\Migrations\ConfiguredMigrationScopeFactory;
use App\Core\Modules\Migrations\MigrationCatalog;
use App\Core\Modules\Migrations\MigrationApplyOptions;
use App\Core\Modules\Migrations\MigrationDatabasePlanner;
use App\Core\Modules\Migrations\MigrationRunner;
use App\Core\Modules\ModuleRegistry;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class BlogOperationalDoctorRuntimeFactoryFixture implements
    MigrationCommandRuntimeFactoryInterface
{
    public function __construct(
        private readonly MigrationCommandRuntime $runtime
    ) {
    }

    public function create(
        string $projectRoot,
        string $coreRoot
    ): MigrationCommandRuntime {
        return $this->runtime;
    }
}

final class BlogOperationalDoctorTest extends TestCase
{
    private string $projectRoot;
    private string $coreRoot;
    private Filesystem $filesystem;
    private PDO $pdo;
    private MigrationCatalog $catalog;
    private App\Core\Modules\Migrations\MigrationScopeCollection $scopes;
    private string $previousExceptionTraceSetting;

    protected function setUp(): void
    {
        $this->previousExceptionTraceSetting = (string) ini_get(
            'zend.exception_ignore_args'
        );
        ini_set('zend.exception_ignore_args', '1');
        $this->filesystem = new Filesystem();
        $this->projectRoot = sys_get_temp_dir()
            . '/liquidstack-blog-operational-doctor-'
            . bin2hex(random_bytes(8));
        $this->coreRoot = dirname(__DIR__, 2);
        $this->filesystem->mkdir([
            $this->projectRoot . '/App/config',
            $this->projectRoot . '/src/scss',
        ]);
        $this->filesystem->mirror(
            $this->coreRoot . '/modules/webadmin/published/assets',
            $this->projectRoot . '/public/assets/modules/webadmin'
        );
        $this->filesystem->mirror(
            $this->coreRoot . '/modules/blog/published/assets',
            $this->projectRoot . '/public/assets/modules/blog'
        );
        $this->filesystem->mirror(
            $this->coreRoot . '/modules/blog/resources/project',
            $this->projectRoot
        );
        $this->filesystem->dumpFile(
            $this->projectRoot . '/composer.json',
            json_encode([
                'require' => [
                    'liquidstack/core' => '*',
                    'liquidstack/blog' => '*',
                ],
            ], JSON_THROW_ON_ERROR) . PHP_EOL
        );
        $this->filesystem->dumpFile(
            $this->projectRoot . '/App/config/config.php',
            "<?php\n"
        );
        $this->filesystem->dumpFile(
            $this->projectRoot . '/App/config/langs.php',
            "<?php\nreturn ['es', 'en'];\n"
        );
        $this->filesystem->dumpFile(
            $this->projectRoot . '/src/scss/_config.scss',
            '$color00: #fff;' . PHP_EOL
        );
        $this->filesystem->dumpFile(
            $this->projectRoot . '/.env',
            implode("\n", [
                'BBDD_SERVER=localhost',
                'BBDD_USER=fixture',
                'BBDD_PASS=blog-doctor-secret-must-not-leak',
                'BBDD_NAME=fixture',
                WebAdminConfig::SECURITY_KEY_ENV . '=' . $this->securityKey(),
                BlogPublicOrigin::ENV . '=https://canonical.example.test',
                'LIQUIDSTACK_WEBADMIN_SYSTEM_SUPERADMIN_EMAIL=superadmin@example.invalid',
                'LIQUIDSTACK_WEBADMIN_SITE_ADMIN_EMAIL=admin@example.invalid',
                '',
            ])
        );

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $registry = ModuleRegistry::forProject(
            $this->projectRoot,
            $this->coreRoot
        );
        $this->catalog = MigrationCatalog::fromRegistry($registry);
        $this->scopes = (new ConfiguredMigrationScopeFactory())->create(
            $registry,
            $this->projectRoot
        );
        $preview = (new MigrationDatabasePlanner())->plan(
            $this->pdo,
            $this->catalog,
            $this->scopes
        );
        (new MigrationRunner())->apply(
            $this->pdo,
            $this->catalog,
            $this->scopes,
            new MigrationApplyOptions(
                expectedPlanHash: $preview->hash(),
                allowDestructive: true,
                backupConfirmed: true
            )
        );
    }

    protected function tearDown(): void
    {
        ini_set(
            'zend.exception_ignore_args',
            $this->previousExceptionTraceSetting
        );
        $this->filesystem->remove($this->projectRoot);
    }

    public function testDoctorReportsBlogReadyWithoutWritingOrLeaking(): void
    {
        $before = $this->databaseSnapshot();
        $report = (new ModuleDoctor(
            migrationRuntimeFactory:
                new BlogOperationalDoctorRuntimeFactoryFixture(
                    new MigrationCommandRuntime(
                        $this->pdo,
                        $this->catalog,
                        $this->scopes
                    )
                )
        ))->inspect($this->projectRoot, $this->coreRoot);
        $payload = $report->toArray();
        $blog = $payload['module_diagnostics']['blog'];

        self::assertTrue($report->isHealthy());
        self::assertTrue($blog['configuration']['ready']);
        self::assertTrue($blog['routing']['ready']);
        self::assertTrue(
            $blog['environment']['public_origin']['ready']
        );
        self::assertSame('ready', $blog['dependency']['status']);
        self::assertSame('applied', $blog['database']['status']);
        self::assertSame('ready', $blog['tags']['status']);
        self::assertTrue($blog['tags']['ready']);
        self::assertSame('standalone', $blog['public_shell']['mode']);
        self::assertTrue($blog['public_shell']['ready']);
        self::assertFalse($blog['public_shell']['complete']);
        self::assertSame([
            'public/assets/modules/blog/blog-admin-list.js',
            'public/assets/modules/blog/blog-admin.css',
            'public/assets/modules/blog/blog-analytics.js',
            'public/assets/modules/blog/blog-editor.js',
            'public/assets/modules/blog/blog-public.css',
            'public/assets/modules/blog/blog-public.js',
            'public/assets/modules/blog/blog-redaction.js',
            'public/assets/modules/blog/flags/LICENSE.flag-icons.txt',
            'public/assets/modules/blog/flags/es-pv.svg',
            'public/assets/modules/blog/flags/es.svg',
            'public/assets/modules/blog/flags/gb.svg',
            'public/assets/modules/blog/icons/position-center.svg',
            'public/assets/modules/blog/icons/position-left.svg',
            'public/assets/modules/blog/icons/position-right.svg',
            'public/assets/modules/blog/redaction/bundle.js',
            'public/assets/modules/blog/redaction/editor.css',
            'public/assets/modules/blog/redaction/index.html',
            'public/assets/modules/blog/redaction/picker.css',
            'src/js/modules/blog/blogCollectionLoader.js',
        ], $blog['assets']['required']);
        self::assertTrue($blog['readiness']['blog_ready']);
        self::assertSame([], $blog['readiness']['blockers']);
        self::assertSame($before, $this->databaseSnapshot());
        $originChecks = array_values(array_filter(
            $payload['checks'],
            static fn (array $check): bool =>
                ($check['id'] ?? null)
                    === 'blog.environment.public_origin'
        ));
        self::assertCount(1, $originChecks);
        self::assertSame('warning', $originChecks[0]['status'] ?? null);
        $shellChecks = array_values(array_filter(
            $payload['checks'],
            static fn (array $check): bool =>
                ($check['id'] ?? null) === 'blog.public_shell'
        ));
        self::assertCount(1, $shellChecks);
        self::assertSame('warning', $shellChecks[0]['status'] ?? null);

        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(
            'blog-doctor-secret-must-not-leak',
            $encoded
        );
        self::assertStringNotContainsString(
            'https://canonical.example.test',
            $encoded
        );
        self::assertStringNotContainsString('ls_blog_', $encoded);
    }

    public function testCapabilityDriftBlocksBlogReadiness(): void
    {
        $this->pdo->exec(
            "DELETE FROM ls_webadmin_capabilities "
            . "WHERE code = 'blog.articles.publish'"
        );
        $report = (new ModuleDoctor(
            migrationRuntimeFactory:
                new BlogOperationalDoctorRuntimeFactoryFixture(
                    new MigrationCommandRuntime(
                        $this->pdo,
                        $this->catalog,
                        $this->scopes
                    )
                )
        ))->inspect($this->projectRoot, $this->coreRoot);
        $blog = $report->toArray()['module_diagnostics']['blog'];

        self::assertFalse($report->isHealthy());
        self::assertFalse($blog['readiness']['blog_ready']);
        self::assertSame('blocked', $blog['database']['status']);
        self::assertContains(
            'database.migrations_not_ready',
            $blog['readiness']['blockers']
        );
    }

    public function testConfiguredIncompletePublicShellIsOperationalError(): void
    {
        $this->filesystem->mkdir([
            $this->projectRoot . '/App/config/modules',
            $this->projectRoot . '/App/views',
        ]);
        $this->filesystem->dumpFile(
            $this->projectRoot . '/App/views/blog-article.php',
            "<?php declare(strict_types=1);\n"
        );
        $this->filesystem->dumpFile(
            $this->projectRoot . '/App/config/modules/blog.php',
            "<?php\nreturn ['public_article_view' => "
                . "'App/views/blog-article.php'];\n"
        );
        $this->filesystem->remove(
            $this->projectRoot . '/src/js/blogArticle.js'
        );
        $environment = file_get_contents($this->projectRoot . '/.env');
        self::assertIsString($environment);
        $this->filesystem->dumpFile(
            $this->projectRoot . '/.env',
            $environment . "RAIZ=http://localhost:1309\nDEV_MODE=1\n"
        );

        $report = (new ModuleDoctor(
            migrationRuntimeFactory:
                new BlogOperationalDoctorRuntimeFactoryFixture(
                    new MigrationCommandRuntime(
                        $this->pdo,
                        $this->catalog,
                        $this->scopes
                    )
                )
        ))->inspect($this->projectRoot, $this->coreRoot);
        $payload = $report->toArray();
        $blog = $payload['module_diagnostics']['blog'];

        self::assertFalse($report->isHealthy());
        self::assertSame('project', $blog['public_shell']['mode']);
        self::assertFalse($blog['public_shell']['ready']);
        self::assertContains(
            'public_shell.project_not_ready',
            $blog['readiness']['blockers']
        );
        $checks = array_values(array_filter(
            $payload['checks'],
            static fn (array $check): bool =>
                ($check['id'] ?? null) === 'blog.public_shell'
        ));
        self::assertCount(1, $checks);
        self::assertSame('error', $checks[0]['status'] ?? null);
    }

    public function testInvalidPublicShellSecurityConfigIsOperationalError(): void
    {
        $this->filesystem->mkdir(
            $this->projectRoot . '/App/config/modules'
        );
        $this->filesystem->dumpFile(
            $this->projectRoot . '/App/config/modules/blog-public.php',
            "<?php\nreturn ['security_sources' => "
                . "['script' => ['https://private.example.test/path']]];\n"
        );

        $report = (new ModuleDoctor(
            migrationRuntimeFactory:
                new BlogOperationalDoctorRuntimeFactoryFixture(
                    new MigrationCommandRuntime(
                        $this->pdo,
                        $this->catalog,
                        $this->scopes
                    )
                )
        ))->inspect($this->projectRoot, $this->coreRoot);
        $payload = $report->toArray();
        $blog = $payload['module_diagnostics']['blog'];

        self::assertFalse($report->isHealthy());
        self::assertSame('standalone', $blog['public_shell']['mode']);
        self::assertFalse($blog['public_shell']['ready']);
        self::assertSame(
            'invalid',
            $blog['public_shell']['security_config']['status']
        );
        self::assertContains(
            'public_shell.security_not_ready',
            $blog['readiness']['blockers']
        );
        $checks = array_values(array_filter(
            $payload['checks'],
            static fn (array $check): bool =>
                ($check['id'] ?? null) === 'blog.public_shell'
        ));
        self::assertCount(1, $checks);
        self::assertSame('error', $checks[0]['status'] ?? null);
        self::assertStringNotContainsString(
            'private.example.test',
            json_encode($payload, JSON_THROW_ON_ERROR)
        );
    }

    public function testTagCapabilityDriftHasDedicatedDoctorBlocker(): void
    {
        $this->pdo->exec(
            'DELETE FROM ls_webadmin_role_capabilities WHERE role_id = '
                . '(SELECT id FROM ls_webadmin_roles WHERE code = '
                . "'site_admin') AND capability_id = (SELECT id FROM "
                . "ls_webadmin_capabilities WHERE code = 'blog.tags.edit')"
        );
        $report = (new ModuleDoctor(
            migrationRuntimeFactory:
                new BlogOperationalDoctorRuntimeFactoryFixture(
                    new MigrationCommandRuntime(
                        $this->pdo,
                        $this->catalog,
                        $this->scopes
                    )
                )
        ))->inspect($this->projectRoot, $this->coreRoot);
        $blog = $report->toArray()['module_diagnostics']['blog'];

        self::assertFalse($report->isHealthy());
        self::assertSame(
            'administration_not_ready',
            $blog['tags']['status']
        );
        self::assertContains(
            'tags.administration_not_ready',
            $blog['readiness']['blockers']
        );
    }

    public function testMissingDomExtensionBlocksOnlySelectedBlog(): void
    {
        $report = (new ModuleDoctor(
            migrationRuntimeFactory:
                new BlogOperationalDoctorRuntimeFactoryFixture(
                    new MigrationCommandRuntime(
                        $this->pdo,
                        $this->catalog,
                        $this->scopes
                    )
                ),
            blogDiagnostics: new BlogDiagnosticService(
                domExtensionAvailable: false
            )
        ))->inspect($this->projectRoot, $this->coreRoot);
        $payload = $report->toArray();
        $blog = $payload['module_diagnostics']['blog'];

        self::assertFalse($report->isHealthy());
        self::assertFalse($blog['readiness']['blog_ready']);
        self::assertSame(
            ['runtime.dom_extension_missing'],
            $blog['readiness']['blockers']
        );
        self::assertSame('missing', $blog['runtime']['dom_extension']['status']);

        $checks = array_values(array_filter(
            $payload['checks'],
            static fn (array $check): bool =>
                ($check['id'] ?? null) === 'blog.runtime.dom_extension'
        ));
        self::assertCount(1, $checks);
        self::assertSame('error', $checks[0]['status'] ?? null);
    }

    public function testMissingBlogAssetsBlockReadinessWithoutAWrite(): void
    {
        $this->filesystem->remove(
            $this->projectRoot
                . '/public/assets/modules/blog/blog-public.js'
        );
        $before = $this->databaseSnapshot();

        $report = (new ModuleDoctor(
            migrationRuntimeFactory:
                new BlogOperationalDoctorRuntimeFactoryFixture(
                    new MigrationCommandRuntime(
                        $this->pdo,
                        $this->catalog,
                        $this->scopes
                    )
                )
        ))->inspect($this->projectRoot, $this->coreRoot);
        $payload = $report->toArray();
        $blog = $payload['module_diagnostics']['blog'];

        self::assertFalse($report->isHealthy());
        self::assertFalse($blog['readiness']['blog_ready']);
        self::assertContains(
            'assets.missing_or_invalid',
            $blog['readiness']['blockers']
        );
        self::assertSame(
            ['public/assets/modules/blog/blog-public.js'],
            $blog['assets']['missing']
        );
        self::assertSame($before, $this->databaseSnapshot());
    }

    public function testOptionalBlogResourcesCanBeAbsentWithoutBlocking(): void
    {
        $this->filesystem->remove([
            $this->projectRoot . '/App/controllers',
            $this->projectRoot . '/App/templates',
            $this->projectRoot . '/App/views/showroom',
            $this->projectRoot . '/src/js/resources',
            $this->projectRoot . '/src/js/showroom',
            $this->projectRoot . '/src/scss/resources',
            $this->projectRoot . '/src/scss/showroom',
        ]);

        $report = (new ModuleDoctor(
            migrationRuntimeFactory:
                new BlogOperationalDoctorRuntimeFactoryFixture(
                    new MigrationCommandRuntime(
                        $this->pdo,
                        $this->catalog,
                        $this->scopes
                    )
                )
        ))->inspect($this->projectRoot, $this->coreRoot);
        $blog = $report->toArray()['module_diagnostics']['blog'];

        self::assertTrue($report->isHealthy());
        self::assertTrue($blog['assets']['ready']);
        self::assertSame([], $blog['assets']['missing']);
        self::assertSame([
            'public/assets/modules/blog/blog-admin-list.js',
            'public/assets/modules/blog/blog-admin.css',
            'public/assets/modules/blog/blog-analytics.js',
            'public/assets/modules/blog/blog-editor.js',
            'public/assets/modules/blog/blog-public.css',
            'public/assets/modules/blog/blog-public.js',
            'public/assets/modules/blog/blog-redaction.js',
            'public/assets/modules/blog/flags/LICENSE.flag-icons.txt',
            'public/assets/modules/blog/flags/es-pv.svg',
            'public/assets/modules/blog/flags/es.svg',
            'public/assets/modules/blog/flags/gb.svg',
            'public/assets/modules/blog/icons/position-center.svg',
            'public/assets/modules/blog/icons/position-left.svg',
            'public/assets/modules/blog/icons/position-right.svg',
            'public/assets/modules/blog/redaction/bundle.js',
            'public/assets/modules/blog/redaction/editor.css',
            'public/assets/modules/blog/redaction/index.html',
            'public/assets/modules/blog/redaction/picker.css',
            'src/js/modules/blog/blogCollectionLoader.js',
        ], $blog['assets']['required']);
        self::assertTrue($blog['readiness']['blog_ready']);
    }

    private function securityKey(): string
    {
        return rtrim(strtr(
            base64_encode(str_repeat('B', 32)),
            '+/',
            '-_'
        ), '=');
    }

    /** @return array<string, mixed> */
    private function databaseSnapshot(): array
    {
        $schema = $this->pdo->query(
            "SELECT type, name, tbl_name, sql FROM sqlite_master "
            . "ORDER BY type, name"
        )->fetchAll(PDO::FETCH_ASSOC);
        $counts = [];
        foreach ($schema as $entry) {
            if (
                ($entry['type'] ?? null) !== 'table'
                || !is_string($entry['name'] ?? null)
                || str_starts_with($entry['name'], 'sqlite_')
            ) {
                continue;
            }
            $table = str_replace('"', '""', $entry['name']);
            $counts[$entry['name']] = (int) $this->pdo->query(
                'SELECT COUNT(*) FROM "' . $table . '"'
            )->fetchColumn();
        }

        return ['schema' => $schema, 'counts' => $counts];
    }
}
