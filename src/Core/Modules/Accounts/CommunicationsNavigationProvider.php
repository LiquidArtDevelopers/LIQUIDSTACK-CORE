<?php

declare(strict_types=1);

namespace App\Core\Modules\Accounts;

use App\Core\Accounts\Http\Admin\AccountsAdminAccess;
use App\Core\Modules\ModuleProjectProviderInterface;
use App\Core\Modules\ModuleWebAdminNavigationProviderInterface;
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;

final class CommunicationsNavigationProvider implements ModuleProjectProviderInterface, ModuleWebAdminNavigationProviderInterface
{
    public static function moduleId(): string { return 'accounts'; }

    public static function availableIn(string $projectRoot): bool
    {
        $path = $projectRoot . '/App/config/communications.php';
        return is_file($path) && !is_link($path);
    }

    public function webAdminNavigationItem(): WebAdminNavigationItem
    {
        return new WebAdminNavigationItem(
            'accounts', 'Comunicaciones', '/communications', AccountsAdminAccess::MANAGE, capabilityOwner: 'webadmin'
        );
    }
}
