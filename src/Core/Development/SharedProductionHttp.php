<?php

declare(strict_types=1);

namespace App\Core\Development;

use App\Core\Accounts\Configuration\AccountsConfig;
use App\Core\Accounts\Configuration\AccountsConfigLoader;
use App\Core\Blog\PublicDelivery\BlogPublicMediaRoute;
use App\Core\Commerce\Http\CommercePublicMediaRoute;
use App\Core\Environment\ProjectEnvironmentLoader;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\ModuleRegistry;

/**
 * Solo para el desarrollo contra el catálogo compartido. El panel gestiona
 * la única biblioteca en el servidor. El navegador recibe sus variantes
 * públicas desde localhost para respetar la política same-origin de CORE.
 */
final class SharedProductionHttp
{
    private const MAX_BYTES = 12_582_912;
    private const HEADERS = [
        'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'; base-uri 'none'",
        'Referrer-Policy' => 'no-referrer',
        'Cross-Origin-Resource-Policy' => 'same-origin',
        'X-Content-Type-Options' => 'nosniff',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    /**
     * @param list<string> $commerceAliases Trusted legacy prefixes defined in project code.
     * @param list<string> $accountRegistrationPaths Additional public registration pages owned by the project.
     */
    public function __construct(
        private readonly string $origin,
        private readonly string $switch = 'LIQUIDSTACK_SHARED_PRODUCTION',
        private readonly array $commerceAliases = [],
        private readonly array $accountRegistrationPaths = [],
        private readonly ?string $accountRegistrationAction = null
    ) {
        if (!preg_match('~\Ahttps://[a-z0-9.-]+\z~D', $origin)
            || !filter_var(substr($origin, 8), FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !str_contains(substr($origin, 8), '.') || filter_var(substr($origin, 8), FILTER_VALIDATE_IP)
            || !preg_match('/\A[A-Z][A-Z0-9_]*\z/D', $switch)) {
            throw new \InvalidArgumentException('Invalid shared production configuration');
        }
        foreach ($commerceAliases as $prefix) {
            if (!is_string($prefix) || !preg_match('~\A(?:/[a-zA-Z0-9_-]+)+\z~D', $prefix)) {
                throw new \InvalidArgumentException('Invalid public media prefix');
            }
        }
        foreach ($accountRegistrationPaths as $path) {
            if (!AccountsConfig::isPublicPath($path)) {
                throw new \InvalidArgumentException('Invalid registration page');
            }
        }
        if ($accountRegistrationAction !== null && !AccountsConfig::isPublicPath($accountRegistrationAction)) {
            throw new \InvalidArgumentException('Invalid registration action');
        }
    }

    public function handle(string $projectRoot): void
    {
        if (PHP_SAPI !== 'cli-server' || !isset($_SERVER['REQUEST_URI'])) {
            return;
        }
        // No leer el cuerpo, los parámetros ni las cookies de la petición.
        $request = Request::fromServer(array_intersect_key($_SERVER, [
            'REQUEST_METHOD' => true, 'REQUEST_URI' => true,
            'CONTENT_LENGTH' => true, 'HTTP_TRANSFER_ENCODING' => true,
        ]));
        $checkAccounts = !self::admin($request->path()) && !str_ends_with($request->path(), '.avif');
        if ($checkAccounts && !file_exists($projectRoot . '/' . AccountsConfig::PROJECT_CONFIG_PATH)
            && !str_starts_with($request->path(), AccountsConfig::DEFAULT_BASE_PATH)
            && !$this->accountRegistrationPaths && $this->accountRegistrationAction === null) {
            return;
        }
        $environment = (new ProjectEnvironmentLoader())->load($projectRoot);
        if (!$environment->isUsable()) {
            return;
        }
        $values = $environment->values();
        $accounts = null;
        if ($checkAccounts && ($values[$this->switch] ?? '') === '1' && ($values['DEV_MODE'] ?? '') === '1') {
            try {
                if (!ModuleRegistry::forProject($projectRoot)->isEnabled('accounts')) {
                    return;
                }
                $accounts = (new AccountsConfigLoader())->load($projectRoot);
            } catch (\Throwable) {
                (new Response(503, '', ['Cache-Control' => 'no-store'] + self::HEADERS))->emit();
                exit;
            }
        }
        $response = $this->response($request, $values, self::fetch(...), $accounts);
        if ($response !== null) {
            $response->emit();
            exit;
        }
    }

    /**
     * @param array<string,mixed> $environment
     * @param callable(string,string):(?array{status:int,mime:string,length:int,body:string}) $read
     */
    public function response(
        Request $request,
        #[\SensitiveParameter] array $environment,
        callable $read,
        ?AccountsConfig $accounts = null
    ): ?Response {
        if (($environment[$this->switch] ?? null) !== '1'
            || ($environment['DEV_MODE'] ?? null) !== '1') {
            return null;
        }
        // El lanzador de CORE puede elegir otro puerto si 1311 está ocupado.
        // Solo aceptar el origen efectivo que ha reservado para este proceso.
        $origin = $environment['RAIZ'] ?? '';
        $runtime = $environment['LIQUIDSTACK_DEV_APP_ORIGIN'] ?? 'http://localhost:1311';
        $validOrigin = is_string($origin) && $origin === $runtime
            && preg_match('~^http://localhost:([1-9][0-9]{0,4})$~D', $origin, $parts)
            && (int) $parts[1] <= 65535;
        if ($accounts !== null) {
            $account = $this->accountResponse($request, $accounts, $validOrigin);
            if ($account !== null) {
                return $account;
            }
        }
        if (!$validOrigin) {
            return self::admin($request->path())
                ? new Response(503, '', ['Cache-Control' => 'no-store'] + self::HEADERS)
                : null;
        }
        $path = $request->path();
        $method = $request->method();
        $headers = ['Cache-Control' => 'no-store'] + self::HEADERS;
        if (self::admin($path)) {
            if ($method !== 'GET') {
                return new Response(405, '', ['Allow' => 'GET'] + $headers);
            }
            if (!$request->hasValidPath()
                || !preg_match('~\A/admin(?:/[a-zA-Z0-9][a-zA-Z0-9._-]*)*/?\z~', $path)) {
                return new Response(404, '', $headers);
            }
            return new Response(302, '', ['Location' => $this->origin . $path] + $headers);
        }

        $media = $this->media($path);
        if (!$request->hasValidPath() || $media === null) {
            return null;
        }
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            return new Response(405, '', ['Allow' => 'GET, HEAD'] + $headers);
        }
        $file = $read($this->origin . $media, $method);
        if (($file['status'] ?? null) === 404) {
            return new Response(404, '', $headers);
        }
        if ($file === null || $file['status'] !== 200 || $file['mime'] !== 'image/avif'
            || $file['length'] > self::MAX_BYTES || $file['length'] === 0) {
            return new Response(502, '', $headers);
        }
        $body = $method === 'HEAD' ? '' : $file['body'];
        $length = $method === 'HEAD' ? $file['length'] : strlen($body);
        if ($method === 'GET' && ($length > self::MAX_BYTES
            || ($file['length'] > 0 && $length !== $file['length'])
            || substr($body, 4, 8) !== 'ftypavif')) {
            return new Response(502, '', $headers);
        }
        // Construir nuestras cabeceras sin copiar cookies, redirecciones ni
        // otros datos de la respuesta remota.
        $image = ['Content-Type' => 'image/avif', 'Cache-Control' => 'private, max-age=900'];
        if ($length > 0) {
            $image['Content-Length'] = (string) $length;
        }
        return new Response(200, $body, $image + self::HEADERS);
    }

    private function accountResponse(Request $request, AccountsConfig $config, bool $validOrigin): ?Response
    {
        $path = $request->path();
        $base = $config->backendPath();
        $redirect = false;
        if ($path !== $base && !str_starts_with($path, $base . '/') && $path !== $this->accountRegistrationAction) {
            $registration = in_array($path, $this->accountRegistrationPaths, true);
            $page = false;
            foreach ($config->locales() as $locale) {
                $page = array_search($path, $config->publicPaths($locale), true);
                if ($page !== false) break;
            }
            if ($page === false && !$registration) {
                return null;
            }
            $redirect = $page === false
                ? $config->registrationMode() !== 'invitation'
                : in_array($page, ['home', 'login', 'recover', 'documents', 'communications'], true);
        }
        $headers = ['Cache-Control' => 'no-store'] + self::HEADERS;
        if (!$validOrigin) {
            return new Response(503, '', $headers);
        }
        if ($request->method() !== 'GET' || !$request->hasValidMethod()) {
            return new Response(405, '', ['Allow' => 'GET'] + $headers);
        }
        if (!$request->hasValidPath() || !$request->hasValidBody() || !$request->hasValidHeaders()
            || $request->bodySize() !== 0 || $request->formParams() !== []
            || $request->header('content-length', '0') !== '0' || $request->header('transfer-encoding') !== null) {
            return new Response(404, '', $headers);
        }
        // The local menu must not open a session or contact the remote Accounts backend.
        if ($path === $base . '/context') {
            return new Response(200, '{"authenticated":false,"permissions":[]}',
                ['Content-Type' => 'application/json; charset=UTF-8'] + $headers);
        }
        if (!$redirect) {
            return new Response(404, '', $headers);
        }
        return new Response(302, '', ['Location' => $this->origin . $path] + $headers);
    }

    private static function admin(string $path): bool
    {
        return $path === '/admin' || str_starts_with($path, '/admin/');
    }

    private function media(string $path): ?string
    {
        if (class_exists(BlogPublicMediaRoute::class) && BlogPublicMediaRoute::match($path) !== null) {
            return $path;
        }
        if (!class_exists(CommercePublicMediaRoute::class)) {
            return null;
        }
        foreach ($this->commerceAliases as $prefix) {
            if (str_starts_with($path, $prefix . '/')) {
                $canonical = CommercePublicMediaRoute::PREFIX . substr($path, strlen($prefix));
                return CommercePublicMediaRoute::match($canonical) !== null ? $path : null;
            }
        }
        return CommercePublicMediaRoute::match($path) !== null ? $path : null;
    }

    /** @return array{status:int,mime:string,length:int,body:string}|null */
    private static function fetch(string $url, string $method): ?array
    {
        if (!function_exists('curl_init') || !($curl = curl_init($url))) {
            return null;
        }
        $body = '';
        $configured = curl_setopt_array($curl, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'LiquidStack/1.0 (public media)',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT_MS => 2000,
            CURLOPT_TIMEOUT_MS => 7000,
            CURLOPT_NOBODY => $method === 'HEAD',
            CURLOPT_HTTPHEADER => ['Accept: image/avif'],
            CURLOPT_MAXFILESIZE => self::MAX_BYTES,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if (!$configured || curl_exec($curl) === false) {
            return null;
        }
        return [
            'status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
            'mime' => strtolower(trim(explode(';', (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE))[0])),
            'length' => (int) curl_getinfo($curl, CURLINFO_CONTENT_LENGTH_DOWNLOAD_T),
            'body' => $body,
        ];
    }
}
