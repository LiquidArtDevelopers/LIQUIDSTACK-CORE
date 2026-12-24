<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Rates;

use InvalidArgumentException;

/** Numeric euro amounts only. Keep the units, HTML and translated surrounding copy untouched. */
final class RateMoney
{
    // One amount may precede a second amount with a shared currency marker.
    private const EURO = '~<[^>]*>(*SKIP)(*F)|(?<![\p{L}\d.,])([0-9]{1,6}(?:[.,][0-9]{1,2})?)(?=(?:\s|&nbsp;)*(?:€|&euro;|euros?\b|euroko[a-z]*\b|\+\s*\d+(?:[.,]\d{1,2})?\s*€))~iu';

    public static function cents(string $value): int
    {
        if (preg_match('/\A([0-9]{1,6})(?:[,.]([0-9]{1,2}))?\z/D', trim($value), $m) !== 1) {
            throw new InvalidArgumentException('rates.amount');
        }
        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    public static function format(int $cents): string
    {
        if ($cents < 0 || $cents > 99999999) {
            throw new InvalidArgumentException('rates.amount');
        }
        return intdiv($cents, 100) . ',' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /** A zero and a price pending consultation have distinct meanings. @return list<int|null> */
    public static function read(string $value): array
    {
        if (preg_match('/\A(?:GRATIS|DOAN)\z/iu', trim($value))) {
            return [0];
        }
        if (preg_match('/\A(?:(?:A )?consultar|Kontsultatu)\z/iu', trim($value))) {
            return [null];
        }
        preg_match_all(self::EURO, $value, $matches);
        return array_map(self::cents(...), $matches[1]);
    }

    /** Only substitute tokens with a matching sequence in this exact field. */
    public static function apply(string $text, array $original, array $updated): string
    {
        if ($original === $updated) {
            return $text;
        }
        if ($original !== self::read($text) || count($updated) !== count($original)) {
            throw new InvalidArgumentException('rates.source_changed');
        }
        if (count($updated) === 1 && !preg_match(self::EURO, $text)) {
            return self::format($updated[0]) . ' €';
        }
        $i = 0;
        return preg_replace_callback(self::EURO, static function (array $match) use ($original, $updated, &$i): string {
            $slot = $i++;
            return $original[$slot] === $updated[$slot] ? $match[1] : self::format($updated[$slot]);
        }, $text) ?? throw new InvalidArgumentException('rates.source_changed');
    }
}
