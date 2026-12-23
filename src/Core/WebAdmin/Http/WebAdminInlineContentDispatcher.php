<?php
declare(strict_types=1);

namespace App\Core\WebAdmin\Http;

use App\Core\Environment\ProjectRuntimeProfile;
use App\Core\Http\PrivateRouteTransportPolicy;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Security\SecureTokenGenerator;
use RuntimeException;
use Throwable;

/** One opt-in editorial adapter under the existing Admin cookie path. */
final class WebAdminInlineContentDispatcher
{
    public function __construct(
        private readonly WebAdminHttpRuntimeFactoryInterface $runtimeFactory = new WebAdminHttpRuntimeFactory(),
        private readonly PrivateRouteTransportPolicy $transport = new PrivateRouteTransportPolicy()
    ) {}

    public function handle(Request $request, ModuleRuntimeContext $context, WebAdminConfig $config): Response
    {
        try {
            $profile = ProjectRuntimeProfile::fromEnvironment($context->environment());
            if (!$request->isValid() || $request->method() !== 'POST'
                || $request->path() !== $config->basePath() . '/inline/content'
                || $request->queryParams() !== [] || $request->uploadedFiles() !== []
                || $request->bodySize() > 200000
                || $request->header('origin') !== $profile->origin()
                || $request->header('sec-fetch-site') === 'cross-site'
                || strtolower(trim(explode(';', $request->header('content-type', '') ?? '')[0])) !== 'application/x-www-form-urlencoded'
                || !$this->transport->accepts($request, $context->environment())) {
                return $this->json(403, 'Edición no disponible.');
            }
            $sid = $request->cookie($config->cookieName());
            if (!is_string($sid) || !(new SecureTokenGenerator())->hasValidFormat($sid)) {
                return $this->json(401, 'Inicia sesión en Administración.');
            }
            if (!$context->environmentIsUsable()) return $this->json(503, 'Edición no disponible.');
            $runtime = $this->runtimeFactory->create($context, $config);
            if (!$runtime->authorization()->mayAccessWebAdmin($sid)) {
                return $this->json(403, 'Edición no disponible.');
            }
            // Neither project configuration nor adapter PHP is evaluated for an
            // anonymous/expired session. The request never selects either file.
            $configFile = $context->projectRoot() . '/App/config/webadmin-inline.php';
            if (!file_exists($configFile) && !is_link($configFile)) return $this->json(404, 'Edición no disponible.');
            if (is_link($context->projectRoot() . '/App')) throw new RuntimeException('invalid_source');
            $appRoot = realpath($context->projectRoot() . '/App');
            if (!is_string($appRoot)) throw new RuntimeException('invalid_configuration');
            $configFile = $this->containedFile($appRoot, 'config/webadmin-inline.php');
            $settings = $this->load($configFile, false);
            if (!is_array($settings) || array_keys($settings) === []
                || array_diff(array_keys($settings), ['capability', 'handler_file', 'handler_class']) !== []
                || !is_string($settings['capability'] ?? null)
                || preg_match('/\A[a-z][a-z0-9_.-]{2,127}\z/D', $settings['capability']) !== 1
                || !is_string($settings['handler_file'] ?? null)
                || preg_match('#\Aapp/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\.php\z#D', $settings['handler_file']) !== 1
                || !is_string($settings['handler_class'] ?? null)
                || preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/D', $settings['handler_class']) !== 1) {
                throw new RuntimeException('invalid_configuration');
            }
            if (!$runtime->authorization()->hasCapability($sid, $settings['capability'])) {
                return $this->json(403, 'No tienes permiso para editar este contenido.');
            }
            $class = $settings['handler_class'];
            if (class_exists($class, false) && !is_subclass_of($class, WebAdminInlineContentHandlerInterface::class)) throw new RuntimeException('invalid_handler');
            $handlerFile = $this->containedFile($appRoot, $settings['handler_file']);
            $this->load($handlerFile, true);
            if (!class_exists($class, false) || !is_subclass_of($class, WebAdminInlineContentHandlerInterface::class)) {
                throw new RuntimeException('invalid_handler');
            }
            $handler = new $class();
            $response = $handler->handleInline($request, $context->projectRoot(), $context->environment(), $runtime);
            return new Response($response->status(), $response->body(), array_replace($response->headers(), $this->headers()));
        } catch (\InvalidArgumentException) {
            return $this->json(403, 'Edición no disponible.');
        } catch (Throwable) {
            return $this->json(503, 'Edición no disponible.');
        }
    }

    private function containedFile(string $appRoot, string $relative): string
    {
        $candidate = rtrim($appRoot, '/\\') . '/' . $relative;
        $resolved = realpath($candidate);
        $prefix = str_replace('\\', '/', rtrim($appRoot, '/\\')) . '/';
        $normalized = is_string($resolved) ? str_replace('\\', '/', $resolved) : '';
        $contained = PHP_OS_FAMILY === 'Windows'
            ? strncasecmp($normalized, $prefix, strlen($prefix)) === 0
            : str_starts_with($normalized, $prefix);
        if (!$contained || !is_string($resolved) || !is_file($resolved) || !is_readable($resolved)) throw new RuntimeException('invalid_source');
        $probe = $candidate;
        while (str_replace('\\', '/', $probe) !== rtrim(str_replace('\\', '/', $appRoot), '/')) {
            if (is_link($probe)) throw new RuntimeException('invalid_source');
            $next = dirname($probe);
            if ($next === $probe) throw new RuntimeException('invalid_source');
            $probe = $next;
        }
        return $resolved;
    }

    private function load(string $file, bool $once): mixed
    {
        $level = ob_get_level(); ob_start();
        try {
            $result = (static function (string $file, bool $once): mixed {
                return $once ? require_once $file : require $file;
            })($file, $once);
            if (ob_get_clean() !== '') throw new RuntimeException('invalid_output');
            return $result;
        } finally { while (ob_get_level() > $level) ob_end_clean(); }
    }
    /** @return array<string,string> */
    private function headers(): array
    {
        return ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'private, no-store',
            'Vary' => 'Cookie, Accept', 'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex, nofollow'];
    }
    private function json(int $status, string $message): Response
    {
        return new Response($status, json_encode(['ok' => false, 'message' => $message], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $this->headers());
    }
}
