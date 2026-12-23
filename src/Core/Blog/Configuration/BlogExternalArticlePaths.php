<?php
declare(strict_types=1);
namespace App\Core\Blog\Configuration;

use App\Core\Blog\BlogInput;
use Throwable;

/** Explicit, project-owned historical article URLs; never a root catch-all. */
final class BlogExternalArticlePaths
{
    /** @var array<string,array<string,string>> */
    private readonly array $paths;

    /** @param list<string> $languages */
    public function __construct(mixed $paths = [], array $languages = [])
    {
        if (!is_array($paths) || ($paths !== [] && array_is_list($paths))) {
            throw new BlogConfigException('config.expected_object', 'external_article_paths');
        }
        $seen = []; $normalized = [];
        foreach ($paths as $locale => $entries) {
            if (!is_string($locale) || !in_array($locale, $languages, true)
                || !is_array($entries) || ($entries !== [] && array_is_list($entries))) {
                throw new BlogConfigException('config.external_article_paths_invalid', 'external_article_paths');
            }
            foreach ($entries as $slug => $path) {
                try { $validSlug = is_string($slug) && BlogInput::slug($slug) !== null; }
                catch (Throwable) { $validSlug = false; }
                if (!$validSlug || !self::validPath($path)) {
                    throw new BlogConfigException('config.external_article_paths_invalid', 'external_article_paths.' . $locale);
                }
                $lookup = rtrim($path, '/');
                if (isset($seen[$lookup])) throw new BlogConfigException('config.duplicate_route', 'external_article_paths.' . $locale);
                $seen[$lookup] = true; $normalized[$locale][$slug] = $path;
            }
        }
        $this->paths = $normalized;
    }

    public static function validPath(mixed $path): bool
    {
        return is_string($path) && strlen($path) <= 2048
            && preg_match('#\A/[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?:/[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?)*/?\z#D', $path) === 1;
    }

    public function pathFor(string $locale, string $slug): ?string { return $this->paths[$locale][$slug] ?? null; }
    /** @return array<string,array<string,string>> */
    public function toArray(): array { return $this->paths; }
    /** @return list<array{locale:string,slug:string,path:string}> */
    public function routes(): array
    {
        $routes = [];
        foreach ($this->paths as $locale => $entries) foreach ($entries as $slug => $path) $routes[] = compact('locale','slug','path');
        return $routes;
    }
    /** @return list<string> */
    public function prefixes(): array { return array_map(static fn(array $route): string => rtrim($route['path'],'/'), $this->routes()); }
    /** @return array{locale:string,slug:string,path:string}|null */
    public function match(string $path): ?array
    {
        foreach ($this->routes() as $route) if (rtrim($path,'/') === rtrim($route['path'],'/')) return $route;
        return null;
    }
}
