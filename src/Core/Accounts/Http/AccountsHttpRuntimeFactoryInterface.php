<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http;
use App\Core\Accounts\Configuration\AccountsConfig;
use App\Core\Modules\ModuleRuntimeContext;
interface AccountsHttpRuntimeFactoryInterface
{
    public function create(ModuleRuntimeContext $context, AccountsConfig $config): AccountsHttpRuntime;
}
