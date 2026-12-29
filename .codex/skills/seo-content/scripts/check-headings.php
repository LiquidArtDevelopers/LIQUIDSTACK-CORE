<?php
declare(strict_types=1);

use LiquidStack\SeoContent\HeadingAudit;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/HeadingAudit.php';

try {
    $origin = rtrim($argv[1] ?? '', '/');
    if (!preg_match('~^https?://(?:[a-z0-9.-]+|\[::1\])(?::\d+)?$~iD', $origin)) {
        throw new InvalidArgumentException('Uso: php check-headings.php https://ejemplo.test [mapa.json] (o JSON en stdin)');
    }
    $json = isset($argv[2]) ? file_get_contents($argv[2]) : stream_get_contents(STDIN);
    $plan = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($plan) || !extension_loaded('dom')) {
        throw new InvalidArgumentException('Se requiere ext-dom y un objeto JSON de rutas.');
    }
    $read = static function (string $path) use ($origin): string {
        $context = stream_context_create(['http' => [
            'method' => 'GET', 'follow_location' => 0, 'timeout' => 25, 'ignore_errors' => true,
            'header' => "Accept: text/html\r\nUser-Agent: LiquidStack-HeadingAudit/1",
        ]]);
        $html = @file_get_contents($origin . $path, false, $context);
        $headers = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? []);
        $status = $headers[0] ?? 'Sin respuesta HTTP';
        if ($html === false || !preg_match('/^HTTP\/\S+ 200\b/', $status)) {
            throw new RuntimeException($status);
        }
        return $html;
    };
    $errors = HeadingAudit::check($plan, $read, $origin);
    foreach ($errors as $error) {
        fwrite(STDERR, $error . PHP_EOL);
    }
    $links = array_sum(array_map(static fn(array $p): int => count($p['links'] ?? []), $plan));
    printf(
        "%d %s, %d %s, %d %s.\n",
        count($plan), count($plan) === 1 ? 'página' : 'páginas',
        $links, $links === 1 ? 'relación' : 'relaciones',
        count($errors), count($errors) === 1 ? 'error' : 'errores'
    );
    exit($errors ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(2);
}
