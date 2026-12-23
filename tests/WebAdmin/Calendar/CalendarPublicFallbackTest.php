<?php
declare(strict_types=1);
use App\Core\Http\Request;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Calendar\Public\{CalendarPublicBootstrap,CalendarPublicCollectionDefinition,CalendarPublicCollectionRegistry,CalendarPublicConfig,CalendarPublicMediaDelivery,CalendarPublicPageBuilder};
use PHPUnit\Framework\TestCase;
require_once __DIR__.'/CalendarPublicCollectionFixtures.php';

final class CalendarPublicFallbackTest extends TestCase
{
    private function definition(?string $fallback):CalendarPublicCollectionDefinition
    {
        $base=calendarCollectionFixtureDefinition();return new CalendarPublicCollectionDefinition($base->key,$base->paths,$base->content,$base->categorySlugs,$base->copyKeys,contentFallbackLocale:$fallback);
    }
    private function builder(array $events):CalendarPublicPageBuilder{return new CalendarPublicPageBuilder(new CalendarPublicCollectionFixtureReader($events,calendarCollectionFixtureCategories()),calendarCollectionFixtureConfig(),new CalendarPublicNativeFixtureClock());}
    public function testFallbackIsOptInAndKeepsTheRealEditorialUrlAndRequestedUi():void
    {
        $event=calendarCollectionFixtureEvent();unset($event['localizations']['eu']);$builder=$this->builder([$event]);
        self::assertSame([],$builder->collection($this->definition(null),'eu',['date'=>'2026-11-11'])->upcoming);
        $page=$builder->collection($this->definition('es'),'eu',['date'=>'2026-11-11']);
        self::assertCount(1,$page->upcoming);self::assertSame('eu',$page->locale);self::assertSame('/eu/atala/',$page->canonicalPath);
        self::assertSame('es',$page->upcoming[0]['content_locale']);self::assertSame('Evento 1',$page->upcoming[0]['title']);self::assertStringStartsWith('/evento/evento-1/?',$page->upcoming[0]['url']);self::assertStringContainsString('return_locale=eu',$page->upcoming[0]['url']);
        self::assertSame('EU first',$page->data['categories'][0]['name']);self::assertSame('Al',$page->data['labels']['days'][0]);
        $context=$builder->collectionContext($this->definition('es'),'eu');$detail=$builder->event('es','evento-1',null,$context,['view'=>'week','date'=>'2026-11-11']);
        self::assertSame('/evento/evento-1/',$detail->canonicalPath);self::assertSame('/eu/atala/?view=week&date=2026-11-11#calendario-registered-80',$detail->data['index_url']);
    }
    public function testActualRequestedVariantWinsOnceAndFallbackNeverLeaksDraftsOrOtherScopes():void
    {
        $bilingual=calendarCollectionFixtureEvent();$esOnly=calendarCollectionFixtureEvent(2);unset($esOnly['localizations']['eu']);
        $draft=calendarCollectionFixtureEvent(3);$draft['status']='draft';$archived=calendarCollectionFixtureEvent(4);$archived['status']='archived';$outside=calendarCollectionFixtureEvent(5,[2]);
        $page=$this->builder([$bilingual,$esOnly,$draft,$archived,$outside])->collection($this->definition('es'),'eu',['date'=>'2026-11-11']);
        self::assertSame(['Ekitaldia 1','Evento 2'],array_column($page->upcoming,'title'));self::assertSame(['eu','es'],array_column($page->upcoming,'content_locale'));self::assertStringStartsWith('/eu/ekitaldia/ekitaldia-1/',$page->upcoming[0]['url']);
        $count=0;foreach($page->data['periods'] as $period)foreach($period['days'] as $day)$count+=count($day['events']);self::assertSame(2,$count);
    }
    public function testReturnLocaleIsValidatedByRegisteredCollectionAndDoesNotCreateAnEventTranslation():void
    {
        $root=sys_get_temp_dir().'/calendar-return-locale-'.bin2hex(random_bytes(5));mkdir($root);$view=$root.'/view.php';file_put_contents($view,'<?php echo $calendarPage->canonicalPath."|".($calendarPage->data["index_url"]??"");');
        try{
            $config=new CalendarPublicConfig(true,['es'=>['index'=>'/eventos/','event'=>'/evento/{slug}/','collection'=>'/eventos/coleccion/{slug}/'],'eu'=>['index'=>'/eu/ekitaldiak/','event'=>'/eu/ekitaldia/{slug}/','collection'=>'/eu/ekitaldiak/bilduma/{slug}/']],'Europe/Madrid',views:['event'=>$view],urlPolicy:new \App\Core\Routing\PublicUrlPolicy(['URL_TRAILING_SLASH'=>'1','LANG_DEFAULT_PREFIX'=>'0']),defaultLocale:'es');
            $event=calendarCollectionFixtureEvent();unset($event['localizations']['eu']);$reader=new CalendarPublicCollectionFixtureReader([$event],calendarCollectionFixtureCategories());$def=$this->definition('es');
            $registry=new CalendarPublicCollectionRegistry(['registered'=>['paths'=>$def->paths,'content'=>$def->content,'category_slugs'=>$def->categorySlugs,'copy_keys'=>$def->copyKeys,'content_fallback_locale'=>'es']]);
            $media=(new ReflectionClass(CalendarPublicMediaDelivery::class))->newInstanceWithoutConstructor();$runtime=new CalendarPublicBootstrap($config,new CalendarPublicPageBuilder($reader,$config,new CalendarPublicNativeFixtureClock()),$media,new ModuleRuntimeContext($root,['RAIZ'=>'https://calendar.test']),$registry);
            $request=static fn(array $query,string $path='/evento/evento-1/'):Request=>Request::fromInput(['REQUEST_METHOD'=>'GET','REQUEST_URI'=>$path],$query);
            $response=$runtime->handle($request(['return_collection'=>'registered','return_locale'=>'eu','return_view'=>'week','return_date'=>'2026-11-11']));self::assertSame(200,$response->status());self::assertStringContainsString('/eu/atala/?view=week',$response->body());
            foreach([['return_locale'=>'eu'],['return_collection'=>'registered','return_locale'=>'fr'],['return_collection'=>'registered','return_locale'=>['eu']],['return_collection'=>'registered','return_locale'=>'//evil.invalid']] as $invalid)self::assertSame(404,$runtime->handle($request($invalid))->status());
            self::assertSame(404,$runtime->handle($request([],'/eu/ekitaldia/evento-1/'))->status());
        }finally{unlink($view);rmdir($root);}
    }
    public function testFallbackConfigurationRejectsUnregisteredOrNonStringLocales():void
    {
        $base=calendarCollectionFixtureDefinition();$data=['paths'=>$base->paths,'content'=>$base->content,'category_slugs'=>$base->categorySlugs,'copy_keys'=>$base->copyKeys];
        foreach(['fr',false,['es']] as $invalid){try{CalendarPublicCollectionDefinition::fromArray('registered',$data+['content_fallback_locale'=>$invalid]);self::fail('Unregistered fallback accepted');}catch(InvalidArgumentException $error){self::assertSame('calendar.public.collection_invalid',$error->getMessage());}}
    }
}
