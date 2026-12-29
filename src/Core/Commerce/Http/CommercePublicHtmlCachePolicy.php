<?php

declare(strict_types=1);

namespace App\Core\Commerce\Http;

/** Listings and item pages must reflect the latest publication and basket state. */
final class CommercePublicHtmlCachePolicy
{
    /**
     * Response::emit replaces queued headers. Retain the project's privacy
     * restrictions and any additional dimensions of the rendered variant.
     *
     * @param list<string> $queuedHeaders
     * @return array<string, string>
     */
    public static function headers(bool $hasBasket, array $queuedHeaders): array
    {
        $private = $hasBasket;
        $vary = ['cookie' => 'Cookie'];
        foreach ($queuedHeaders as $header) {
            [$name, $value] = array_pad(explode(':', $header, 2), 2, '');
            if (
                strcasecmp($name, 'Cache-Control') === 0
                && preg_match('/(?:^|,)\s*(?:private|no-store)\b/i', $value) === 1
            ) {
                $private = true;
            }
            if (strcasecmp($name, 'Vary') !== 0) {
                continue;
            }
            foreach (explode(',', $value) as $field) {
                $field = trim($field);
                if ($field !== '') {
                    $vary[strtolower($field)] ??= $field;
                }
            }
        }

        return [
            'Cache-Control' => $private
                ? 'private, no-store, no-cache, must-revalidate, max-age=0'
                : 'public, no-cache, must-revalidate',
            'Vary' => isset($vary['*']) ? '*' : implode(', ', $vary),
        ];
    }
}
