<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Display;

use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicBootstrap;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicConfig;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicConfigLoader;

/** The panel stores canonical slugs, even when the displayed label is localized. */
final class CalendarCategoryOptions
{
    /** @return array<string|int, string> Numeric slugs become integer keys in PHP. */
    public static function forProject(string $projectRoot, ?array $environment = null, string $locale = 'es'): array
    {
        $context = new ModuleRuntimeContext($projectRoot, $environment ?? $_ENV);
        $config = (new CalendarPublicConfigLoader())->load($projectRoot, $context->languages(), $context->environment());
        if (!$config->enabled()) return [];

        $categories = CalendarPublicBootstrap::reader($context, $config)->directories('categories');
        $options = [];
        foreach ($categories as $category) {
            $slug = $category['slug'] ?? null;
            if (!is_string($slug) || !CalendarPublicConfig::validSlug($slug)) continue;
            $name = $category['localizations'][$locale]['name'] ?? $category['name'] ?? null;
            $options[$slug] = is_string($name) && trim($name) !== '' ? $name : $slug;
        }
        return $options;
    }
}
