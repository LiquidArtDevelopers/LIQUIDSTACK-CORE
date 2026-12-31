<?php

declare(strict_types=1);

namespace Tests\Commerce;

use App\Core\Commerce\CommerceCapabilities;
use App\Core\Modules\Commerce\CommerceMigrationProvider;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Http\WebAdminShellContextFactory;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalog;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalogFactory;
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

require_once dirname(__DIR__) . '/WebAdmin/Forms/FormsFixture.php';

final class CommerceCoursesNavigationProviderTest extends TestCase
{
    private const SIMULATION = ['SCHEDULED_ADMIN_ENABLED' => '1', 'SCHEDULED_SIMULATION_DIR' => 'private'];
    private const CONFIG = ['admin' => '/gestion/talleres', 'simulation' => ['admin' => '/gestion/talleres/pruebas']];
    private string $root;
    private Filesystem $files;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/course-navigation-' . bin2hex(random_bytes(8));
        $this->files = new Filesystem();
        $this->modules(['commerce', 'accounts']);
        $this->files->dumpFile($this->root . '/App/config/modules/webadmin.php', "<?php return ['path' => '/gestion'];");
        foreach (['config/routes/get', 'config/routes/post', 'app/scheduled/entry', 'views/scheduled/portal'] as $name) {
            $this->files->dumpFile($this->root . '/App/' . $name . '.php', '<?php return [];');
        }
        $this->configure(self::CONFIG);
    }

    protected function tearDown(): void
    {
        $this->files->remove($this->root);
    }

    public function testSessionAndProtectedAssignmentAreRecheckedWhenTheCatalogIsReused(): void
    {
        [$fixture, $auth] = $this->session();
        $shell = new WebAdminShellContextFactory('/gestion', $auth, $this->catalog());
        $render = static fn (): string => (new WebAdminShellRenderer())->render(
            'Panel', '', $shell->create($fixture->sid, $fixture->csrf, '/gestion/talleres')
        );

        self::assertTrue($auth->hasCapability($fixture->sid, CommerceCapabilities::PRODUCTS_EDIT));
        self::assertTrue($auth->hasCapability($fixture->sid, CommerceCapabilities::INQUIRIES_MANAGE));
        self::assertFalse($auth->isSystemSuperadmin($fixture->sid));
        self::assertStringNotContainsString('/gestion/talleres', $render());
        $fixture->pdo->exec("UPDATE wa_user_roles SET role_id=(SELECT id FROM wa_roles WHERE code='system_superadmin')");
        self::assertFalse($auth->isSystemSuperadmin($fixture->sid), 'Manual assignment is not bootstrap.');
        self::assertStringNotContainsString('/gestion/talleres', $render());

        $fixture->pdo->exec("UPDATE wa_user_roles SET source='bootstrap'");
        self::assertTrue($auth->isSystemSuperadmin($fixture->sid));
        $html = $render();
        self::assertSame(1, substr_count($html, 'href="/gestion/talleres"'));
        self::assertStringContainsString('href="/gestion/talleres" aria-current="page"', $html);
        self::assertStringNotContainsString('/gestion/talleres/pruebas', $html);

        $fixture->pdo->exec("UPDATE wa_user_roles SET role_id=(SELECT id FROM wa_roles WHERE code='site_admin')");
        self::assertStringNotContainsString('/gestion/talleres', $render());
        $fixture->pdo->exec("UPDATE wa_user_roles SET role_id=(SELECT id FROM wa_roles WHERE code='system_superadmin')");
        $fixture->pdo->exec("UPDATE wa_sessions SET revoked_at='2030-01-01 00:09:00.000000'");
        self::assertFalse($auth->isSystemSuperadmin($fixture->sid));
        self::assertStringNotContainsString('/gestion/talleres', $render());
    }

    public function testDirectGrantsOrAmbiguousAssignmentsDoNotBypassTheProtectedRole(): void
    {
        [$fixture, $auth] = $this->session();
        $catalog = $this->catalog();
        $item = $this->courseItem($catalog);
        self::assertNotNull($item);
        $fixture->pdo->exec('INSERT INTO wa_user_capabilities(user_id,capability_id) SELECT 1,id FROM wa_capabilities');
        $fixture->pdo->exec('DELETE FROM wa_user_roles');
        self::assertTrue($auth->hasCapability($fixture->sid, CommerceCapabilities::PRODUCTS_EDIT));
        self::assertTrue($auth->hasCapability($fixture->sid, CommerceCapabilities::INQUIRIES_MANAGE));
        self::assertFalse($catalog->isVisibleFor($item, $auth, $fixture->sid));

        $fixture->pdo->exec("INSERT INTO wa_user_roles(user_id,role_id,source) SELECT 1,id,'bootstrap' FROM wa_roles WHERE code='system_superadmin'");
        self::assertTrue($catalog->isVisibleFor($item, $auth, $fixture->sid));
        foreach ([
            "INSERT INTO wa_user_roles(user_id,role_id,source) SELECT 1,id,'manual' FROM wa_roles WHERE code='editor'",
            'UPDATE wa_user_roles SET assigned_by_user_id=1',
            'UPDATE wa_users SET created_by_user_id=1',
            "UPDATE wa_roles SET is_protected=0 WHERE code='system_superadmin'",
            "UPDATE wa_roles SET is_delegable=1 WHERE code='system_superadmin'",
        ] as $mutation) {
            $fixture->pdo->beginTransaction();
            $fixture->pdo->exec($mutation);
            self::assertFalse($catalog->isVisibleFor($item, $auth, $fixture->sid), $mutation);
            $fixture->pdo->rollBack();
        }
    }

    public function testExplicitDelegationStillRequiresBothCommerceCapabilities(): void
    {
        $this->configure(self::CONFIG + ['admin_access' => 'capabilities']);
        $catalog = $this->catalog();
        $item = $this->courseItem($catalog);
        self::assertNotNull($item);
        [$fixture, $auth] = $this->session();
        self::assertFalse($auth->isSystemSuperadmin($fixture->sid));
        self::assertTrue($catalog->isVisibleFor($item, $auth, $fixture->sid));
        foreach ([CommerceCapabilities::PRODUCTS_EDIT, CommerceCapabilities::INQUIRIES_MANAGE] as $permission) {
            $fixture->pdo->beginTransaction();
            $fixture->pdo->prepare('DELETE FROM wa_role_capabilities WHERE capability_id IN (SELECT id FROM wa_capabilities WHERE code=?)')
                ->execute([$permission]);
            self::assertFalse($catalog->isVisibleFor($item, $auth, $fixture->sid), $permission);
            $fixture->pdo->rollBack();
        }
    }

    public function testNoNavigationUnlessScheduledServicesAreInstalledAndActive(): void
    {
        self::assertNotNull($this->courseItem($this->catalog()));
        self::assertNotNull($this->courseItem($this->catalog(['SCHEDULED_ENABLED' => '1'])));
        self::assertNull($this->courseItem($this->catalog([])));
        self::assertNull($this->courseItem($this->catalog(['SCHEDULED_ADMIN_ENABLED' => '1'])));
        self::assertNull($this->courseItem($this->catalog(self::SIMULATION, false)));
        self::assertNull($this->courseItem(WebAdminNavigationCatalogFactory::fromRegistry(ModuleRegistry::forProject($this->root))));
        foreach ([['commerce'], ['accounts']] as $modules) {
            $this->modules($modules);
            self::assertNull($this->courseItem($this->catalog()));
        }
        $this->modules(['commerce', 'accounts']);
        foreach (['config/scheduled.php', 'app/scheduled/entry.php', 'views/scheduled/portal.php'] as $file) {
            $path = $this->root . '/App/' . $file;
            $contents = file_get_contents($path);
            $this->files->remove($path);
            self::assertNull($this->courseItem($this->catalog()), $file);
            $this->files->dumpFile($path, $contents);
        }
    }

    public function testInvalidConfigurationLeavesTheRestOfCommerceAccessible(): void
    {
        foreach ([
            ['admin_access' => 'everyone'],
            ['admin' => '/admin/cursos'],
            ['admin' => 'https://example.test/gestion/test'],
            ['admin' => '/gestion/login', 'simulation' => ['admin' => '/gestion/login/example']],
            ['simulation' => ['admin' => '/gestion/talleres/../login']],
            ['simulation' => ['admin' => '/gestion/other']],
        ] as $changes) {
            $this->configure($changes + self::CONFIG);
            $catalog = $this->catalog();
            self::assertNull($this->courseItem($catalog));
            self::assertContains('/commerce', array_map(static fn ($item) => $item->suffix(), $catalog->items()));
        }
    }

    private function courseItem(WebAdminNavigationCatalog $catalog): ?WebAdminNavigationItem
    {
        foreach ($catalog->items() as $item) {
            if ($item->module() === 'commerce' && $item->label() === 'Cursos') {
                return $item;
            }
        }
        return null;
    }

    private function modules(array $modules): void
    {
        $require = ['liquidstack/core' => '*'];
        foreach ($modules as $module) {
            $require['liquidstack/' . $module] = '*';
        }
        $this->files->dumpFile($this->root . '/composer.json', json_encode(compact('require'), JSON_THROW_ON_ERROR));
    }

    private function configure(array $config): void
    {
        $this->files->dumpFile($this->root . '/App/config/scheduled.php', '<?php return ' . var_export($config, true) . ';');
    }

    private function catalog(array $env = self::SIMULATION, bool $usable = true): WebAdminNavigationCatalog
    {
        return WebAdminNavigationCatalogFactory::fromRegistry(
            ModuleRegistry::forProject($this->root),
            new ModuleRuntimeContext($this->root, $env, $usable)
        );
    }

    /** @return array{\FormsFixture, WebAdminAuthorizationService} */
    private function session(): array
    {
        $fixture = new \FormsFixture();
        $scope = MigrationScope::forTablePrefix('webadmin', 'wa_');
        foreach (CommerceMigrationProvider::migrations() as $migration) {
            if ($migration->id() === '0003_commerce_capabilities') {
                foreach ($migration->statementsFor('sqlite', $scope) as $sql) {
                    $fixture->pdo->exec($sql);
                }
            }
        }
        $tables = WebAdminTableNames::fromPdo($fixture->pdo, 'wa_');
        return [$fixture, new WebAdminAuthorizationService($fixture->pdo, $tables, $fixture->clock)];
    }
}
