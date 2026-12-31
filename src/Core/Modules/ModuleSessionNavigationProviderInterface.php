<?php

declare(strict_types=1);

namespace App\Core\Modules;

use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;

/** Optional module destinations with project configuration and a per-viewer policy. */
interface ModuleSessionNavigationProviderInterface extends ModuleWebAdminNavigationProviderInterface
{
    /** Called once per catalog. Do not retain the environment or session data. */
    public function prepareNavigation(ModuleRegistry $registry, ModuleRuntimeContext $context): bool;

    /** Called after the item's capability gate and before any badge read. */
    public function isVisibleFor(
        WebAdminAuthorizationService $authorization,
        #[\SensitiveParameter] string $sessionToken
    ): bool;
}
