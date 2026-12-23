<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Public;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Local calendar dates are never obtained by dividing UTC seconds into days. */
final class CalendarPublicWindow
{
    private readonly DateTimeImmutable $anchor;
    private readonly DateTimeImmutable $from;
    private readonly DateTimeImmutable $to;
    public function __construct(public readonly string $view, string $date, public readonly string $timezone)
    {
        if (!in_array($view, ['year', 'month', 'week'], true) || !preg_match('/\A(?:19|20|21)\d{2}-\d{2}-\d{2}\z/', $date)) throw new InvalidArgumentException('calendar.public.query_invalid');
        $zone = new DateTimeZone($timezone);
        $anchor = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $zone);
        if (!$anchor || $anchor->format('Y-m-d') !== $date) throw new InvalidArgumentException('calendar.public.query_invalid');
        $this->anchor = $anchor;
        if ($view === 'week') { $this->from = $anchor->modify('-' . ((int) $anchor->format('N') - 1) . ' days'); $this->to = $this->from->modify('+7 days'); }
        else {
            $first = $view === 'year' ? $anchor->setDate((int) $anchor->format('Y'), 1, 1) : $anchor->modify('first day of this month');
            $end = $view === 'year' ? $first->modify('+1 year') : $first->modify('+1 month');
            $this->from = self::monday($first);
            $this->to = (int) $end->format('N') === 1 ? $end : $end->modify('next monday');
        }
    }
    public static function fromQuery(array $query, string $timezone, DateTimeImmutable $now): self
    {
        foreach (['view', 'date', 'category'] as $key) if (isset($query[$key]) && !is_string($query[$key])) throw new InvalidArgumentException('calendar.public.query_invalid');
        if (isset($query['category']) && $query['category'] !== '' && !CalendarPublicConfig::validSlug($query['category'])) throw new InvalidArgumentException('calendar.public.query_invalid');
        return new self($query['view'] ?? 'month', $query['date'] ?? $now->setTimezone(new DateTimeZone($timezone))->format('Y-m-d'), $timezone);
    }
    public function anchor(): DateTimeImmutable { return $this->anchor; }
    public function from(): DateTimeImmutable { return $this->from; }
    public function to(): DateTimeImmutable { return $this->to; }
    public function fromUtc(): DateTimeImmutable { return $this->from->setTimezone(new DateTimeZone('UTC')); }
    public function toUtc(): DateTimeImmutable { return $this->to->setTimezone(new DateTimeZone('UTC')); }
    public function previous(): string { return $this->shift(-1); }
    public function next(): string { return $this->shift(1); }
    private function shift(int $direction): string
    {
        $anchor = $this->view === 'month' ? $this->anchor->modify('first day of this month') : ($this->view === 'year' ? $this->anchor->setDate((int) $this->anchor->format('Y'), 1, 1) : $this->anchor);
        return $anchor->modify(($direction > 0 ? '+' : '-') . '1 ' . ['year' => 'year', 'month' => 'month', 'week' => 'week'][$this->view])->format('Y-m-d');
    }
    public function periods(): array
    {
        if ($this->view === 'week') return [['anchor' => $this->from, 'from' => $this->from, 'to' => $this->to]];
        $first = $this->view === 'year' ? $this->anchor->setDate((int) $this->anchor->format('Y'), 1, 1) : $this->anchor->modify('first day of this month');
        $periods = [];
        for ($i = 0; $i < ($this->view === 'year' ? 12 : 1); ++$i) {
            $month = $first->modify('+' . $i . ' months'); $end = $month->modify('+1 month');
            $periods[] = ['anchor' => $month, 'from' => self::monday($month), 'to' => (int) $end->format('N') === 1 ? $end : $end->modify('next monday')];
        }
        return $periods;
    }
    private static function monday(DateTimeImmutable $date): DateTimeImmutable { return $date->modify('-' . ((int) $date->format('N') - 1) . ' days'); }
}
