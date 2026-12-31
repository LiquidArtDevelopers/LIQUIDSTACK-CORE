<?php
declare(strict_types=1);
namespace App\Core\Modules\Accounts;
use App\Core\Accounts\Http\Admin\{AccountsAdminController,AccountsAdminRequestPolicy,AccountsAdminRuntimeFactory,AccountsAdminRuntimeFactoryInterface};
use App\Core\Accounts\Http\AccountsHttpResponseFactory;
use App\Core\Communications\CommunicationsController;
use App\Core\Environment\ProjectRuntimeProfile;
use App\Core\Http\{PrivateRouteTransportPolicy,Request,Response};
use App\Core\Modules\{ModuleRegistry,ModuleRouteProviderInterface,ModuleRuntimeContext};
use App\Core\Routing\ModuleRouteCollection;
use App\Core\WebAdmin\Configuration\{WebAdminConfig,WebAdminConfigLoader};
use App\Core\WebAdmin\Routing\WebAdminRoutePolicy;
use App\Core\WebAdmin\Security\SecureTokenGenerator;
use Throwable;
/** Optional WebAdmin integration. Accounts itself never enables or authenticates as WebAdmin. */
final class AccountsAdminRouteProvider implements ModuleRouteProviderInterface
{
    private ?ModuleRuntimeContext $context = null;
    private ?WebAdminConfig $config = null;
    private ?AccountsAdminController $controller = null;
    public function __construct(private readonly AccountsAdminRuntimeFactoryInterface $factory = new AccountsAdminRuntimeFactory(), private readonly AccountsAdminRequestPolicy $policy = new AccountsAdminRequestPolicy(), private readonly ?string $coreRoot = null) {}
    public static function moduleId(): string { return 'accounts'; }
    public function registerRoutes(ModuleRouteCollection $routes, ModuleRuntimeContext $context): void
    {
        $registry = ModuleRegistry::forProject($context->projectRoot(), $this->coreRoot ?? dirname(__DIR__, 4));
        if (!$registry->isEnabled('accounts') || !$registry->isEnabled('webadmin')) return;
        try {
            $config = (new WebAdminConfigLoader())->load($context->projectRoot(), $context->environment());
            $path = (new WebAdminRoutePolicy())->resolve($context->projectRoot(), $config->basePath(), $context->languages())->registeredPath();
            if ($path === null) return;
            if ($path !== $config->basePath()) $config = $config->withBasePath($path);
            $base = $path . '/accounts';
            $ui = \App\Core\WebAdmin\Http\WebAdminUi::forProject($context->projectRoot(), $path, $context->environment());
            if (CommunicationsNavigationProvider::availableIn($context->projectRoot())) {
                $mail = $path . '/communications';
                $routes->claimPrefix('accounts', $mail, [$this, 'notFound'], [$this, 'methodNotAllowed'], $ui);
                foreach (['GET', 'POST'] as $method) {
                    $routes->add('accounts', $method, $mail, fn(Request $request): Response => $this->handle('communications', $request));
                }
            }
            // This independent native claim also works when Accounts is registered
            // before WebAdmin. The longest matching owner remains explicit.
            $routes->claimPrefix('accounts', $base, [$this, 'notFound'], [$this, 'methodNotAllowed'], $ui);
            $routes->add('accounts', 'POST', $base . '/users/invite', fn(Request $request): Response => $this->handle('invite', $request));
            $routes->add('accounts', 'POST', $base . '/users/alias', fn(Request $request): Response => $this->handle('alias', $request));
            $routes->add('accounts', 'POST', $base . '/users/categories', fn(Request $request): Response => $this->handle('categories', $request));
            $routes->add('accounts', 'POST', $base . '/users/catalog', fn(Request $request): Response => $this->handle('catalog', $request));
            $routes->add('accounts', 'POST', $base . '/users/delete', fn(Request $request): Response => $this->handle('deleteAccount', $request));
            foreach ([['GET', $base, 'index'], ['GET', $base . '/user', 'user'], ['GET', $base . '/roles', 'roles'], ['POST', $base . '/users/roles', 'assign'], ['POST', $base . '/users/permissions', 'direct'], ['POST', $base . '/users/suspend', 'suspend'], ['POST', $base . '/users/resume', 'resume'], ['POST', $base . '/roles/save', 'saveRole'], ['POST', $base . '/roles/delete', 'deleteRole']] as [$method, $route, $operation]) $routes->add('accounts', $method, $route, fn(Request $request): Response => $this->handle($operation, $request));
            $this->context = $context; $this->config = $config;
        } catch (Throwable) { /* A configuration failure never claims an unrelated project route. */ }
    }
    public function notFound(Request $request): Response { return (new AccountsHttpResponseFactory())->plain(404, 'Not found'); }
    public function methodNotAllowed(Request $request, array $allowed = []): Response { return (new AccountsHttpResponseFactory())->plain(405, 'Method not allowed')->withAddedHeader('Allow', implode(', ', $allowed)); }
    private function handle(string $operation, Request $request): Response
    {
        $responses = new AccountsHttpResponseFactory();
        if ($this->context === null || $this->config === null) return $responses->plain(503, 'Gestión de cuentas no disponible.');
        try { $profile = ProjectRuntimeProfile::fromEnvironment($this->context->environment()); }
        catch (Throwable) { return $responses->plain(503, 'Gestión de cuentas no disponible.'); }
        if (!$this->policy->accepts($operation, $request) || $request->header('host') !== $profile->authority() || !(new PrivateRouteTransportPolicy())->accepts($request, $this->context->environment()) || ($request->method() === 'POST' && !$this->policy->sameOrigin($request, $profile->origin(), $profile->authority()))) return $responses->plain(400, 'Bad request');
        $sid = $request->cookie($this->config->cookieName());
        if (!is_string($sid) || !(new SecureTokenGenerator())->hasValidFormat($sid)) return $responses->redirect($this->config->basePath() . '/login');
        try {
            if ($operation === 'communications') {
                $runtime = $this->factory->create($this->context, $this->config);
                return (new CommunicationsController($runtime, $this->context))->handle($request);
            }
            $this->controller ??= new AccountsAdminController($this->factory->create($this->context, $this->config), $this->policy);
            return $this->controller->handle($operation, $request);
        } catch (Throwable) {
            return $this->policy->wantsJson($request) ? $responses->json(503, ['ok' => false, 'message' => 'No se ha podido completar la operación. No se han confirmado los cambios.']) : $responses->plain(503, 'No se ha podido preparar la gestión de cuentas. Comprueba las migraciones y el catálogo de accesos.');
        }
    }
}
