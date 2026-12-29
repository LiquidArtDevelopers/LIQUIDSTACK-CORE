<?php

declare(strict_types=1);

namespace App\Core\Modules\WebAdmin;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\ModulePreBootstrapPublicRoutePrefixProviderInterface;
use App\Core\Modules\ModuleProjectProviderInterface;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Routing\ModulePublicRouteCollection;
use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;
use App\Core\WebAdmin\SchoolDocuments\PublishedSchoolDocuments;
use App\Core\WebAdmin\SchoolDocuments\SchoolDocumentStore;
use Throwable;

/** Deliver verified current files before the legacy application creates its session. */
final class WebAdminSchoolDocumentsPublicProvider implements ModuleProjectProviderInterface, ModulePreBootstrapPublicRoutePrefixProviderInterface
{
    public static function moduleId(): string
    {
        return 'webadmin';
    }

    public static function availableIn(string $projectRoot): bool
    {
        return PublishedSchoolDocuments::kinds($projectRoot) !== [];
    }

    public static function publicRoutePrefixes(ModuleRuntimeContext $context): array
    {
        if (!$context->environmentIsUsable() || !self::availableIn($context->projectRoot())) {
            return [];
        }
        try {
            $prefix = PublishedSchoolDocuments::PREFIX;
            $base = (new WebAdminConfigLoader())->load($context->projectRoot(), $context->environment())->basePath();
            return str_starts_with($prefix . '/', $base . '/') || str_starts_with($base . '/', $prefix . '/') ? [] : [$prefix];
        } catch (Throwable) {
            return [];
        }
    }

    public static function preBootstrapPublicRoutePrefixes(ModuleRuntimeContext $context): array
    {
        return self::publicRoutePrefixes($context);
    }

    public function registerPublicRoutes(ModulePublicRouteCollection $routes, ModuleRuntimeContext $context): void
    {
        foreach (self::publicRoutePrefixes($context) as $prefix) {
            $routes->addGet('webadmin', $prefix, static function (Request $request) use ($context, $prefix): Response {
                $headers = [
                    'Cache-Control' => 'no-store',
                    'X-Content-Type-Options' => 'nosniff',
                    'X-Robots-Tag' => 'noindex, nofollow',
                    'Cross-Origin-Resource-Policy' => 'same-origin',
                    'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'; sandbox",
                    'Referrer-Policy' => 'no-referrer',
                ];
                $missing = new Response(404, '', $headers);
                if (!$request->isValid() || $request->queryParams() !== []
                    || !preg_match('~\A' . preg_quote($prefix, '~') . '/(20\d\d)/(calendar|hh|lh)/([0-9a-f]{64})/(open|download)\.pdf\z~', $request->path(), $m)) {
                    return $missing;
                }
                try {
                    $store = new SchoolDocumentStore($context->projectRoot(), $context->environment());
                    if (!isset($store->kinds[$m[2]])) {
                        return $missing;
                    }
                    $data = $store->read((int) $m[1], $m[2], true);
                    if (!isset($data['pdf']) || !hash_equals($data['sha256'], $m[3])) {
                        return $missing;
                    }
                    $filename = $m[2] . '-' . $m[1] . '-' . ((int) $m[1] + 1) . '.pdf';
                    $disposition = $m[4] === 'open' ? 'inline' : 'attachment';
                    return new Response(200, $request->method() === 'HEAD' ? '' : $data['pdf'], $headers + [
                        'Content-Type' => 'application/pdf',
                        'Content-Length' => (string) $data['bytes'],
                        'Content-Disposition' => $disposition . '; filename="' . $filename . '"',
                    ]);
                } catch (Throwable) {
                    return new Response(503, '', $headers);
                }
            });
        }
    }
}
