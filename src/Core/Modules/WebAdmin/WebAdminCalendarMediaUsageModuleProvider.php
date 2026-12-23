<?php

declare(strict_types=1);

namespace App\Core\Modules\WebAdmin;

use App\Core\Modules\Migrations\MigrationScopeCollection;
use App\Core\Modules\ModuleRegistry;
use App\Core\WebAdmin\Calendar\PdoCalendarRepository;
use App\Core\WebAdmin\Media\Usage\MediaUsageModuleProviderInterface;
use App\Core\WebAdmin\Media\Usage\MediaUsageProviderInterface;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use PDO;

/** Calendar is part of WebAdmin; its references protect Media independently of Blog. */
final class WebAdminCalendarMediaUsageModuleProvider implements MediaUsageModuleProviderInterface
{
    public static function moduleId(): string
    {
        return 'webadmin';
    }

    public function createMediaUsageProvider(
        PDO $pdo,
        ModuleRegistry $registry,
        MigrationScopeCollection $scopes
    ): ?MediaUsageProviderInterface {
        $scope = $scopes->get('webadmin');
        if ($scope === null || !(new WebAdminCalendarSchemaGate())->isReady($pdo, $registry, $scopes)) {
            // Pending migration is unknown usage, never permission to delete an asset.
            return null;
        }

        return new PdoCalendarRepository(
            $pdo,
            WebAdminTableNames::fromPdo($pdo, $scope->tablePrefix())
        );
    }
}
