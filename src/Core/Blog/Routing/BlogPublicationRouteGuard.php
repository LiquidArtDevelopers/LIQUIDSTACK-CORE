<?php

declare(strict_types=1);

namespace App\Core\Blog\Routing;

use App\Core\Blog\BlogException;
use App\Core\Blog\BlogInput;
use App\Core\Blog\Configuration\BlogConfig;
use App\Core\Routing\StaticRouteCollisionInspector;
use Throwable;
use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;

final class BlogPublicationRouteGuard
{
    public function __construct(
        private readonly StaticRouteCollisionInspector $inspector =
            new StaticRouteCollisionInspector()
    ) {
    }

    public function assertAvailable(
        string $projectRoot,
        BlogConfig $config,
        string $locale,
        string $slug
    ): void {
        $locale = BlogInput::locale($locale);
        $slug = BlogInput::slug($slug)
            ?? throw new BlogException(BlogException::INVALID_INPUT);
        $base = $config->publicPath($locale);
        if ($base === null) {
            throw new BlogException(BlogException::INVALID_INPUT);
        }
        $path = $config->articlePath($locale, $slug);
        if ($config->externalArticlePaths()->pathFor($locale, $slug) !== null) {
            try { $privatePrefix = (new WebAdminConfigLoader())->load($projectRoot)->basePath(); }
            catch (Throwable) { throw new BlogException(BlogException::STORAGE_UNAVAILABLE); }
            if ($path === $privatePrefix || str_starts_with($path, rtrim($privatePrefix,'/').'/')) throw new BlogException(BlogException::SLUG_CONFLICT);
            foreach (array_merge($config->publicIndex()->categoryArchives()->toArray(), $config->publicIndex()->tagArchives()->toArray()) as $archive) {
                if (rtrim($archive['path'],'/') === rtrim($path,'/') || str_starts_with($path,rtrim($archive['path'],'/').'/')) throw new BlogException(BlogException::SLUG_CONFLICT);
            }
        }

        try {
            $assessment = $this->inspector->inspect($projectRoot, $path);
        } catch (Throwable) {
            throw new BlogException(BlogException::STORAGE_UNAVAILABLE);
        }
        if (!$assessment['complete']) {
            throw new BlogException(BlogException::STORAGE_UNAVAILABLE);
        }
        foreach ($assessment['collisions'] as $collision) {
            if (rtrim($config->publicLookupPath($collision['route']), '/') === rtrim($config->publicLookupPath($path), '/')) {
                throw new BlogException(BlogException::SLUG_CONFLICT);
            }
        }

        $publicTarget = rtrim($projectRoot, '/\\') . '/public' . $path;
        if (file_exists($publicTarget) || is_link($publicTarget)) {
            throw new BlogException(BlogException::SLUG_CONFLICT);
        }
    }
}
