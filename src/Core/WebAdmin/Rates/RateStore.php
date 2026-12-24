<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Rates;

use RuntimeException;

/**
 * Durable project data, outside the document root and Composer-owned trees.
 * A single atomic replacement covers every target and locale of a publication.
 */
final class RateStore
{
    private const MAX_BYTES = 4194304;
    private readonly string $directory;

    public function __construct(private readonly string $root)
    {
        $this->directory = $root . '/storage/webadmin/rates';
    }

    public static function enabled(string $root): bool
    {
        $config = $root . '/App/config/webadmin-rates.php';
        return is_file($config) && !is_link($config);
    }

    public function load(): array
    {
        $file = $this->directory . '/published.json';
        $this->checkPath(false);
        if (is_link($file)) {
            throw new RuntimeException('rates.storage');
        }
        if (!file_exists($file)) {
            return ['schema' => 1, 'groups' => []];
        }
        $json = @file_get_contents($file, false, null, 0, self::MAX_BYTES + 1);
        if (!is_string($json) || strlen($json) > self::MAX_BYTES) {
            throw new RuntimeException('rates.storage');
        }
        $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        if (($data['schema'] ?? null) !== 1 || !is_array($data['groups'] ?? null)) {
            throw new RuntimeException('rates.storage');
        }
        return $data;
    }

    /** Callback checks current source revision and returns the complete new state. */
    public function update(callable $change): array
    {
        $this->checkPath(true);
        $lockPath = $this->directory . '/write.lock';
        $lock = is_link($lockPath) ? false : @fopen($lockPath, 'c');
        if (!$lock) {
            throw new RuntimeException('rates.storage');
        }
        $tmp = null;
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('rates.busy');
            }
            $data = $this->load();
            $next = $change($data);
            if ($next === $data) {
                return $data;
            }
            $json = json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $tmp = $this->directory . '/.' . bin2hex(random_bytes(16)) . '.tmp';
            if (strlen($json) > self::MAX_BYTES || @file_put_contents($tmp, $json, LOCK_EX) !== strlen($json)) {
                throw new RuntimeException('rates.storage');
            }
            if (!@chmod($tmp, 0600) || !@rename($tmp, $this->directory . '/published.json')) {
                throw new RuntimeException('rates.storage');
            }
            return $next;
        } finally {
            if ($tmp !== null && is_file($tmp)) {
                @unlink($tmp);
            }
            fclose($lock);
        }
    }

    private function checkPath(bool $create): void
    {
        $path = $this->root;
        foreach (['storage', 'webadmin', 'rates'] as $segment) {
            $path .= '/' . $segment;
            if (is_link($path)) {
                throw new RuntimeException('rates.storage');
            }
            if ($create && !is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) {
                throw new RuntimeException('rates.storage');
            }
            if (file_exists($path) && !is_dir($path)) {
                throw new RuntimeException('rates.storage');
            }
        }
    }
}
