<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Social;

use InvalidArgumentException;

/**
 * Editorial settings are project-owned. Posts contain references only.
 * Never fetch a submitted URL. Only rebuild permalinks on the official host.
 */
final class InstagramSelection
{
    /** @param array<string,mixed> $values */
    public static function normalize(array $values, string $username): array
    {
        $mode = $values['mode'] ?? null;
        $profile = $values['profile'] ?? false;
        $rows = $values['posts'] ?? [];
        if (!in_array($mode, ['manual', 'automatic', 'mixed'], true)
            || !in_array($profile, [true, false, '1', '0', 1, 0], true)
            || !is_array($rows) || !array_is_list($rows) || count($rows) > 3) {
            throw new InvalidArgumentException('social.settings');
        }

        $posts = [];
        foreach ($rows as $url) {
            if (!is_string($url)) {
                throw new InvalidArgumentException('social.post');
            }
            if (trim($url) === '') {
                continue;
            }
            $url = trim($url);
            // Instagram share links may include the account, tracking parameters and a fragment.
            if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
                || !preg_match('~\Ahttps://(?:www\.|m\.)?instagram\.com/(?:([a-zA-Z0-9_.]{1,30})/)?(p|reel)/([A-Za-z0-9_-]{5,32})/?(?:[?#].*)?\z~D', $url, $parts)
                || ($parts[1] !== '' && strtolower($parts[1]) !== $username)
                || isset($posts[$parts[3]])) {
                throw new InvalidArgumentException('social.post');
            }
            $posts[$parts[3]] = "https://www.instagram.com/{$parts[2]}/{$parts[3]}/";
        }
        if ($mode !== 'automatic' && $profile && count($posts) > 2) {
            throw new InvalidArgumentException('social.slots');
        }
        return ['mode' => $mode, 'profile' => (bool) $profile, 'posts' => array_values($posts)];
    }

    /** @return list<array{permalink:string}> */
    public static function items(string $username, array $settings, array $latest): array
    {
        $items = [];
        if ($settings['profile']) {
            $items['profile'] = ['permalink' => "https://www.instagram.com/{$username}/"];
        }
        $fixed = $settings['mode'] === 'automatic' ? [] : $settings['posts'];
        $feed = $settings['mode'] === 'manual' ? [] : $latest;
        foreach (array_merge($fixed, $feed) as $url) {
            $code = basename($url);
            $items['post:' . $code] ??= ['permalink' => $url];
            if (count($items) === 3) {
                break;
            }
        }
        return array_values($items);
    }
}
