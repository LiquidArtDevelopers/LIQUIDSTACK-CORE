<?php
declare(strict_types=1);

namespace App\Core\Seo;

use App\Core\Blog\Configuration\BlogConfigLoader;
use App\Core\Commerce\Configuration\CommerceConfigLoader;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicConfigLoader;
use RuntimeException;
use function App\Core\Support\shouldExcludeFromSitemap;

/** Shared discovery for CLI and HTTP. Never reads the content databases. */
final class SitemapPlan
{
    /** @param array<string,string> $paths endpoint => source */
    private function __construct(
        public readonly string $index,
        public readonly array $paths,
        public readonly array $aliases,
        public readonly array $providers,
        public readonly array $disabled,
        public readonly array $omit,
        public readonly bool $snapshot,
        public readonly bool $publish
    ) {}

    public static function settings(string $root): array
    {
        $file = $root . '/App/config/sitemaps.php';
        if (is_link($file)) throw new RuntimeException('sitemap.config_invalid');
        $settings = is_file($file) ? require $file : [];
        if (!is_array($settings)) throw new RuntimeException('sitemap.config_invalid');
        return $settings;
    }

    public static function create(ModuleRuntimeContext $ctx, array $settings, ?string $coreRoot = null): self
    {
        $keys = ['mode','index_path','additional_paths','providers','aliases','exclude','disabled','omit_paths','publish','snapshot'];
        if (array_diff(array_keys($settings), $keys) || in_array(null, $settings, true) || ($settings['mode'] ?? null) !== 'auto'
            || !is_bool($settings['publish'] ?? true) || !is_bool($settings['snapshot'] ?? false)) {
            throw new RuntimeException('sitemap.config_invalid');
        }
        foreach (array_diff($keys, ['mode','index_path','publish','snapshot']) as $key) {
            if (!is_array($settings[$key] ?? []) || (!in_array($key, ['aliases','providers'], true)
                && !array_is_list($settings[$key] ?? []))) throw new RuntimeException('sitemap.config_invalid');
        }
        $index = $settings['index_path'] ?? '/sitemap_index.xml';
        $providers = $settings['providers'] ?? [];
        $aliases = $settings['aliases'] ?? [];
        $exclude = $settings['exclude'] ?? [];
        $disabled = $settings['disabled'] ?? [];
        $publish = $settings['publish'] ?? true;
        foreach (array_merge($exclude, $disabled) as $module) {
            if (!in_array($module, ['calendar','blog','commerce'], true)) throw new RuntimeException('sitemap.invalid_module');
        }
        $root = $ctx->projectRoot();
        $registry = ModuleRegistry::forProject($root, $coreRoot);
        $languages = $ctx->languages();
        $env = $ctx->environment();
        $modules = [];
        if ($registry->isEnabled('blog')) {
            $modules['blog'] = (new BlogConfigLoader())->load($root, $languages, $env)->sitemapPath();
        }
        if ($registry->isEnabled('webadmin')) {
            $calendar = (new CalendarPublicConfigLoader())->load($root, $languages, $env);
            if ($calendar->sitemapPath() !== null) $modules['calendar'] = $calendar->sitemapPath();
        }
        if ($registry->isEnabled('commerce')) {
            $commerce = (new CommerceConfigLoader())->load($root, $languages, $env);
            if ($commerce->publicEnabled()) $modules['commerce'] = $commerce->sitemapPath();
        }
        $extras = $settings['additional_paths'] ?? [];
        $all = array_merge([$index, '/sitemap.xml'], array_values($modules), array_keys($providers), $extras, array_keys($aliases));
        SitemapIndex::validateChildren($all);
        foreach ($all as $path) {
            if (!str_ends_with($path, '.xml')) throw new RuntimeException('sitemap.invalid_xml_path');
        }
        SitemapIndex::validatePath($index);
        $paths = ['/sitemap.xml' => 'static'];
        $blocked = [];
        foreach ($modules as $module => $path) {
            // An excluded module normally keeps its own endpoint. On a preview site,
            // publish=false must also stop that endpoint before module dispatch.
            if (!$publish || in_array($module, $disabled, true)) $blocked[] = $path;
            if (!in_array($module, $disabled, true) && !in_array($module, $exclude, true)) $paths[$path] = $module;
        }
        foreach ($providers as $path => $provider) {
            if (!is_callable($provider)) throw new RuntimeException('sitemap.invalid_provider');
            $paths[$path] = 'provider';
        }
        foreach ($extras as $path) $paths[$path] = 'file';
        foreach ($aliases as $alias => $target) {
            if (!is_string($target) || ($target !== $index && !isset($paths[$target]))) {
                throw new RuntimeException('sitemap.unknown_alias_target');
            }
        }
        $omit = $settings['omit_paths'] ?? [];
        foreach ($omit as $path) {
            if (!is_string($path) || !str_starts_with($path, '/')) throw new RuntimeException('sitemap.invalid_omission');
        }
        return new self($index, $paths, $aliases, $providers, $blocked, $omit, $settings['snapshot'] ?? false, $publish);
    }

    public function dynamic(): bool
    {
        return (bool) array_diff($this->paths, ['static']);
    }

    public function robots(string $previous, string $origin): string
    {
        $text = preg_replace('/^[ \t]*sitemap[ \t]*:.*(?:\n|$)/mi', '', str_replace(["\r\n","\r"], "\n", $previous));
        $text = rtrim($text ?: '') ?: "User-agent: *\nAllow: /";
        if ($this->publish) $text .= "\n\nSitemap: " . SitemapIndex::origin($origin) . $this->index;
        return str_replace("\n", PHP_EOL, $text . "\n");
    }

    public function routes(array $routes, string $root): array
    {
        $reserved = array_merge([$this->index], array_keys($this->paths), array_keys($this->aliases), $this->disabled);
        foreach ($routes as $locale => $table) {
            if (array_intersect(array_keys($table), $reserved)) throw new RuntimeException('sitemap.route_collision');
            foreach ($table as $url => $meta) {
                if (!is_array($meta)) continue;
                $content = $meta['content'] ?? '';
                $robots = $meta['robots'] ?? '';
                if (is_string($content) && preg_match('~\A[a-z0-9_-]+\z~iD', $content)
                    && preg_match('~\A[a-z0-9_-]+\z~iD', (string) $locale)) {
                    $file = "$root/App/config/languages/$content/$locale.json";
                    if (is_file($file)) {
                        $catalogue = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
                        $robots = $meta['robots'] ?? $catalogue['robots'] ?? '';
                    }
                }
                if (is_array($robots)) $robots = $robots['content'] ?? '';
                if (!$this->publish || in_array($url, $this->omit, true) || !empty($meta['private'])
                    || ($meta['noindex'] ?? false) || (is_string($robots) && preg_match('/\b(noindex|none)\b/i', $robots))) {
                    $routes[$locale][$url]['sitemap'] = false;
                }
            }
        }
        return $routes;
    }

    /** Check the filtered build input before the legacy generator groups translations by key. */
    public function hasStaticPages(array $routes): bool
    {
        $pages = [];
        foreach ($routes as $locale => $table) {
            foreach ($table as $url => $meta) {
                if (!is_array($meta) || shouldExcludeFromSitemap($url, $meta)) continue;
                $key = $meta['translation_key'] ?? $meta['content'] ?? null;
                if (!$key) continue;
                if (isset($pages[$locale][$key])) {
                    throw new RuntimeException(sprintf(
                        'sitemap.duplicate_translation_key: %s %s and %s (set distinct translation_key values)',
                        $locale, $pages[$locale][$key], $url
                    ));
                }
                $pages[$locale][$key] = $url;
            }
        }
        return $pages !== [];
    }
}
