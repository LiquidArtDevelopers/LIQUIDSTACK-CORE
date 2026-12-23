<?php

declare(strict_types=1);

use App\Core\Modules\Migrations\MigrationCatalog;
use App\Core\Modules\ModuleCatalog;
use App\Core\Modules\ModuleDefinition;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\ModuleSelection;
use App\Core\Modules\WebAdmin\WebAdminCalendarMediaUsageModuleProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarNavigationProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarPublicRouteProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarRouteProvider;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicConfigLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** Installation boundaries: Calendar belongs to Admin, never to Blog or Commerce. */
final class CalendarIntrinsicIntegrationTest extends TestCase
{
    private string $project;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/liquidstack-calendar-intrinsic-' . bin2hex(random_bytes(8));
        mkdir($this->project, 0700);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->project);
    }

    public static function installations(): iterable
    {
        yield 'Admin only' => [['liquidstack/webadmin']];
        yield 'Admin and Blog' => [['liquidstack/webadmin', 'liquidstack/blog']];
        yield 'Admin and Commerce' => [['liquidstack/webadmin', 'liquidstack/commerce']];
        yield 'All three' => [['liquidstack/webadmin', 'liquidstack/blog', 'liquidstack/commerce']];
        yield 'Transitive Admin from Blog' => [['liquidstack/blog']];
        yield 'Transitive Admin from Commerce' => [['liquidstack/commerce']];
    }

    #[DataProvider('installations')]
    public function testCalendarComesWithEveryAdminInstallation(array $requirements): void
    {
        $catalog = ModuleCatalog::fromCoreRoot(dirname(__DIR__, 3));
        $registry = ModuleRegistry::fromSelection(ModuleSelection::fromRequirementNames($catalog, $requirements));
        self::assertTrue($registry->isEnabled('webadmin'));
        self::assertFalse($registry->isEnabled('calendar'));
        self::assertSame([], $catalog->get('webadmin')->dependencies());
        self::assertArrayNotHasKey('calendar', $catalog->all());

        $classes = array_column($registry->providers('routes'), 'class');
        self::assertContains(WebAdminCalendarRouteProvider::class, $classes);
        self::assertContains(WebAdminCalendarPublicRouteProvider::class, $classes);
        self::assertContains(WebAdminCalendarNavigationProvider::class, array_column($registry->providers('navigation'), 'class'));
        self::assertContains(WebAdminCalendarMediaUsageModuleProvider::class, array_column($registry->providers('services'), 'class'));

        $calendarMigrations = array_values(array_filter(
            MigrationCatalog::fromRegistry($registry)->entries(),
            static fn (array $entry): bool => $entry['migration']->id() === WebAdminCalendarMigrationProvider::ID
        ));
        self::assertCount(1, $calendarMigrations);
        self::assertSame('webadmin', $calendarMigrations[0]['module']);
        self::assertFalse($calendarMigrations[0]['migration']->isDestructive());
        self::assertSame([], WebAdminCalendarPublicRouteProvider::publicRoutePrefixes(new ModuleRuntimeContext($this->project)));
    }

    public function testCoreAloneDoesNotInstallAdminOrClaimCalendarRoutes(): void
    {
        $catalog = ModuleCatalog::fromCoreRoot(dirname(__DIR__, 3));
        $registry = ModuleRegistry::fromSelection(ModuleSelection::fromRequirementNames($catalog, ['liquidstack/core']));
        self::assertFalse($registry->isEnabled('webadmin'));
        self::assertSame([], $registry->providers('routes'));
        self::assertSame([], MigrationCatalog::fromRegistry($registry)->entries());
    }

    public function testMissingPublicConfigurationIsDisabledWithUtcAndNoPublicPaths(): void
    {
        $config = (new CalendarPublicConfigLoader())->load($this->project, ['es', 'eu']);
        self::assertFalse($config->enabled());
        self::assertSame('UTC', $config->timezone());
        self::assertSame([], $config->prefixes());
        self::assertNull($config->eventPath('es', 'example'));
    }

    public static function forbiddenPackageTargets(): iterable
    {
        yield 'environment' => ['.env'];
        yield 'private admin configuration' => ['App/config/modules/webadmin.php'];
        yield 'router' => ['App/config/routes/get.php'];
        yield 'unrelated project controller' => ['App/controllers/projectContact.php'];
        yield 'unrelated Blog shell' => ['App/app/_moduleBlogPublicArticle.php'];
        yield 'directory takeover' => ['App/app'];
    }

    #[DataProvider('forbiddenPackageTargets')]
    public function testCalendarDoesNotExpandTheInstallerIntoUnrelatedProjectFiles(string $target): void
    {
        $manifest = json_decode(file_get_contents(dirname(__DIR__, 3) . '/modules/webadmin/module.json'), true, 512, JSON_THROW_ON_ERROR);
        $manifest['project_files'] = [['source'=>'resources/project/App/app/_moduleCalendarPublicIndex.php', 'target'=>$target, 'type'=>'file', 'policy'=>'managed_hash']];
        $folder = $this->project . '/webadmin';
        mkdir($folder, 0700);
        file_put_contents($folder . '/module.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $this->expectException(RuntimeException::class);
        ModuleDefinition::fromManifest($folder . '/module.json');
    }
}
