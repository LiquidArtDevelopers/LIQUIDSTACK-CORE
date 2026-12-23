<?php
declare(strict_types=1);

use App\Core\Environment\ProjectEnvironmentLoader;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Support\Paths;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicBootstrap;

// One native read boundary, required before output by a consumer using a slider.
$calendarPublicCollections=null;$calendarPublicCollectionRuntime=null;
try{$environment=(new ProjectEnvironmentLoader())->load(Paths::projectRoot());$calendarPublicCollectionRuntime=CalendarPublicBootstrap::current(new ModuleRuntimeContext(Paths::projectRoot(),$environment->values(),$environment->isUsable()));$calendarPublicCollections=$calendarPublicCollectionRuntime->builder();}catch(Throwable){}
unset($environment);
