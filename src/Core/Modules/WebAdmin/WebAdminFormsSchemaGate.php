<?php
declare(strict_types=1);
namespace App\Core\Modules\WebAdmin;
use App\Core\Modules\Migrations\MigrationFeatureGate;
use App\Core\Modules\Migrations\MigrationFeatureRequirement;
use App\Core\Modules\Migrations\MigrationRuntimeTableShapeProbe;
use App\Core\Modules\Migrations\MigrationScopeCollection;
use App\Core\Modules\ModuleRegistry;
use App\Core\WebAdmin\Forms\FormsMigrationVerifier;
use PDO;
use Throwable;
final class WebAdminFormsSchemaGate
{
    public function isReady(PDO $pdo,ModuleRegistry $registry,MigrationScopeCollection $scopes): bool
    {
        try{$scope=$scopes->get('webadmin');return $scope!==null&&(new MigrationFeatureGate())->isReady($pdo,$registry,$scopes,new MigrationFeatureRequirement('webadmin','webadmin.forms',['0001_webadmin_identity_and_access',WebAdminCalendarMigrationProvider::ID,WebAdminFormsMigrationProvider::ID]))&&(new MigrationRuntimeTableShapeProbe())->hasColumns($pdo,$scope,FormsMigrationVerifier::TABLES);}catch(Throwable){return false;}
    }
}
