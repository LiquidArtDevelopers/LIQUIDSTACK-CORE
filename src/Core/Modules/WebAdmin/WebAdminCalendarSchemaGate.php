<?php
declare(strict_types=1);
namespace App\Core\Modules\WebAdmin;

use App\Core\Modules\Migrations\MigrationFeatureGate;
use App\Core\Modules\Migrations\MigrationFeatureRequirement;
use App\Core\Modules\Migrations\MigrationRuntimeTableShapeProbe;
use App\Core\Modules\Migrations\MigrationScopeCollection;
use App\Core\Modules\ModuleRegistry;
use App\Core\WebAdmin\Calendar\CalendarDayMigrationVerifier;
use App\Core\WebAdmin\Calendar\CalendarMigrationVerifier;
use PDO;
use Throwable;

final class WebAdminCalendarSchemaGate
{
    /** A pending calendar day migration must not disable event management. */
    public function dayPlansReady(PDO $pdo, ModuleRegistry $registry, MigrationScopeCollection $scopes): bool
    {
        $scope = $scopes->get('webadmin');
        return $scope !== null && (new MigrationFeatureGate())->isReady(
            $pdo, $registry, $scopes,
            new MigrationFeatureRequirement('webadmin', 'webadmin.calendar.days', [WebAdminCalendarDayMigrationProvider::ID])
        ) && (new MigrationRuntimeTableShapeProbe())->hasColumns($pdo, $scope, CalendarDayMigrationVerifier::TABLES);
    }

    public function isReady(PDO $pdo,ModuleRegistry $registry,MigrationScopeCollection $scopes): bool
    {
        try {
            $scope=$scopes->get('webadmin');
            return $scope!==null && (new MigrationFeatureGate())->isReady($pdo,$registry,$scopes,new MigrationFeatureRequirement('webadmin','webadmin.calendar',['0001_webadmin_identity_and_access','0005_webadmin_media_quarantine',WebAdminCalendarMigrationProvider::ID,WebAdminCalendarEndMigrationProvider::ID]))
                && (new MigrationRuntimeTableShapeProbe())->hasColumns($pdo,$scope,CalendarMigrationVerifier::TABLES);
        }catch(Throwable){return false;}
    }
}
