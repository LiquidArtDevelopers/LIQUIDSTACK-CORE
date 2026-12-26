<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Public;

use App\Core\Routing\PublicUrlPolicy;
use RuntimeException;

final class CalendarPublicConfigLoader
{
    public const PROJECT_FILE = 'App/config/modules/calendar.php';
    public function load(string $projectRoot, array $languages, array $environment = []): CalendarPublicConfig
    {
        $root = realpath($projectRoot);
        if ($root === false) throw new RuntimeException('calendar.public.project_invalid');
        $file = $root . '/' . self::PROJECT_FILE;
        $raw = [];
        if (file_exists($file) || is_link($file)) {
            if (!is_file($file) || is_link($file) || !is_readable($file)) throw new RuntimeException('calendar.public.config_invalid');
            $level = ob_get_level(); ob_start();
            try { $raw = (static fn (string $path): mixed => require $path)($file); $output = ob_get_clean(); }
            catch (\Throwable) { while (ob_get_level() > $level) ob_end_clean(); throw new RuntimeException('calendar.public.config_invalid'); }
            if ($output !== '') throw new RuntimeException('calendar.public.config_invalid');
        }
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw)) || array_diff(array_keys($raw), ['public_enabled', 'public_paths', 'timezone', 'media_path', 'views', 'security_sources', 'content_fallback_locale', 'page_metadata', 'sitemap_path'])) throw new RuntimeException('calendar.public.config_invalid');
        if (isset($raw['public_enabled']) && !is_bool($raw['public_enabled']) || array_key_exists('public_enabled', $raw) && $raw['public_enabled'] === null) throw new RuntimeException('calendar.public.config_invalid');
        foreach(['timezone','media_path','sitemap_path'] as $field)if(array_key_exists($field,$raw)&&!is_string($raw[$field]))throw new RuntimeException('calendar.public.config_invalid');
        foreach(['public_paths','views','security_sources','page_metadata'] as $field)if(array_key_exists($field,$raw)&&!is_array($raw[$field]))throw new RuntimeException('calendar.public.config_invalid');
        $paths = $raw['public_paths'] ?? [];
        if (!is_array($paths) || array_diff(array_keys($paths), $languages)) throw new RuntimeException('calendar.public.config_invalid');
        $fallback=$raw['content_fallback_locale']??null;
        if($fallback!==null&&(!is_string($fallback)||!array_key_exists($fallback,$paths)))throw new RuntimeException('calendar.public.config_invalid');
        $views = $raw['views'] ?? ['index' => 'App/views/calendar-index.php', 'event' => 'App/views/calendar-event.php'];
        if (!is_array($views) || array_diff(array_keys($views), ['index', 'event'])) throw new RuntimeException('calendar.public.view_invalid');
        $resolved = [];
        foreach ($views as $kind => $relative) {
            if (!is_string($relative) || !preg_match('~\AApp/views/[a-zA-Z0-9/_-]+\.php\z~', $relative) || str_contains($relative, '//')) throw new RuntimeException('calendar.public.view_invalid');
            $path = $root . '/' . $relative;
            if (($raw['public_enabled'] ?? false) === true && (!is_file($path) || is_link($path) || !str_starts_with(str_replace('\\', '/', (string) realpath($path)), str_replace('\\', '/', $root) . '/'))) throw new RuntimeException('calendar.public.view_invalid');
            $resolved[$kind] = $path;
        }
        $defaultLocale = $environment['LANG_DEFAULT'] ?? null;
        if (!is_string($defaultLocale) || !in_array($defaultLocale, $languages, true)) {
            $defaultLocale = $languages[0] ?? 'en';
        }
        return new CalendarPublicConfig($raw['public_enabled'] ?? false, $paths, $raw['timezone'] ?? 'UTC', $raw['media_path'] ?? '/calendar/media', $resolved, new PublicUrlPolicy($environment), $defaultLocale, $raw['security_sources'] ?? [], $fallback, $raw['page_metadata']??[], $raw['sitemap_path'] ?? null);
    }
}
