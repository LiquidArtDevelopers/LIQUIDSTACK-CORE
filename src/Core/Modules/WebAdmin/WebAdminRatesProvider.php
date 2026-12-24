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
use App\Core\WebAdmin\Forms\Http\FormsHttpResponseFactory;
use App\Core\WebAdmin\Forms\Http\FormsHttpRuntimeFactory;
use App\Core\WebAdmin\Forms\Http\FormsHttpRuntimeFactoryInterface;
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;
use App\Core\WebAdmin\Rates\RateController;
use App\Core\WebAdmin\Rates\RateStore;
use App\Core\WebAdmin\Routing\WebAdminRoutePolicy;
use App\Core\WebAdmin\Security\SecureTokenGenerator;
use Throwable;

final class WebAdminRatesProvider implements ModuleProjectProviderInterface, ModuleRouteProviderInterface, ModuleWebAdminNavigationProviderInterface
{
    public function __construct(
        private readonly FormsHttpRuntimeFactoryInterface $runtimeFactory = new FormsHttpRuntimeFactory(),
        private readonly FormsHttpResponseFactory $responses = new FormsHttpResponseFactory(),
        private readonly PrivateRouteTransportPolicy $transport = new PrivateRouteTransportPolicy()
    ) {
    }

    public static function moduleId(): string
    {
        return 'webadmin';
    }

    public static function availableIn(string $projectRoot): bool
    {
        return RateStore::enabled($projectRoot);
    }

    public function webAdminNavigationItem(): WebAdminNavigationItem
    {
        return new WebAdminNavigationItem('webadmin', 'Tarifas', '/rates', 'webadmin.forms.view');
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
            $prefix = $base . '/rates';
            $routes->claimChildPrefix('webadmin', 'webadmin', $base, $prefix,
                fn(Request $request): Response => $this->responses->plain(404, 'Not found'),
                fn(Request $request, array $allowed = []): Response => $this->responses->plain(405, 'Method not allowed')->withAddedHeader('Allow', implode(', ', $allowed))
            );
            $handle = fn(Request $request): Response => $this->handle($request, $context, $config);
            $routes->add('webadmin', 'GET', $prefix, $handle);
            $routes->add('webadmin', 'POST', $prefix . '/save', $handle);
        } catch (Throwable) {
            // A disabled or colliding private prefix must never take over a public route.
        }
    }

    private function handle(Request $request, ModuleRuntimeContext $context, WebAdminConfig $config): Response
    {
        $post = $request->method() === 'POST';
        $bad = $this->responses->json(400, ['ok' => false, 'message' => 'Solicitud no válida.']);
        if (!$this->transport->accepts($request, $context->environment()) || !$this->accepts($request)) {
            return $bad;
        }
        if ($post) {
            try {
                $origin = ProjectRuntimeProfile::fromEnvironment($context->environment())->origin();
                if ($request->header('Origin') !== $origin) {
                    return $bad;
                }
            } catch (Throwable) {
                return $bad;
            }
        }
        $session = $request->cookie($config->cookieName());
        if (!is_string($session) || !(new SecureTokenGenerator())->hasValidFormat($session)) {
            return $post
                ? $this->responses->json(401, ['ok' => false, 'message' => 'Vuelve a iniciar sesión antes de publicar.'])
                : $this->responses->redirect($config->basePath() . '/login');
        }
        try {
            $runtime = $this->runtimeFactory->create($context, $config);
            return (new RateController($runtime, $context->projectRoot()))->handle($request, $session);
        } catch (Throwable) {
            return $this->responses->json(503, ['ok' => false, 'message' => 'No se ha podido abrir Tarifas. Revisa la configuración y los permisos de almacenamiento.']);
        }
    }

    private function accepts(Request $request): bool
    {
        if (!$request->isValid() || !$request->hasValidHeaders() || $request->uploadedFiles() || $request->isMultipartFormData()) {
            return false;
        }
        if ($request->method() !== 'POST') {
            return in_array($request->method(), ['GET', 'HEAD'], true) && !$request->formParams()
                && !array_diff(array_keys($request->queryParams()), ['group'])
                && ($request->queryParams() === [] || self::group($request->query('group')));
        }

        $length = $request->header('Content-Length', '0');
        $post = $request->formParams();
        if ($request->queryParams() || count($post) !== 4 || array_diff(array_keys($post), ['group', 'csrf', 'version', 'changes'])
            || !ctype_digit($length) || (int) $length > 65536 || $request->bodySize() > 65536
            || strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0])) !== 'application/x-www-form-urlencoded'
            || strtolower((string) $request->header('Sec-Fetch-Site')) === 'cross-site') {
            return false;
        }
        return self::group($post['group']) && is_string($post['csrf']) && strlen($post['csrf']) <= 128
            && is_string($post['version']) && preg_match('/\A[a-f0-9]{64}\z/D', $post['version']) === 1
            && is_string($post['changes']) && strlen($post['changes']) <= 16384;
    }

    private static function group(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-z][a-z0-9_-]{0,62}\z/D', $value) === 1;
    }
}
