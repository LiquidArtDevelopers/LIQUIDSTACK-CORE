<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http;
use App\Core\Accounts\Domain\AccountPrincipal;
use App\Core\Http\Response;
use Throwable;
final class AccountsFileResponder
{
    public const MAX_BYTES = 67108864;
    public function respond(?AccountsFileLocator $locator, AccountPrincipal $principal, string $id, bool $head = false): Response
    {
        $responses = new AccountsHttpResponseFactory();
        try {
            if ($locator === null || preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/', $id) !== 1) return $responses->plain(404, 'Not found');
            $file = $locator->locate($principal, $id);
            if ($file === null || !$principal->hasPermission($file->permission)) return $responses->plain(404, 'Not found');
            if (!in_array($file->mimeType, ['application/pdf', 'image/avif', 'image/webp', 'image/jpeg', 'image/png'], true)) throw new \RuntimeException();
            $relative = str_replace('\\', '/', $file->relativePath);
            if (preg_match('#\A[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_.-]+)+\z#', $relative) !== 1 || str_contains($relative, '..')) throw new \RuntimeException();
            $root = realpath($file->storageRoot);
            if ($root === false || is_link($file->storageRoot) || !is_dir($root)) throw new \RuntimeException();
            $path = $root;
            foreach (explode('/', $relative) as $part) { $path .= DIRECTORY_SEPARATOR . $part; if (is_link($path)) throw new \RuntimeException(); }
            $resolved = realpath($path);
            if ($resolved === false || !str_starts_with($resolved, $root . DIRECTORY_SEPARATOR) || !is_file($resolved) || !is_readable($resolved)) throw new \RuntimeException();
            $handle = @fopen($resolved, 'rb');
            if ($handle === false) throw new \RuntimeException();
            try {
                $stat = fstat($handle); $bytes = is_array($stat) ? $stat['size'] : null;
                if (!is_int($bytes) || $bytes < 1 || $bytes > self::MAX_BYTES || ($file->expectedBytes !== null && $bytes !== $file->expectedBytes)) throw new \RuntimeException();
                $body = stream_get_contents($handle, self::MAX_BYTES + 1);
                if (!is_string($body) || strlen($body) !== $bytes || ($file->expectedSha256 !== null && !hash_equals(strtolower($file->expectedSha256), hash('sha256', $body)))) throw new \RuntimeException();
                $actualMime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($body);
                if ($actualMime !== $file->mimeType) throw new \RuntimeException();
            } finally { fclose($handle); }
            $name = str_replace(['\\', '/'], '_', $file->downloadName);
            if ($name === '' || preg_match('/[\x00-\x1f\x7f]/', $name) === 1 || strlen($name) > 240) throw new \RuntimeException();
            $fallback = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $name);
            $headers = AccountsHttpResponseFactory::privateHeaders() + ['Content-Type' => $file->mimeType, 'Content-Length' => (string)$bytes, 'Content-Disposition' => ($file->inline ? 'inline' : 'attachment') . '; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($name), 'Content-Security-Policy' => "default-src 'none'; sandbox; frame-ancestors 'self'", 'Cross-Origin-Resource-Policy' => 'same-origin'];
            return new Response(200, $head ? '' : $body, $headers);
        } catch (Throwable) { return $responses->plain(404, 'Not found'); }
    }
}
