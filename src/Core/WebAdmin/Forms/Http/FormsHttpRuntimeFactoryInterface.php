<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Forms\Http;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
interface FormsHttpRuntimeFactoryInterface { public function create(ModuleRuntimeContext $context,WebAdminConfig $config): FormsHttpRuntime; }
