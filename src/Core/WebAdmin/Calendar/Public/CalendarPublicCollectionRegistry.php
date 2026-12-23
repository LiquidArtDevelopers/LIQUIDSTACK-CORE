<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Public;

use RuntimeException;

/** Registered code-owned pages only; no URL/path/file is supplied by a visitor. */
final class CalendarPublicCollectionRegistry
{
    private array $definitions = [];
    public function __construct(array $input = [])
    {
        if (count($input) > 128) throw new RuntimeException('calendar.public.collections_invalid');
        $paths = [];
        foreach ($input as $key => $data) {
            if (!is_string($key) || !is_array($data)) throw new RuntimeException('calendar.public.collections_invalid');
            $definition = CalendarPublicCollectionDefinition::fromArray($key, $data);
            foreach ($definition->paths as $path) {
                if (isset($paths[$path])) throw new RuntimeException('calendar.public.collection_path_collision');
                $paths[$path] = true;
            }
            $this->definitions[$key] = $definition;
        }
    }
    public static function forProject(string $root): self
    {
        $file = rtrim($root, '/\\') . '/App/config/calendar-collections.php';
        if (!file_exists($file) && !is_link($file)) return new self();
        if (!is_file($file) || is_link($file) || !is_readable($file)) throw new RuntimeException('calendar.public.collections_invalid');
        $level = ob_get_level(); ob_start();
        try { $input = (static fn (string $path): mixed => require $path)($file); $output = ob_get_clean(); }
        catch (\Throwable) { while (ob_get_level() > $level) ob_end_clean(); throw new RuntimeException('calendar.public.collections_invalid'); }
        if ($output !== '' || !is_array($input)) throw new RuntimeException('calendar.public.collections_invalid');
        return new self($input);
    }
    public function get(string $key): ?CalendarPublicCollectionDefinition { return $this->definitions[$key] ?? null; }
    public function all(): array { return array_values($this->definitions); }
    public function forPath(string $path): ?CalendarPublicCollectionDefinition
    {
        foreach ($this->definitions as $definition) if (in_array($path, $definition->paths, true)) return $definition;
        return null;
    }
    public function copy(string $root, CalendarPublicCollectionDefinition $definition, string $locale): array
    {
        if ($definition->path($locale) === null) throw new RuntimeException('calendar.public.not_found');
        $catalog = [];
        foreach (['global', $definition->content[$locale]] as $slug) {
            $directory = rtrim($root, '/\\') . '/App/config/languages/' . $slug;
            $file = $directory . '/' . $locale . '.json';
            if (!is_file($file) || is_link($file) || is_link($directory)) continue;
            $size = filesize($file); if ($size === false || $size > 4194304) throw new RuntimeException('calendar.public.copy_invalid');
            $data = json_decode((string) file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
            if (is_array($data)) $catalog = array_replace($catalog, $data);
        }
        $copy = []; foreach ($definition->copyKeys as $kind => $key) {
            $value = $catalog[$key]['text'] ?? null;
            if (is_string($value) && strlen($value) <= 8000) $copy[$kind] = ['key' => $key, 'text' => $value];
        }
        return $copy;
    }
}
