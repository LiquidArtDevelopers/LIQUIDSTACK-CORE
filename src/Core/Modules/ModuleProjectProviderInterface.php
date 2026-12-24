<?php

declare(strict_types=1);

namespace App\Core\Modules;

/** Optional routes and navigation may depend on a non-secret, project-owned configuration. */
interface ModuleProjectProviderInterface extends ModuleProviderInterface
{
    public static function availableIn(string $projectRoot): bool;
}
