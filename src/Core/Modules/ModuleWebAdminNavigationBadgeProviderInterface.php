<?php

declare(strict_types=1);

namespace App\Core\Modules;

use App\Core\WebAdmin\Navigation\WebAdminNavigationBadge;

/** Optional per-request counts, consulted only after the navigation capability gate. */
interface ModuleWebAdminNavigationBadgeProviderInterface extends ModuleWebAdminNavigationProviderInterface
{
    public function webAdminNavigationBadge(ModuleRuntimeContext $context): ?WebAdminNavigationBadge;
}
