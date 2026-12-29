<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Display;

use App\Core\WebAdmin\Calendar\Public\CalendarPublicConfig;
use App\Core\WebAdmin\SchoolDocuments\DocumentMetadata;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * An instance is a concrete route and a stable slot in a project-owned manifest.
 * Editors can narrow a feed but cannot change its origin, URL or authorization.
 */
final class ResourceSettings
{
    private array $locations = ['documents' => [], 'calendar' => []];
    private array $labels = [];
    private array $state = [];
    private ?string $directory = null;

    public static function manifest(string $root): array
    {
        $path = $root . '/App/config/webadmin-resources.php';
        return is_file($path) ? (require $path) : [];
    }

    public function __construct(string $root, ?array $environment = null)
    {
        $manifest = self::manifest($root);
        if (!$manifest) return;
        $this->labels = $manifest['categories'] ?? [];
        foreach ($this->locations as $kind => $_) {
            foreach ($manifest[$kind] ?? [] as $row) {
                $path = $row['path'];
                $id = $row['id'];
                $source = $kind === 'calendar' ? 'public' : ($row['source'] ?? '');
                if (!preg_match('~^/(?!/)[^?#\x00-\x20\\\\]*$~D', $path)
                    || !preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $id)
                    || !in_array($source, ['public', 'private'], true)) throw new RuntimeException('display.route');
                $key = self::key($path, $id, $source);
                if (isset($this->locations[$kind][$key])) throw new RuntimeException('display.duplicate');
                $this->locations[$kind][$key] = [
                    'id' => $id, 'path' => $path, 'source' => $source, 'label' => $row['label'] ?? $id,
                    'mode' => $row['mode'] ?? (!empty($row['categories']) ? 'categories' : 'all'),
                    'categories' => $row['categories'] ?? [], 'placement' => $row['placement'] ?? 'all',
                    'visible' => $row['visible'] ?? true, 'file' => $row['file'] ?? '',
                ];
            }
        }
        $env = $environment ?? $_ENV;
        $base = trim((string) ($env['LIQUIDSTACK_WEBADMIN_SCHOOL_DOCUMENTS_ROOT'] ?? ''));
        $media = rtrim(str_replace('\\', '/', (string) ($env['LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT'] ?? '')), '/');
        if ($base === '' && $media !== '') $base = dirname($media) . '/school-documents';
        if ($base === '' && in_array($env['DEV_MODE'] ?? null, [true, 1, '1'], true)) $base = $root . '/storage/webadmin/school-documents';
        if ($base === '') return;
        $base = rtrim(str_replace('\\', '/', $base), '/');
        if (!preg_match('~\A(?:[a-zA-Z]:)?/[^/]~', $base)
            || preg_match('~(?:^|/)(?:\.{1,2}|public|public_html|www)(?:/|$)~i', $base)
            || str_contains($base, "\0")
            || ($media !== '' && str_starts_with(strtolower($base) . '/', strtolower($media) . '/'))) {
            throw new RuntimeException('display.directory');
        }
        $this->directory = $base;
        $this->checkDirectory(false);
        $this->reload();
    }

    private static function key(string $path, string $id, string $source): string
    {
        return hash('sha256', (rtrim($path, '/') ?: '/') . "\0" . $id . "\0" . $source);
    }

    public static function documentCategories(string $projectRoot, ?array $environment = null): array
    {
        return (new self($projectRoot, $environment))->categories();
    }

    public function categories(): array
    {
        return array_replace($this->labels, $this->state['labels'] ?? []);
    }

    public static function calendar(string $projectRoot, string $path, string $id = 'agenda', ?array $environment = null): array
    {
        try {
            $row = (new self($projectRoot, $environment))->rows('calendar')[self::key($path, $id, 'public')] ?? null;
            return ['visible' => $row['visible'] ?? true, 'categories' => $row['categories'] ?? []];
        } catch (Throwable) {
            return ['visible' => false, 'categories' => []];
        }
    }

    /** Accept ONLY rows already authorized for this visitor. The source is set by the caller, never by request data. */
    public static function documents(string $projectRoot, string $path, string $id, string $source, array $files, ?array $environment = null): array
    {
        try {
            $row = (new self($projectRoot, $environment))->rows('documents')[self::key($path, $id, $source)] ?? null;
            return $row ? self::filter($row, $files) : [];
        } catch (Throwable) {
            return [];
        }
    }

    public static function filter(array $row, array $files): array
    {
        if ($row['visible'] !== true) return [];
        return array_values(array_filter($files, static function (array $file) use ($row): bool {
            if (($file['source'] ?? null) !== $row['source']) return false;
            if ($row['placement'] !== 'all' && $row['placement'] !== ($file['placement'] ?? null)) return false;
            return match ($row['mode']) {
                'all' => true,
                'file' => $row['file'] !== '' && $row['file'] === ($file['id'] ?? null),
                'categories' => (bool) array_intersect($row['categories'], $file['categories'] ?? []),
                'exclude' => !array_intersect($row['categories'], $file['categories'] ?? []),
                default => false,
            };
        }));
    }

    public function rows(string $kind): array
    {
        $rows = $this->locations[$kind] ?? [];
        foreach ($rows as $key => $row) {
            $data = $this->state[$kind][$key] ?? $row;
            $rows[$key] = $this->selectors($kind, $data) + $row;
        }
        return $rows;
    }

    private function selectors(string $kind, array $data): array
    {
        $calendar = $kind === 'calendar';
        $mode = $data['mode'] ?? null;
        $visible = $data['visible'] ?? null;
        $placement = $calendar ? 'all' : ($data['placement'] ?? null);
        $file = $mode === 'file' ? ($data['file'] ?? '') : '';
        $categories = in_array($mode, ['categories', 'exclude'], true) ? ($data['categories'] ?? []) : [];
        if (!is_bool($visible) || !in_array($placement, ['all', 'fixed', 'dated'], true)
            || !in_array($mode, $calendar ? ['all', 'categories'] : ['all', 'categories', 'file', 'exclude'], true)
            || ($mode === 'file' && (!is_string($file) || !preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $file)))
            || !is_array($categories) || !array_is_list($categories)
            || (in_array($mode, ['categories', 'exclude'], true) && !$categories)
            || (!$calendar && !DocumentMetadata::validSlugs($categories))
            || ($calendar && (count($categories) > 32 || array_filter($categories, static fn($slug) =>
                !is_string($slug) || !CalendarPublicConfig::validSlug($slug))))) {
            throw new InvalidArgumentException('display.selection');
        }
        return compact('mode', 'visible', 'placement', 'file', 'categories');
    }

    public function version(): string
    {
        return hash('sha256', serialize([$this->state, $this->locations, $this->labels]));
    }

    public function save(string $kind, string $key, array $data, string $version, array $allowedCategories, array $allowedFiles = []): void
    {
        if (!isset($this->locations[$kind][$key])) throw new InvalidArgumentException('display.unknown');
        $entry = $this->selectors($kind, $data);
        if (array_diff($entry['categories'], $allowedCategories)
            || ($entry['mode'] === 'file' && !in_array($entry['file'], $allowedFiles, true))) {
            throw new InvalidArgumentException('display.unavailable');
        }
        $this->write($version, $kind, $key, $entry);
    }

    public function category(string $slug, string $label, string $version): void
    {
        $label = trim($label);
        if (!DocumentMetadata::validSlugs([$slug]) || !preg_match('/\A[^\p{C}<>]{1,80}\z/u', $label)
            || (!isset($this->categories()[$slug]) && count($this->categories()) >= 64)) {
            throw new InvalidArgumentException('display.category');
        }
        $this->write($version, 'labels', $slug, $label);
    }

    private function checkDirectory(bool $create): void
    {
        $path = $this->directory ?? throw new RuntimeException('display.unconfigured');
        $missing = [];
        while (!is_dir($path)) {
            if (is_link($path) || file_exists($path) || dirname($path) === $path) throw new RuntimeException('display.invalid_path');
            $missing[] = $path;
            $path = dirname($path);
        }
        if (is_link($path) || str_replace('\\', '/', (string) realpath($path)) !== $path) throw new RuntimeException('display.linked_path');
        if ($create) foreach (array_reverse($missing) as $part) {
            if ((!@mkdir($part, 0700) && !is_dir($part)) || is_link($part)
                || str_replace('\\', '/', (string) realpath($part)) !== $part) throw new RuntimeException('display.create');
        }
    }

    private function reload(): void
    {
        $file = $this->directory . '/.webadmin-display.json';
        if (is_link($file)) throw new RuntimeException('display.link');
        if (!file_exists($file)) {
            $this->state = [];
            return;
        }
        $value = json_decode((string) file_get_contents($file), true, 12, JSON_THROW_ON_ERROR);
        if (!is_array($value) || ($value['schema'] ?? null) !== 1) throw new RuntimeException('display.schema');
        foreach (['labels', 'calendar', 'documents'] as $kind) {
            if (!is_array($value[$kind] ?? null)) throw new RuntimeException('display.structure');
        }
        $this->state = $value;
    }

    private function write(string $version, string $kind, string $key, array|string $entry): void
    {
        $this->checkDirectory(true);
        $file = $this->directory . '/.webadmin-display.json';
        if (is_link($file . '.lock') || !($lock = fopen($file . '.lock', 'c+'))) throw new RuntimeException('display.lock');
        try {
            if (!flock($lock, LOCK_EX)) throw new RuntimeException('display.busy');
            $this->reload();
            if (!hash_equals($this->version(), $version)) throw new InvalidArgumentException('display.conflict');
            $next = $this->state + ['schema' => 1, 'labels' => [], 'calendar' => [], 'documents' => []];
            $next[$kind][$key] = $entry;
            $json = json_encode($next, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $tmp = $file . '.' . bin2hex(random_bytes(16));
            if (file_put_contents($tmp, $json) !== strlen($json) || !chmod($tmp, 0600) || !rename($tmp, $file)) {
                throw new RuntimeException('display.save');
            }
            $this->state = $next;
        } finally {
            if (isset($tmp) && is_file($tmp)) @unlink($tmp);
            fclose($lock);
        }
    }
}
