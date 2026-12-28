<?php

declare(strict_types=1);

use App\Core\Commerce\CommerceCapabilities;
use App\Core\Commerce\Dashboard\PdoCommerceDashboard;
use App\Core\Database\PdoConnectionFactoryInterface;
use App\Core\Modules\Migrations\MigrationApplyOptions;
use App\Core\Modules\Migrations\MigrationCatalog;
use App\Core\Modules\Migrations\MigrationDatabasePlanner;
use App\Core\Modules\Migrations\MigrationRunner;
use App\Core\Modules\Migrations\MigrationScopeCollection;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Dashboard\WebAdminDashboardService;
use App\Core\WebAdmin\Http\WebAdminDashboardHtmlRenderer;
use App\Core\WebAdmin\Http\WebAdminHttpRuntimeFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CommerceDashboardTest extends TestCase
{
    private PDO $pdo;
    private string $root;
    private ModuleRuntimeContext $context;
    private string $previousExceptionSetting;

    protected function setUp(): void
    {
        $this->previousExceptionSetting = (string) ini_set('zend.exception_ignore_args', '1');
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->root = sys_get_temp_dir().'/liquidstack-dashboard-'.bin2hex(random_bytes(8));
        $fs = new Filesystem();
        $fs->dumpFile($this->root.'/composer.json', '{"require":{"liquidstack/commerce":"*"}}');
        $fs->dumpFile($this->root.'/App/config/langs.php', "<?php return ['eu','es'];");
        $fs->dumpFile($this->root.'/App/config/modules/commerce.php', "<?php return ['database'=>['table_prefix'=>'shop_']];");
        $this->context = new ModuleRuntimeContext($this->root, [
            WebAdminConfig::SECURITY_KEY_ENV => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
        ]);
    }

    protected function tearDown(): void
    {
        ini_set('zend.exception_ignore_args', $this->previousExceptionSetting);
        (new Filesystem())->remove($this->root);
    }

    public function testInactiveOrUnreadyCommerceDoesNotOfferBrokenLinksOrInventCounts(): void
    {
        $registry = ModuleRegistry::forProject($this->root);
        $providers = PdoCommerceDashboard::providers($this->pdo, $registry, $this->context, WebAdminConfig::defaults());
        $service = new WebAdminDashboardService($providers);
        $html = $this->render($service, []);
        self::assertStringNotContainsString('Resumen no disponible', $html);
        self::assertStringNotContainsString('Productos', $html);
        $html = $this->render($service, [CommerceCapabilities::PRODUCTS_VIEW, CommerceCapabilities::PRODUCTS_EDIT]);
        self::assertStringContainsString('Resumen no disponible', $html);
        self::assertStringNotContainsString('/commerce', $html);
        self::assertStringNotContainsString('webadminDashboard-count', $html);
        (new Filesystem())->dumpFile($this->root.'/composer.json', '{"require":{"liquidstack/webadmin":"*"}}');
        self::assertSame([], PdoCommerceDashboard::providers(
            $this->pdo, ModuleRegistry::forProject($this->root), $this->context, WebAdminConfig::defaults()
        ));
    }

    public function testRuntimeUsesIndependentPermissionsAndOnlyReadsTheRequiredCommerceProjection(): void
    {
        $registry = ModuleRegistry::forProject($this->root);
        $catalog = MigrationCatalog::fromRegistry($registry);
        $scopes = MigrationScopeCollection::fromTablePrefixes([
            'webadmin' => WebAdminConfig::DEFAULT_TABLE_PREFIX, 'commerce' => 'shop_',
        ]);
        $plan = (new MigrationDatabasePlanner())->plan($this->pdo, $catalog, $scopes);
        (new MigrationRunner())->apply($this->pdo, $catalog, $scopes, new MigrationApplyOptions(
            expectedPlanHash: $plan->hash(), allowDestructive: true, backupConfirmed: true
        ));
        $connection = new class($this->pdo) implements PdoConnectionFactoryInterface {
            public function __construct(private readonly PDO $pdo) {}
            public function connect(): PDO { return $this->pdo; }
        };
        $factory = new WebAdminHttpRuntimeFactory(connectionFactoryResolver: static fn () => $connection);
        $service = $factory->create($this->context, WebAdminConfig::defaults())->dashboard();
        $view = CommerceCapabilities::PRODUCTS_VIEW;
        $edit = CommerceCapabilities::PRODUCTS_EDIT;
        $inquiries = CommerceCapabilities::INQUIRIES_VIEW;
        $empty = $this->render($service, [$view, $edit, $inquiries]);
        self::assertStringContainsString('Aún no hay productos.', $empty);
        self::assertStringContainsString('Aún no hay solicitudes.', $empty);
        self::assertStringNotContainsString('webadminDashboard-panels', $empty);
        self::assertStringNotContainsString('webadminDashboard-count', $empty);
        $this->pdo->exec("INSERT INTO shop_products(public_id, editorial_status) VALUES
            ('10000000-0000-4000-8000-000000000001', 'active'),
            ('10000000-0000-4000-8000-000000000002', 'draft');
            INSERT INTO shop_product_localizations(product_id,locale,title,translation_status) VALUES
            (1, 'eu', '<Produktu bat>', 'source'), (1, 'es', 'Producto uno', 'translated'),
            (2, 'eu', 'Produktu bi', 'source');
            INSERT INTO shop_inquiries(public_id,operation_id,payload_sha256,locale,contact_name,email,privacy_version)
            VALUES ('20000000-0000-4000-8000-000000000001','30000000-0000-4000-8000-000000000001',
            hex(zeroblob(32)),'es','Persona privada','cliente@example.test','1')");
        $this->pdo->exec('PRAGMA query_only = ON');

        $html = $this->render($service, [$view]);
        self::assertStringContainsString('href="/gestor/commerce"', $html);
        self::assertStringContainsString('Ver catálogo', $html);
        self::assertStringContainsString('webadminDashboard-count">2</span>', $html);
        self::assertStringContainsString('&lt;Produktu bat&gt;', $html);
        self::assertStringNotContainsString('/products/', $html);
        self::assertStringNotContainsString('Solicitudes', $html);
        $html = $this->render($service, [$inquiries]);
        self::assertStringContainsString('href="/gestor/commerce/inquiries"', $html);
        self::assertStringContainsString('webadminDashboard-count">1</span>', $html);
        self::assertStringNotContainsString('Productos', $html);
        self::assertStringNotContainsString('Persona privada', $html);
        self::assertStringNotContainsString('cliente@example.test', $html);
        $html = $this->render($service, [$view, $edit, $inquiries]);
        self::assertStringContainsString('Añadir producto', $html);
        self::assertSame(1, substr_count($html, 'webadminAction--primary'));
        self::assertStringContainsString('href="/gestor/commerce/products/new"', $html);
        self::assertStringContainsString('href="/gestor/commerce/products/edit?product=10000000-0000-4000-8000-000000000001&amp;locale=eu"', $html);
        self::assertStringContainsString('&lt;Produktu bat&gt;', $html);
        self::assertStringNotContainsString('Producto uno', $html);
        self::assertSame(2, substr_count($html, '/commerce/products/edit?'));
        self::assertSame(1, substr_count($html, '/commerce/inquiries'));
        self::assertStringNotContainsString('/blog', $html);
        self::assertStringNotContainsString('/calendar', $html);
    }

    private function render(WebAdminDashboardService $service, array $capabilities): string
    {
        $summary = $service->summary(
            static fn (string $capability): bool => in_array($capability, $capabilities, true),
            new DateTimeImmutable('2026-11-20T12:00:00Z'), new DateTimeZone('UTC')
        );
        return (new WebAdminDashboardHtmlRenderer())->render('/gestor', $summary, false, null, 'UTC');
    }
}
