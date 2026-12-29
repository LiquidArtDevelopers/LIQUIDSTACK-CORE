<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Http;

use App\Core\Support\Paths;

/** Identidad visual opcional del consumidor, siempre del mismo origen. */
final class WebAdminBrand
{
    private function __construct(
        public readonly string $name,
        public readonly ?string $logo,
        public readonly string $locale
    ) {
    }

    public static function forProject(string $root): ?self
    {
        $file = $root . '/App/config/webadmin-brand.php';
        if (!is_file($file) || is_link($file)) {
            return null;
        }
        $brand = (static fn (string $file): mixed => require $file)($file);
        if (!is_array($brand)) {
            return null;
        }
        $name = $brand['name'] ?? null;
        if (!is_string($name) || trim($name) === '') {
            return null;
        }
        $logo = $brand['logo'] ?? null;
        if (!is_string($logo)
            || !preg_match('~\A/assets/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\.(?:png|svg|jpe?g|avif|webp)\z~D', $logo)
            || !is_file(Paths::publicPathForProject($root) . $logo)) {
            $logo = null;
        }

        $locale = is_string($brand['locale'] ?? null) ? $brand['locale'] : '';
        return new self(trim($name), $logo, WebAdminAuthLabels::locale($locale));
    }
}
