<?php
declare(strict_types=1);

use App\Core\Routing\PublicUrlPolicy;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicConfig;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicPageBuilder;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicReadRepositoryInterface;

/** Project the local fixtures with the native public calendar, without a DB or an Admin identity. */
function showroom_calendar_demo(string $locale, string $basePath, array $query, callable $text): array
{
    $path = rtrim($basePath, '/') . '/modules-sections/';
    $config = new CalendarPublicConfig(
        true,
        [$locale => ['index' => $path, 'event' => $path . 'event/{slug}/']],
        'Europe/Madrid',
        urlPolicy: new PublicUrlPolicy($_ENV),
        defaultLocale: $_ENV['LANG_DEFAULT'] ?? 'es'
    );
    $copy = [];
    foreach ([
        'heading' => 'sectionCalendar01_86_title',
        'intro' => 'sectionCalendar01_86_intro',
        'all' => 'sectionCalendar01_86_all',
        'empty' => 'moduleCalendarGrid01_86_empty',
        'upcoming' => 'sectionCalendarSlider01_86_title',
    ] as $field => $key) {
        $copy[$field] = ['key' => $key, 'text' => $text($key, '')];
    }

    $sample = static fn(string $field): string => $text('sectionCalendarEvent01_86_' . $field, '');
    $categories = [
        ['slug' => 'workshop', 'name' => $sample('workshop'), 'color' => '#246a85'],
        ['slug' => 'walk', 'name' => $sample('walk'), 'color' => '#9c4a27'],
    ];
    $today = new DateTimeImmutable('today', new DateTimeZone($config->timezone()));
    $events = [];
    // Only the translatable catalogue owns this demo. There are no Admin event IDs.
    $bindings = [];
    $prefix = 'sectionCalendarEvent01_86_';
    foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $offset => $slug) {
        $day = $today->modify("+{$offset} days");
        $start = $offset === 0 ? $day : $day->setTime(10, 0);
        $end = match ($offset) {
            0 => $day->modify('+1 day'),
            1 => null,
            2 => $start,
            default => $start->modify('+90 minutes'),
        };
        $bindings[$slug] = [
            'owner' => 'catalog',
            'keys' => [
                'title' => $prefix . $slug . '_title',
                'description' => $prefix . $slug . '_body',
                'venue_id' => $prefix . ($offset % 2 === 0 ? 'hall' : 'park'),
                'organizer_id' => $prefix . 'organizer',
            ],
        ];
        $events[$slug] = [
            'status' => 'published',
            'slug' => $slug,
            'title' => $sample($slug . '_title'),
            'description' => $sample($slug . '_body'),
            'categories' => [$categories[$offset % 2]],
            'venue' => ['name' => $sample($offset % 2 === 0 ? 'hall' : 'park')],
            'organizer' => ['name' => $sample('organizer')],
            'starts_at' => $start->format(DATE_ATOM),
            'ends_at' => $end?->format(DATE_ATOM),
            'all_day' => $offset === 0,
        ];
    }
    $reader = new class($events, $categories) implements CalendarPublicReadRepositoryInterface {
        public function __construct(private array $events, private array $categories) {}

        public function directories(string $kind): array
        {
            return $kind === 'categories' ? $this->categories : [];
        }

        public function publishedEvents(string $locale, ?string $category = null): array
        {
            return array_values(array_filter($this->events, static fn(array $event): bool =>
                $category === null || $event['categories'][0]['slug'] === $category
            ));
        }

        public function findPublished(string $locale, string $slug): ?array
        {
            return $this->events[$slug] ?? null;
        }

        public function occurrences(DateTimeImmutable $from, DateTimeImmutable $to, string $locale, ?string $category = null, int $limit = 2000): array
        {
            $matches = array_filter($this->publishedEvents($locale, $category), static function (array $event) use ($from, $to): bool {
                $start = new DateTimeImmutable($event['starts_at']);
                return $start < $to && ($start >= $from || ($event['ends_at'] !== null && new DateTimeImmutable($event['ends_at']) > $from));
            });
            return array_slice($matches, 0, $limit);
        }
    };

    $builder = new CalendarPublicPageBuilder($reader, $config);
    if (!in_array($query['category'] ?? null, array_column($categories, 'slug'), true)) {
        unset($query['category']);
    }
    try {
        $page = $builder->index($locale, $query);
    } catch (InvalidArgumentException $exception) {
        if ($exception->getMessage() !== 'calendar.public.query_invalid') {
            throw $exception;
        }
        $page = $builder->index($locale);
    }
    $data = $page->data;
    $index = $data['index_url'];
    $data['collection'] = [
        'key' => 'showroom-calendar',
        'endpoint' => $index,
        'copy' => $copy,
        'show_category_filter' => true,
    ];
    $data['heading'] = $copy['heading']['text'];
    $data['intro'] = $copy['intro']['text'];
    $data['labels']['all'] = $copy['all']['text'];
    $data['labels']['empty'] = $copy['empty']['text'];

    // Keep every link inside this showroom route, including the no-JS fallback.
    $anchor = '#calendario-showroom-calendar-86';
    foreach (['views', 'navigation'] as $field) {
        $data[$field] = array_map(static fn(string $href): string => $href . $anchor, $data[$field]);
    }
    $context = array_intersect_key($data, array_flip(['view', 'date', 'category']));
    $url = static fn(array $params): string => $index . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    $bindCategories = static function (array $categories) use ($prefix): array {
        foreach ($categories as $i => $category) {
            $categories[$i]['name_copy'] = ['key' => $prefix . $category['slug']];
        }
        return $categories;
    };
    $data['categories'] = $bindCategories($data['categories']);
    $cards = [];
    foreach ($page->upcoming as $event) {
        $event['inline'] = $bindings[$event['slug']];
        $event['categories'] = $bindCategories($event['categories']);
        $event['url'] = $url($context + ['event' => $event['slug']]) . '#sectionCalendarEvent01-86';
        foreach ($event['categories'] as $position => $category) {
            $event['categories'][$position]['url'] = $url(['category' => $category['slug']] + $context) . $anchor;
        }
        $cards[$event['slug']] = $event;
    }
    foreach ($data['periods'] as &$period) {
        foreach ($period['days'] as &$day) {
            foreach ($day['events'] as &$event) {
                $event['inline'] = $bindings[$event['slug']];
                $event['categories'] = $bindCategories($event['categories']);
                $event['url'] = $cards[$event['slug']]['url'];
            }
            unset($event);
        }
        unset($day);
    }
    unset($period);
    $slug = is_string($query['event'] ?? null) ? $query['event'] : '';
    return [
        'calendar' => $data,
        'cards' => array_values($cards),
        'event' => $cards[$slug] ?? reset($cards),
        'back' => $url($context) . $anchor,
        'css' => $page->categoryCss(),
    ];
}
