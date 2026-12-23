<?php
declare(strict_types=1);
use App\Core\WebAdmin\Calendar\Public\CalendarPublicConfig;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicConfigLoader;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicPageBuilder;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicSecurity;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicText;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicWindow;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\WebAdmin\WebAdminCalendarPublicRouteProvider;
use PHPUnit\Framework\TestCase;
require_once __DIR__.'/CalendarPublicFixtures.php';

final class CalendarPublicTest extends TestCase
{
    public function testPublicOffByDefaultAndActualConfiguredRoutesOnly():void
    {
        self::assertFalse((new CalendarPublicConfig())->enabled());self::assertSame('UTC',(new CalendarPublicConfig())->timezone());
        self::assertSame([],calendarPublicNativeFixtureConfig(false)->prefixes());$config=calendarPublicNativeFixtureConfig();
        self::assertSame('/evento/cita/', $config->eventPath('es','cita'));self::assertNull($config->categoryPath('eu','deporte'));self::assertNull($config->eventPath('fr','cita'));
        self::assertSame(['kind'=>'category','locale'=>'es','slug'=>'deporte'],$config->match('/eventos/categoria/deporte/'));
        foreach(['/admin','/api/calendar','/evento/../admin','/evento/test//','/evento/%2f/'] as $path)self::assertNull($config->match($path));
        self::assertContains('/calendar/media',$config->prefixes());self::assertSame('webadmin',WebAdminCalendarPublicRouteProvider::moduleId());
        self::assertSame([],WebAdminCalendarPublicRouteProvider::publicRoutePrefixes(new ModuleRuntimeContext(__DIR__.'/missing-calendar-project',[],false)));
    }
    public function testDefaultLocalePolicyAlsoMatchesEventAndCategoryPrefixes():void
    {
        $config=new CalendarPublicConfig(true,['es'=>['index'=>'/es/calendar/','event'=>'/es/event/{slug}/','category'=>'/es/category/{slug}/']],urlPolicy:new \App\Core\Routing\PublicUrlPolicy(['LANG_DEFAULT_PREFIX'=>'0','URL_TRAILING_SLASH'=>'1']),defaultLocale:'es');
        self::assertSame('/event/hello/',$config->eventPath('es','hello'));self::assertSame('hello',$config->match('/event/hello/')['slug']);self::assertContains('/category',$config->prefixes());
    }
    public function testOnlyMediaRunsBeforeLegacyButHtmlKeepsNativePublicDispatchAndDeferredSessionClaim():void
    {
        $root=sys_get_temp_dir().'/calendar-prefix-'.bin2hex(random_bytes(8));$fs=new \Symfony\Component\Filesystem\Filesystem();$fs->mkdir([$root.'/App/config/modules',$root.'/App/views']);
        try{
            file_put_contents($root.'/App/config/langs.php','<?php return ["es"];');
            foreach(['index','event'] as $kind)file_put_contents($root.'/App/views/calendar-'.$kind.'.php','<?php /* test shell */');
            file_put_contents($root.'/App/config/modules/calendar.php','<?php return ["public_enabled"=>true,"public_paths"=>["es"=>["index"=>"/eventos/","event"=>"/evento/{slug}/"]]];');
            $context=new ModuleRuntimeContext($root,['LANG_DEFAULT_PREFIX'=>'0','URL_TRAILING_SLASH'=>'1']);
            self::assertSame(['/calendar/media'],WebAdminCalendarPublicRouteProvider::preBootstrapPublicRoutePrefixes($context));
            self::assertContains('/eventos',WebAdminCalendarPublicRouteProvider::publicRoutePrefixes($context));self::assertContains('/evento',WebAdminCalendarPublicRouteProvider::publicRoutePrefixes($context));
            self::assertNotContains('/eventos',WebAdminCalendarPublicRouteProvider::preBootstrapPublicRoutePrefixes($context));
        }finally{$fs->remove($root);}
    }
    public function testMediaPrefixCannotCollideAndNullCategoryConfigFailsClosed():void
    {
        foreach([['index'=>'/calendar/media','event'=>'/event/{slug}/'],['index'=>'/calendar/','event'=>'/event/{slug}/','category'=>null]] as $paths){try{new CalendarPublicConfig(true,['es'=>$paths]);self::fail('Invalid routes accepted');}catch(InvalidArgumentException){self::assertTrue(true);}}
    }
    public function testLoaderRejectsMalformedOptionalValuesEvenWhilePublicExposureIsDisabled():void
    {
        $root=sys_get_temp_dir().'/calendar-config-'.bin2hex(random_bytes(8));mkdir($root.'/App/config/modules',0777,true);$file=$root.'/App/config/modules/calendar.php';
        try{
            self::assertFalse((new CalendarPublicConfigLoader())->load($root,['es'])->enabled());
            foreach(['timezone'=>null,'media_path'=>null,'views'=>null,'public_paths'=>null,'security_sources'=>null,'public_enabled'=>1] as $field=>$value){file_put_contents($file,'<?php return '.var_export([$field=>$value],true).';');try{(new CalendarPublicConfigLoader())->load($root,['es']);self::fail('Malformed optional config accepted: '.$field);}catch(RuntimeException){self::assertTrue(true);}}
            file_put_contents($file,'<?php return ["public_enabled"=>false,"timezone"=>"UTC"];');self::assertSame('UTC',(new CalendarPublicConfigLoader())->load($root,['es'])->timezone());
        }finally{if(is_file($file))unlink($file);rmdir($root.'/App/config/modules');rmdir($root.'/App/config');rmdir($root.'/App');rmdir($root);}
    }
    public function testLeapYearWindowMondayAndMonthNavigationAreLocalCalendarDates():void
    {
        $year=new CalendarPublicWindow('year','2024-02-29','Europe/Madrid');self::assertCount(12,$year->periods());self::assertSame('1',$year->from()->format('N'));self::assertSame('1',$year->to()->format('N'));self::assertLessThanOrEqual(378*86400,$year->toUtc()->getTimestamp()-$year->fromUtc()->getTimestamp());
        $month=new CalendarPublicWindow('month','2026-01-31','Europe/Madrid');self::assertSame('2026-02-01',$month->next());self::assertSame('2025-12-01',$month->previous());
        $week=new CalendarPublicWindow('week','2026-03-29','Europe/Madrid');self::assertSame('2026-03-23',$week->from()->format('Y-m-d'));self::assertSame('2026-03-30',$week->to()->format('Y-m-d'));
    }
    public function testInvalidDateFilterAndArrayQueryAreRejected():void
    {
        foreach([['date'=>'2026-02-30'],['view'=>'century'],['category'=>['x']],['category'=>'../secret']] as $query){try{CalendarPublicWindow::fromQuery($query,'UTC',new DateTimeImmutable());self::fail('Invalid query accepted');}catch(InvalidArgumentException){self::assertTrue(true);}}
    }
    public function testCalendarProjectsMultipleColoredEventsAndExclusiveAllDayEndWithoutFakeTranslation():void
    {
        $allDay=calendarPublicNativeFixtureEvent(2,['all_day'=>true,'starts_at'=>'2026-11-10T23:00:00Z','ends_at'=>'2026-11-12T23:00:00Z','starts_local'=>'2026-11-11T00:00','ends_local'=>'2026-11-13T00:00']);
        $reader=new CalendarPublicNativeFixtureReader([calendarPublicNativeFixtureEvent(),$allDay],$allDay['categories']);$builder=new CalendarPublicPageBuilder($reader,calendarPublicNativeFixtureConfig(),new CalendarPublicNativeFixtureClock());
        $page=$builder->index('es',['view'=>'month','date'=>'2026-11-01']);$days=array_column($page->data['periods'][0]['days'],null,'date');
        self::assertCount(2,$days['2026-11-11']['events']);self::assertCount(1,$days['2026-11-12']['events']);self::assertCount(0,$days['2026-11-13']['events']);
        self::assertSame('Deporte',$days['2026-11-11']['events'][0]['categories'][0]['name']);self::assertStringContainsString('background-color:#0099cc',$page->categoryCss());self::assertStringNotContainsString('style=',$page->categoryCss());
        self::assertCount(0,$builder->index('eu',['date'=>'2026-11-01'])->upcoming);self::assertArrayNotHasKey('eu',$builder->event('es','evento-1')->alternates);
        self::assertSame('deporte',$builder->index('es',['date'=>'2026-11-01','category'=>'deporte'])->data['category']);
    }
    public function testYearCapsDayLabelsButOffersBoundedMonthNavigation():void
    {
        $events=array_map(static fn(int $n):array=>calendarPublicNativeFixtureEvent($n),range(1,10));$page=(new CalendarPublicPageBuilder(new CalendarPublicNativeFixtureReader($events),calendarPublicNativeFixtureConfig(),new CalendarPublicNativeFixtureClock()))->index('es',['view'=>'year','date'=>'2026-11-11']);
        $november=$page->data['periods'][10];$day=array_column($november['days'],null,'date')['2026-11-11'];self::assertCount(2,$day['events']);self::assertSame(8,$day['more_count']);self::assertStringContainsString('view=month',$day['more_url']);self::assertCount(6,$page->upcoming);
    }
    public function testCategoryHreflangUsesGlobalSlugOnlyWhenLocaleArchiveIsConfigured():void
    {
        $category=calendarPublicNativeFixtureEvent()['categories'][0];$category['localizations']=['eu'=>['name'=>'Kirola']];
        $config=new CalendarPublicConfig(true,['es'=>['index'=>'/eventos/','event'=>'/evento/{slug}/','category'=>'/eventos/categoria/{slug}/'],'eu'=>['index'=>'/eu/ekitaldiak/','event'=>'/eu/ekitaldia/{slug}/','category'=>'/eu/ekitaldiak/kategoria/{slug}/']],defaultTimezone:'Europe/Madrid',urlPolicy:new \App\Core\Routing\PublicUrlPolicy(['URL_TRAILING_SLASH'=>'1','LANG_DEFAULT_PREFIX'=>'0']),defaultLocale:'es');
        $page=(new CalendarPublicPageBuilder(new CalendarPublicNativeFixtureReader([],[$category]),$config,new CalendarPublicNativeFixtureClock()))->index('es',['date'=>'2026-11-11'],'deporte');
        self::assertSame('/eu/ekitaldiak/kategoria/deporte/',$page->alternates['eu']);
        $singleLocale=(new CalendarPublicPageBuilder(new CalendarPublicNativeFixtureReader([],[$category]),calendarPublicNativeFixtureConfig(),new CalendarPublicNativeFixtureClock()))->index('es',['date'=>'2026-11-11'],'deporte');self::assertArrayNotHasKey('eu',$singleLocale->alternates);
    }
    public function testOccurrenceDetailUsesMovedDateCancelledStatusAndCleanSeriesCanonical():void
    {
        $event=calendarPublicNativeFixtureEvent(1,['recurrence'=>['frequency'=>'weekly','interval'=>1,'weekdays'=>[3],'count'=>10,'until'=>null], 'exceptions'=>[['occurrence_key'=>'2026-11-11T18:00','action'=>'move','starts_local'=>'2026-11-12T20:00','ends_local'=>'2026-11-12T21:00'],['occurrence_key'=>'2026-11-18T18:00','action'=>'cancel']]]);
        $reader=new CalendarPublicNativeFixtureReader([$event]);$builder=new CalendarPublicPageBuilder($reader,calendarPublicNativeFixtureConfig(),new CalendarPublicNativeFixtureClock());
        $page=$builder->event('es','evento-1','2026-11-11T18:00');self::assertStringContainsString('12/11/2026',$page->event['date_label']);self::assertSame('/evento/evento-1/',$page->canonicalPath);self::assertStringContainsString('occurrence=2026-11-11T18%3A00',$page->event['url']);self::assertSame('2026-11-12T20:00:00+01:00',$page->structuredData['startDate']);
        self::assertSame('https://schema.org/EventCancelled',$builder->event('es','evento-1','2026-11-18T18:00')->structuredData['eventStatus']);
        $builder->event('es','evento-1');self::assertCount(0,$reader->calls,'Detail must not query all calendar occurrences');
        foreach(['2026-11-11T18:01','bad','2026-02-30T18:00'] as $key){try{$builder->event('es','evento-1',$key);self::fail('Unknown occurrence accepted');}catch(RuntimeException $e){self::assertSame('calendar.public.not_found',$e->getMessage());}}
    }
    public function testPastRecurringSeriesHasExplicitNoticeAndOrganizerContacts():void
    {
        $event=calendarPublicNativeFixtureEvent(1,['starts_at'=>'2025-11-11T17:00:00Z','ends_at'=>'2025-11-11T18:00:00Z','starts_local'=>'2025-11-11T18:00','ends_local'=>'2025-11-11T19:00','recurrence'=>['frequency'=>'daily','interval'=>1,'weekdays'=>[],'count'=>2,'until'=>null]]);
        $page=(new CalendarPublicPageBuilder(new CalendarPublicNativeFixtureReader([$event]),calendarPublicNativeFixtureConfig(),new CalendarPublicNativeFixtureClock()))->event('es','evento-1');
        self::assertNotSame('',$page->event['series_notice']);self::assertSame('+34 943 000 000',$page->event['organizer_phone']);self::assertSame('Europe/Madrid',$page->structuredData['additionalProperty'][0]['value']);
    }
    public function testCancelledOccurrencesStayInCalendarAndDetailButNotUpcomingAndMapUsesOnlyCoordinates():void
    {
        $event=calendarPublicNativeFixtureEvent(1,['status'=>'cancelled','venue'=>['name'=>'Pista','latitude'=>43.31,'longitude'=>-1.98]]);$builder=new CalendarPublicPageBuilder(new CalendarPublicNativeFixtureReader([$event]),calendarPublicNativeFixtureConfig(),new CalendarPublicNativeFixtureClock());$page=$builder->index('es',['date'=>'2026-11-11']);
        self::assertSame([],$page->upcoming);$day=array_column($page->data['periods'][0]['days'],null,'date')['2026-11-11'];self::assertCount(1,$day['events']);self::assertSame('Cancelado',$day['events'][0]['cancelled_label']);
        $detail=$builder->event('es','evento-1');self::assertStringContainsString('query=43.31%2C-1.98',$detail->event['map_url']);self::assertSame('https://schema.org/EventCancelled',$detail->structuredData['eventStatus']);
    }
    public function testDescriptionAndCspDoNotTrustEditorialHtmlOrCustomOrigins():void
    {
        $html=CalendarPublicText::description('<p onclick="alert(1)">Texto <b>fiel</b><script>bad()</script><a href="javascript:x">sin enlace</a><a href="/curso/">curso</a></p><iframe src="https://evil.test"></iframe>');
        self::assertStringContainsString('<b>fiel</b>',$html);self::assertStringContainsString('href="/curso/"',$html);foreach(['onclick','javascript:','bad()','iframe'] as $needle)self::assertStringNotContainsString($needle,$html);
        $security=new CalendarPublicSecurity(['DEV_MODE'=>'1','RAIZ'=>'http://127.0.0.1:8890'],calendarPublicNativeFixtureConfig());self::assertTrue($security->noindex);self::assertSame('no-store, private',$security->headers['Cache-Control']);self::assertStringContainsString("script-src-attr 'none'",$security->headers['Content-Security-Policy']);self::assertStringContainsString("frame-src 'none'",$security->headers['Content-Security-Policy']);
    }
    public function testNoindexHeaderMatchesNativeDevelopmentBooleanSpellingsWithoutChangingProduction():void
    {
        foreach([true,'1','TRUE','on','yes'] as $dev){$security=new CalendarPublicSecurity(['DEV_MODE'=>$dev,'RAIZ'=>'https://example.test'],calendarPublicNativeFixtureConfig());self::assertTrue($security->noindex);self::assertSame('noindex, nofollow',$security->headers['X-Robots-Tag']);}
        $production=new CalendarPublicSecurity(['DEV_MODE'=>false,'RAIZ'=>'https://example.test'],calendarPublicNativeFixtureConfig());self::assertFalse($production->noindex);self::assertArrayNotHasKey('X-Robots-Tag',$production->headers);
        self::assertSame(str_repeat('á',220),CalendarPublicText::excerpt('<p>'.str_repeat('á',300).'</p>'));
    }
}
