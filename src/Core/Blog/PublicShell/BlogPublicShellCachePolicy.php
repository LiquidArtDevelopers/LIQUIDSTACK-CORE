<?php

declare(strict_types=1);

namespace App\Core\Blog\PublicShell;

/** Opt-in privacy for project HTML shells containing session-bound forms. */
final class BlogPublicShellCachePolicy
{
    /** @param array<string, string> $headers @return array<string, string> */
    public static function apply(array $headers, bool $privateCache): array
    {
        if (!$privateCache) {
            return $headers;
        }

        $current = $headers['Cache-Control'] ?? '';
        if (preg_match('/(?:^|,)\s*no-store\s*(?:,|$)/i', $current) === 1) {
            // Preserve preview/error restrictions that are already stronger.
            $current = implode(', ', array_filter(
                array_map('trim', explode(',', $current)),
                static fn (string $directive): bool => strtolower($directive) !== 'public'
            ));
            $headers['Cache-Control'] = $current;
            if (preg_match('/(?:^|,)\s*private\s*(?:,|$)/i', $current) !== 1) {
                $headers['Cache-Control'] = $current . ', private';
            }
        } else {
            $headers['Cache-Control'] = 'no-store, private';
        }

        return $headers;
    }
}
