<?php
declare(strict_types=1);

use App\Core\WebAdmin\Calendar\CalendarEventInput;
use App\Core\WebAdmin\Calendar\CalendarException;
use App\Core\WebAdmin\Calendar\CalendarRecurrenceExpander;
use PHPUnit\Framework\TestCase;

final class CalendarDomainTest extends TestCase
{
    public static function input(array $replace=[]): array
    {
        return array_replace([
            'public_id'=>'11111111-1111-4111-8111-111111111111','lock_version'=>0,'status'=>'published',
            'timezone'=>'Europe/Madrid','starts_local'=>'2026-03-27T17:00','ends_local'=>'2026-03-27T18:00','all_day'=>false,
            'localizations'=>['es'=>['title'=>'Entrenamiento','slug'=>'entrenamiento','description'=>'<p>Deporte <strong>para todos</strong>.</p>']],
            'recurrence'=>['frequency'=>'none'],
        ],$replace);
    }
    private function event(array $replace=[]): array {return CalendarEventInput::event(self::input($replace))+['exceptions'=>[]];}
    private function dates(array $event,string $from='2026-01-01',string $to='2027-01-01'): array
    {
        return array_column((new CalendarRecurrenceExpander())->occurrences($event,new DateTimeImmutable($from.' UTC'),new DateTimeImmutable($to.' UTC')),'starts_local');
    }
    public function testDailyPreservesWallTimeAcrossSpringAndAutumn(): void
    {
        $event=$this->event(['recurrence'=>['frequency'=>'daily','count'=>4]]);
        $rows=(new CalendarRecurrenceExpander())->occurrences($event,new DateTimeImmutable('2026-03-27 UTC'),new DateTimeImmutable('2026-04-01 UTC'));
        self::assertSame(['2026-03-27T17:00','2026-03-28T17:00','2026-03-29T17:00','2026-03-30T17:00'],array_column($rows,'starts_local'));
        self::assertSame('2026-03-28T16:00:00Z',$rows[1]['starts_at']); self::assertSame('2026-03-29T15:00:00Z',$rows[2]['starts_at']);
        $event=$this->event(['starts_local'=>'2026-10-24T17:00','ends_local'=>'2026-10-24T18:00','recurrence'=>['frequency'=>'daily','count'=>2]]);
        $rows=(new CalendarRecurrenceExpander())->occurrences($event,new DateTimeImmutable('2026-10-24 UTC'),new DateTimeImmutable('2026-10-27 UTC'));
        self::assertSame(['2026-10-24T15:00:00Z','2026-10-25T16:00:00Z'],array_column($rows,'starts_at'));
    }
    public function testGapRejectedAndFoldChoosesEarlierInstantDeterministically(): void
    {
        self::assertSame('2026-10-25T00:30:00Z',CalendarEventInput::utc(CalendarEventInput::date('2026-10-25T02:30','Europe/Madrid','starts_local')));
        $this->expectException(CalendarException::class);CalendarEventInput::date('2026-03-29T02:30','Europe/Madrid','starts_local');
    }
    public function testMonthly31SkipsInsteadOfRollingAndCountCountsValidDates(): void
    {
        self::assertSame(['2026-01-31T17:00','2026-03-31T17:00','2026-05-31T17:00'], $this->dates($this->event(['starts_local'=>'2026-01-31T17:00','ends_local'=>'2026-01-31T18:00','recurrence'=>['frequency'=>'monthly','count'=>3]])));
    }
    public function testYearlyLeapSkipsMissingDate(): void
    {
        $event=$this->event(['starts_local'=>'2024-02-29T17:00','ends_local'=>'2024-02-29T18:00','recurrence'=>['frequency'=>'yearly','count'=>3]]);
        self::assertSame(['2028-02-29T17:00'],$this->dates($event,'2028-01-01','2029-01-01'));
        self::assertSame(['2032-02-29T17:00'],$this->dates($event,'2032-01-01','2033-01-01'));
    }
    public function testWeeklyIntervalAndInclusiveUntilDate(): void
    {
        $event=$this->event(['starts_local'=>'2026-11-02T17:00','ends_local'=>'2026-11-02T18:00','recurrence'=>['frequency'=>'weekly','interval'=>2,'weekdays'=>[1,3,5],'until'=>'2026-11-18']]);
        self::assertSame(['2026-11-02T17:00','2026-11-04T17:00','2026-11-06T17:00','2026-11-16T17:00','2026-11-18T17:00'],$this->dates($event));
    }
    public function testDailyDstGapSkippedAndNotCounted(): void
    {
        $event=$this->event(['starts_local'=>'2026-03-28T02:30','ends_local'=>'2026-03-28T03:30','recurrence'=>['frequency'=>'daily','count'=>3]]);
        self::assertSame(['2026-03-28T02:30','2026-03-30T02:30','2026-03-31T02:30'],$this->dates($event));
        $event=$this->event(['starts_local'=>'2026-03-28T00:30','ends_local'=>'2026-03-28T02:30','recurrence'=>['frequency'=>'daily','count'=>3]]);
        self::assertSame(['2026-03-28T00:30','2026-03-30T00:30','2026-03-31T00:30'],$this->dates($event));
    }
    public function testAllDayHasExclusiveEndAndDstDayKeepsLocalMidnights(): void
    {
        $event=$this->event(['starts_local'=>'2026-03-29T00:00','ends_local'=>'2026-03-30T00:00','all_day'=>true]);
        $rows=(new CalendarRecurrenceExpander())->occurrences($event,new DateTimeImmutable('2026-03-29 UTC'),new DateTimeImmutable('2026-03-30 UTC'));
        self::assertCount(1,$rows);self::assertSame(23*3600,(new DateTimeImmutable($rows[0]['ends_at']))->getTimestamp()-(new DateTimeImmutable($rows[0]['starts_at']))->getTimestamp());
        self::assertSame([], $this->dates($event,'2026-03-30','2026-03-31'));
    }
    public function testMovedOldOccurrenceEntersWindowAndCancelledRemainsLabelled(): void
    {
        $event=$this->event(['starts_local'=>'2020-01-01T17:00','ends_local'=>'2020-01-01T18:00','recurrence'=>['frequency'=>'weekly','count'=>3]]);
        $event['exceptions']=[['occurrence_key'=>'2020-01-01T17:00','action'=>'move','starts_local'=>'2026-11-10T18:00','ends_local'=>'2026-11-10T19:00']];
        $rows=(new CalendarRecurrenceExpander())->occurrences($event,new DateTimeImmutable('2026-11-10 UTC'),new DateTimeImmutable('2026-11-11 UTC'));
        self::assertCount(1,$rows);self::assertSame('2020-01-01T17:00',$rows[0]['occurrence_key']);self::assertSame('2026-11-10T18:00',$rows[0]['starts_local']);
        $event=$this->event();$event['exceptions']=[['occurrence_key'=>'2026-03-27T17:00','action'=>'cancel']];
        $rows=(new CalendarRecurrenceExpander())->occurrences($event,new DateTimeImmutable('2026-03-27 UTC'),new DateTimeImmutable('2026-03-28 UTC'));
        self::assertSame('cancelled',$rows[0]['status']);
    }
    public function testOldUnboundedDailyIsFastAndBounded(): void
    {
        $event=$this->event(['starts_local'=>'1900-01-01T17:00','ends_local'=>'1900-01-01T18:00','recurrence'=>['frequency'=>'daily']]);
        $before=microtime(true);self::assertCount(31,$this->dates($event,'2026-01-01','2026-02-01'));self::assertLessThan(2.0,microtime(true)-$before);
        $this->expectException(CalendarException::class);$this->dates($event,'2026-01-01','2028-01-01');
    }
    public function testMultiDayOverlapWithoutStartInsideAndQueryLimitSignals(): void
    {
        $event=$this->event(['starts_local'=>'2026-03-25T17:00','ends_local'=>'2026-03-30T18:00']);
        self::assertCount(1,$this->dates($event,'2026-03-27','2026-03-28'));
        $this->expectException(CalendarException::class);
        (new CalendarRecurrenceExpander())->occurrences($this->event(['recurrence'=>['frequency'=>'daily']]),new DateTimeImmutable('2026-03-27 UTC'),new DateTimeImmutable('2026-04-10 UTC'),2);
    }
    public function testInvalidHtmlAndIncompatibleRecurrenceCannotEnterStorage(): void
    {
        foreach(['<img src=x onerror=alert(1)>','<script>alert(1)</script>','<a href="javascript:alert(1)">x</a>','<p style="color:red">x</p>'] as $html) {
            try{CalendarEventInput::event(self::input(['localizations'=>['es'=>['title'=>'Prueba','slug'=>'prueba','description'=>$html]]]));self::fail('Unsafe markup');}
            catch(CalendarException $error){self::assertSame('calendar.validation',$error->errorCode());self::assertNotEmpty($error->fieldErrors());self::assertStringNotContainsString($html,$error->getMessage());}
        }
        $this->expectException(CalendarException::class);CalendarEventInput::recurrence(['frequency'=>'daily','count'=>2,'until'=>'2026-12-31']);
    }
    public function testDefaultTimezoneIsUtcAndNoBlogDependency(): void
    {
        $input=self::input();unset($input['timezone']);self::assertSame('UTC',CalendarEventInput::event($input)['timezone']);
    }
    public function testEditorialTablePreservesStructureHeadersAndBoundedCellSpans():void
    {
        $html='<p>Encuentros &amp; horarios</p><table><caption>Fin de semana</caption><thead><tr><th scope="col" colspan="3">Encuentro</th></tr></thead><tbody>';
        for($row=0;$row<9;$row++)$html.='<tr><th scope="row" rowspan="1">TEAM '.$row.'</th><td>vs</td><td>Visitante</td></tr>';
        $html.='</tbody><tfoot><tr><td colspan="100" rowspan="100">Información</td></tr></tfoot></table>';
        $input=self::input(['localizations'=>['es'=>['title'=>'Natación','slug'=>'natacion','description'=>$html]]]);
        $stored=CalendarEventInput::event($input);
        self::assertSame($html,$stored['localizations']['es']['description']);
        $input['localizations']['es']['description']=$stored['localizations']['es']['description'];
        self::assertSame($stored,CalendarEventInput::event($input));
        $dom=new DOMDocument();$previous=libxml_use_internal_errors(true);try{$dom->loadHTML($stored['localizations']['es']['description']);}finally{libxml_clear_errors();libxml_use_internal_errors($previous);}
        self::assertSame(9,(new DOMXPath($dom))->query('//tbody/tr')->length);
        self::assertSame(27,(new DOMXPath($dom))->query('//tbody/tr/*')->length);
    }
    public function testTableCannotCarryScriptsStylesMediaOrUnboundedSpans():void
    {
        $unsafe=['<script>alert(1)</script>','<style>body{display:none}</style>','<img src="https://example.test/a.png">','<iframe src="https://example.test/"></iframe>',
            '<html><body><table><tr><td>x</td></tr></table></body></html>',
            '<table style="width:100%"><tr><td>x</td></tr></table>','<table onclick="alert(1)"><tr><td>x</td></tr></table>',
            '<table><tr><th scope="javascript">x</th></tr></table>','<table><tr><td scope="col">x</td></tr></table>',
            '<table><tr><td background="https://example.test/a.png">x</td></tr></table>'];
        foreach(['0','-1','101','9999','1.0','1e2','01',' 2','2 '] as $span)foreach(['rowspan','colspan'] as $attribute)$unsafe[]='<table><tr><td '.$attribute.'="'.$span.'">x</td></tr></table>';
        foreach($unsafe as $html){
            try{CalendarEventInput::event(self::input(['localizations'=>['es'=>['title'=>'Prueba','slug'=>'prueba','description'=>$html]]]));self::fail('Unsafe table accepted: '.$html);}
            catch(CalendarException $error){self::assertSame('calendar.validation',$error->errorCode());self::assertSame(['localizations.es.description'=>'unsafe_html'],$error->fieldErrors());}
        }
    }
    public function testSlugCanBeDerivedServerSideForEventAndCategory(): void
    {
        $input=self::input(['localizations'=>['es'=>['title'=>'Natación y competición','slug'=>'','description'=>'']]]);
        self::assertSame('natacion-y-competicion',CalendarEventInput::event($input)['localizations']['es']['slug']);
        self::assertSame('natacion',CalendarEventInput::directory('categories',['name'=>'Natación','color'=>'#123456'])['slug']);
    }
    public function testStoredSeriesFrontierIsExactAndUnboundedIsExplicit(): void
    {
        $expander=new CalendarRecurrenceExpander();
        self::assertSame('2026-03-27T17:00:00Z',$expander->seriesEndsAt($this->event()));
        self::assertNull($expander->seriesEndsAt($this->event(['recurrence'=>['frequency'=>'daily']])));
        self::assertSame('2026-05-31T16:00:00Z',$expander->seriesEndsAt($this->event(['starts_local'=>'2026-01-31T17:00','ends_local'=>'2026-01-31T18:00','recurrence'=>['frequency'=>'monthly','count'=>3]])));
        self::assertSame('2026-11-18T17:00:00Z',$expander->seriesEndsAt($this->event(['starts_local'=>'2026-11-02T17:00','ends_local'=>'2026-11-02T18:00','recurrence'=>['frequency'=>'weekly','interval'=>2,'weekdays'=>[1,3,5],'until'=>'2026-11-18']])));
    }
    public function testUnsupportedUntilAndUnreachableFiniteCountAreRejectedNotTruncated(): void
    {
        try{CalendarEventInput::recurrence(['frequency'=>'daily','until'=>'9999-12-31']);self::fail('Unsupported date');}
        catch(CalendarException $error){self::assertSame(['recurrence.until'=>'beyond_supported_range'],$error->fieldErrors());}
        $expander=new CalendarRecurrenceExpander();
        foreach([['frequency'=>'yearly','count'=>500],['frequency'=>'weekly','interval'=>52,'count'=>500]] as $rule){
            try{$expander->seriesEndsAt($this->event(['recurrence'=>$rule]));self::fail('Unreachable count');}
            catch(CalendarException $error){self::assertSame(['recurrence.count'=>'beyond_supported_range'],$error->fieldErrors());}
        }
    }
    public function testLocaleMatchesNativeLowercaseSubtagContract(): void
    {
        foreach(['en-gb','zh-hans','en-abcdefgh'] as $locale){
            $event=CalendarEventInput::event(self::input(['localizations'=>[$locale=>['title'=>'Localized event','slug'=>'event','description'=>'']]]));self::assertArrayHasKey($locale,$event['localizations']);
            $category=CalendarEventInput::directory('categories',['name'=>'Sport','color'=>'#123456','localizations'=>[$locale=>['name'=>'Localized sport']]]);self::assertArrayHasKey($locale,$category['localizations']);
        }
        $this->expectException(CalendarException::class);CalendarEventInput::event(self::input(['localizations'=>['en-GB'=>['title'=>'Wrong normalized locale','slug'=>'event','description'=>'']]]));
    }
    public function testUnknownEndStaysNullAcrossFiniteRecurrenceAndHasAnIndexBoundOnly():void
    {
        $event=$this->event(['ends_local'=>null,'recurrence'=>['frequency'=>'weekly','count'=>3]]);
        self::assertNull($event['ends_local']);self::assertNull($event['ends_at']);
        $expander=new CalendarRecurrenceExpander();$rows=$expander->occurrences($event,new DateTimeImmutable('2026-03-27 UTC'),new DateTimeImmutable('2026-04-11 UTC'));
        self::assertCount(3,$rows);foreach($rows as $row){self::assertNull($row['ends_local']);self::assertNull($row['ends_at']);}
        self::assertSame('2026-04-10T15:00:00Z',$expander->seriesEndsAt($event));
        self::assertSame($event['starts_at'],$expander->seriesEndsAt($this->event(['ends_local'=>null])));
    }
    public function testInstantAndUnknownEventsIncludeTheLeftWindowBoundaryWithoutInventingDuration():void
    {
        $expander=new CalendarRecurrenceExpander();
        foreach([null,'2030-01-01T00:00'] as $ending){
            $event=$this->event(['timezone'=>'UTC','starts_local'=>'2030-01-01T00:00','ends_local'=>$ending]);
            $rows=$expander->occurrences($event,new DateTimeImmutable('2030-01-01 UTC'),new DateTimeImmutable('2030-01-02 UTC'));
            self::assertCount(1,$rows);self::assertSame($ending,$rows[0]['ends_local']);
            self::assertSame([],$expander->occurrences($event,new DateTimeImmutable('2029-12-31 UTC'),new DateTimeImmutable('2030-01-01 UTC')));
            self::assertSame([],$expander->occurrences($event,new DateTimeImmutable('2030-01-02 UTC'),new DateTimeImmutable('2030-01-03 UTC')));
            if($ending!==null)self::assertSame($rows[0]['starts_at'],$rows[0]['ends_at']);
        }
    }
    public function testAllDayRequiresKnownPositiveEndAndNegativeIntervalsStayInvalid():void
    {
        foreach([[null,'required_end'],['2030-01-01T00:00','all_day_zero_interval'],['2029-12-31T00:00','invalid_interval']] as [$ending,$reason]){
            try{$this->event(['timezone'=>'UTC','starts_local'=>'2030-01-01T00:00','ends_local'=>$ending,'all_day'=>true]);self::fail('Invalid all-day end');}
            catch(CalendarException $error){self::assertSame(['ends_local'=>$reason],$error->fieldErrors());}
        }
        $this->expectException(CalendarException::class);$this->event(['ends_local'=>'2026-03-27T16:59']);
    }
    public function testUnknownDailyEndDoesNotHideDstGapOrCreateATemporaryFinish():void
    {
        $event=$this->event(['starts_local'=>'2026-03-28T02:30','ends_local'=>null,'recurrence'=>['frequency'=>'daily','count'=>3]]);
        self::assertSame(['2026-03-28T02:30','2026-03-30T02:30','2026-03-31T02:30'],$this->dates($event,'2026-03-27','2026-04-01'));
        self::assertSame('2026-03-31T00:30:00Z',(new CalendarRecurrenceExpander())->seriesEndsAt($event));
    }
    public function testMovedUnknownAndInstantEndsStayExplicitAtWindowBoundaries():void
    {
        foreach([null,'2030-01-01T00:00'] as $ending){
            $event=$this->event(['timezone'=>'UTC','starts_local'=>'2020-01-01T17:00','ends_local'=>null]);
            $event['exceptions']=[['occurrence_key'=>'2020-01-01T17:00','action'=>'move','starts_local'=>'2030-01-01T00:00','ends_local'=>$ending]];
            $expander=new CalendarRecurrenceExpander();$rows=$expander->occurrences($event,new DateTimeImmutable('2030-01-01 UTC'),new DateTimeImmutable('2030-01-02 UTC'));
            self::assertCount(1,$rows);self::assertSame($ending,$rows[0]['ends_local']);
            self::assertSame($ending,$expander->occurrence($event,'2020-01-01T17:00')['ends_local']);
        }
    }
}
