<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Http;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
interface CalendarHttpRuntimeFactoryInterface
{
    public function create(ModuleRuntimeContext $context, WebAdminConfig $config): CalendarHttpRuntime;
}
