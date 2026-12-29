<?php
declare(strict_types=1);
use App\Core\WebAdmin\Calendar\Public\{CalendarPublicCategoryScope,CalendarPublicCollectionDefinition,CalendarPublicCollectionRegistry,CalendarPublicPageBuilder};
use PHPUnit\Framework\TestCase;
require_once __DIR__.'/CalendarPublicCollectionFixtures.php';

final class CalendarPublicCollectionTest extends TestCase
{
    private function builder(CalendarPublicCollectionFixtureReader $reader):CalendarPublicPageBuilder { return new CalendarPublicPageBuilder($reader,calendarCollectionFixtureConfig(),new CalendarPublicNativeFixtureClock()); }
    public function testZeroOneAndManyStayWithinScopeAndNoEventIsInvented():void
    {
        foreach([0,1,30] as $count){$events=[];for($i=1;$i<=$count;$i++)$events[]=calendarCollectionFixtureEvent($i);
            $reader=new CalendarPublicCollectionFixtureReader($events,calendarCollectionFixtureCategories());$page=$this->builder($reader)->collection(calendarCollectionFixtureDefinition(),'es',['date'=>'2026-11-11'],calendarCollectionFixtureCopy());
            self::assertSame('/seccion/',$page->canonicalPath);self::assertCount(min($count,6),$page->upcoming);self::assertSame('Calendario de esta sección',$page->data['heading']);self::assertSame('sectionCalendar01_80_title',$page->data['collection']['copy']['heading']['key']);
            self::assertFalse($page->data['collection']['show_category_filter']);self::assertCount(1,$page->data['categories']);self::assertSame('first',$page->data['categories'][0]['slug']);
            foreach($reader->reads as $ids)self::assertSame([calendarCollectionFixtureCategories()[0]['public_id']],$ids);
        }
    }
    public function testMultipleCategoryUnionDoesNotDuplicateEventsAndSelectionOnlyNarrowsIt():void
    {
        $reader=new CalendarPublicCollectionFixtureReader([calendarCollectionFixtureEvent(1,[0]),calendarCollectionFixtureEvent(2,[1]),calendarCollectionFixtureEvent(3,[0,1]),calendarCollectionFixtureEvent(4,[2])],calendarCollectionFixtureCategories());$builder=$this->builder($reader);$definition=calendarCollectionFixtureDefinition(['first','second']);
        $all=$builder->collection($definition,'es',['date'=>'2026-11-11','category'=>'']);self::assertCount(3,$all->upcoming);self::assertTrue($all->data['collection']['show_category_filter']);self::assertSame(['first','second'],array_column($all->data['categories'],'slug'));
        $narrowed=$builder->collection($definition,'es',['date'=>'2026-11-11','category'=>'second']);self::assertSame(['evento-2','evento-3'],array_column($narrowed->upcoming,'slug'));
        $before=count($reader->reads);try{$builder->collection($definition,'es',['category'=>'outside']);self::fail('Out-of-scope selection accepted');}catch(InvalidArgumentException $error){self::assertSame('calendar.public.category_outside_scope',$error->getMessage());}
        self::assertCount($before,$reader->reads);
    }
    public function testNumericZeroIsARealCategoryInTheGridSliderNavigationAndReturnLink(): void
    {
        $categories = calendarCollectionFixtureCategories();
        $categories[0]['slug'] = '0';
        $first = calendarCollectionFixtureEvent(1);
        $first['categories'] = [$categories[0]];
        $reader = new CalendarPublicCollectionFixtureReader([$first, calendarCollectionFixtureEvent(2, [1])], $categories);
        $builder = $this->builder($reader);
        $definition = calendarCollectionFixtureDefinition(['0', 'second']);
        $query = ['date' => '2026-11-11', 'category' => '0'];
        $page = $builder->collection($definition, 'es', $query);

        self::assertSame('0', $page->data['category']);
        self::assertSame(['evento-1'], array_column($page->upcoming, 'slug'));
        $events = array_merge(...array_column($page->data['periods'][0]['days'], 'events'));
        self::assertSame(['evento-1'], array_column($events, 'slug'));
        self::assertStringContainsString('category=0#', $page->data['navigation']['next']);
        self::assertStringContainsString('return_category=0', $page->upcoming[0]['url']);
        $context = $builder->collectionContext($definition, 'es');
        $event = $builder->event('es', 'evento-1', null, $context, $query);
        self::assertSame('/seccion/?view=month&date=2026-11-11&category=0#calendario-registered-80', $event->data['index_url']);

        $this->expectExceptionMessage('calendar.public.category_outside_scope');
        $builder->collection(calendarCollectionFixtureDefinition(['second']), 'es', $query);
    }

    public function testUnknownConfiguredCategoryFailsClosedBeforeOccurrenceReads():void
    {
        $reader=new CalendarPublicCollectionFixtureReader([calendarCollectionFixtureEvent()],calendarCollectionFixtureCategories());
        try{$this->builder($reader)->collection(calendarCollectionFixtureDefinition(['not-present']),'es');self::fail('Unknown category broadened collection');}catch(RuntimeException $error){self::assertSame('calendar.public.scope_missing',$error->getMessage());}
        self::assertSame([],$reader->reads);
        $this->expectExceptionMessage('calendar.public.scope_empty');CalendarPublicCategoryScope::resolve([],calendarCollectionFixtureCategories(),'es');
    }
    public function testNativeSsrLinksKeepStaticPageAndEventReturnsPreserveContextWithoutChangingCanonical():void
    {
        $reader=new CalendarPublicCollectionFixtureReader([calendarCollectionFixtureEvent()],calendarCollectionFixtureCategories());$builder=$this->builder($reader);$definition=calendarCollectionFixtureDefinition();$page=$builder->collection($definition,'es',['view'=>'month','date'=>'2026-11-11']);
        self::assertSame('/seccion/',$page->data['index_url']);foreach(array_merge($page->data['views'],$page->data['navigation']) as $url){self::assertStringStartsWith('/seccion/?',$url);self::assertStringEndsWith('#calendario-registered-80',$url);}
        self::assertStringContainsString('return_collection=registered',$page->upcoming[0]['url']);self::assertStringContainsString('occurrence=',$page->upcoming[0]['url']);
        $context=$builder->collectionContext($definition,'es');$event=$builder->event('es','evento-1',null,$context,['view'=>'week','date'=>'2026-11-11']);
        self::assertSame('/evento/evento-1/',$event->canonicalPath);self::assertSame('/seccion/?view=week&date=2026-11-11#calendario-registered-80',$event->data['index_url']);
        self::assertSame('/eu/atala/',$page->alternates['eu']);
    }
    public function testTranslatedCategoryLabelsNeverReplaceTheCanonicalScopeIdentifier():void
    {
        $reader=new CalendarPublicCollectionFixtureReader([calendarCollectionFixtureEvent()],calendarCollectionFixtureCategories());$page=$this->builder($reader)->collection(calendarCollectionFixtureDefinition(),'eu',['date'=>'2026-11-11','category'=>'first']);
        self::assertSame('EU first',$page->data['categories'][0]['name']);self::assertSame('first',$page->data['categories'][0]['slug']);self::assertSame('/eu/atala/',$page->canonicalPath);self::assertStringStartsWith('/eu/ekitaldia/ekitaldia-1/',$page->upcoming[0]['url']);
    }
    public function testAnEventCannotClaimTheBacklinkOfAnUnrelatedRegisteredScope():void
    {
        $reader=new CalendarPublicCollectionFixtureReader([calendarCollectionFixtureEvent(1,[2])],calendarCollectionFixtureCategories());$builder=$this->builder($reader);$context=$builder->collectionContext(calendarCollectionFixtureDefinition(),'es');
        $this->expectExceptionMessage('calendar.public.not_found');$builder->event('es','evento-1',null,$context);
    }
    public function testDefinitionRejectsEmptyScopesUnknownPropertiesAndExternalPages():void
    {
        $base=['paths'=>['es'=>'/seccion/'],'content'=>['es'=>'source'],'category_slugs'=>['first'],'copy_keys'=>array_map(static fn(array $entry):string=>$entry['key'],calendarCollectionFixtureCopy())];
        foreach([array_replace($base,['category_slugs'=>[]]),array_replace($base,['paths'=>['es'=>'//evil.example/']]),$base+['raw_sql'=>'SELECT *'],array_replace($base,['content'=>['es'=>'../private']])] as $invalid){try{CalendarPublicCollectionDefinition::fromArray('key',$invalid);self::fail('Malformed definition accepted');}catch(InvalidArgumentException $error){self::assertSame('calendar.public.collection_invalid',$error->getMessage());}}
        self::assertNull((new CalendarPublicCollectionRegistry())->get('not-registered'));
    }
    public function testCollectionCopyReadsNativeLocaleObjectsAndSeesInlineSourceEditsWithoutCaching():void
    {
        $root=sys_get_temp_dir().'/calendar-collection-copy-'.bin2hex(random_bytes(6));mkdir($root.'/App/config/languages/source-es',0777,true);mkdir($root.'/App/config/languages/source-eu');
        $file=$root.'/App/config/languages/source-es/es.json';$euFile=$root.'/App/config/languages/source-eu/eu.json';
        try{
            $catalog=[];foreach(calendarCollectionFixtureCopy() as $entry)$catalog[$entry['key']]=['text'=>$entry['text']];file_put_contents($file,json_encode($catalog,JSON_THROW_ON_ERROR));file_put_contents($euFile,json_encode(['sectionCalendar01_80_title'=>['text'=>'EU egutegia']],JSON_THROW_ON_ERROR));
            $registry=new CalendarPublicCollectionRegistry();$definition=calendarCollectionFixtureDefinition();
            self::assertSame('Calendario de esta sección',$registry->copy($root,$definition,'es')['heading']['text']);self::assertSame('EU egutegia',$registry->copy($root,$definition,'eu')['heading']['text']);
            $catalog['sectionCalendar01_80_title']['text']='Título editado por el editor nativo';file_put_contents($file,json_encode($catalog,JSON_THROW_ON_ERROR));
            self::assertSame('Título editado por el editor nativo',$registry->copy($root,$definition,'es')['heading']['text']);
            self::assertSame('sectionCalendar01_80_title',$registry->copy($root,$definition,'es')['heading']['key']);
        }finally{unlink($file);unlink($euFile);rmdir($root.'/App/config/languages/source-es');rmdir($root.'/App/config/languages/source-eu');rmdir($root.'/App/config/languages');rmdir($root.'/App/config');rmdir($root.'/App');rmdir($root);}
    }
}
