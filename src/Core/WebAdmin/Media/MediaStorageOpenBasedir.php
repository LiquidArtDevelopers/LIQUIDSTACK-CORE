<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Media;

/** @internal Lexical limit for ancestor checks, never a substitute for PHP's filesystem policy. */
final class MediaStorageOpenBasedir
{
    /**
     * The input path is already absolute and normalized by PrivateMediaStorage.
     * Return a comparison key, including '' for Unix /, or null if unrestricted.
     * Never resolve a candidate through realpath: a link at the boundary itself
     * must still be inspected using its original spelling.
     */
    public static function boundary(
        string $path,
        string $restriction,
        string $workingDirectory,
        bool $windows
    ): ?string {
        if ($restriction === '') {
            return null;
        }

        $path = rtrim($windows ? strtolower(str_replace('\\', '/', $path)) : $path, '/');
        $boundary = null;
        foreach (explode($windows ? ';' : ':', $restriction) as $entry) {
            if ($entry === '') {
                continue;
            }

            $base = self::base($entry, $workingDirectory, $windows);
            // If roots overlap, validate every inspectable ancestor, not just
            // those below the most specific entry. Do not match sibling names.
            if ($base !== null && str_starts_with($path . '/', $base . '/')
                && ($boundary === null || strlen($base) < strlen($boundary))) {
                $boundary = $base;
            }
        }

        if ($boundary === null) {
            throw new MediaException('webadmin.media.storage_root_invalid');
        }

        return $boundary;
    }

    private static function base(
        string $entry,
        string $workingDirectory,
        bool $windows
    ): ?string {
        if ($windows) {
            $entry = strtolower(str_replace('\\', '/', $entry));
            // Media roots on Windows are drive-qualified. Never reinterpret
            // a UNC rule as a directory on the current drive.
            if (str_starts_with($entry, '//')) {
                return null;
            }
            $workingDirectory = strtolower(str_replace('\\', '/', $workingDirectory));
        }
        $absolute = $windows
            ? preg_match('/\A[a-z]:\//', $entry) === 1
            : str_starts_with($entry, '/');
        if (!$absolute) {
            if ($workingDirectory === '' || ($windows && str_contains($entry, ':'))) {
                return null;
            }
            $entry = $windows && str_starts_with($entry, '/')
                ? substr($workingDirectory, 0, 2) . $entry
                : $workingDirectory . '/' . $entry;
        }

        $segments = [];
        foreach (explode('/', $entry) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            // Never guess the meaning of parent traversal across a link.
            if ($segment === '..') {
                return null;
            }
            $segments[] = $segment;
        }

        return rtrim(($windows ? '' : '/') . implode('/', $segments), '/');
    }
}
