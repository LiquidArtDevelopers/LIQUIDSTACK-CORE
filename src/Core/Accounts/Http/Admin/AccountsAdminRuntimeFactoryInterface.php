<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http\Admin;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
interface AccountsAdminRuntimeFactoryInterface
{
    public function create(ModuleRuntimeContext $context, WebAdminConfig $config): AccountsAdminRuntime;
}
