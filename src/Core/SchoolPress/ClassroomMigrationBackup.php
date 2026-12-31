<?php

declare(strict_types=1);

namespace App\Core\SchoolPress;

use PDO;
use RuntimeException;

/** @internal Called only by Classroom while it owns the migration write lock. */
final class ClassroomMigrationBackup
{
    private const FAILURE = 'SchoolPress backup unavailable';
    private const DATABASE = 'schoolpress.sqlite';

    public static function beforeMigration(string $dir, PDO $reader, int $version): void
    {
        if (is_link($dir) || is_link($dir . '/' . self::DATABASE)
            || (int) $reader->query('PRAGMA user_version')->fetchColumn() !== $version || !in_array($version, [1,2], true)) {
            throw new RuntimeException(self::FAILURE);
        }

        $base = $dir . '/backups';
        if (!is_dir($base) && !@mkdir($base, 0700)) throw new RuntimeException(self::FAILURE);
        self::privateDirectory($base);
        $stage = $base . '/.pending-' . bin2hex(random_bytes(16));
        if (!@mkdir($stage, 0700)) throw new RuntimeException(self::FAILURE);
        $database = $stage . '/' . self::DATABASE;
        $weather = $stage . '/weather.json';
        try {
            // VACUUM cannot run on the connection holding BEGIN IMMEDIATE. Use
            // the independent read-only connection and SQLite's consistent snapshot.
            $reader->prepare('VACUUM main INTO ?')->execute([$database]);
            $files = [self::DATABASE => self::seal($database)];
            self::verify($database, $version);

            // The logo is a BLOB in SQLite. Never copy sessions or SQLite sidecars.
            $cache = $dir . '/weather.json';
            if (is_link($cache)) throw new RuntimeException(self::FAILURE);
            if (file_exists($cache)) {
                if (!is_file($cache)) throw new RuntimeException(self::FAILURE);
                $data = @file_get_contents($cache, false, null, 0, 65537);
                if ($data === false || strlen($data) > 65536 || @file_put_contents($weather, $data) !== strlen($data)) {
                    throw new RuntimeException(self::FAILURE);
                }
                $files['weather.json'] = self::seal($weather);
            }

            // A rejected classroom request may roll back after a valid snapshot.
            // Retrying reuses only an identical verified copy, never overwriting it.
            $target = $base . '/v' . $version . '-' . hash('sha256', implode('', $files));
            if (file_exists($target) || is_link($target)) {
                self::privateDirectory($target);
                foreach ($files as $name => $hash) {
                    $file = $target . '/' . $name;
                    if (is_link($file) || !is_file($file) || !self::isPrivate($file) || @hash_file('sha256', $file) !== $hash) {
                        throw new RuntimeException(self::FAILURE);
                    }
                }
                return;
            }
            if (!@rename($stage, $target)) throw new RuntimeException(self::FAILURE);
        } finally {
            if (is_dir($stage) && !is_link($stage)) {
                foreach ([$weather, $database] as $file) if (is_file($file)) @unlink($file);
                @rmdir($stage);
            }
        }
    }

    private static function privateDirectory(string $path): void
    {
        if (is_link($path) || !is_dir($path) || !self::isPrivate($path)) throw new RuntimeException(self::FAILURE);
    }

    private static function isPrivate(string $path): bool
    {
        // Windows inherits the ACL of the private storage directory.
        return PHP_OS_FAMILY === 'Windows' || ((@fileperms($path) ?: 0777) & 0077) === 0;
    }

    private static function seal(string $file): string
    {
        if (is_link($file) || !is_file($file) || !@chmod($file, 0600)) throw new RuntimeException(self::FAILURE);
        clearstatcache(true, $file);
        if (!self::isPrivate($file)) throw new RuntimeException(self::FAILURE);
        $stream = @fopen($file, 'r+b');
        if (!$stream) throw new RuntimeException(self::FAILURE);
        try {
            if (!fsync($stream)) throw new RuntimeException(self::FAILURE);
        } finally {
            fclose($stream);
        }
        return hash_file('sha256', $file) ?: throw new RuntimeException(self::FAILURE);
    }

    private static function verify(string $file, int $version): void
    {
        $copy = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $copy->exec('PRAGMA query_only = ON');
        if ((int) $copy->query('PRAGMA user_version')->fetchColumn() !== $version
            || $copy->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) !== ['ok']
            || $copy->query('PRAGMA foreign_key_check')->fetchColumn() !== false) {
            throw new RuntimeException(self::FAILURE);
        }
        $tables = $copy->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        if (array_diff(['settings', 'profiles', 'stories', 'extra_student_languages', 'issue',
            'identity', 'editorial_audit', 'pupil_attempts', 'pupil_failures'], $tables)) {
            throw new RuntimeException(self::FAILURE);
        }
    }
}
