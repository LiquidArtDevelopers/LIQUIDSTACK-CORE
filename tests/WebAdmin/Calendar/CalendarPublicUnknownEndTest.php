<?php
declare(strict_types=1);
use App\Core\WebAdmin\Calendar\Public\{CalendarPublicPageBuilder,CalendarPublicText};
use PHPUnit\Framework\TestCase;
require_once __DIR__.'/CalendarPublicFixtures.php';

final class CalendarPublicUnknownEndTest extends TestCase
{
    private function builder(array $event):CalendarPublicPageBuilder{return new CalendarPublicPageBuilder(new CalendarPublicNativeFixtureReader([$event]),calendarPublicNativeFixtureConfig(),new CalendarPublicNativeFixtureClock());}
    public function testUnknownEndRemainsNullAndIsNotInventedInSchemaOrVisibleTime():void
    {
        $event=calendarPublicNativeFixtureEvent(1,['ends_at'=>null,'ends_local'=>null]);$page=$this->builder($event)->event('es','evento-1');
        self::assertNull($page->event['ends_at']);self::assertArrayNotHasKey('endDate',$page->structuredData);self::assertStringContainsString('18:00',$page->event['date_label']);self::assertStringContainsString(CalendarPublicText::labels('es')['end_unknown'],$page->event['date_label']);self::assertStringNotContainsString(' – ',$page->event['date_label']);
    }
    public function testExplicitEqualMidnightIsPreservedInsteadOfBeingReclassifiedAsUnknown():void
    {
        $event=calendarPublicNativeFixtureEvent(1,['starts_at'=>'2026-11-10T23:00:00Z','ends_at'=>'2026-11-10T23:00:00Z','starts_local'=>'2026-11-11T00:00','ends_local'=>'2026-11-11T00:00']);$page=$this->builder($event)->event('es','evento-1');
        self::assertSame($page->structuredData['startDate'],$page->structuredData['endDate']);self::assertStringContainsString('00:00 – 00:00',$page->event['date_label']);self::assertStringNotContainsString(CalendarPublicText::labels('es')['end_unknown'],$page->event['date_label']);
    }
    public function testUnknownOrInstantAtTheExactWeekBoundaryAppearsOnOnlyItsStartDay():void
    {
        foreach([null,'2026-11-08T23:00:00Z'] as $end){$event=calendarPublicNativeFixtureEvent(1,['starts_at'=>'2026-11-08T23:00:00Z','ends_at'=>$end,'starts_local'=>'2026-11-09T00:00','ends_local'=>$end===null?null:'2026-11-09T00:00']);$page=$this->builder($event)->index('es',['view'=>'week','date'=>'2026-11-09']);$nonempty=[];foreach($page->data['periods'][0]['days'] as $day)if($day['events']!==[])$nonempty[]=$day['date'];self::assertSame(['2026-11-09'],$nonempty);}
    }
    public function testAnUnknownEndDoesNotTurnAPastOneOffEventIntoAnUnboundedPublicDuration():void
    {
        $event=calendarPublicNativeFixtureEvent(1,['ends_at'=>null,'ends_local'=>null]);$page=$this->builder($event)->index('es',['view'=>'month','date'=>'2026-12-10']);$count=0;foreach($page->data['periods'][0]['days'] as $day)$count+=count($day['events']);self::assertSame(0,$count);
    }
    public function testAllDayRemainsDateOnlyInLabelsAndExclusiveInTheGrid():void
    {
        $event=calendarPublicNativeFixtureEvent(1,['starts_at'=>'2026-11-10T23:00:00Z','ends_at'=>'2026-11-11T23:00:00Z','starts_local'=>'2026-11-11T00:00','ends_local'=>'2026-11-12T00:00','all_day'=>true]);$page=$this->builder($event)->event('es','evento-1');self::assertSame('11/11/2026 · Todo el día',$page->event['date_label']);self::assertStringNotContainsString('00:00',$page->event['date_label']);
        $grid=$this->builder($event)->index('es',['view'=>'week','date'=>'2026-11-11']);$nonempty=[];foreach($grid->data['periods'][0]['days'] as $day)if($day['events']!==[])$nonempty[]=$day['date'];self::assertSame(['2026-11-11'],$nonempty);
    }
}
