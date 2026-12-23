<?php
declare(strict_types=1);
namespace App\Core\Blog\Configuration;

use App\Core\Blog\BlogInput;
use Throwable;

/** Explicit tag archives; aliases may share a tag while retaining distinct memberships. */
final class BlogTagArchiveRoutes
{
    private readonly array $routes;
    public function __construct(mixed $routes = [], array $languages = [])
    {
        if (!is_array($routes) || !array_is_list($routes)) $this->fail();
        $seen = []; $normalized = [];
        foreach ($routes as $route) {
            if (!is_array($route) || array_diff(array_keys($route), ['locale','slug','path','pagination_path','translation_key','page_size','allow_empty','title','noindex','article_slugs']) !== []) $this->fail();
            $base = array_diff_key($route, ['noindex'=>true,'article_slugs'=>true]);
            try { new BlogCategoryArchiveRoutes([$base], $languages); }
            catch (Throwable) { $this->fail(); }
            $path = rtrim($route['path'], '/');
            if (isset($seen[$path]) || (isset($route['noindex']) && !is_bool($route['noindex']))) $this->fail();
            if (array_key_exists('article_slugs', $route)) {
                if (!is_array($route['article_slugs']) || !array_is_list($route['article_slugs']) || count($route['article_slugs']) > 1000) $this->fail();
                $slugs = [];
                foreach ($route['article_slugs'] as $slug) {
                    try { if (!is_string($slug) || BlogInput::slug($slug) === null) $this->fail(); }
                    catch (Throwable) { $this->fail(); }
                    if (isset($slugs[$slug])) $this->fail();
                    $slugs[$slug] = true;
                }
            }
            $seen[$path] = true; $normalized[] = $route;
        }
        $this->routes = $normalized;
    }
    public function toArray(): array { return $this->routes; }
    public function forBase(string $locale, string $path): ?array
    {
        foreach ($this->routes as $route) if ($route['locale'] === $locale && rtrim($route['path'],'/') === rtrim($path,'/')) return $route;
        return null;
    }
    public function forPath(string $locale, string $path): ?array
    {
        foreach ($this->routes as $route) {
            if ($route['locale'] !== $locale) continue;
            if (rtrim($route['path'],'/') === rtrim($path,'/')) return $route;
            $pattern = '#\A'.str_replace(preg_quote('{page}','#'),'[1-9][0-9]{0,5}',preg_quote($route['pagination_path'],'#')).'\z#D';
            if (preg_match($pattern,$path) === 1) return $route;
        }
        return null;
    }
    public function equivalents(array $source): array
    {
        $result = [$source['locale'] => $source['path']];
        if (!isset($source['translation_key'])) return $result;
        foreach ($this->routes as $route) if (($route['translation_key'] ?? null) === $source['translation_key']) $result[$route['locale']] = $route['path'];
        return $result;
    }
    private function fail(): never { throw new BlogConfigException('config.tag_archive_invalid', 'public_index.tag_archives'); }
}
