<?php
declare(strict_types=1);

use App\Core\WebAdmin\Calendar\CalendarDayPlan;

require_once __DIR__ . '/_calendarResources.php';

/** One set of editable event links per date, including the compact year view. */
function controller_moduleCalendarGrid01(int $i = 0, array $params = []): string
{
    $data = $params['calendar'] ?? null;
    if (!is_array($data) || ($data['visible'] ?? true) !== true || !is_array($data['periods'] ?? null) || !is_array($data['labels'] ?? null)) return '';

    $e = 'liquidstack_calendar_escape';
    $view = in_array($data['view'] ?? '', ['year', 'month', 'week'], true) ? $data['view'] : 'month';
    $year = $view === 'year';
    $key = $data['collection']['key'] ?? '';
    $scope = is_string($key) && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $key) === 1 ? $key . '-' : '';
    $prefix = 'moduleCalendarGrid01-' . $scope . sprintf('%02d', max(0, $i));
    $plan = is_array($data['day_plan'] ?? null) ? $data['day_plan'] : [];
    $legend = [];
    $tables = $heads = '';
    $count = $periodNumber = 0;
    foreach (array_slice($data['labels']['days'] ?? [], 0, 7) as $label) {
        $heads .= '<th scope="col">' . $e($label) . '</th>';
    }

    foreach (array_slice($data['periods'], 0, 12) as $period) {
        if (!is_array($period) || !is_array($period['days'] ?? null)) continue;
        $captionId = $prefix . '-period-' . (++$periodNumber);
        $agenda = $rows = '';
        $cells = [];
        foreach (array_slice($period['days'], 0, 42) as $day) {
            if (!is_array($day) || !is_string($day['date'] ?? null) || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $day['date'])) continue;
            $outside = !empty($day['outside']);
            $date = $e($day['date']);
            $label = $e($day['label'] ?? $date);
            $number = $e($day['number'] ?? '');
            $mark = $outside ? null : ($plan[$day['date']] ?? null);
            $attributes = $description = $tooltip = '';
            if (is_array($mark) && is_string($mark['id'] ?? null) && preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $mark['id'])
                && is_string($mark['label'] ?? null) && trim($mark['label']) !== ''
                && is_string($mark['color'] ?? null) && preg_match('/\A#[0-9a-fA-F]{6}\z/', $mark['color'])
                && in_array($mark['symbol'] ?? null, CalendarDayPlan::SYMBOLS, true)) {
                $kind = $mark['id'];
                $description = $prefix . '-type-' . $kind;
                $attributes = ' data-calendar-day-kind="' . $kind . '" data-calendar-day-symbol="' . $mark['symbol']
                    . '" data-calendar-day-color="' . strtolower(substr($mark['color'], 1)) . '"';
                $name = $e($mark['label']);
                $hours = $e($mark['hours'] ?? '');
                $note = $e($mark['note'] ?? '');
                $tooltip = ' title="' . implode(' · ', array_filter([$name, $hours, $note], 'strlen')) . '"';
                $legend[$kind] ??= '<li id="' . $description . '"' . $attributes . '><strong>' . $name . '</strong>'
                    . ($hours !== '' ? ' <span>' . $hours . '</span>' : '')
                    . ($note !== '' ? ' <span>' . $note . '</span>' : '') . '</li>';
            }
            $events = $markers = '';
            $markerCount = 0;
            // Adjacent days recur in the next month's table. List each date only in its own month.
            $items = ($year && $outside) || !is_array($day['events'] ?? null) ? [] : $day['events'];
            foreach (array_slice($items, 0, 2000) as $event) {
                if (!is_array($event) || ($href = liquidstack_calendar_url($event['url'] ?? null)) === '') continue;
                $inline = $event['inline'] ?? null;
                $title = $e($event['title'] ?? '');
                $events .= '<li' . liquidstack_calendar_inline_root($inline) . '><a class="moduleCalendarGrid01-event" href="' . $e($href) . '">'
                    . liquidstack_calendar_badges($event['categories'] ?? [])
                    . '<span class="moduleCalendarGrid01-event-title"' . liquidstack_calendar_inline_field($inline, 'title') . '>' . $title . '</span>'
                    . '<span' . liquidstack_calendar_inline_field($inline, 'schedule') . '>' . $e($event['time_label'] ?? '') . '</span>'
                    . (!empty($event['cancelled_label']) ? '<span class="calendarCancelled">' . $e($event['cancelled_label']) . '</span>' : '')
                    . '</a></li>';
                if ($year && $markerCount < 2) {
                    ++$markerCount;
                    $color = liquidstack_calendar_category_class($event['categories'][0]['color'] ?? null);
                    $markers .= '<span class="calendarCategory ' . $color . '" aria-hidden="true"></span>';
                }
                ++$count;
            }
            $details = $events === '' ? '' : '<ul>' . $events . '</ul>';
            $more = liquidstack_calendar_url($day['more_url'] ?? null);
            if ($more !== '' && !($year && $outside)) {
                $details .= '<a data-calendar-nav class="moduleCalendarGrid01-more" href="' . $e($more) . '">'
                    . $e($data['labels']['more'] ?? '') . ' (' . $e($day['more_count'] ?? '') . ')</a>';
            }
            $jump = $year && $details !== '';
            $time = '<time datetime="' . $date . '" aria-label="' . $label . '"'
                . (!$jump && $description !== '' ? ' aria-describedby="' . $description . '"' . $tooltip : '')
                . '>' . $number . '</time>';
            if ($jump) {
                $dayId = $captionId . '-day-' . $date;
                $agenda .= '<div class="moduleCalendarGrid01-day" id="' . $dayId . '" tabindex="-1">'
                    . $time . '<div>' . $details . '</div></div>';
                $time = '<a class="moduleCalendarGrid01-jump" href="#' . $dayId . '" aria-label="' . $label
                    . '" aria-describedby="' . trim($dayId . ' ' . $description) . '"' . $tooltip . '>'
                    . $time . '<span>' . $markers . '</span></a>';
                $details = '';
            }
            $cells[] = '<td' . $attributes . ($outside ? ' class="moduleCalendarGrid01-outside"' : '')
                . (!empty($day['today']) ? ' aria-current="date"' : '') . '>' . $time . $details . '</td>';
        }
        foreach (array_chunk($cells, 7) as $week) {
            $rows .= '<tr>' . implode('', $week) . '</tr>';
        }
        $tables .= '<div class="moduleCalendarGrid01-period" role="region" tabindex="0" aria-labelledby="' . $captionId . '">'
            . '<table><caption id="' . $captionId . '">' . $e($period['label'] ?? '') . '</caption><thead><tr>'
            . $heads . '</tr></thead><tbody>' . $rows . '</tbody></table>' . $agenda . '</div>';
    }

    return render('App/templates/_moduleCalendarGrid01.html', [
        '{view}' => $view,
        '{tables}' => ($legend === [] ? '' : '<ul class="moduleCalendarGrid01-legend" data-calendar-day-legend role="list" aria-label="'
            . $e($data['labels']['day_legend'] ?? '') . '">' . implode('', $legend) . '</ul>')
            . (!$year && $tables !== '' && !empty($data['labels']['grid_scroll'])
            ? '<p class="moduleCalendarGrid01-hint"><span aria-hidden="true">↔</span> '
                . $e($data['labels']['grid_scroll']) . '</p>' : '') . $tables,
        '{empty}' => $count === 0 ? '<p class="moduleCalendarGrid01-empty"'
            . liquidstack_calendar_copy_binding($data['collection']['copy']['empty'] ?? null)
            . '>' . $e($data['labels']['empty'] ?? '') . '</p>' : '',
    ]);
}
