<?php

declare(strict_types=1);

namespace App\Core\Routing;

/**
 * Optional public path spelling. Missing flags preserve the legacy contract.
 * Operational module routes are dispatched before this legacy URL boundary.
 */
final class PublicUrlPolicy
{
    /** @param array<string, mixed> $environment */
    public function __construct(private readonly array $environment)
    {
    }

    public function omitsDefaultLanguagePrefix(): bool
    {
        return ($this->environment['LANG_DEFAULT_PREFIX'] ?? null) === '0';
    }

    public function usesTrailingSlash(): bool
    {
        return ($this->environment['URL_TRAILING_SLASH'] ?? null) === '1';
    }

    public function isExplicit(): bool
    {
        return $this->omitsDefaultLanguagePrefix() || $this->usesTrailingSlash();
    }

    public function normalizePath(string $path): string
    {
        $normalized = $path === '/' ? '/' : rtrim($path, '/');
        if ($normalized === '') {
            $normalized = '/';
        }

        if (
            !$this->usesTrailingSlash()
            || $normalized === '/'
            || $this->isFileLike($normalized)
        ) {
            return $normalized;
        }

        return $normalized . '/';
    }

    public function omitDefaultPrefix(string $path, string $defaultLanguage): string
    {
        if (!$this->omitsDefaultLanguagePrefix()) {
            return $path;
        }

        $prefix = '/' . $defaultLanguage;
        if (strtolower(rtrim($path, '/')) === $prefix) {
            return '/';
        }
        if (strtolower(substr($path, 0, strlen($prefix) + 1)) === $prefix . '/') {
            return substr($path, strlen($prefix));
        }

        return $path;
    }

    public function normalizeHref(string $href): string
    {
        $boundary = strcspn($href, '?#');
        $path = substr($href, 0, $boundary);
        $suffix = substr($href, $boundary);
        $hasLeadingSlash = str_starts_with($path, '/');
        $normalized = $this->normalizePath('/' . ltrim($path, '/'));
        return ($hasLeadingSlash ? $normalized : ltrim($normalized, '/')) . $suffix;
    }

    /** Internal public namespace spelling; endpoint/file contracts stay separate. */
    public function moduleBasePath(string $path, string $defaultLocale): string
    {
        return $this->omitDefaultPrefix($path, $defaultLocale);
    }

    public function publicPath(string $path, string $defaultLocale): string
    {
        return $this->normalizeHref($this->moduleBasePath($path, $defaultLocale));
    }

    /** Only public providers use this lookup form after native canonicalization. */
    public function lookupPath(string $path): string
    {
        return $this->usesTrailingSlash() && $path !== '/'
            ? rtrim($path, '/')
            : $path;
    }

    /**
     * Return a safe relative Location while preserving the request query.
     * Paths arrive decoded from the legacy resolver, hence encode segments.
     */
    public function redirectLocation(string $path, string $query = ''): ?string
    {
        if (
            !str_starts_with($path, '/')
            || str_starts_with($path, '//')
            || str_contains($path, "\\")
            || preg_match('/[\x00-\x1F\x7F]/', $path . $query) === 1
            || preg_match('//u', $path) !== 1
        ) {
            return null;
        }

        $encoded = implode('/', array_map('rawurlencode', explode('/', $path)));
        return $encoded . ($query !== '' ? '?' . $query : '');
    }

    private function isFileLike(string $path): bool
    {
        return preg_match('~\.[a-z0-9]{1,12}\z~iD', $path) === 1;
    }
}
