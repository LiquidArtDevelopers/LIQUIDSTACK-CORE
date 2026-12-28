#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Core\Support\Paths;
use App\Core\Seo\SitemapIndex;
use App\Core\Seo\SitemapPlan;
use App\Core\Commerce\Configuration\CommerceConfigLoader;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicConfigLoader;
use App\Core\Blog\Configuration\BlogConfigLoader;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use Dotenv\Dotenv;

require_once __DIR__ . '/../../vendor/autoload.php';

Paths::setProjectRoot(dirname(__DIR__, 2));

$dotenv = Dotenv::createImmutable(Paths::projectRoot());
$dotenv->safeLoad();

$arrayRutasGet = require Paths::appPath() . '/config/routes/get.php';

if (empty($arrayRutasGet) || !isset($arrayRutasGet[$_ENV['LANG_DEFAULT'] ?? 'es'])) {
    fwrite(STDERR, "Error: No se encontraron rutas válidas en el idioma por defecto.\n");
    exit(1);
}

// Validate the full plan before touching the previous build. Never publish localhost.
$publicPath = Paths::publicPath();
$productionHost = SitemapIndex::origin(getProductionHost());
$_ENV['RAIZ'] = $productionHost;
$root = Paths::projectRoot();
$languages = (new ModuleRuntimeContext($root, $_ENV))->languages() ?: array_keys($arrayRutasGet);
$registry = ModuleRegistry::forProject($root);
$settings = SitemapPlan::settings($root);
if (($settings['mode'] ?? null) === 'auto') {
    $plan = SitemapPlan::create(new ModuleRuntimeContext($root, $_ENV), $settings);
    $routes = $plan->routes($arrayRutasGet, $root);
    $index = $publicPath . $plan->index;
    $robots = $publicPath . '/robots.txt';
    SitemapIndex::assertWritableIndex($index);
    foreach (array_merge($plan->paths, $plan->aliases, array_fill_keys($plan->disabled, 'disabled')) as $endpoint => $type) {
        $file = $publicPath . $endpoint;
        if (is_link($file) || ($type === 'file' && !is_file($file))
            || (!in_array($type, ['static','file'], true) && file_exists($file))) {
            throw new RuntimeException('sitemap.module_file_collision: ' . $endpoint);
        }
    }
    if (is_link($robots)) throw new RuntimeException('sitemap.unsafe_robots');
    $text = $plan->robots(is_file($robots) ? file_get_contents($robots) : '', $productionHost);
    $hasPages = $plan->publish && $plan->hasStaticPages($routes);
    if (!$hasPages && $plan->publish && !$plan->dynamic()) {
        throw new RuntimeException('sitemap.no_publishable_routes');
    }
    if ($hasPages) {
        generarSitemapMultilingue($routes, $publicPath);
    } else {
        $empty = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"/>';
        if (file_put_contents($publicPath . '/sitemap.xml', $empty, LOCK_EX) !== strlen($empty)) {
            throw new RuntimeException('sitemap.write_failed');
        }
    }
    if (($plan->dynamic() && !$plan->snapshot) || !$plan->publish) {
        // Only a previously managed build may be retired. Never shadow the HTTP controller.
        if (is_file($index) && !unlink($index)) throw new RuntimeException('sitemap.index_retire_failed');
    } else {
        $children = $plan->paths;
        if (!$hasPages) unset($children['/sitemap.xml']);
        $xml = SitemapIndex::render($productionHost, $plan->index, array_keys($children));
        if (file_put_contents($index, $xml, LOCK_EX) !== strlen($xml)) throw new RuntimeException('sitemap.index_write_failed');
    }
    if (file_put_contents($robots, $text, LOCK_EX) !== strlen($text)) throw new RuntimeException('sitemap.robots_write_failed');
    echo "Sitemap generado y robots.txt actualizado.\n";
    return;
}
if (!is_array($settings) || array_diff(array_keys($settings), ['index_path', 'additional_paths'])
    || (array_key_exists('index_path', $settings) && !is_string($settings['index_path']))
    || (array_key_exists('additional_paths', $settings) && !is_array($settings['additional_paths']))
    || !array_is_list($settings['additional_paths'] ?? [])) {
    throw new RuntimeException('sitemap.config_invalid');
}
$indexPath = $settings['index_path'] ?? null;
$children = ['/sitemap.xml'];
if ($registry->isEnabled('blog')) {
    $children[] = (new BlogConfigLoader())->load($root, $languages, $_ENV)->sitemapPath();
}
if ($registry->isEnabled('webadmin')) {
    $calendar = (new CalendarPublicConfigLoader())->load($root, $languages, $_ENV);
    if ($calendar->sitemapPath() !== null) $children[] = $calendar->sitemapPath();
}
if ($indexPath !== null && $registry->isEnabled('commerce')) {
    $commerce = (new CommerceConfigLoader())->load($root, $languages, $_ENV);
    if ($commerce->publicEnabled()) $children[] = $commerce->sitemapPath();
}
foreach (array_slice($children, 1) as $endpoint) {
    if (is_file($publicPath . $endpoint) || is_link($publicPath . $endpoint)) {
        throw new RuntimeException('sitemap.module_file_collision: ' . $endpoint);
    }
}
foreach ($settings['additional_paths'] ?? [] as $extra) {
    if (!is_string($extra) || !str_ends_with($extra, '.xml')) throw new RuntimeException('sitemap.invalid_extra');
    $children[] = $extra;
}
SitemapIndex::validateChildren($children);
foreach ($children as $path) {
    foreach ($arrayRutasGet as $routes) {
        if (isset($routes[$path]) && !in_array($path, $settings['additional_paths'] ?? [], true)) {
            throw new RuntimeException('sitemap.route_collision');
        }
    }
}
if ($indexPath !== null) {
    foreach ($arrayRutasGet as $routes) {
        if (isset($routes[$indexPath])) throw new RuntimeException('sitemap.index_route_collision');
    }
    $xml = SitemapIndex::render($productionHost, $indexPath, $children);
    SitemapIndex::assertWritableIndex($publicPath . $indexPath);
}

generarSitemapMultilingue($arrayRutasGet, $publicPath);
if ($indexPath !== null) {
    if (!is_file($publicPath . '/sitemap.xml') || file_put_contents($publicPath . $indexPath, $xml, LOCK_EX) !== strlen($xml)) {
        throw new RuntimeException('sitemap.index_write_failed');
    }
    array_unshift($children, $indexPath);
}
foreach ($children as $child) {
    ensureRobotsTxtHasSitemap($publicPath . '/robots.txt', $productionHost . $child);
}

echo "Sitemap generado y robots.txt actualizado.\n";

function getProductionHost(): string
{
    $candidates = [
        $_ENV['HOST_PRODUCCION'] ?? null,
        $_ENV['HOST_PRODUCTION'] ?? null,
        $_ENV['PRODUCTION_HOST'] ?? null,
        $_ENV['RAIZ'] ?? null,
    ];

    foreach ($candidates as $candidate) {
        if (!is_string($candidate)) {
            continue;
        }

        $trimmed = trim($candidate);
        if ($trimmed !== '') {
            return rtrim($trimmed, '/');
        }
    }

    return '';
}

function ensureRobotsTxtHasSitemap(string $robotsPath, string $sitemapUrl): void
{
    $directory = dirname($robotsPath);
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException("No se pudo crear el directorio para robots.txt: {$directory}");
    }

    $robotsContent = '';
    if (is_file($robotsPath)) {
        $robotsContent = (string) file_get_contents($robotsPath);
    } else {
        $robotsContent = "User-agent: *" . PHP_EOL . "Allow: /" . PHP_EOL . PHP_EOL;
    }

    $robotsContent = normalizeLineEndings($robotsContent);
    $sitemapLine = 'Sitemap: ' . $sitemapUrl;
    $targetPath = parse_url($sitemapUrl, PHP_URL_PATH);
    if (!is_string($targetPath) || $targetPath === '') {
        throw new RuntimeException('La URL del sitemap no contiene una ruta válida.');
    }

    $lines = explode(PHP_EOL, rtrim($robotsContent));
    $normalizedLines = [];
    $targetWritten = false;
    foreach ($lines as $line) {
        if (preg_match('/\Asitemap:\s*(\S+)\s*\z/i', $line, $matches) === 1) {
            $existingPath = parse_url($matches[1], PHP_URL_PATH);
            if (is_string($existingPath) && $existingPath === $targetPath) {
                if (!$targetWritten) {
                    $normalizedLines[] = $sitemapLine;
                    $targetWritten = true;
                }
                continue;
            }
        }
        $normalizedLines[] = $line;
    }

    if (!$targetWritten) {
        while ($normalizedLines !== [] && end($normalizedLines) === '') {
            array_pop($normalizedLines);
        }
        if ($normalizedLines !== []) {
            $normalizedLines[] = '';
        }
        $normalizedLines[] = $sitemapLine;
    }

    $robotsContent = rtrim(implode(PHP_EOL, $normalizedLines)) . PHP_EOL;
    if (is_link($robotsPath) || file_put_contents($robotsPath, $robotsContent, LOCK_EX) !== strlen($robotsContent)) {
        throw new RuntimeException('sitemap.robots_write_failed');
    }
}

function normalizeLineEndings(string $content): string
{
    return (string) preg_replace('/\r\n|\r|\n/', PHP_EOL, $content);
}
