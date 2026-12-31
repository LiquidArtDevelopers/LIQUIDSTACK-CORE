<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Navigation;

use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\ModuleSessionNavigationProviderInterface;
use App\Core\Modules\ModuleWebAdminNavigationBadgeProviderInterface;
use App\Core\Modules\ModuleWebAdminNavigationProviderInterface;
use RuntimeException;

/** Builds the canonical navigation catalog from active module providers. */
final class WebAdminNavigationCatalogFactory
{
    public static function fromRegistry(
        ModuleRegistry $registry,
        ?ModuleRuntimeContext $context = null
    ): WebAdminNavigationCatalog {
        $items = [];
        $badges = [];
        $visibility = [];

        foreach ($registry->webAdminNavigationProviders() as $registered) {
            $className = $registered['class'];
            $provider = new $className();
            if (!$provider instanceof ModuleWebAdminNavigationProviderInterface) {
                throw new RuntimeException(
                    'Invalid WebAdmin navigation provider.'
                );
            }

            if ($provider instanceof ModuleSessionNavigationProviderInterface) {
                if (!$context?->environmentIsUsable() || !$provider->prepareNavigation($registry, $context)) {
                    continue;
                }
            }
            $item = $provider->webAdminNavigationItem();
            if ($item->module() !== $registered['module']) {
                throw new RuntimeException(
                    'WebAdmin navigation provider module mismatch.'
                );
            }

            $items[] = $item;
            if ($provider instanceof ModuleSessionNavigationProviderInterface) {
                $visibility[$item->suffix()] = $provider->isVisibleFor(...);
            }
            if ($context?->environmentIsUsable() && $provider instanceof ModuleWebAdminNavigationBadgeProviderInterface) {
                $badges[$item->suffix()] = static fn () => $provider->webAdminNavigationBadge($context);
            }
        }

        return new WebAdminNavigationCatalog($items, $badges, $visibility);
    }
}
