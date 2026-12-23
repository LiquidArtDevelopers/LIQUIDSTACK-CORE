<?php

declare(strict_types=1);

namespace App\Core\Routing;

/** Explicit translation identity is opt-in; old route tables stay positional. */
final class LocalizedRouteMap
{
    /**
     * @param array<string, array<string, mixed>> $routes
     * @return array<string, string>
     */
    public static function equivalents(string $locale, string $path, array $routes): array
    {
        $sourceRoutes = $routes[$locale] ?? [];
        if (!is_array($sourceRoutes) || !array_key_exists($path, $sourceRoutes)) {
            return [];
        }

        $source = $sourceRoutes[$path];
        $identity = is_array($source) ? ($source['translation_key'] ?? null) : null;
        $position = array_search($path, array_keys($sourceRoutes), true);
        $result = [];

        foreach ($routes as $targetLocale => $targetRoutes) {
            if (!is_array($targetRoutes)) {
                continue;
            }
            if (is_string($identity) && $identity !== '') {
                if ($targetLocale === $locale) {
                    $result[$targetLocale] = $path;
                    continue;
                }
                $matches = [];
                foreach ($targetRoutes as $targetPath => $target) {
                    if (
                        is_string($targetPath)
                        && is_array($target)
                        && ($target['translation_key'] ?? null) === $identity
                    ) {
                        $matches[] = $targetPath;
                    }
                }
                if (count($matches) === 1) {
                    $result[(string) $targetLocale] = $matches[0];
                }
                continue;
            }

            $targetPath = array_keys($targetRoutes)[$position] ?? null;
            if (is_string($targetPath)) {
                $result[(string) $targetLocale] = $targetPath;
            }
        }

        return $result;
    }
}
