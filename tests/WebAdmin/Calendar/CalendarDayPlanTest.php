<?php
declare(strict_types=1);

use App\Core\WebAdmin\Calendar\CalendarDayPlan;
use App\Core\WebAdmin\Calendar\CalendarDayPlanTemplate;
use App\Core\WebAdmin\Calendar\CalendarException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CalendarDayPlanTest extends TestCase
{
    private function plan(): array
    {
        $base = [
            'id' => 'standard', 'labels' => ['es' => 'Ordinaria', 'eu' => 'Arrunta'],
            'color' => '#12abc3', 'symbol' => 'circle',
            'hours' => [['09:30', '13:00'], ['14:30', '16:15']], 'notes' => ['eu' => 'Sarrera nagusia'],
        ];
        return [
            'scope' => 'section-a', 'lock_version' => 1,
            'types' => [$base, ['id' => 'holiday', 'symbol' => 'cross', 'labels' => ['es' => 'Festivo'], 'color' => '#AA3366']],
            'ranges' => [
                ['start' => '2028-02-28', 'end' => '2028-03-31', 'weekdays' => [1,2,3,4,5], 'type' => 'standard'],
                ['start' => '2028-02-29', 'end' => '2028-02-29', 'weekdays' => [2], 'type' => 'holiday'],
                ['start' => '2028-03-01', 'end' => '2028-03-01', 'weekdays' => [3], 'type' => ''],
                ['start' => '2028-03-26', 'end' => '2028-03-26', 'weekdays' => [7], 'type' => 'standard'],
            ],
        ];
    }

    public function testInclusiveDatesWeekdaysOverridesAndExplicitBlankInLocalCivilTime(): void
    {
        $dates = ['2028-02-27','2028-02-28','2028-02-29','2028-03-01','2028-03-25','2028-03-26','2028-03-31','2028-04-03'];
        $plan = $this->plan();
        $days = CalendarDayPlan::project($plan, 'eu', $dates, 'es');
        self::assertSame(['2028-02-28','2028-02-29','2028-03-26','2028-03-31'], array_keys($days));
        self::assertSame('Festivo', $days['2028-02-29']['label']);
        self::assertSame('', $days['2028-02-29']['hours']);
        self::assertSame('09:30–13:00 · 14:30–16:15', $days['2028-02-28']['hours']);
        self::assertSame('#12ABC3', $days['2028-03-26']['color']);
        self::assertSame('Sarrera nagusia', $days['2028-03-31']['note']);
        $plan['ranges'] = array_reverse($plan['ranges']);
        self::assertSame('Ordinaria', CalendarDayPlan::project($plan, 'es', $dates)['2028-02-29']['label']);
        self::assertSame([], CalendarDayPlan::project(CalendarDayPlan::blank(''), 'es', $dates));
    }

    public function testStrictInputsRejectAmbiguousRulesAndUnknownTranslations(): void
    {
        $invalid = [
            ['scope' => '../invalid'], ['lock_version' => '1'], ['actor' => 1],
            ['types' => [1]], ['types' => [['color' => 'red;display:none']]],
            ['types' => [['labels' => ['en' => 'Unknown']]]], ['types' => [['labels' => ['es' => "a\0b"]]]],
            ['types' => [['notes' => ['es' => str_repeat('á', 301)]]]],
            ['types' => [['symbol' => 'abc']]], ['types' => [1 => ['id' => 'standard']]],
            ['types' => [['hours' => [['09:00','16:00']]]]], ['types' => [['hours' => [['9:30','13:00']]]]],
            ['types' => [['hours' => [['10:00','10:00']]]]], ['ranges' => [['start' => '2027-02-29']]],
            ['ranges' => [['end' => '2028-02-27']]], ['ranges' => [['type' => 'missing']]],
            ['ranges' => [['weekdays' => [2,2]]]], ['ranges' => [['weekdays' => [0]]]],
            ['ranges' => [['weekdays' => ['1']]]], ['ranges' => [['exec' => 'extra']]],
            ['ranges' => [1 => ['weekdays' => [5]]]],
        ];
        foreach ($invalid as $i => $patch) {
            try {
                CalendarDayPlan::normalize(array_replace_recursive($this->plan(), $patch), ['es', 'eu']);
                self::fail("Invalid plan #$i was accepted");
            } catch (CalendarException $error) {
                self::assertSame('calendar.validation', $error->errorCode());
                self::assertNotEmpty($error->fieldErrors());
            }
        }
        $plan = $this->plan();
        $plan['ranges'] = array_fill(0, CalendarDayPlan::MAX_RANGES + 1, $plan['ranges'][0]);
        $this->expectException(CalendarException::class);
        CalendarDayPlan::normalize($plan);
    }

    public function testTemplateIsScopedUnpublishedAndBounded(): void
    {
        $root = sys_get_temp_dir() . '/calendar-template-' . bin2hex(random_bytes(8));
        $fs = new Filesystem();
        $file = $root . '/App/config/calendar-days/collection-section-a.json';
        $languages = ['es', 'eu'];
        $plan = ['lock_version'=>0] + $this->plan();
        try {
            $fs->dumpFile($file, json_encode($plan, JSON_THROW_ON_ERROR));
            self::assertNull(CalendarDayPlanTemplate::read($root, '', $languages));
            self::assertNull(CalendarDayPlanTemplate::read($root, 'section-b', $languages));
            self::assertSame(CalendarDayPlan::normalize($plan), CalendarDayPlanTemplate::read($root, 'section-a', $languages));
            foreach (['{', json_encode($this->plan()), json_encode(['scope'=>''] + $plan), str_repeat(' ', 262145)] as $invalid) {
                $fs->dumpFile($file, $invalid);
                try {
                    CalendarDayPlanTemplate::read($root, 'section-a', $languages);
                    self::fail('A template must belong to this agenda and never carry a published revision.');
                } catch (CalendarException $error) {
                    self::assertSame('calendar.invalid_template', $error->errorCode());
                }
            }
        } finally {
            $fs->remove($root);
        }
    }
}
