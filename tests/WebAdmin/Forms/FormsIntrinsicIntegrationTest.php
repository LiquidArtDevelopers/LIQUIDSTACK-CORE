<?php
declare(strict_types=1);
use App\Core\Modules\ModuleCatalog;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleSelection;
use App\Core\Modules\Migrations\MigrationCatalog;
use App\Core\Modules\WebAdmin\WebAdminFormsRouteProvider;
use App\Core\Modules\WebAdmin\WebAdminFormsNavigationProvider;
use App\Core\Modules\WebAdmin\WebAdminFormsMigrationProvider;
use PHPUnit\Framework\TestCase;
final class FormsIntrinsicIntegrationTest extends TestCase
{
    public function testFormsAlwaysComesWithAdminAndHasNoOptionalModuleDependency():void
    {
        $catalog=ModuleCatalog::fromCoreRoot(dirname(__DIR__,3));
        foreach([['liquidstack/webadmin'],['liquidstack/webadmin','liquidstack/blog'],['liquidstack/commerce']]as$selection){
            $registry=ModuleRegistry::fromSelection(ModuleSelection::fromRequirementNames($catalog,$selection));self::assertTrue($registry->isEnabled('webadmin'));self::assertFalse($registry->isEnabled('forms'));self::assertSame([],$catalog->get('webadmin')->dependencies());
            self::assertContains(WebAdminFormsRouteProvider::class,array_column($registry->providers('routes'),'class'));self::assertContains(WebAdminFormsNavigationProvider::class,array_column($registry->providers('navigation'),'class'));
            $entries=array_values(array_filter(MigrationCatalog::fromRegistry($registry)->entries(),static fn(array $entry):bool=>$entry['migration']->id()===WebAdminFormsMigrationProvider::ID));self::assertCount(1,$entries);self::assertSame('webadmin',$entries[0]['module']);
        }
        $registry=ModuleRegistry::fromSelection(ModuleSelection::fromRequirementNames($catalog,['liquidstack/core']));self::assertFalse($registry->isEnabled('webadmin'));self::assertSame([],$registry->providers('routes'));self::assertSame([],MigrationCatalog::fromRegistry($registry)->entries());
    }
}
