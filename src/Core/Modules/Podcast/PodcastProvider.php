<?php

declare(strict_types=1);

namespace App\Core\Modules\Podcast;

use App\Core\Http\PrivateRouteTransportPolicy;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\ModuleProjectProviderInterface;
use App\Core\Modules\ModuleRouteProviderInterface;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\ModuleWebAdminNavigationBadgeProviderInterface;
use App\Core\Routing\ModuleRouteCollection;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;
use App\Core\WebAdmin\Http\WebAdminHttpResponseFactory;
use App\Core\WebAdmin\Http\WebAdminHttpRuntimeFactory;
use App\Core\WebAdmin\Http\WebAdminHttpRuntimeFactoryInterface;
use App\Core\WebAdmin\Http\WebAdminUi;
use App\Core\WebAdmin\Media\Http\WebAdminMediaHttpRuntimeFactory;
use App\Core\WebAdmin\Media\Http\WebAdminMediaHttpRuntimeFactoryInterface;
use App\Core\WebAdmin\Media\MediaService;
use App\Core\WebAdmin\Navigation\WebAdminNavigationBadge;
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;
use App\Core\WebAdmin\Routing\WebAdminRoutePolicy;
use App\Core\WebAdmin\Security\SecureTokenGenerator;
use App\Core\Podcast\Podcast;
use Throwable;

final class PodcastProvider implements ModuleProjectProviderInterface, ModuleRouteProviderInterface, ModuleWebAdminNavigationBadgeProviderInterface
{
    public function __construct(
        private readonly WebAdminHttpRuntimeFactoryInterface $factory = new WebAdminHttpRuntimeFactory(),
        private readonly PrivateRouteTransportPolicy $transport = new PrivateRouteTransportPolicy(),
        private readonly WebAdminMediaHttpRuntimeFactoryInterface $media = new WebAdminMediaHttpRuntimeFactory()
    ) {
    }

    public static function moduleId(): string
    {
        return 'podcast';
    }

    public static function availableIn(string $projectRoot): bool
    {
        $path = $projectRoot . '/App/config/podcast.php';
        return is_file($path) && !is_link($path);
    }

    public function webAdminNavigationItem(): WebAdminNavigationItem
    {
        return new WebAdminNavigationItem('podcast', WebAdminUi::text('Podcast', 'Irratia'), '/podcast', 'webadmin.access', 'webadmin');
    }

    public function webAdminNavigationBadge(ModuleRuntimeContext $context): ?WebAdminNavigationBadge
    {
        try {
            if (!self::availableIn($context->projectRoot()) || !Podcast::inSchool($context)) return null;
            $num = Podcast::store($context)?->reviewCount() ?? 0;
            return $num ? new WebAdminNavigationBadge(
                $num, WebAdminUi::text($num . ' por revisar', $num . ' berrikusteko')
            ) : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function registerRoutes(ModuleRouteCollection $routes, ModuleRuntimeContext $context): void
    {
        if (!$context->environmentIsUsable() || !self::availableIn($context->projectRoot())) {
            return;
        }
        try {
            $config = (new WebAdminConfigLoader())->load($context->projectRoot(), $context->environment());
            $base = (new WebAdminRoutePolicy())->resolve($context->projectRoot(), $config->basePath(), $context->languages())->registeredPath();
            if ($base === null) {
                return;
            }
            if ($base !== $config->basePath()) {
                $config = $config->withBasePath($base);
            }
            $prefix = $base . '/podcast';
            $missing = static fn(Request $r): Response => Podcast::response(404);
            $method = static fn(Request $r, array $allowed): Response => Podcast::response(405)
                ->withAddedHeader('Allow', implode(', ', $allowed));
            $routes->claimChildPrefix('podcast', 'webadmin', $base, $prefix, $missing, $method);
            $routes->claimPrefix('podcast', '/podcast',
                fn(Request $r): Response => $this->handle('reader', $r, $context, $config), $method);
            $routes->add('podcast', 'GET', $prefix,
                fn(Request $r): Response => $this->handle('admin', $r, $context, $config));
            $routes->add('podcast', 'GET', $prefix . '/', static fn(Request $r): Response =>
                Podcast::response(301)->withAddedHeader('Location', $prefix));
            foreach (['GET', 'POST'] as $verb) {
                $routes->add('podcast', $verb, $prefix . '/api',
                    fn(Request $r): Response => $this->handle('api', $r, $context, $config));
            }
        } catch (Throwable) {
            // A disabled or misconfigured installation cannot take over another module.
        }
    }

    private function handle(string $action, Request $request, ModuleRuntimeContext $context, WebAdminConfig $config): Response
    {
        try {
            if (!$request->isValid()) return Podcast::response(400);
            $media = fn(): MediaService => $this->media->create($context, $config)->media();
            if ($action === 'reader' && $request->path() !== '/podcast/studio') {
                return (new Podcast($context, $config->basePath(), $media))->reader($request);
            }
            if (!$this->transport->accepts($request, $context->environment())) return Podcast::response(400);
            if ($action === 'reader') {
                return (new Podcast($context, $config->basePath(), $media))->reader($request);
            }
            $token = $request->cookie($config->cookieName());
            $csrf = null;
            if (is_string($token) && (new SecureTokenGenerator())->hasValidFormat($token)) {
                $admin = $this->factory->create($context, $config);
                $auth = $admin->authentication();
                $person = $auth->resolveAuthenticatedSession($token);
                if ($person && $admin->authorization()->mayAccessWebAdmin($token)) {
                    $csrf = $auth->authenticatedCsrfToken($token);
                }
            }
            if (!$csrf) {
                if ($action === 'api') {
                    return Podcast::response(401, '{"error":"expired"}', 'application/json; charset=utf-8');
                }
                $base = $config->basePath();
                return (new WebAdminHttpResponseFactory($config))->redirect($base . '/login')
                    ->withAddedHeader('Set-Cookie', 'LS_PODCAST_RETURN=1; Path=' . $base
                        . '; Max-Age=300; HttpOnly; SameSite=Lax' . ($request->isSecureTransport() ? '; Secure' : ''));
            }
            if ($action === 'admin') {
                return (new Podcast($context, $config->basePath(), $media))->studio(
                    $request, 'admin', WebAdminUi::text('es', 'eu')
                );
            }
            $coversAllowed = $admin->authorization()->hasCapability($token, MediaService::VIEW_CAPABILITY);
            return (new Podcast($context, $config->basePath(), $media))->api($request, [
                'role' => 'admin',
                'id' => $person->userPublicId(),
                'media' => $coversAllowed,
                'languages' => $context->languages() ?: ['es'],
                'idleSeconds' => max(1, min($person->idleExpiresAt()->getTimestamp(),
                    $person->absoluteExpiresAt()->getTimestamp()) - time()),
            ], $csrf->csrfToken());
        } catch (Throwable) {
            return Podcast::response(503);
        }
    }
}
