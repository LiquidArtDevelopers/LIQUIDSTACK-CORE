<?php
declare(strict_types=1);

namespace App\Core\Seo;

use App\Core\Environment\ProjectRuntimeProfile;
use InvalidArgumentException;
use RuntimeException;

/** Shared by the build and by projects serving historical index URLs dynamically. */
final class SitemapIndex
{
    private const MARKER = '<!-- LiquidStack sitemap index -->';

    public static function origin(string $value): string
    {
        $origin = ProjectRuntimeProfile::fromEnvironment(['RAIZ' => $value, 'DEV_MODE' => '0'])->origin();
        $host = strtolower(trim((string) parse_url($origin, PHP_URL_HOST), '[]'));
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_starts_with($host, '127.')
            || $host === '0.0.0.0' || $host === '::1') {
            throw new InvalidArgumentException('sitemap.origin_invalid');
        }
        return $origin;
    }

    /** @param list<string> $children */
    public static function validateChildren(array $children): void
    {
        if (!array_is_list($children) || !$children || count($children) > 50000) {
            throw new InvalidArgumentException('sitemap.children_invalid');
        }
        $seen = [];
        foreach ($children as $child) {
            // Public module endpoints can live below a directory or have no extension.
            if (!is_string($child) || strlen($child) > 512
                || !preg_match('~\A(?:/[a-zA-Z0-9][a-zA-Z0-9._-]*)+\z~', $child)) {
                throw new InvalidArgumentException('sitemap.invalid_path');
            }
            if (isset($seen[$child])) throw new InvalidArgumentException('sitemap.duplicate_path');
            $seen[$child] = true;
        }
    }

    /** @param list<string> $children */
    public static function render(string $origin, string $path, array $children): string
    {
        $origin = self::origin($origin);
        self::validatePath($path);
        self::validateChildren($children);
        if (in_array($path, $children, true)) throw new InvalidArgumentException('sitemap.duplicate_path');
        $xml = ['<?xml version="1.0" encoding="UTF-8"?>', self::MARKER,
            '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'];
        foreach ($children as $child) {
            $xml[] = '  <sitemap><loc>' . htmlspecialchars($origin . $child, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                . '</loc></sitemap>';
        }
        $xml[] = '</sitemapindex>';
        $document = implode("\n", $xml) . "\n";
        if (strlen($document) > 52428800) throw new InvalidArgumentException('sitemap.index_too_large');
        return $document;
    }

    public static function assertWritableIndex(string $file): void
    {
        if (is_link($file) || (file_exists($file) && (!is_file($file)
            || !str_contains((string) file_get_contents($file, false, null, 0, 256), self::MARKER)))) {
            throw new RuntimeException('sitemap.unmanaged_index');
        }
    }

    private static function validatePath(mixed $path): void
    {
        if (!is_string($path) || !preg_match('~\A/[a-zA-Z0-9][a-zA-Z0-9_-]*\.xml\z~', $path)) {
            throw new InvalidArgumentException('sitemap.invalid_path');
        }
    }
}
