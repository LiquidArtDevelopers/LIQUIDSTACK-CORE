<?php
declare(strict_types=1);
namespace App\Core\Blog\Configuration;

use App\Core\Blog\BlogInput;
use Throwable;

/** Exact category archives and bounded pagination; no inferred translations. */
final class BlogCategoryArchiveRoutes
{
    /** @var list<array{locale:string,slug:string,path:string,pagination_path:string,translation_key?:string}> */
    private readonly array $routes;

    public function __construct(mixed $routes = [], array $languages = [])
    {
        if (!is_array($routes) || !array_is_list($routes)) throw new BlogConfigException('config.expected_list', 'public_index.category_archives');
        $normalized = []; $seen = []; $identities = [];
        foreach ($routes as $route) {
            if (!is_array($route) || array_diff(array_keys($route), ['locale','slug','path','pagination_path','translation_key','page_size','allow_empty','title']) !== []
                || !is_string($route['locale'] ?? null) || !in_array($route['locale'], $languages,true)
                || !BlogExternalArticlePaths::validPath($route['path'] ?? null)
                || !is_string($route['pagination_path'] ?? null) || substr_count($route['pagination_path'],'{page}') !== 1
                || !BlogExternalArticlePaths::validPath(str_replace('{page}','2',$route['pagination_path']))) {
                throw new BlogConfigException('config.category_archive_invalid','public_index.category_archives');
            }
            try { $validSlug = is_string($route['slug'] ?? null) && BlogInput::slug($route['slug']) !== null; }
            catch (Throwable) { $validSlug = false; }
            if (!$validSlug || !str_starts_with($route['pagination_path'], rtrim($route['path'],'/').'/')
                || preg_match('#/\{page\}/?\z#D',$route['pagination_path']) !== 1) {
                throw new BlogConfigException('config.category_archive_invalid','public_index.category_archives');
            }
            $path = rtrim($route['path'],'/'); $identity = $route['locale'].':'.$route['slug'];
            if (isset($seen[$path]) || isset($identities[$identity])) throw new BlogConfigException('config.duplicate_route','public_index.category_archives');
            if (isset($route['translation_key']) && (!is_string($route['translation_key']) || !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._:-]{0,189}\z/D',$route['translation_key']))) {
                throw new BlogConfigException('config.category_archive_invalid','public_index.category_archives');
            }
            $seen[$path] = true; $identities[$identity] = true; $normalized[] = $route;
            if ((isset($route['page_size']) && (!is_int($route['page_size']) || $route['page_size'] < 1 || $route['page_size'] > BlogPublicIndexConfig::MAX_PAGE_SIZE))
                || (isset($route['allow_empty']) && !is_bool($route['allow_empty']))
                || (isset($route['title']) && (!is_string($route['title']) || trim($route['title']) === '' || strlen($route['title']) > 255 || preg_match('/[\x00-\x1f\x7f]/',$route['title'])))) {
                throw new BlogConfigException('config.category_archive_invalid','public_index.category_archives');
            }
            if (($route['allow_empty'] ?? false) && !isset($route['title'])) throw new BlogConfigException('config.category_archive_title_required','public_index.category_archives');
        }
        $this->routes = $normalized;
    }
    public function toArray(): array { return $this->routes; }
    public function forBase(string $locale,string $path): ?array
    {
        foreach ($this->routes as $route) if ($route['locale']===$locale && rtrim($route['path'],'/')===rtrim($path,'/')) return $route;
        return null;
    }
    public function forPath(string $locale,string $path): ?array
    {
        foreach ($this->routes as $route) {
            if ($route['locale']!==$locale) continue;
            if (rtrim($route['path'],'/')===rtrim($path,'/')) return $route;
            $pattern = '#\A'.str_replace(preg_quote('{page}','#'),'[1-9][0-9]{0,5}',preg_quote($route['pagination_path'],'#')).'\z#D';
            if (preg_match($pattern,$path)===1) return $route;
        }
        return null;
    }
    /** Equivalents are opt-in identities, never equal-slug guesses. */
    public function equivalents(array $source): array
    {
        $result = [$source['locale']=>$source['path']];
        if (!isset($source['translation_key'])) return $result;
        foreach ($this->routes as $route) if (($route['translation_key']??null)===$source['translation_key']) $result[$route['locale']]=$route['path'];
        return $result;
    }
}
