<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Social;

use RuntimeException;

/** One private, atomic snapshot per site and Instagram account. No writes on public reads. */
final class SocialStorage
{
    private const SIZE = 32768;
    private readonly string $directory;

    public function __construct(string $root, string $username, string $override)
    {
        $base = str_replace('\\', '/', rtrim($override !== '' ? $override : $root . '/storage/webadmin/social', '/\\'));
        if (!preg_match('~\A(?:[a-zA-Z]:)?/[^/]~', $base)
            || preg_match('~(?:^|/)(?:\.{1,2}|public|public_html|www)(?:/|$)~i', $base)
            || str_contains($base, "\0")) {
            throw new RuntimeException('social.directory');
        }
        $this->directory = $base . '/' . $username;
    }

    private function ensure(bool $create): void
    {
        $path = $this->directory;
        $missing = [];
        while (!is_dir($path)) {
            if (is_link($path) || file_exists($path) || dirname($path) === $path) {
                throw new RuntimeException('social.path');
            }
            $missing[] = $path;
            $path = dirname($path);
        }
        $this->verify($path);
        if ($create) {
            foreach (array_reverse($missing) as $part) {
                if (!@mkdir($part, 0700) && !is_dir($part)) {
                    throw new RuntimeException('social.create');
                }
                $this->verify($part);
            }
        }
    }

    private function verify(string $path): void
    {
        $real = realpath($path);
        if ($real === false || is_link($path) || str_replace('\\', '/', $real) !== str_replace('\\', '/', $path)) {
            throw new RuntimeException('social.path');
        }
    }

    public function sessions(): string
    {
        $this->ensure(true);
        $path = $this->directory . '/sessions';
        if (!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) {
            throw new RuntimeException('social.sessions');
        }
        $this->verify($path);
        return $path;
    }

    public function read(): ?array
    {
        $this->ensure(false);
        $file = $this->directory . '/state.json';
        if (is_link($file)) {
            throw new RuntimeException('social.file');
        }
        if (!file_exists($file)) {
            return null;
        }
        $raw = is_file($file) ? @file_get_contents($file, false, null, 0, self::SIZE + 1) : false;
        $state = is_string($raw) && strlen($raw) <= self::SIZE ? json_decode($raw, true, 12) : null;
        if (!is_array($state) || ($state['schema'] ?? null) !== 1) {
            throw new RuntimeException('social.snapshot');
        }
        return $state;
    }

    public function write(callable $change): void
    {
        $this->ensure(true);
        $path = $this->directory . '/state.lock';
        $lock = is_link($path) ? false : @fopen($path, 'c');
        if (!$lock) {
            throw new RuntimeException('social.lock');
        }
        $tmp = null;
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('social.busy');
            }
            $next = $change($this->read());
            $json = json_encode($next, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if (strlen($json) > self::SIZE) {
                throw new RuntimeException('social.limit');
            }
            $tmp = $this->directory . '/.' . bin2hex(random_bytes(16)) . '.tmp';
            $file = @fopen($tmp, 'xb');
            if (!$file) {
                $tmp = null;
                throw new RuntimeException('social.open');
            }
            try {
                if (!@chmod($tmp, 0600) || fwrite($file, $json) !== strlen($json) || !fflush($file)) {
                    throw new RuntimeException('social.write');
                }
            } finally {
                fclose($file);
            }
            if (!@rename($tmp, $this->directory . '/state.json')) {
                throw new RuntimeException('social.publish');
            }
        } finally {
            if ($tmp !== null && is_file($tmp)) {
                @unlink($tmp);
            }
            fclose($lock);
        }
    }
}
