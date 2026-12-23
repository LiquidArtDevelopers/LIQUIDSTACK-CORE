<?php

declare(strict_types=1);

namespace App\Core\Blog\Http;

use App\Core\Blog\Configuration\BlogConfig;

/** Resolve only configured archives; aliases require an exact article member. */
final class BlogPublicArticleTaxonomyLinksResolver
{
    /** @return array{categories:array<string,string>,tags:array<string,string>} */
    public function resolve(
        BlogConfig $config,
        BlogPublicArticleViewModel $article
    ): array {
        $locale = $article->locale();
        $links = ['categories' => [], 'tags' => []];
        $articlePath = parse_url($article->canonicalUrl(), PHP_URL_PATH);
        $external = is_string($articlePath)
            ? $config->externalArticlePaths()->match($articlePath)
            : null;
        $articleSlug = ($external['locale'] ?? null) === $locale
            ? $external['slug']
            : null;
        $categoryRoutes = $config->publicIndex()->categoryArchives()->toArray();
        $tagRoutes = $config->publicIndex()->tagArchives()->toArray();

        foreach ($article->categories() as $term) {
            foreach ($categoryRoutes as $route) {
                if (
                    $route['locale'] === $locale
                    && $route['slug'] === $term['slug']
                ) {
                    $links['categories'][$term['slug']] =
                        $config->publicUrlPath($route['path']);
                }
            }
        }

        foreach ($article->tags() as $term) {
            $candidates = [];
            foreach ($tagRoutes as $route) {
                if (
                    $route['locale'] !== $locale
                    || $route['slug'] !== $term['slug']
                ) {
                    continue;
                }
                if (
                    array_key_exists('article_slugs', $route)
                    && (
                        $articleSlug === null
                        || !in_array($articleSlug, $route['article_slugs'], true)
                    )
                ) {
                    continue;
                }
                $candidates[] = $config->publicUrlPath($route['path']);
            }
            if (count($candidates) === 1) {
                $links['tags'][$term['slug']] = $candidates[0];
            }
        }

        return $links;
    }
}
