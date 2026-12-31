<?php
declare(strict_types=1);
namespace App\Core\Modules\Accounts;
use App\Core\Accounts\Configuration\{AccountsConfig,AccountsConfigLoader};
use App\Core\Accounts\Http\AccountsLogoutForm;
use App\Core\Accounts\Http\{AccountsHttpController,AccountsHttpResponseFactory,AccountsHttpRuntimeFactory,AccountsHttpRuntimeFactoryInterface,AccountsRequestPolicy};
use App\Core\Environment\ProjectRuntimeProfile;
use App\Core\Http\{PrivateRouteTransportPolicy,Request,Response};
use App\Core\Modules\{ModuleRouteProviderInterface,ModuleRuntimeContext};
use App\Core\Routing\ModuleRouteCollection;
use Throwable;
final class AccountsRouteProvider implements ModuleRouteProviderInterface
{
    private ?ModuleRuntimeContext $context = null;
    private ?AccountsConfig $config = null;
    private ?AccountsHttpController $controller = null;
    public function __construct(private readonly AccountsHttpRuntimeFactoryInterface $runtimeFactory = new AccountsHttpRuntimeFactory(), private readonly AccountsRequestPolicy $requestPolicy = new AccountsRequestPolicy(), private readonly ?string $coreRoot = null) {}
    public static function moduleId(): string { return 'accounts'; }
    public function registerRoutes(ModuleRouteCollection $routes, ModuleRuntimeContext $context): void
    {
        try { $this->config = (new AccountsConfigLoader())->load($context->projectRoot(), $context->environment()); }
        catch (Throwable) { $this->config = null; }
        $this->context = $context;
        $prefix = $this->config?->backendPath() ?? AccountsConfig::DEFAULT_BASE_PATH;
        $routes->claimPrefix('accounts', $prefix, [$this, 'notFound'], [$this, 'methodNotAllowed']);
        foreach (['login', 'recover', 'reset', 'change-password', 'logout'] as $operation) $routes->add('accounts', 'POST', $prefix . '/' . $operation, fn(Request $request): Response => $this->handle($operation, $request));
        foreach (['GET', 'HEAD'] as $method) {
            $routes->add('accounts', $method, $prefix . '/logout-form', fn(Request $request): Response => $this->handle('logout-form', $request));
            $routes->add('accounts', $method, $prefix . '/context', fn(Request $request): Response => $this->handle('context', $request));
            if (is_file($context->projectRoot() . '/App/config/communications.php')) {
                $routes->add('accounts', $method, $prefix . '/publication-image', fn(Request $request): Response => $this->handle('publication-image', $request));
            }
            $routes->add('accounts', $method, $prefix . '/file', fn(Request $request): Response => $this->handle('file', $request));
            foreach (['accounts.js', 'accounts.css', 'publications.css', 'publications.js', 'standalone.js', 'auth02.js'] as $asset) $routes->add('accounts', $method, $prefix . '/assets/' . $asset, fn(Request $request): Response => $this->asset($asset, $request));
        }
    }
    public function notFound(Request $request): Response { return (new AccountsHttpResponseFactory())->plain(404, 'Not found'); }
    public function methodNotAllowed(Request $request, array $allowed = []): Response { return (new AccountsHttpResponseFactory())->plain(405, 'Method not allowed')->withAddedHeader('Allow', implode(', ', $allowed)); }
    private function handle(string $operation, Request $request): Response
    {
        $response = $this->handleOperation($operation, $request);
        return $request->method() === 'HEAD' ? $response->withoutBody() : $response;
    }
    private function handleOperation(string $operation, Request $request): Response
    {
        $responses = new AccountsHttpResponseFactory();
        if ($operation === 'logout-form') {
            return (new AccountsLogoutForm($this->runtimeFactory, $this->requestPolicy))->respond($this->context, $this->config, $request);
        }
        if ($this->context === null || $this->config === null || ($operation === 'context' && !$this->context->environmentIsUsable())) return $responses->plain(503, 'Accounts unavailable');
        // Reject hostile shape/authority/origin before constructing PDO or a project provider.
        try { $profile = ProjectRuntimeProfile::fromEnvironment($this->context->environment()); }
        catch (Throwable) { return $responses->plain(503, 'Accounts unavailable'); }
        if (!$this->requestPolicy->accepts($operation, $request) || !(new PrivateRouteTransportPolicy())->accepts($request, $this->context->environment()) || $request->header('host') !== $profile->authority() || (($request->method() === 'POST' || $operation === 'context') && !$this->requestPolicy->sameOrigin($request, $profile->origin(), $profile->authority()))) return $responses->plain(400, 'Bad request');
        if ($operation === 'context') {
            $token = $request->cookie($this->config->cookieName());
            // Anonymous shell enhancement must not open PDO, inspect schema,
            // construct providers, create preauth or mutate malformed cookies.
            if (!is_string($token) || preg_match('/\A[A-Za-z0-9_-]{43}\z/', $token) !== 1) return $responses->json(200, ['authenticated' => false, 'permissions' => []]);
        }
        try {
            if ($operation === 'publication-image') {
                $valid = $this->runtimeFactory->create($this->context, $this->config);
                $principal = $valid->service->sessionReadonly($request->cookie($this->config->cookieName()))?->principal();
                $hub = $principal ? \App\Core\Communications\PrivateReader::forAccount($this->context, $principal) : null;
                return $hub?->image($request->query('entry'), $request->query('file')) ?? $responses->plain(404, 'Not found');
            }
            $this->controller ??= new AccountsHttpController($this->runtimeFactory->create($this->context, $this->config), $this->requestPolicy);
            $response = $this->controller->handle($operation, $request);
            return $response;
        } catch (Throwable) {
            return $this->requestPolicy->wantsJson($request) ? $responses->json(503, ['ok' => false, 'code' => 'unavailable', 'message' => 'No se ha podido completar la solicitud. Inténtalo más tarde.']) : $responses->plain(503, 'El acceso privado no está disponible. Inténtalo más tarde.');
        }
    }
    private function asset(string $name, Request $request): Response
    {
        if (!$request->isValid() || $request->queryParams() !== [] || $request->formParams() !== [] || $request->body() !== '') return (new AccountsHttpResponseFactory())->plain(400, 'Bad request');
        $path = ($this->coreRoot ?? dirname(__DIR__, 4)) . '/modules/accounts/published/assets/' . $name;
        if (!is_file($path) || is_link($path) || !is_readable($path)) return (new AccountsHttpResponseFactory())->plain(404, 'Not found');
        $body = file_get_contents($path);
        if (!is_string($body)) return (new AccountsHttpResponseFactory())->plain(503, 'Asset unavailable');
        return new Response(200, $request->method() === 'HEAD' ? '' : $body, ['Content-Type' => str_ends_with($name, '.css') ? 'text/css; charset=UTF-8' : 'text/javascript; charset=UTF-8', 'Cache-Control' => 'no-cache', 'X-Content-Type-Options' => 'nosniff', 'Cross-Origin-Resource-Policy' => 'same-origin']);
    }
}
