<?php
declare(strict_types=1);
namespace App\Core\Modules\Accounts;
use App\Core\Modules\ModuleWebAdminNavigationProviderInterface;
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;
final class AccountsAdminNavigationProvider implements ModuleWebAdminNavigationProviderInterface
{
    public static function moduleId(): string { return 'accounts'; }
    public function webAdminNavigationItem(): WebAdminNavigationItem
    {
        return new WebAdminNavigationItem('accounts', 'Usuarios web y accesos', '/accounts', 'webadmin.users.capabilities.manage', capabilityOwner: 'webadmin');
    }
}
