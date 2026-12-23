<?php

declare(strict_types=1);

namespace App\Core\Modules\Blog;

use App\Core\Blog\Configuration\BlogConfigLoader;
use App\Core\Blog\Http\BlogPublicHttpController;
use App\Core\Blog\Http\BlogPublicHtmlRenderer;
use App\Core\Blog\Http\BlogPublicMediaHttpResponseFactory;
use App\Core\Blog\Http\BlogPublicHttpRuntimeFactory;
use App\Core\Blog\Http\BlogPublicHttpRuntimeFactoryInterface;
use App\Core\Blog\PublicDelivery\BlogPublicMediaRoute;
use App\Core\Blog\Sitemap\Delivery\BlogSitemapDeliveryFactory;
use App\Core\Blog\Sitemap\Delivery\BlogSitemapDeliveryFactoryInterface;
use App\Core\Blog\Sitemap\Delivery\BlogSitemapHttpController;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\ModulePublicRouteProviderInterface;
use App\Core\Modules\ModulePreBootstrapPublicRouteProviderInterface;
use App\Core\Modules\ModulePreBootstrapPublicRoutePrefixProviderInterface;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Routing\ModulePublicRouteCollection;
use Throwable;
use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;
use App\Core\Blog\Configuration\BlogConfigException;

final class BlogPublicRouteProvider implements
    ModulePublicRouteProviderInterface,
    ModulePreBootstrapPublicRouteProviderInterface,
    ModulePreBootstrapPublicRoutePrefixProviderInterface
{
    private ?BlogPublicHttpController $controller = null;
    private ?BlogSitemapHttpController $sitemapController = null;
    private ?ModuleRuntimeContext $context = null;
    private ?\App\Core\Blog\Configuration\BlogConfig $config = null;
    private readonly BlogSitemapDeliveryFactoryInterface
        $sitemapDeliveryFactory;
    private readonly bool $useDedicatedSitemapDelivery;

    public function __construct(
        private readonly BlogPublicHttpRuntimeFactoryInterface $runtimeFactory =
            new BlogPublicHttpRuntimeFactory(),
        private readonly BlogConfigLoader $configLoader =
            new BlogConfigLoader(),
        private readonly BlogPublicMediaHttpResponseFactory
            $mediaResponseFactory = new BlogPublicMediaHttpResponseFactory(),
        ?BlogSitemapDeliveryFactoryInterface $sitemapDeliveryFactory = null
    ) {
        $this->sitemapDeliveryFactory = $sitemapDeliveryFactory
            ?? new BlogSitemapDeliveryFactory();
        // Existing injected public-runtime doubles retain their old contract.
        $this->useDedicatedSitemapDelivery =
            $sitemapDeliveryFactory !== null
            || $runtimeFactory instanceof BlogPublicHttpRuntimeFactory;
    }

    public static function moduleId(): string
    {
        return 'blog';
    }

    /** @return list<string> */
    public static function publicRoutePrefixes(
        ModuleRuntimeContext $context
    ): array {
        try {
            $config = (new BlogConfigLoader())->load(
                $context->projectRoot(),
                $context->languages(),
                $context->environment()
            );

            return array_values(array_unique(array_merge(
                array_values($config->publicPaths()),
                $config->externalArticlePaths()->prefixes(),
                [
                    $config->sitemapPath(),
                    BlogPublicMediaRoute::PREFIX,
                ]
            )));
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<string> */
    public static function preBootstrapPublicRoutePaths(
        ModuleRuntimeContext $context
    ): array {
        try {
            $config = (new BlogConfigLoader())->load(
                $context->projectRoot(),
                $context->languages(),
                $context->environment()
            );

            return [$config->sitemapPath()];
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<string> */
    public static function preBootstrapPublicRoutePrefixes(
        ModuleRuntimeContext $context
    ): array {
        return [BlogPublicMediaRoute::PREFIX];
    }

    public function registerPublicRoutes(
        ModulePublicRouteCollection $routes,
        ModuleRuntimeContext $context
    ): void {
        $config = $this->configLoader->load(
            $context->projectRoot(),
            $context->languages(),
            $context->environment()
        );
        $this->context = $context;
        $this->config = $config;
        if ($config->externalArticlePaths()->toArray() !== []) {
            $privatePrefix = (new WebAdminConfigLoader())->load($context->projectRoot(), $context->environment())->basePath();
            foreach ($config->externalArticlePaths()->routes() as $external) {
                if (rtrim($external['path'],'/') === $privatePrefix || str_starts_with($external['path'],rtrim($privatePrefix,'/').'/')) {
                    throw new BlogConfigException('config.webadmin_route_collision','external_article_paths');
                }
            }
        }

        foreach ($config->publicPaths() as $locale => $base) {
            $routes->addGet(
                self::moduleId(),
                $base,
                fn (Request $request): ?Response =>
                    $this->article($request, $locale, $base)
            );
        }
        foreach ($config->externalArticlePaths()->routes() as $external) {
            $prefix = rtrim($external['path'], '/');
            if (in_array($prefix, $config->publicPaths(), true)) continue;
            $routes->addGet(self::moduleId(), $prefix,
                function (Request $request) use ($external): ?Response {
                    if (rtrim($request->path(), '/') !== rtrim($external['path'], '/')) return null;
                    $response = $this->controller()->article($external['locale'], $external['slug']);
                    if ($response?->status() === 200 && $request->path() !== $external['path']) {
                        return new Response(301, '', ['Location'=>$external['path']]);
                    }
                    return $response;
                });
        }
        $routes->addGet(
            self::moduleId(),
            $config->sitemapPath(),
            fn (Request $request): ?Response => $this->sitemap($request)
        );
        $routes->addGet(
            self::moduleId(),
            BlogPublicMediaRoute::PREFIX,
            fn (Request $request): Response => $this->media($request)
        );
    }

    private function article(
        Request $request,
        string $locale,
        string $base
    ): ?Response {
        $path = $this->config?->publicLookupPath($request->path()) ?? $request->path();
        if ($path === $base || !str_starts_with($path, $base . '/')) {
            return null;
        }
        $slug = substr($path, strlen($base) + 1);
        if (
            $slug === ''
            || str_contains($slug, '/')
            || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $slug) !== 1
        ) {
            return null;
        }

        $response = $this->controller()->article($locale, $slug);
        $external = $this->config?->externalArticlePaths()->pathFor($locale, $slug);
        return $response?->status() === 200 && $external !== null && $request->path() !== $external
            ? new Response(301, '', ['Location' => $external]) : $response;
    }

    private function sitemap(Request $request): ?Response
    {
        $context = $this->requiredContext();
        $config = $this->configLoader->load(
            $context->projectRoot(),
            $context->languages(),
            $context->environment()
        );
        if ($request->path() !== $config->sitemapPath()) {
            return null;
        }

        return $this->useDedicatedSitemapDelivery
            ? $this->sitemapController()->handle($request)
            : $this->controller()->sitemap($request);
    }

    private function media(Request $request): Response
    {
        $head = $request->method() === 'HEAD';
        $match = BlogPublicMediaRoute::match($request->path());
        if ($match === null) {
            return $this->mediaResponseFactory->notFound($head);
        }

        return $this->controller()->media(
            $match['public_id'],
            $match['width'],
            $head
        );
    }

    private function controller(): BlogPublicHttpController
    {
        if ($this->controller instanceof BlogPublicHttpController) {
            return $this->controller;
        }

        $runtime = $this->runtimeFactory->create($this->requiredContext());

        return $this->controller = new BlogPublicHttpController(
            $runtime,
            new BlogPublicHtmlRenderer(
                $runtime->config()->publicArticleViewPath()
            ),
            robotsPolicy: $runtime->robotsPolicy()
        );
    }

    private function sitemapController(): BlogSitemapHttpController
    {
        if ($this->sitemapController instanceof BlogSitemapHttpController) {
            return $this->sitemapController;
        }

        return $this->sitemapController = new BlogSitemapHttpController(
            $this->sitemapDeliveryFactory->create($this->requiredContext())
        );
    }

    private function requiredContext(): ModuleRuntimeContext
    {
        if (!$this->context instanceof ModuleRuntimeContext) {
            throw new \RuntimeException('Blog public routes are unavailable.');
        }

        return $this->context;
    }
}
