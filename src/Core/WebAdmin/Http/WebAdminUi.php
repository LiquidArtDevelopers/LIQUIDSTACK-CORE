<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Http;

use App\Core\Http\PrivateRouteTransportPolicy;
use App\Core\Http\Request;
use App\Core\Http\Response;

/** Interface language for one private request. Content and mail locales are independent. */
final class WebAdminUi
{
    private const COOKIE = 'ls_wa_lang';
    private const PARAM = 'wa_lang';
    private const LABELS = ['eu' => 'Euskara', 'es' => 'Castellano'];
    private static ?self $current = null;

    /** @param list<string> $languages */
    private function __construct(
        private readonly array $languages,
        private readonly string $language,
        private readonly string $url
    ) {}

    /** @param array<string,mixed> $environment */
    public static function forProject(string $root, string $prefix, #[\SensitiveParameter] array $environment): ?\Closure
    {
        $file = $root . '/App/config/webadmin-brand.php';
        if (!is_file($file) || is_link($file)) return null;
        $config = (static fn(string $file): mixed => require $file)($file);
        $values = $config['panel_languages'] ?? null;
        if (!is_array($values) || !array_is_list($values)) return null;
        $languages = [];
        foreach ($values as $value) {
            if (is_string($value) && isset(self::LABELS[$value]) && !in_array($value, $languages, true)) {
                $languages[] = $value;
            }
        }
        if (!$languages) return null;
        return static function (Request $request, callable $next) use ($languages, $prefix, $environment): Response {
            $language = $request->cookie(self::COOKIE);
            $selected = $request->query(self::PARAM);
            $query = $request->queryParams();
            unset($query[self::PARAM]);
            if (str_starts_with($request->path(), $prefix . '/display/') || $request->path() === $prefix . '/communications') unset($query['saved']);
            // Keep the current document tab when switching language after a write.
            if ($request->path() === $prefix . '/school-documents' && isset($query['done'])) {
                if (($query['view'] ?? null) !== 'school') {
                    $query['view'] = in_array($query['done'], ['saved', 'removed', 'library-saved', 'library-removed', 'library-edited'], true) ? 'public' : 'private';
                }
                unset($query['done']);
            }
            // Only reuse a path already matched by the private router. Never accept a return URL.
            $url = $request->method() === 'GET' && $request->isValid()
                ? $request->path() . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '')
                : $prefix;
            // Password links and other one-time tickets never enter language links.
            $calendarScope = $request->path() === $prefix . '/calendar/days' && is_string($query['scope'] ?? null)
                && ($query['scope'] === '' || \App\Core\WebAdmin\Calendar\Public\CalendarPublicConfig::validSlug($query['scope']));
            if (array_diff(array_keys($query), [
                ...($calendarScope ? ['scope'] : []),
                ...self::commerceKeys($request->path(), $prefix, $query),
                'post', 'locale', 'page', 'q', 'search', 'filter', 'status', 'sort', 'order', 'view',
                'category', 'tag', 'id', 'pick', 'user', 'role', 'type', 'month', 'year', 'event', 'date',
            ])) $url = $prefix;
            if ($request->method() === 'GET' && $request->isValid() && in_array($selected, $languages, true)
                && (new PrivateRouteTransportPolicy())->accepts($request, $environment)) {
                return new Response(303, '', [
                    'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer',
                    'X-Robots-Tag' => 'noindex, nofollow', 'Location' => $url,
                    'Set-Cookie' => self::COOKIE . '=' . $selected . '; Path=' . $prefix
                        . '; HttpOnly; SameSite=Lax' . ($request->isSecureTransport() ? '; Secure' : ''),
                ]);
            }
            $previous = self::$current;
            self::$current = new self($languages, in_array($language, $languages, true) ? $language : $languages[0], $url);
            try {
                return $next($request);
            } finally {
                self::$current = $previous;
            }
        };
    }

    /** @param array<string,mixed> $query @return list<string> */
    private static function commerceKeys(string $path, string $prefix, array $query): array
    {
        // Keep identifiers scoped to their screens, even when Commerce is not installed.
        if ($path === $prefix . '/commerce/taxonomies') {
            return in_array($query['tab'] ?? null, ['categories', 'tags', 'attributes'], true) ? ['tab'] : [];
        }
        $key = match ($path) {
            $prefix . '/commerce/products/edit' => 'product',
            $prefix . '/commerce/inquiries/detail' => 'inquiry',
            default => null,
        };
        if ($key === null || !is_string($query[$key] ?? null)) {
            return [];
        }
        return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $query[$key]) === 1
            ? [$key] : [];
    }

    public static function language(string $fallback = 'es'): string
    {
        return self::$current?->language ?? $fallback;
    }

    /** Plain text, to be escaped for the target context by the caller. */
    public static function text(string $es, string $eu): string
    {
        return self::language() === 'eu' ? $eu : $es;
    }

    public static function switcher(): string
    {
        $ui = self::$current;
        if ($ui === null || count($ui->languages) < 2) return '';
        $html = '<nav class="webadminLanguages" aria-label="' . self::text('Idioma del panel', 'Panelaren hizkuntza') . '">';
        foreach ($ui->languages as $code) {
            $url = $ui->url . (str_contains($ui->url, '?') ? '&' : '?') . self::PARAM . '=' . $code;
            $attrs = ' lang="' . $code . '" aria-label="' . self::LABELS[$code] . '" title="' . self::LABELS[$code] . '"';
            $html .= $code === $ui->language
                ? '<span aria-current="true"' . $attrs . '>' . strtoupper($code) . '</span>'
                : '<a' . $attrs . ' href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">' . strtoupper($code) . '</a>';
        }
        return $html . '</nav>';
    }
}
