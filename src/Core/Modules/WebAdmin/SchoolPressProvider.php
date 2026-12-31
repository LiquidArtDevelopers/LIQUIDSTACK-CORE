<?php

declare(strict_types=1);

namespace App\Core\Modules\WebAdmin;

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
use App\Core\SchoolPress\SchoolPress;
use App\Core\SchoolPress\RequestError;
use Throwable;

final class SchoolPressProvider implements ModuleProjectProviderInterface, ModuleRouteProviderInterface, ModuleWebAdminNavigationBadgeProviderInterface
{
    public function __construct(
        private readonly WebAdminHttpRuntimeFactoryInterface $factory = new WebAdminHttpRuntimeFactory(),
        private readonly PrivateRouteTransportPolicy $transport = new PrivateRouteTransportPolicy(),
        private readonly WebAdminMediaHttpRuntimeFactoryInterface $media = new WebAdminMediaHttpRuntimeFactory()
    ) {
    }

    public static function moduleId(): string
    {
        return 'webadmin';
    }

    public static function availableIn(string $projectRoot): bool
    {
        $path = $projectRoot . '/App/config/schoolpress.php';
        return is_file($path) && !is_link($path);
    }

    public function webAdminNavigationItem(): WebAdminNavigationItem
    {
        return new WebAdminNavigationItem('webadmin', WebAdminUi::text('Periódico escolar', 'Eskolako egunkaria'), '/schoolpress', 'webadmin.access');
    }

    public function webAdminNavigationBadge(ModuleRuntimeContext $context): ?WebAdminNavigationBadge
    {
        if (!self::availableIn($context->projectRoot())) return null;
        $pending = SchoolPress::pendingReviews($context);
        if ($pending === null) return null;

        $stories = $pending['stories'];
        $issues = $pending['issues'];
        $parts = [];
        if ($stories > 0) $parts[] = WebAdminUi::text($stories === 1 ? '1 texto' : $stories . ' textos', $stories === 1 ? 'Testu bat' : $stories . ' testu');
        if ($issues > 0) $parts[] = WebAdminUi::text($issues === 1 ? '1 número' : $issues . ' números', $issues === 1 ? 'zenbaki bat' : $issues . ' zenbaki');
        return $parts === [] ? null : new WebAdminNavigationBadge(
            $stories + $issues, ucfirst(implode(WebAdminUi::text(' y ', ' eta '), $parts)) . WebAdminUi::text(' por revisar', ' berrikusteko')
        );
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
            $prefix = $base . '/schoolpress';
            $missing = static fn(Request $r): Response => SchoolPress::response(404);
            $method = static fn(Request $r, array $allowed): Response => SchoolPress::response(405)
                ->withAddedHeader('Allow', implode(', ', $allowed));
            $routes->claimChildPrefix('webadmin', 'webadmin', $base, $prefix, $missing, $method);
            $routes->claimPrefix('webadmin', '/egunkaria',
                fn(Request $r): Response => $this->handle('reader', $r, $context, $config), $method);
            foreach ([$prefix => 'teacher', '/egunkaria/ikasleak' => 'pupil'] as $path => $role) {
                $routes->add('webadmin', 'GET', $path . ($role === 'teacher' ? '' : '/'),
                    fn(Request $r): Response => $this->handle($role, $r, $context, $config));
                foreach (['GET', 'POST'] as $verb) {
                    $routes->add('webadmin', $verb, $path . '/api',
                        fn(Request $r): Response => $this->handle($role . '-api', $r, $context, $config));
                }
            }
            $routes->add('webadmin', 'GET', '/egunkaria/ikasleak', static fn(Request $r): Response =>
                SchoolPress::response(301)->withAddedHeader('Location', '/egunkaria/ikasleak/'));
            $routes->add('webadmin', 'GET', $prefix . '/', static fn(Request $r): Response =>
                SchoolPress::response(301)->withAddedHeader('Location', $prefix));
        } catch (Throwable) {
            // Invalid or colliding project configuration cannot override another module.
        }
    }

    private function handle(string $action, Request $request, ModuleRuntimeContext $context, WebAdminConfig $config): Response
    {
        try {
            if (!$request->isValid()) return SchoolPress::response(400);
            // Only a used or requested album needs the optional Media runtime.
            $press = new SchoolPress($context, fn(): MediaService => $this->media->create($context, $config)->media());
            if ($action === 'reader') return $press->reader($request);
            if (!$this->transport->accepts($request, $context->environment())) return SchoolPress::response(400);
            if ($action === 'pupil') return $press->studio(pupilEntry: true);
            if ($action === 'pupil-api') return $press->api($request);
            $token = $request->cookie($config->cookieName());
            $csrf = null;
            if (is_string($token) && (new SecureTokenGenerator())->hasValidFormat($token)) {
                $admin = $this->factory->create($context, $config);
                // Watching a colleague work is passive. Resolve the current capability on
                // every read, without minting a token or touching WebAdmin idle expiry.
                if ($action === 'teacher-api' && $request->method() === 'GET'
                    && array_key_exists('watch', $request->queryParams())) {
                    if (!$admin->authorization()->mayAccessWebAdmin($token)) {
                        return SchoolPress::response(401, '{"error":"expired"}', 'application/json; charset=utf-8');
                    }
                    return $press->api($request, ['actor'=>'teacher']);
                }
                $auth = $admin->authentication();
                $person = $auth->resolveAuthenticatedSession($token);
                if ($person && $admin->authorization()->mayAccessWebAdmin($token)) {
                    $csrf = $auth->authenticatedCsrfToken($token);
                }
            }
            if (!$csrf) {
                if ($action === 'teacher-api') {
                    return SchoolPress::response(401, '{"error":"expired"}', 'application/json; charset=utf-8');
                }
                $base = $config->basePath();
                return (new WebAdminHttpResponseFactory($config))->redirect($base . '/login')
                    ->withAddedHeader('Set-Cookie', 'LS_PRESS_RETURN=1; Path=' . $base
                        . '; Max-Age=300; HttpOnly; SameSite=Lax' . ($request->isSecureTransport() ? '; Secure' : ''));
            }
            if ($action === 'teacher') return $press->studio(teacherEntry: true);
            return $press->api($request, [
                'actor' => 'teacher', 'epoch' => 1, 'csrf' => $csrf->csrfToken(),
                // Solo en una importación con CSRF válido. No consultar ni bloquear roles en lecturas ordinarias.
                'canImportStory' => static fn(): bool => in_array(
                    $admin->userManagement()->managementRole($token), ['site_admin', 'system_superadmin'], true
                ),
                'canManagePhotos' => $admin->authorization()->hasCapability($token, MediaService::VIEW_CAPABILITY),
                'issueId' => (int) $request->header('X-Issue') ?: null,
                'name' => trim((string) $person->displayName()) ?: 'Irakaslea',
                'userId' => $person->userPublicId(),
                'idleSeconds' => max(1, min($person->idleExpiresAt()->getTimestamp(),
                    $person->absoluteExpiresAt()->getTimestamp()) - time()),
            ]);
        } catch (RequestError $e) {
            return SchoolPress::response($e->getCode(), 'Zenbaki hau ez dago eskuragarri.');
        } catch (Throwable) {
            return SchoolPress::response(503, 'Ezin izan dugu egunkaria ireki. Saiatu berriro.');
        }
    }
}
