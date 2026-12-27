<?php

declare(strict_types=1);

namespace App\Core\Modules\WebAdmin;

use App\Core\Environment\ProjectRuntimeProfile;
use App\Core\Http\PrivateRouteTransportPolicy;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\ModuleProjectProviderInterface;
use App\Core\Modules\ModuleRouteProviderInterface;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\ModuleWebAdminNavigationProviderInterface;
use App\Core\Routing\ModuleRouteCollection;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;
use App\Core\WebAdmin\Http\WebAdminHttpResponseFactory;
use App\Core\WebAdmin\Http\WebAdminHttpRuntimeFactory;
use App\Core\WebAdmin\Http\WebAdminHttpRuntimeFactoryInterface;
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;
use App\Core\WebAdmin\Routing\WebAdminRoutePolicy;
use App\Core\WebAdmin\Security\SecureTokenGenerator;
use App\Core\WebAdmin\Social\SocialController;
use App\Core\WebAdmin\Social\SocialRequestPolicy;
use App\Core\WebAdmin\Social\SocialStore;
use App\Core\WebAdmin\Social\SocialView;
use Throwable;

/** An opt-in WebAdmin screen, including its private, same-origin OAuth return. */
final class WebAdminSocialProvider implements ModuleProjectProviderInterface, ModuleRouteProviderInterface, ModuleWebAdminNavigationProviderInterface
{
    public function __construct(
        private readonly WebAdminHttpRuntimeFactoryInterface $runtimeFactory = new WebAdminHttpRuntimeFactory(),
        private readonly PrivateRouteTransportPolicy $transport = new PrivateRouteTransportPolicy()
    ) {
    }

    public static function moduleId(): string
    {
        return 'webadmin';
    }

    public static function availableIn(string $projectRoot): bool
    {
        try {
            return SocialStore::enabled($projectRoot);
        } catch (Throwable) {
            return false;
        }
    }

    public function webAdminNavigationItem(): WebAdminNavigationItem
    {
        return new WebAdminNavigationItem('webadmin', 'Redes sociales', '/social', SocialController::CAPABILITY);
    }

    public function registerRoutes(ModuleRouteCollection $routes, ModuleRuntimeContext $context): void
    {
        if (!self::availableIn($context->projectRoot())) {
            return;
        }
        try {
            $config = (new WebAdminConfigLoader())->load($context->projectRoot(), $context->environment());
            $base = (new WebAdminRoutePolicy())->resolve($context->projectRoot(), $config->basePath(), $context->languages())->registeredPath();
            if ($base === null) {
                return;
            }
            if ($config->basePath() !== $base) {
                $config = $config->withBasePath($base);
            }
            $responses = new WebAdminHttpResponseFactory($config);
            $prefix = $base . '/social';
            $routes->claimChildPrefix('webadmin', 'webadmin', $base, $prefix,
                static fn(Request $request): Response => $responses->plain(404, 'Not found'),
                static fn(Request $request, array $allowed = []): Response => $responses->plain(405, 'Method not allowed')->withAddedHeader('Allow', implode(', ', $allowed))
            );
            $routes->add('webadmin', 'GET', $prefix,
                fn(Request $request): Response => $this->handle('index', $request, $context, $config));
            $routes->add('webadmin', 'GET', $prefix . '/callback',
                fn(Request $request): Response => $this->handle('return', $request, $context, $config));
            foreach (['save', 'connect', 'confirm', 'callback', 'disconnect', 'sync'] as $action) {
                $routes->add('webadmin', 'POST', $prefix . '/' . $action,
                    fn(Request $request): Response => $this->handle($action, $request, $context, $config));
            }
        } catch (Throwable) {
            // Registration must not take over a conflicting route.
        }
    }

    private function handle(string $action, Request $request, ModuleRuntimeContext $context, WebAdminConfig $config): Response
    {
        $responses = new WebAdminHttpResponseFactory($config);
        $bad = $responses->plain(400, 'Solicitud no válida.');
        if (!$this->transport->accepts($request, $context->environment()) || !(new SocialRequestPolicy())->accepts($action, $request)) {
            return $bad;
        }
        if ($request->method() === 'POST') {
            try {
                if ($request->header('Origin') !== ProjectRuntimeProfile::fromEnvironment($context->environment())->origin()) {
                    return $bad;
                }
            } catch (Throwable) {
                return $bad;
            }
        }
        $path = $config->basePath() . '/social';
        // SameSite=Strict withholds the admin SID on Instagram's redirect.
        // Never read or change private data here. Only a same-origin POST can continue.
        if ($action === 'return') {
            return $responses->html(200, (new SocialView())->bridge($path, $request->queryParams()), ['Referrer-Policy' => 'origin']);
        }
        $sid = $request->cookie($config->cookieName());
        if (!is_string($sid) || !(new SecureTokenGenerator())->hasValidFormat($sid)) {
            return $responses->redirect($config->basePath() . '/login');
        }
        try {
            $runtime = $this->runtimeFactory->create($context, $config);
            $store = new SocialStore($context->projectRoot(), $context->environment(), $path . '/callback');
            return (new SocialController($runtime, $store, $responses))->handle($action, $request, $sid);
        } catch (Throwable) {
            return $responses->plain(503, 'Redes sociales no está disponible. Comprueba la configuración y el almacenamiento privado.');
        }
    }
}
