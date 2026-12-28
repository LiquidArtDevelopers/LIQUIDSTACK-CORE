<?php
declare(strict_types=1);

namespace App\Core\Seo;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Routing\ModulePublicRouteDispatcher;
use App\Core\Support\Paths;
use RuntimeException;
use Throwable;

/** Resolves only declared XML paths before the consumer starts its PHP session. */
final class SitemapEndpoint
{
    public static function dispatch(
        Request $request, ModuleRuntimeContext $ctx, ModulePublicRouteDispatcher $modules, ?string $coreRoot = null
    ): ?Response {
        $path = $request->path();
        if (!$request->hasValidPath() || !str_ends_with($path, '.xml')) return null;
        try {
            $settings = SitemapPlan::settings($ctx->projectRoot());
            if (($settings['mode'] ?? null) !== 'auto') return null;
            $plan = SitemapPlan::create($ctx, $settings, $coreRoot);
            $target = $plan->aliases[$path] ?? $path;
            $index = $target === $plan->index;
            if (in_array($path, $plan->disabled, true) || (!$plan->publish && ($index || isset($plan->paths[$target])))) {
                return new Response(404, '', ['X-Robots-Tag' => 'noindex', 'Cache-Control' => 'no-store']);
            }
            $custom = isset($plan->providers[$path]);
            $filtered = $plan->omit && isset($plan->paths[$path]) && $plan->paths[$path] !== 'static';
            if (!$index && !$custom && !$filtered && $path === $target) return null;
            if (!in_array($request->method(), ['GET','HEAD'], true)) return new Response(405, '', ['Allow'=>'GET, HEAD']);
            if (!$ctx->environmentIsUsable()) throw new RuntimeException('sitemap.invalid_environment');
            $env = $ctx->environment();
            if (filter_var($env['DEV_MODE'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                if ($index) return new Response(404, '', ['X-Robots-Tag'=>'noindex']);
                return self::xml($request, SitemapPublication::collection('', []))->withAddedHeader('X-Robots-Tag','noindex');
            }
            $origin = SitemapIndex::origin($env['RAIZ'] ?? '');
            $sources = [];
            foreach ($plan->paths as $endpoint => $type) {
                $sources[$endpoint] = static function () use ($type, $endpoint, $plan, $ctx, $modules, $origin): string {
                    if ($type === 'static' || $type === 'file') {
                        $root = Paths::publicPathForProject($ctx->projectRoot(), $ctx->environment());
                        $file = $root . $endpoint;
                        if (!is_file($file) || is_link($file) || !is_readable($file) || filesize($file) > 52428800) {
                            throw new RuntimeException('sitemap.missing_file');
                        }
                        $xml = file_get_contents($file);
                    } elseif ($type === 'provider') {
                        $items = ($plan->providers[$endpoint])($ctx);
                        $xml = is_string($items) ? $items : SitemapPublication::collection($origin, $items);
                    } else {
                        // Reuse public visibility, cache and module failure policy. Never loop back over HTTP.
                        $get = Request::fromServer(['REQUEST_METHOD'=>'GET', 'REQUEST_URI'=>$endpoint, 'HTTPS'=>'on',
                            'HTTP_HOST'=>parse_url($origin, PHP_URL_HOST)]);
                        $response = $modules->dispatchBeforeLegacy($get);
                        if ($response?->status() !== 200) throw new RuntimeException('sitemap.module_unavailable');
                        $xml = $response->body();
                    }
                    return SitemapPublication::filter($origin, $xml, $plan->omit);
                };
            }
            if ($index) return self::xml($request, SitemapPublication::index($origin, $target, $sources));
            $xml = $sources[$target]();
            SitemapPublication::locations($origin, $xml);
            return self::xml($request, $xml);
        } catch (Throwable $e) {
            error_log('sitemap.unavailable ' . $e::class . ' ' . (str_starts_with($e->getMessage(), 'sitemap.') ? $e->getMessage() : 'source'));
            // Never replace a failed source with a successful but incomplete index.
            return new Response(503, '', ['Cache-Control'=>'no-store', 'Retry-After'=>'300']);
        }
    }

    private static function xml(Request $request, string $xml): Response
    {
        $etag = '"' . hash('sha256', $xml) . '"';
        $headers = ['Content-Type'=>'application/xml; charset=UTF-8', 'Cache-Control'=>'public, no-cache, must-revalidate',
            'ETag'=>$etag, 'X-Content-Type-Options'=>'nosniff'];
        foreach (explode(',', $request->header('if-none-match', '')) as $tag) {
            if (in_array(trim($tag), ['*', $etag, 'W/' . $etag], true)) return new Response(304, '', $headers);
        }
        return new Response(200, $request->method() === 'HEAD' ? '' : $xml, $headers + ['Content-Length'=>(string)strlen($xml)]);
    }
}
