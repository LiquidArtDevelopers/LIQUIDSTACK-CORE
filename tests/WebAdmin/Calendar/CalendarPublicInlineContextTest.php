<?php
declare(strict_types=1);
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Calendar\CalendarInlineCopyInput;
use App\Core\WebAdmin\Calendar\Public\{CalendarPublicInlineContext,CalendarPublicPageBuilder};
use PHPUnit\Framework\TestCase;
require_once __DIR__.'/CalendarPublicFixtures.php';

final class CalendarPublicInlineContextTest extends TestCase
{
    public function testPublishedCopyMetadataContainsOnlyPublicIdentityAndResolvedPathsInProduction():void
    {
        $event=calendarPublicNativeFixtureEvent(1,['lock_version'=>7]);$reader=new CalendarPublicNativeFixtureReader([$event]);$builder=new CalendarPublicPageBuilder($reader,calendarPublicNativeFixtureConfig(),new CalendarPublicNativeFixtureClock(),inlineContext:new CalendarPublicInlineContext('/backoffice'));
        $page=$builder->event('es','evento-1');$inline=$page->event['inline'];
        self::assertSame(['provider','owner','event_id','locale','revision','hash','context','save'],array_keys($inline));self::assertSame(CalendarInlineCopyInput::fingerprint($event),$inline['hash']);self::assertSame('/backoffice/calendar/inline/context',$inline['context']);self::assertSame('/backoffice/calendar/inline',$inline['save']);self::assertSame(7,$inline['revision']);
        self::assertStringNotContainsString('csrf',json_encode($inline,JSON_THROW_ON_ERROR));self::assertStringNotContainsString('session',json_encode($inline,JSON_THROW_ON_ERROR));
        $upcoming=$builder->index('es',['date'=>'2026-11-11'])->upcoming;self::assertSame($inline,$upcoming[0]['inline']);
    }
    public function testInlinePathsFollowNativeCollisionPolicyWithoutConnectingToAnyDatabase():void
    {
        $root=sys_get_temp_dir().'/calendar-inline-context-'.bin2hex(random_bytes(6));mkdir($root.'/App/config/modules',0777,true);mkdir($root.'/App/config/routes');
        file_put_contents($root.'/App/config/modules/webadmin.php',"<?php return ['path'=>'/backoffice'];");file_put_contents($root.'/App/config/langs.php',"<?php return ['es','eu'];");
        try{
            $runtime=new ModuleRuntimeContext($root,['DEV_MODE'=>false]);$event=calendarPublicNativeFixtureEvent(1,['lock_version'=>1]);
            self::assertSame('/backoffice/calendar/inline',CalendarPublicInlineContext::forProject($runtime)->metadata($event,'es')['save']);
            file_put_contents($root.'/App/config/routes/get.php',"<?php return ['/backoffice'=>'static.php'];");
            self::assertSame('/admin/calendar/inline',CalendarPublicInlineContext::forProject($runtime)->metadata($event,'es')['save']);
            file_put_contents($root.'/App/config/routes/get.php',"<?php return ['/backoffice'=>'one.php','/admin'=>'two.php'];");self::assertNull(CalendarPublicInlineContext::forProject($runtime));
        }finally{(new Symfony\Component\Filesystem\Filesystem())->remove($root);}
    }
    public function testUnversionedOrNonPublicEventsAndExternalInlinePathsFailClosed():void
    {
        $context=new CalendarPublicInlineContext('/admin');$event=calendarPublicNativeFixtureEvent();self::assertNull($context->metadata($event,'es'));
        $event['lock_version']=1;$event['status']='draft';self::assertNull($context->metadata($event,'es'));$event['status']='published';self::assertNull($context->metadata($event,'eu'));
        $this->expectException(InvalidArgumentException::class);new CalendarPublicInlineContext('//evil.invalid');
    }
    public function testOccurrenceCancellationDoesNotChangeTheCanonicalCopyVersionFingerprint():void
    {
        $event=calendarPublicNativeFixtureEvent(1,['lock_version'=>3,'exceptions'=>[['occurrence_key'=>'2026-11-11T18:00','action'=>'cancel']]]);
        $builder=new CalendarPublicPageBuilder(new CalendarPublicNativeFixtureReader([$event]),calendarPublicNativeFixtureConfig(),new CalendarPublicNativeFixtureClock(),inlineContext:new CalendarPublicInlineContext('/admin'));
        $page=$builder->event('es','evento-1','2026-11-11T18:00');self::assertNotSame('',$page->event['cancelled_label']);self::assertSame(CalendarInlineCopyInput::fingerprint($event),$page->event['inline']['hash']);
        $row=array_replace($event,['status'=>'cancelled','_calendar_copy_hash'=>CalendarInlineCopyInput::fingerprint($event)]);self::assertSame($page->event['inline']['hash'],(new CalendarPublicInlineContext('/admin'))->metadata($row,'es')['hash']);
    }
}
