<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Http;
use App\Core\Http\Request;
use App\Core\Http\Response;

final class CalendarHttpResponseFactory
{
    /** A public page can ask if editing is available without disclosing any event or session data. */
    public function anonymousInlineContext(Request $request, string $message): Response
    {
        if ($request->method() === 'GET' && $request->header('X-LiquidStack-Calendar-Probe') === '1') {
            return $this->json(200, ['ok' => false, 'editable' => false]);
        }
        return $this->json(401, ['ok' => false, 'message' => $message]);
    }

    private function headers(bool $html = false): array
    {
        return ['Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0', 'Pragma' => 'no-cache',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive', 'Referrer-Policy' => $html ? 'same-origin' : 'no-referrer',
            'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
            'Cross-Origin-Opener-Policy' => 'same-origin', 'Cross-Origin-Resource-Policy' => 'same-origin',
            'Content-Security-Policy' => "default-src 'none'; connect-src 'self'; img-src 'self'; style-src 'self'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'"];
    }
    public function html(int $status, string $body): Response { return new Response($status, $body, $this->headers(true) + ['Content-Type' => 'text/html; charset=utf-8', 'Content-Language' => 'es']); }
    public function plain(int $status, string $body): Response { return new Response($status, $body, $this->headers() + ['Content-Type' => 'text/plain; charset=utf-8']); }
    public function redirect(string $path): Response { return new Response(303, '', ['Location' => $path] + $this->headers()); }
    public function json(int $status, array $payload): Response { return new Response($status, json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $this->headers() + ['Content-Type' => 'application/json; charset=utf-8']); }
}
