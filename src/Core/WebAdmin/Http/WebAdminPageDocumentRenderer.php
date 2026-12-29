<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Http;

/**
 * Shared, dependency-free document shell for every private WebAdmin screen.
 *
 * Assets live in the module-owned public namespace and are synchronized by
 * the WebAdmin manifest. Keeping the shell here prevents each feature
 * renderer from growing its own head, CSP assumptions or body contract.
 */
final class WebAdminPageDocumentRenderer
{
    // BASE and its consumers own the icon. Never load the public head or third-party assets here.
    public const FAVICON_LINK = '<link rel="icon" href="/favicon.ico" type="image/x-icon">';
    public const STYLESHEET_PATH = '/assets/modules/webadmin/webadmin.css';
    public const SCRIPT_PATH = '/assets/modules/webadmin/webadmin.js';

    /** Only validated module paths can reach this method. Vite already fingerprints project CSS. */
    private static function assetUrl(string $path, ?int $revision = null): string
    {
        if ($revision !== null) {
            return $path . '?v=' . $revision;
        }
        if (!str_starts_with($path, '/assets/modules/')) {
            return $path;
        }

        [$module, $asset] = explode('/', substr($path, strlen('/assets/modules/')), 2);
        $source = dirname(__DIR__, 4) . '/modules/' . $module . '/published/assets/' . $asset;
        $hash = is_file($source) && is_readable($source) ? hash_file('sha256', $source) : false;

        return $hash === false ? $path : $path . '?v=' . substr($hash, 0, 12);
    }

    public function render(
        string $title,
        string $body,
        ?WebAdminPageAssets $assets = null,
        string $language = 'es'
    ): string
    {
        $assets ??= new WebAdminPageAssets();
        $stylesheets = '<link rel="stylesheet" href="'
            . self::assetUrl(self::STYLESHEET_PATH) . '">';
        foreach ($assets->stylesheets() as $stylesheet) {
            if ($stylesheet === self::STYLESHEET_PATH) {
                continue;
            }
            $stylesheets .= '<link rel="stylesheet" href="'
                . self::assetUrl($stylesheet, $assets->revision) . '">';
        }
        $scripts = '<script src="' . self::assetUrl(self::SCRIPT_PATH)
            . '" defer></script>';
        foreach ($assets->scripts() as $script) {
            if ($script === self::SCRIPT_PATH) {
                continue;
            }
            $scripts .= '<script src="' . self::assetUrl($script, $assets->revision) . '" defer></script>';
        }

        return '<!doctype html><html lang="' . htmlspecialchars($language, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex,nofollow,noarchive">'
            . self::FAVICON_LINK
            . $stylesheets
            . '<title>' . htmlspecialchars(
                $title,
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8',
                false
            ) . '</title></head><body class="webadmin">'
            . $body
            . $scripts
            . '</body></html>';
    }
}
