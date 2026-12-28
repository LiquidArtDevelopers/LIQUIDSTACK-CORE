<?php
declare(strict_types=1);

namespace App\Core\WebAdmin\Calendar;

use App\Core\WebAdmin\Calendar\Public\CalendarPublicConfig;
use JsonException;

/** An opt-in, project-owned starting point. Only an authorized save publishes it. */
final class CalendarDayPlanTemplate
{
    public static function read(string $root, string $scope, array $locales): ?array
    {
        if ($scope !== '' && !CalendarPublicConfig::validSlug($scope)) throw new CalendarException('calendar.not_found');
        $dir = rtrim($root, '/\\') . '/App/config/calendar-days';
        $file = $dir . '/' . ($scope === '' ? 'agenda' : 'collection-' . $scope) . '.json';
        if (is_link($dir) || is_link($file)) throw new CalendarException('calendar.invalid_template');
        if (!file_exists($file)) return null;
        if (!is_file($file) || !is_readable($file)) throw new CalendarException('calendar.invalid_template');
        $json = file_get_contents($file, false, null, 0, CalendarDayPlan::MAX_BYTES + 1);
        if (!is_string($json) || strlen($json) > CalendarDayPlan::MAX_BYTES) {
            throw new CalendarException('calendar.invalid_template');
        }
        try {
            $input = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
            if (!is_array($input) || ($input['scope'] ?? null) !== $scope || ($input['lock_version'] ?? null) !== 0) {
                throw new CalendarException('calendar.invalid_template');
            }
            return CalendarDayPlan::normalize($input, $locales);
        } catch (JsonException | CalendarException) {
            throw new CalendarException('calendar.invalid_template');
        }
    }
}
