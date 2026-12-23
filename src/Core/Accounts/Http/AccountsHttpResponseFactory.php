<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http;
use App\Core\Http\Response;
final class AccountsHttpResponseFactory
{
    /** @return array<string,string> */
    public static function privateHeaders(): array
    {
        return ['Cache-Control' => 'private, no-store, max-age=0', 'Pragma' => 'no-cache', 'Expires' => '0', 'X-Robots-Tag' => 'noindex, nofollow, noarchive', 'Referrer-Policy' => 'same-origin', 'X-Content-Type-Options' => 'nosniff', 'Vary' => 'Cookie, Accept'];
    }
    public function plain(int $status, string $message): Response { return new Response($status, $message, self::privateHeaders() + ['Content-Type' => 'text/plain; charset=UTF-8']); }
    public function redirect(string $path, int $status = 303): Response { return new Response($status, '', self::privateHeaders() + ['Location' => $path]); }
    /** @param array<string,mixed> $data */
    public function json(int $status, array $data): Response { return new Response($status, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), self::privateHeaders() + ['Content-Type' => 'application/json; charset=UTF-8']); }
    public function html(int $status, string $html): Response { return new Response($status, $html, self::privateHeaders() + ['Content-Type' => 'text/html; charset=UTF-8', 'Content-Security-Policy' => "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; form-action 'self'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'"]); }
}
