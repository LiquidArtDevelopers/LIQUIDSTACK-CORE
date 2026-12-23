<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Dashboard;

use DateTimeImmutable;
use DateTimeZone;

final class DashboardPeriod
{
    /** Six calendar months in the editor's confirmed zone, with UTC query bounds. */
    public static function months(DateTimeImmutable $now, DateTimeZone $zone): array
    {
        $names = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
        $start = $now->setTimezone($zone)->modify('first day of this month')->setTime(0, 0)->modify('-5 months');
        $out = []; $utc = new DateTimeZone('UTC');
        for ($i = 0; $i < 6; $i++) {
            $month = $start->modify('+' . $i . ' months');
            $out[] = ['label' => $names[(int)$month->format('n') - 1], 'full' => $names[(int)$month->format('n') - 1] . ' ' . $month->format('Y'),
                'from' => $month->setTimezone($utc)->format('Y-m-d H:i:s.u'),
                'to' => $month->modify('+1 month')->setTimezone($utc)->format('Y-m-d H:i:s.u'), 'value' => 0];
        }
        return $out;
    }
}
