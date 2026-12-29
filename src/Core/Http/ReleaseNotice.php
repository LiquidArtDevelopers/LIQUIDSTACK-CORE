<?php

declare(strict_types=1);

namespace App\Core\Http;

use App\Core\Support\Paths;
use Composer\InstalledVersions;
use Throwable;

/** The check must never render a view, open a session or consult an application's database. */
final class ReleaseNotice
{
    private const PREFIX = '/_liquidstack/release/';
    private const ASSETS = __DIR__ . '/../../../resources/release-notice/';
    private ?string $revision = null;

    public function __construct(private readonly string $root, private readonly array $environment)
    {
    }

    private function revision(): string
    {
        if ($this->revision !== null) return $this->revision;
        // An installation deploying PHP independently can supply its own active revision.
        $id = $this->environment['LIQUIDSTACK_RELEASE_ID'] ?? '';
        $provider = $this->root . '/App/config/deployment-revision.php';
        if (is_file($provider)) {
            try {
                $id = (static fn(string $file) => require $file)($provider);
            } catch (Throwable) {
                return $this->revision = '';
            }
            if (!is_string($id) || trim($id) === '') return $this->revision = '';
        }
        // A request already bound to a release must never read a newer global pointer.
        // Prefer the activated identity, even when only a PHP template has changed.
        $format = '/\A[0-9a-f]{40}-[1-9][0-9]{0,18}-[1-9][0-9]{0,4}\z/';
        if (!is_string($id) || trim($id) === '') {
            $id = basename($this->root);
            if (!preg_match($format, $id)) {
                $marker = $this->root . '/.release';
                $id = is_file($marker) && is_readable($marker)
                    ? trim((string) file_get_contents($marker, false, null, 0, 100)) : '';
                if (!preg_match($format, $id)) $id = '';
            }
        }
        if ($id !== '') return $this->revision = substr(hash('sha256', trim($id)), 0, 16);

        $manifest = Paths::publicPathForProject($this->root, $this->environment) . '/.vite/manifest.json';
        $build = is_readable($manifest) ? hash_file('sha256', $manifest) : '';
        $ref = InstalledVersions::getRootPackage()['reference'] ?? '';
        if (!$build && !$ref) return $this->revision = '';
        $core = InstalledVersions::isInstalled('liquidstack/core')
            ? InstalledVersions::getReference('liquidstack/core') : '';
        return $this->revision = substr(hash('sha256', implode("\0", [
            $ref, $core, $build,
        ])), 0, 16);
    }

    public function asset(Request $request): ?Response
    {
        if (!str_starts_with($request->path(), self::PREFIX) || !$request->isValid()
            || !in_array($request->method(), ['GET', 'HEAD'], true)) return null;
        $name = substr($request->path(), strlen(self::PREFIX));
        if (!in_array($name, ['notice.css', 'notice.js', 'check.js'], true)) return null;
        $revision = $this->revision();
        $check = $name === 'check.js';
        $headers = [
            'Cache-Control' => 'private, no-store, max-age=0',
            // Prevent mod_expires from appending a long JavaScript lifetime to a live probe.
            'Expires' => 'Thu, 01 Jan 1970 00:00:00 GMT',
            'Content-Type' => ($name === 'notice.css' ? 'text/css' : 'text/javascript') . '; charset=utf-8',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Referrer-Policy' => 'no-referrer',
        ];
        if ($revision === '') return new Response(204, '', $headers);
        $headers['X-LiquidStack-Release'] = $revision;
        if ($check) {
            // A self-hosted script also works on private pages without connect-src.
            $body = 'if(document.currentScript)document.currentScript.dataset.lsCurrent="' . $revision . '";';
        } else {
            if (!is_readable(self::ASSETS . $name)) return new Response(404, '', $headers);
            $body = (string) file_get_contents(self::ASSETS . $name);
            if ($request->query('v') === $revision) {
                $headers['Cache-Control'] = 'public, max-age=3600';
                $headers['Expires'] = gmdate('D, d M Y H:i:s', time() + 3600) . ' GMT';
            }
        }
        return new Response(200, $request->method() === 'HEAD' ? '' : $body, $headers);
    }

    /** Preserve all original header lines, including repeated session cookies. */
    public function page(Response $response): Response
    {
        if ($response->status() !== 200 || !str_starts_with(strtolower($response->headerValues('Content-Type')[0] ?? ''), 'text/html')) {
            return $response;
        }
        $headers = [];
        foreach ($response->headerLines() as $line) $headers[strtolower($line['name'])][] = $line['value'];
        $body = $this->decorate($response->body(), $headers);
        if ($body === $response->body()) return $response;
        $headers['x-liquidstack-release'] = $this->revision();
        if (!$this->hasCacheRestrictions($headers)) $headers['cache-control'] = 'no-cache, must-revalidate';
        return new Response(200, $body, $headers);
    }

    /** Legacy views can stream downloads or exit. Inspect only the first buffer, never a whole download. */
    public function beginView(): void
    {
        ob_start(function (string $chunk, int $phase): string {
            if (!($phase & PHP_OUTPUT_HANDLER_START) || ($phase & PHP_OUTPUT_HANDLER_CLEAN)
                || http_response_code() !== 200 || headers_sent()) return $chunk;
            $headers = [];
            foreach (headers_list() as $line) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower($name)][] = trim($value);
            }
            if (!str_starts_with(strtolower($headers['content-type'][0] ?? 'text/html'), 'text/html')) return $chunk;
            $html = $this->decorate($chunk, $headers);
            if ($html !== $chunk) {
                header('X-LiquidStack-Release: ' . $this->revision());
                if (!$this->hasCacheRestrictions($headers)) header('Cache-Control: no-cache, must-revalidate');
            }
            return $html;
        }, 65536);
    }

    private function hasCacheRestrictions(array $headers): bool
    {
        return (bool) preg_match('/\b(?:no-store|no-cache|private)\b/i', implode(',', $headers['cache-control'] ?? []));
    }

    /** Same precedence as UrlResolver, without loading the site's routing table on probes. */
    private function defaultLanguage(): string
    {
        $language = $this->environment['LANG_DEFAULT'] ?? null;
        if (!is_string($language) || trim($language) === '') {
            $file = $this->root . '/App/config/langs.php';
            $languages = is_file($file) ? (static fn(string $file) => require $file)($file) : [];
            $language = is_array($languages) ? ($languages[0] ?? '') : '';
        }
        $language = is_string($language) ? strtolower(trim($language)) : '';
        return preg_match('/\A([a-z]{2,3})(?:[-_]|$)/', $language, $match) ? $match[1] : 'es';
    }

    private function decorate(string $html, array $headers): string
    {
        foreach (['content-disposition', 'content-length', 'content-encoding', 'etag', 'content-range'] as $name) {
            if (isset($headers[$name])) return $html;
        }
        $end = stripos($html, '</head>');
        if ($end === false || !preg_match('~<head(?:\s[^>]*)?>~i', substr($html, 0, $end))
            || str_contains(substr($html, 0, $end), 'data-ls-release=')) return $html;
        $id = $this->revision();
        if ($id === '') return $html;
        $nonce = '';
        foreach ($headers['content-security-policy'] ?? [] as $policy) {
            if (preg_match("~(?:^|;)\s*script-src(?:-elem)?\s+[^;]*'nonce-([a-zA-Z0-9+/_=-]+)'~i", $policy, $match)) {
                $nonce = ' nonce="' . $match[1] . '"';
            }
        }
        // Several public sites use private/no-store even for their home page.
        $private = stripos(implode(',', $headers['x-robots-tag'] ?? []), 'noindex') !== false
            || preg_match('~<meta\b(?=[^>]*\bname=["\']robots["\'])(?=[^>]*\bcontent=["\'][^"\']*\bnoindex\b)~i', substr($html, 0, $end));
        $tags = '<link rel="stylesheet" href="' . self::PREFIX . 'notice.css?v=' . $id . '">'
            . '<script defer src="' . self::PREFIX . 'notice.js?v=' . $id . '" data-ls-release="' . $id
            . '" data-ls-default-lang="' . $this->defaultLanguage()
            . '" data-ls-poll="' . self::PREFIX . 'check.js"' . $nonce . ($private ? ' data-ls-manual' : '') . '></script>';
        return substr_replace($html, $tags, $end, 0);
    }
}
