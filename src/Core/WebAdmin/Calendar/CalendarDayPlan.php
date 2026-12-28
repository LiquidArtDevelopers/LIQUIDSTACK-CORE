<?php
declare(strict_types=1);

namespace App\Core\WebAdmin\Calendar;

use App\Core\WebAdmin\Calendar\Public\CalendarPublicConfig;
use DateTimeImmutable;
use DateTimeZone;

/** Local civil dates, independent of events, UTC offsets and daylight-saving transitions. */
final class CalendarDayPlan
{
    public const SYMBOLS = ['circle', 'diamond', 'triangle', 'star', 'cross', 'bridge', 'bar', 'bow'];
    public const MAX_TYPES = 48;
    public const MAX_RANGES = 512;
    public const MAX_HOURS = 8;
    public const MAX_BYTES = 262144;

    public static function blank(string $scope): array
    {
        return ['scope' => $scope, 'lock_version' => 0, 'types' => [], 'ranges' => []];
    }

    /** The registry, not the shape of the slug, determines which calendars can be edited. */
    public static function normalize(array $plan, ?array $locales = null): array
    {
        CalendarEventInput::keys($plan, ['scope', 'lock_version', 'types', 'ranges']);
        $scope = $plan['scope'] ?? null;
        if (!is_string($scope) || ($scope !== '' && !CalendarPublicConfig::validSlug($scope))) {
            CalendarEventInput::fail('scope');
        }
        $version = $plan['lock_version'] ?? null;
        if (!is_int($version) || $version < 0 || $version > 2147483647) {
            CalendarEventInput::fail('lock_version');
        }

        $types = [];
        foreach (self::items($plan['types'] ?? null, 'types', self::MAX_TYPES) as $i => $type) {
            $field = "types.$i";
            if (!is_array($type)) CalendarEventInput::fail($field);
            CalendarEventInput::keys($type, ['id', 'labels', 'color', 'symbol', 'hours', 'notes']);
            $id = $type['id'] ?? null;
            if (!is_string($id) || !preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $id) || isset($types[$id])) {
                CalendarEventInput::fail("$field.id");
            }
            $labels = self::translations($type['labels'] ?? null, "$field.labels", 100, $locales);
            if (!$labels) CalendarEventInput::fail("$field.labels", 'required');
            $color = $type['color'] ?? null;
            if (!is_string($color) || !preg_match('/\A#[0-9a-fA-F]{6}\z/', $color)) {
                CalendarEventInput::fail("$field.color");
            }
            $symbol = $type['symbol'] ?? null;
            if (!in_array($symbol, self::SYMBOLS, true)) CalendarEventInput::fail("$field.symbol");
            $hours = self::items($type['hours'] ?? [], "$field.hours", self::MAX_HOURS);
            $previous = '';
            foreach ($hours as $j => $pair) {
                if (!is_array($pair) || !array_is_list($pair) || count($pair) !== 2
                    || !self::time($pair[0]) || !self::time($pair[1]) || $pair[0] >= $pair[1] || $pair[0] < $previous) {
                    CalendarEventInput::fail("$field.hours.$j", 'invalid_interval');
                }
                $previous = $pair[1];
            }
            $types[$id] = [
                'id' => $id, 'labels' => $labels, 'color' => strtoupper($color),
                'symbol' => $symbol, 'hours' => $hours,
                'notes' => self::translations($type['notes'] ?? [], "$field.notes", 300, $locales),
            ];
        }

        $ranges = [];
        foreach (self::items($plan['ranges'] ?? null, 'ranges', self::MAX_RANGES) as $i => $range) {
            $field = "ranges.$i";
            if (!is_array($range)) CalendarEventInput::fail($field);
            CalendarEventInput::keys($range, ['start', 'end', 'weekdays', 'type']);
            $start = $range['start'] ?? null;
            $end = $range['end'] ?? null;
            if (!self::date($start)) CalendarEventInput::fail("$field.start");
            if (!self::date($end) || $end < $start) CalendarEventInput::fail("$field.end", 'invalid_interval');
            $days = self::items($range['weekdays'] ?? null, "$field.weekdays", 7);
            $weekdays = [];
            foreach ($days as $day) {
                if (!is_int($day) || $day < 1 || $day > 7 || isset($weekdays[$day])) {
                    CalendarEventInput::fail("$field.weekdays");
                }
                $weekdays[$day] = $day;
            }
            if (!$weekdays) CalendarEventInput::fail("$field.weekdays", 'required');
            // A short interval can otherwise silently paint no dates at all.
            $first = new DateTimeImmutable($start, new DateTimeZone('UTC'));
            $weekday = (int) $first->format('N');
            $offset = min(array_map(static fn(int $day): int => ($day - $weekday + 7) % 7, $weekdays));
            if ($first->modify("+$offset days") > new DateTimeImmutable($end, $first->getTimezone())) {
                CalendarEventInput::fail("$field.weekdays", 'no_matching_date');
            }
            $type = $range['type'] ?? null;
            if (!is_string($type) || ($type !== '' && !isset($types[$type]))) {
                CalendarEventInput::fail("$field.type", 'unknown_type');
            }
            ksort($weekdays);
            $ranges[] = ['start' => $start, 'end' => $end, 'weekdays' => array_values($weekdays), 'type' => $type];
        }
        $normalized = ['scope' => $scope, 'lock_version' => $version, 'types' => array_values($types), 'ranges' => $ranges];
        if (strlen(json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) > self::MAX_BYTES) {
            CalendarEventInput::fail('plan', 'too_large');
        }
        return $normalized;
    }

    /**
     * Resolve only visible dates. A later rule replaces an earlier one, including an explicit blank.
     * @param list<string> $dates
     * @return array<string,array{id:string,label:string,color:string,symbol:string,hours:string,note:string}>
     */
    public static function project(array $plan, string $locale, array $dates, ?string $fallbackLocale = null): array
    {
        $plan = self::normalize($plan);
        if (!$plan['ranges']) return [];
        $types = [];
        foreach ($plan['types'] as $type) {
            $labels = $type['labels'];
            $language = isset($labels[$locale]) ? $locale :
                (isset($labels[$fallbackLocale]) ? $fallbackLocale : array_key_first($labels));
            $types[$type['id']] = [
                'id' => $type['id'], 'label' => $labels[$language], 'color' => $type['color'],
                'symbol' => $type['symbol'],
                'hours' => implode(' · ', array_map(static fn(array $pair): string => implode('–', $pair), $type['hours'])),
                'note' => $type['notes'][$locale] ?? $type['notes'][$language] ?? '',
            ];
        }
        $rules = array_reverse($plan['ranges']);
        $utc = new DateTimeZone('UTC');
        $result = [];
        foreach ($dates as $date) {
            if (!self::date($date)) continue;
            $weekday = (int) (new DateTimeImmutable($date, $utc))->format('N');
            foreach ($rules as $rule) {
                if ($date < $rule['start'] || $date > $rule['end'] || !in_array($weekday, $rule['weekdays'], true)) continue;
                if ($rule['type'] !== '') $result[$date] = $types[$rule['type']];
                break;
            }
        }
        return $result;
    }

    private static function items(mixed $items, string $field, int $max): array
    {
        if (!is_array($items) || !array_is_list($items) || count($items) > $max) CalendarEventInput::fail($field);
        return $items;
    }

    private static function translations(mixed $input, string $field, int $limit, ?array $locales): array
    {
        if (!is_array($input) || count($input) > 20) CalendarEventInput::fail($field);
        $copy = [];
        foreach ($input as $locale => $value) {
            if (!is_string($locale) || !preg_match('/\A[a-z]{2}(?:-[a-z0-9]{2,8})?\z/', $locale)
                || ($locales !== null && !in_array($locale, $locales, true))) {
                CalendarEventInput::fail($field, 'unsupported_locale');
            }
            if (!is_string($value) || !preg_match('//u', $value) || preg_match('/[\x00-\x1f\x7f]/', $value)
                || preg_match_all('/./us', $value) > $limit) CalendarEventInput::fail("$field.$locale");
            $value = trim($value);
            if ($value !== '') $copy[$locale] = $value;
        }
        return $copy;
    }

    private static function date(mixed $date): bool
    {
        return is_string($date) && preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private static function time(mixed $time): bool
    {
        return is_string($time) && preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $time) === 1;
    }
}
