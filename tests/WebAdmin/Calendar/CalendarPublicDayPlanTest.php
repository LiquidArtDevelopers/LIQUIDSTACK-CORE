<?php

declare(strict_types=1);

use App\Core\WebAdmin\Calendar\Public\CalendarPublicPage;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicPageBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

require_once __DIR__ . '/CalendarPublicCollectionFixtures.php';

final class CalendarPublicDayPlanTest extends TestCase
{
    private static function plan(string $scope): array
    {
        return [
            'scope' => $scope,
            'lock_version' => 3,
            'types' => [[
                'id' => 'early',
                'labels' => ['es' => 'Jornada breve', 'eu' => 'Egun laburra'],
                'symbol' => 'triangle', 'color' => '#246A93',
                'hours' => [['09:00', '13:00']],
                'notes' => ['es' => 'Solo por la mañana', 'eu' => 'Goizez bakarrik'],
            ]],
            'ranges' => [[
                'start' => '2025-12-01', 'end' => '2027-01-31',
                'type' => 'early', 'weekdays' => [1, 2, 3, 4, 5, 6, 7],
            ]],
        ];
    }

    public function testOnlyIndexReadsItsOwnPlanAndProjectsVisibleCivilDates(): void
    {
        $reads = [];
        $builder = new CalendarPublicPageBuilder(
            new CalendarPublicNativeFixtureReader([calendarPublicNativeFixtureEvent()]),
            calendarPublicNativeFixtureConfig(), new CalendarPublicNativeFixtureClock(),
            dayPlanResolver: static function (string $scope) use (&$reads): array {
                $reads[] = $scope;
                return self::plan($scope);
            },
        );
        $builder->upcoming('es', 1);
        $builder->event('es', 'evento-1');
        self::assertSame([], $reads);
        foreach (['week' => 7, 'month' => 30, 'year' => 365] as $view => $count) {
            $page = $builder->index('es', [
                'date' => '2026-11-11', 'view' => $view,
                'scope' => 'other', 'collection' => 'other',
            ]);
            self::assertCount($count, $page->data['day_plan']);
            self::assertSame([
                'id' => 'early', 'label' => 'Jornada breve', 'color' => '#246A93', 'symbol' => 'triangle',
                'hours' => '09:00–13:00', 'note' => 'Solo por la mañana',
            ], $page->data['day_plan']['2026-11-11']);
            self::assertCount(1, $page->upcoming);
            self::assertStringNotContainsString('weekdays', json_encode($page->data, JSON_THROW_ON_ERROR));
        }
        self::assertSame(['', '', ''], $reads);
        self::assertSame([], $builder->index('es', ['date' => '2030-07-01'])->data['day_plan']);
    }

    public function testCollectionHasItsOwnScopeEvenWhenItsCategoryChangesOrThePlanIsMissing(): void
    {
        $reads = [];
        $builder = new CalendarPublicPageBuilder(
            new CalendarPublicCollectionFixtureReader([], calendarCollectionFixtureCategories()),
            calendarCollectionFixtureConfig(), new CalendarPublicNativeFixtureClock(),
            dayPlanResolver: static function (string $scope) use (&$reads): ?array {
                $reads[] = $scope;
                return match ($scope) {
                    'registered' => self::plan($scope),
                    'missing' => null,
                    default => self::plan(''),
                };
            },
        );
        $definition = calendarCollectionFixtureDefinition(['first', 'second']);
        foreach (['first', 'second'] as $category) {
            $page = $builder->collection($definition, 'eu', [
                'category' => $category, 'scope' => '', 'collection' => 'other',
            ]);
            self::assertSame('Egun laburra', $page->data['day_plan']['2026-11-11']['label']);
            self::assertSame('Goizez bakarrik', $page->data['day_plan']['2026-11-11']['note']);
            self::assertSame([], $page->upcoming);
        }
        foreach (['missing', 'wrong-scope'] as $key) {
            $page = $builder->collection(calendarCollectionFixtureDefinition(['first'], $key), 'es');
            if ($key === 'missing') self::assertArrayNotHasKey('day_plan', $page->data);
            else self::assertSame([], $page->data['day_plan']);
            self::assertStringNotContainsString('data-calendar-day-color', $page->categoryCss());
        }
        self::assertSame(['registered', 'registered', 'missing', 'wrong-scope'], $reads);
    }

    public function testFailedReadOrInvalidPlanLeavesScopedEventsAvailableWithNoDayMarks(): void
    {
        foreach ([
            static fn(string $scope) => throw new RuntimeException('unavailable'),
            static fn(string $scope) => ['scope' => $scope, 'types' => 'invalid'],
        ] as $read) {
            $builder = new CalendarPublicPageBuilder(
                new CalendarPublicCollectionFixtureReader([calendarCollectionFixtureEvent()], calendarCollectionFixtureCategories()),
                calendarCollectionFixtureConfig(), new CalendarPublicNativeFixtureClock(), dayPlanResolver: $read,
            );
            $page = $builder->collection(calendarCollectionFixtureDefinition(), 'es');
            self::assertSame([], $page->data['day_plan']);
            self::assertSame('Evento 1', $page->upcoming[0]['title']);
            self::assertStringNotContainsString('data-calendar-day-color', $page->categoryCss());
        }
    }

    public function testDayColorsShareTheNonceButNeverBecomeEventBadgesOrFreeCss(): void
    {
        $page = new CalendarPublicPage('index', 'es', '/events/', '', '', [
            'categories' => [['color' => '#112233']],
            'day_plan' => [
                ['color' => '#246A93'], ['color' => '#246a93'], ['color' => '#ffaaee'],
                ['color' => '#abc'], ['color' => '#111111;}</style>'], ['color' => ['invalid']],
            ],
        ], []);
        $css = $page->categoryCss();
        self::assertTrue(CalendarPublicPage::isCategoryCss($css));
        self::assertFalse(CalendarPublicPage::isCategoryCss($css . '</style>'));
        self::assertFalse(CalendarPublicPage::isCategoryCss(str_replace('--calendar-day-color:#246a93', '--calendar-day-color:#112233', $css)));
        self::assertSame(1, substr_count($css, '.calendarCategory.calendarCategory--'));
        self::assertSame(2, substr_count($css, '--calendar-day-color:'));
        self::assertStringContainsString('[data-calendar-day-color="246a93"]{--calendar-day-color:#246a93;}', $css);
        self::assertStringNotContainsString('</style>', $css);

        $node = new Process(['node', '--version']);
        if ($node->run() !== 0) self::markTestSkipped('Node is unavailable.');
        $script = <<<'JS'
            import assert from 'node:assert/strict';
            import {readFileSync} from 'node:fs';
            const source = readFileSync('modules/webadmin/resources/project/src/js/resources/_moduleCalendarGrid01.js');
            const {isCalendarCategoryCss: allowed} = await import('data:text/javascript;base64,' + source.toString('base64'));
            const css = process.argv[1];
            assert(allowed(css));
            assert(allowed(''));
            assert(allowed(css.slice(css.indexOf('.moduleCalendarGrid01'))));
            assert(!allowed(css.replace('#246a93', '#112233')));
            assert(!allowed(css.replace('--calendar-day-color:', 'background:')));
            assert(!allowed(css + 'body{display:none}'));
            JS;
        $test = new Process(['node', '--input-type=module', '-e', $script, $css], dirname(__DIR__, 3));
        self::assertSame(0, $test->run(), $test->getErrorOutput());
    }
}
