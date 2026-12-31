<?php

declare(strict_types=1);

use App\Core\Blog\Diagnostics\BlogDiagnosticService;
use App\Core\Composer\MigrationCommandRuntime;
use App\Core\Composer\MigrationCommandRuntimeFactoryInterface;
use App\Core\Modules\Diagnostics\ModuleDoctor;
use App\Core\Modules\Migrations\MigrationCatalog;
use App\Core\Modules\Migrations\MigrationApplyOptions;
use App\Core\Modules\Migrations\MigrationRunner;
use App\Core\Modules\Migrations\MigrationScopeCollection;
use App\Core\Modules\ModuleRegistry;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class OperationalDoctorRuntimeFactory implements
    MigrationCommandRuntimeFactoryInterface
{
    public function __construct(
        private readonly ?MigrationCommandRuntime $runtime,
        private readonly bool $fail = false
    ) {
    }

    public function create(
        string $projectRoot,
        string $coreRoot
    ): MigrationCommandRuntime {
        if ($this->fail || $this->runtime === null) {
            throw new RuntimeException(
                'sensitive-dsn-and-password-must-not-leak'
            );
        }

        return $this->runtime;
    }
}

final class WebAdminOperationalDoctorTest extends TestCase
{
    private string $projectRoot;
    private string $coreRoot;
    private Filesystem $filesystem;
    private PDO $pdo;
    private MigrationCatalog $catalog;
    private MigrationScopeCollection $scopes;
    private string $previousExceptionTraceSetting;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_sqlite es necesario para estas pruebas.');
        }

        $this->previousExceptionTraceSetting = (string) ini_get(
            'zend.exception_ignore_args'
        );
        ini_set('zend.exception_ignore_args', '1');
        $this->filesystem = new Filesystem();
        $this->projectRoot = sys_get_temp_dir()
            . '/liquidstack-operational-doctor-'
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
        $this->filesystem->dumpFile(
            $this->projectRoot . '/composer.json',
            json_encode([
                'require' => [
                    'liquidstack/core' => '^1.9',
                    'liquidstack/webadmin' => '*',
                ],
            ], JSON_THROW_ON_ERROR)
        );
        $this->filesystem->dumpFile(
            $this->projectRoot . '/App/config/config.php',
            "<?php\n"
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
                'BBDD_PASS=sensitive-db-password-must-not-leak',
                'BBDD_NAME=fixture',
                WebAdminConfig::SECURITY_KEY_ENV . '=' . $this->securityKey(),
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
        $this->scopes = MigrationScopeCollection::fromTablePrefixes([
            'webadmin' => WebAdminConfig::DEFAULT_TABLE_PREFIX,
        ]);
        (new MigrationRunner())->apply(
            $this->pdo,
            $this->catalog,
            $this->scopes,
            new MigrationApplyOptions(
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

    public function testDoctorReportsOperationalRuntimeAndBootstrapReadiness(): void
    {
        $before = $this->databaseSnapshot();
        $runtime = new MigrationCommandRuntime(
            $this->pdo,
            $this->catalog,
            $this->scopes
        );
        $report = (new ModuleDoctor(
            migrationRuntimeFactory: new OperationalDoctorRuntimeFactory(
                $runtime
            )
        ))->inspect($this->projectRoot, $this->coreRoot);
        $payload = $report->toArray();
        $webAdmin = $payload['module_diagnostics']['webadmin'];

        self::assertTrue($report->isHealthy());
        self::assertTrue($webAdmin['readiness']['runtime_ready']);
        self::assertTrue($webAdmin['readiness']['bootstrap_ready']);
        self::assertSame(
            'connected',
            $webAdmin['readiness']['database_connection']
        );
        self::assertSame('applied', $webAdmin['readiness']['migrations']);
        self::assertSame('sqlite', $webAdmin['database']['connection']['driver']);
        self::assertSame([
            'public/assets/modules/webadmin/communications/audience.css',
            'public/assets/modules/webadmin/communications/audience.js',
            'public/assets/modules/webadmin/communications/compose.js',
            'public/assets/modules/webadmin/communications/composer.css',
            'public/assets/modules/webadmin/communications/desk.css',
            'public/assets/modules/webadmin/communications/desk.js',
            'public/assets/modules/webadmin/communications/dialog-motion.js',
            'public/assets/modules/webadmin/communications/dialog-water.js',
            'public/assets/modules/webadmin/communications/editor.js',
            'public/assets/modules/webadmin/communications/hero05-water.js',
            'public/assets/modules/webadmin/communications/library.js',
            'public/assets/modules/webadmin/forms-admin.css',
            'public/assets/modules/webadmin/forms-admin.js',
            'public/assets/modules/webadmin/imagotipo-l17s-white.svg',
            'public/assets/modules/webadmin/lad-filaments.webp',
            'public/assets/modules/webadmin/lad-liquid-metal.webp',
            'public/assets/modules/webadmin/webadmin-access.css',
            'public/assets/modules/webadmin/webadmin-access.js',
            'public/assets/modules/webadmin/webadmin-calendar.css',
            'public/assets/modules/webadmin/webadmin-calendar.js',
            'public/assets/modules/webadmin/webadmin-communications.css',
            'public/assets/modules/webadmin/webadmin-communications.js',
            'public/assets/modules/webadmin/webadmin-dashboard.css',
            'public/assets/modules/webadmin/webadmin-media-picker.css',
            'public/assets/modules/webadmin/webadmin-media-picker.js',
            'public/assets/modules/webadmin/webadmin-rates.css',
            'public/assets/modules/webadmin/webadmin-rates.js',
            'public/assets/modules/webadmin/webadmin-school-documents.css',
            'public/assets/modules/webadmin/webadmin-school-documents.js',
            'public/assets/modules/webadmin/webadmin-social.css',
            'public/assets/modules/webadmin/webadmin-social.js',
            'public/assets/modules/webadmin/webadmin.css',
            'public/assets/modules/webadmin/webadmin.js',
        ], $webAdmin['assets']['required']);
        self::assertContains(
            'webadmin.runtime.password_policy',
            array_column($payload['checks'], 'id')
        );
        self::assertSame($before, $this->databaseSnapshot());

        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(
            'sensitive-db-password-must-not-leak',
            $encoded
        );
        self::assertStringNotContainsString($this->securityKey(), $encoded);
        self::assertStringNotContainsString(
            'superadmin@example.invalid',
            $encoded
        );
    }

    public function testCalendarWithoutBlogDiagnosesSharedScriptsSeparatelyFromThePrivateRuntime(): void
    {
        $doctor = new ModuleDoctor(migrationRuntimeFactory: new OperationalDoctorRuntimeFactory(
            new MigrationCommandRuntime($this->pdo, $this->catalog, $this->scopes)
        ));
        $inspect = fn(): array => $doctor->inspect($this->projectRoot, $this->coreRoot)->toArray();
        $this->filesystem->dumpFile($this->projectRoot.'/App/config/langs.php', "<?php return ['es'];");
        $config = $this->projectRoot.'/App/config/modules/calendar.php';
        $head = $this->projectRoot.'/App/includes/_globalHead.php';
        $event = $this->projectRoot.'/App/views/calendar-event.php';
        $this->filesystem->dumpFile($head, "<script src=\"private-token\"></script>\n<script>secret_function()</script>");
        $this->filesystem->dumpFile($this->projectRoot.'/App/views/calendar-index.php', '<html><head></head></html>');
        $this->filesystem->dumpFile($event, "<?php /* include __DIR__.'/../includes/_globalHead.php'; */ ?>");
        $this->filesystem->dumpFile($config, "<?php return ['public_enabled'=>false];");
        self::assertArrayNotHasKey('calendar_public_head', $inspect()['module_diagnostics']['webadmin']);

        $this->filesystem->dumpFile($config, <<<'PHP'
<?php return [
    'public_enabled' => true,
    'public_paths' => ['es' => ['index' => '/agenda/', 'event' => '/evento/{slug}/']],
];
PHP);
        self::assertArrayNotHasKey('calendar_public_head', $inspect()['module_diagnostics']['webadmin']);
        $this->filesystem->dumpFile($event, <<<'PHP'
<?php throw new RuntimeException('Never execute a view'); ?>
<head><?php include_once (__DIR__ . '/../includes/_globalHead.php'); ?></head>
PHP);
        $report = $inspect();
        self::assertTrue($report['ok']);
        self::assertArrayNotHasKey('blog', $report['module_diagnostics']);
        $admin = $report['module_diagnostics']['webadmin'];
        self::assertTrue($admin['readiness']['runtime_ready']);
        self::assertTrue($admin['readiness']['bootstrap_ready']);
        self::assertFalse($admin['calendar_public_head']['ready']);
        self::assertSame([1, 2], array_column($admin['calendar_public_head']['script_issues'], 'line'));
        $check = array_column($report['checks'], null, 'id')['calendar.public_head'];
        self::assertSame('warning', $check['status']);
        self::assertStringContainsString('línea 1', $check['message']);
        self::assertStringNotContainsString('private-token', json_encode($report, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('secret_function', json_encode($report, JSON_THROW_ON_ERROR));
        $this->filesystem->dumpFile($head, '<script nonce="<?= htmlspecialchars($cspNonce) ?>"></script>');
        $ready = $inspect();
        self::assertTrue($ready['module_diagnostics']['webadmin']['calendar_public_head']['ready']);
        self::assertNotContains('calendar.public_head', array_column($ready['checks'], 'id'));
    }

    public function testConnectionFailureIsGenericAndBlocksBothScopes(): void
    {
        $report = (new ModuleDoctor(
            migrationRuntimeFactory: new OperationalDoctorRuntimeFactory(
                null,
                true
            )
        ))->inspect($this->projectRoot, $this->coreRoot);
        $payload = $report->toArray();
        $webAdmin = $payload['module_diagnostics']['webadmin'];
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);

        self::assertFalse($report->isHealthy());
        self::assertFalse($webAdmin['readiness']['runtime_ready']);
        self::assertFalse($webAdmin['readiness']['bootstrap_ready']);
        self::assertSame(
            'unavailable',
            $webAdmin['readiness']['database_connection']
        );
        self::assertContains(
            'webadmin.database.connection',
            array_column($payload['checks'], 'id')
        );
        self::assertStringNotContainsString(
            'sensitive-dsn-and-password-must-not-leak',
            $encoded
        );
    }

    public function testMissingBlogDomDependencyDoesNotAffectWebAdminOnly(): void
    {
        $runtime = new MigrationCommandRuntime(
            $this->pdo,
            $this->catalog,
            $this->scopes
        );
        $report = (new ModuleDoctor(
            migrationRuntimeFactory: new OperationalDoctorRuntimeFactory(
                $runtime
            ),
            blogDiagnostics: new BlogDiagnosticService(
                domExtensionAvailable: false
            )
        ))->inspect($this->projectRoot, $this->coreRoot);
        $payload = $report->toArray();

        self::assertTrue($report->isHealthy());
        self::assertArrayNotHasKey(
            'blog',
            $payload['module_diagnostics']
        );
        self::assertTrue(
            $payload['module_diagnostics']['webadmin']['readiness'][
                'runtime_ready'
            ]
        );
    }

    public function testMissingRuntimeAssetBlocksWebAdminReadiness(): void
    {
        $this->filesystem->remove(
            $this->projectRoot
                . '/public/assets/modules/webadmin/webadmin.js'
        );
        $before = $this->databaseSnapshot();
        $runtime = new MigrationCommandRuntime(
            $this->pdo,
            $this->catalog,
            $this->scopes
        );

        $report = (new ModuleDoctor(
            migrationRuntimeFactory: new OperationalDoctorRuntimeFactory(
                $runtime
            )
        ))->inspect($this->projectRoot, $this->coreRoot);
        $webAdmin = $report->toArray()['module_diagnostics']['webadmin'];

        self::assertFalse($report->isHealthy());
        self::assertFalse($webAdmin['assets']['ready']);
        self::assertSame(
            ['public/assets/modules/webadmin/webadmin.js'],
            $webAdmin['assets']['missing']
        );
        self::assertFalse($webAdmin['readiness']['runtime_ready']);
        self::assertSame($before, $this->databaseSnapshot());
    }

    private function securityKey(): string
    {
        return rtrim(strtr(
            base64_encode(str_repeat('O', 32)),
            '+/',
            '-_'
        ), '=');
    }

    /** @return array<string, mixed> */
    private function databaseSnapshot(): array
    {
        $schema = $this->pdo->query(
            "SELECT type, name, tbl_name, sql FROM sqlite_master ORDER BY type, name"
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
