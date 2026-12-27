<?php

declare(strict_types=1);

namespace App\Core\Social\Instagram;

use DateTimeImmutable;

/**
 * Projects media from the authorized owner into public references only.
 * Never keep raw Graph responses, temporary CDN URLs or pagination links.
 */
final class InstagramPosts
{
    /** @return list<array{permalink:string,timestamp:string,username:string}> */
    public static function select(array $rows, string $username): array
    {
        $posts = [];
        foreach ($rows as $row) {
            if (!is_string($row['username'] ?? null) || strtolower($row['username']) !== $username
                || !is_string($row['permalink'] ?? null)
                || !preg_match(
                    '~\Ahttps://(?:www\.)?instagram\.com/(?:([a-zA-Z0-9._]{1,30})/)?(p|reel)/([a-zA-Z0-9_-]{5,32})/?\z~D',
                    $row['permalink'],
                    $parts
                )
                || ($parts[1] !== '' && strtolower($parts[1]) !== $username)
                || !is_string($row['timestamp'] ?? null)
                || !preg_match('/^20\d\d-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|\+00:?00)$/D', $row['timestamp'])) {
                continue;
            }
            $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $row['timestamp']);
            if (!$date || $date->format('Y-m-d\TH:i:s') !== substr($row['timestamp'], 0, 19)
                || $date->getTimestamp() > time()) {
                continue;
            }
            $timestamp = $date->format(DATE_ATOM);
            $code = $parts[3];
            if (isset($posts[$code]) && $posts[$code]['timestamp'] >= $timestamp) {
                continue;
            }
            $posts[$code] = [
                'permalink' => "https://www.instagram.com/{$parts[2]}/{$code}/",
                'timestamp' => $timestamp,
                'username' => $username,
            ];
        }
        usort($posts, static fn(array $a, array $b): int => $b['timestamp'] <=> $a['timestamp']);
        return array_slice($posts, 0, 3);
    }
}
