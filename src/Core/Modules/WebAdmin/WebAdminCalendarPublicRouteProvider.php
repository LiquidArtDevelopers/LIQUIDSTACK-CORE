<?php
declare(strict_types=1);
namespace App\Core\Modules\WebAdmin;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\ModulePreBootstrapPublicRoutePrefixProviderInterface;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Routing\ModulePublicRouteCollection;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicBootstrap;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicConfigLoader;
use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;

use App\Core\Modules\ModulePreBootstrapPublicRouteProviderInterface;
use App\Core\WebAdmin\Calendar\Public\CalendarSitemap;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicSecurity;

final class WebAdminCalendarPublicRouteProvider implements ModulePreBootstrapPublicRoutePrefixProviderInterface, ModulePreBootstrapPublicRouteProviderInterface
{
    private ?CalendarPublicBootstrap $runtime=null;
    public static function moduleId():string{return 'webadmin';}
    public static function publicRoutePrefixes(ModuleRuntimeContext $context):array
    {
        try{return (new CalendarPublicConfigLoader())->load($context->projectRoot(),$context->languages(),$context->environment())->prefixes();}catch(\Throwable){return [];}
    }
    public static function preBootstrapPublicRoutePaths(ModuleRuntimeContext $context): array
    {
        try {
            $config = (new CalendarPublicConfigLoader())->load($context->projectRoot(), $context->languages(), $context->environment());
            return $config->sitemapPath() !== null ? [$config->sitemapPath()] : [];
        } catch (\Throwable) {
            return [];
        }
    }

    public static function preBootstrapPublicRoutePrefixes(ModuleRuntimeContext $context):array
    {
        // HTML uses the standard public shell after the project route map exists.
        // Media is the only side-effect-free infrastructure prefix resolved early.
        try{$config=(new CalendarPublicConfigLoader())->load($context->projectRoot(),$context->languages(),$context->environment());return $config->enabled()?[$config->mediaPrefix()]:[];}catch(\Throwable){return [];}
    }
    public function registerPublicRoutes(ModulePublicRouteCollection $routes,ModuleRuntimeContext $context):void
    {
        $config=(new CalendarPublicConfigLoader())->load($context->projectRoot(),$context->languages(),$context->environment());$admin=(new WebAdminConfigLoader())->load($context->projectRoot(),$context->environment())->basePath();
        foreach($config->prefixes() as $prefix){if($prefix===$admin||str_starts_with($prefix,$admin.'/')||str_starts_with($admin,$prefix.'/'))throw new \RuntimeException('calendar.public.private_route_collision');
            if ($prefix === $config->sitemapPath()) {
                $routes->addGet('webadmin', $prefix, static function (Request $request) use ($prefix, $context, $config): ?Response {
                    if ($request->path() !== $prefix) return null;
                    try {
                        $xml = CalendarSitemap::current($context)->render();
                        $headers = ['Content-Type' => 'application/xml; charset=utf-8', 'Cache-Control' => 'no-cache, must-revalidate'];
                        if ((new CalendarPublicSecurity($context->environment(), $config))->noindex) {
                            $headers['X-Robots-Tag'] = 'noindex, nofollow';
                        }
                        return new Response(200, $request->method() === 'HEAD' ? '' : $xml, $headers);
                    } catch (\Throwable) {
                        return new Response(503, 'Service unavailable', ['Cache-Control' => 'no-store', 'Retry-After' => '300']);
                    }
                });
                continue;
            }
            $routes->addGet('webadmin',$prefix,function(Request $request)use($context,$config):?Response{try{$this->runtime??=CalendarPublicBootstrap::current($context,$config);return $this->runtime->handle($request);}catch(\Throwable){return new Response(503,'Service unavailable',['Content-Type'=>'text/plain; charset=utf-8','Cache-Control'=>'no-store']);}});
        }
    }
}
