<?php
declare(strict_types=1);
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\WebAdmin\{WebAdminCalendarMigrationProvider,WebAdminMigrationProvider};
use App\Core\WebAdmin\Calendar\{CalendarEventInput,CalendarInlineCopyInput,PdoCalendarRepository};
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use PHPUnit\Framework\TestCase;
require_once __DIR__.'/CalendarPublicCollectionFixtures.php';

/** Complete native read/hydration on ephemeral SQLite; no sessions/project DB. */
final class CalendarPublicFallbackReadTest extends TestCase
{
    private function fixture(bool $withRealEuVariant=true):array
    {
        $pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);$pdo->exec('PRAGMA foreign_keys=ON');$scope=MigrationScope::forTablePrefix('webadmin','qa_');
        foreach(WebAdminMigrationProvider::migrations() as $migration)foreach($migration->statementsFor('sqlite',$scope) as $sql)$pdo->exec($sql);
        foreach(WebAdminCalendarMigrationProvider::migrations() as $migration)foreach($migration->statementsFor('sqlite',$scope) as $sql)$pdo->exec($sql);
        $category=calendarCollectionFixtureCategories()[0];$stamp='2026-11-10T12:00:00Z';
        $pdo->prepare('INSERT INTO qa_calendar_cats(public_id,name,slug,color,payload_json,fingerprint,lock_version,created_at,updated_at) VALUES(?,?,?,?,?,?,1,?,?)')->execute([$category['public_id'],$category['name'],$category['slug'],$category['color'],json_encode($category,JSON_THROW_ON_ERROR),str_repeat('a',64),$stamp,$stamp]);
        $expectedHashes=[];
        foreach([1=>'published',2=>'published',3=>'draft',4=>'archived'] as $n=>$status){
            $copies=calendarCollectionFixtureEvent($n)['localizations'];if($n===2||!$withRealEuVariant)unset($copies['eu']);
            $event=CalendarEventInput::event(['public_id'=>calendarPublicNativeFixtureEvent($n)['public_id'],'lock_version'=>2,'status'=>$status,'timezone'=>'Europe/Madrid','starts_local'=>'2026-11-11T18:00','ends_local'=>'2026-11-11T19:00','localizations'=>$copies,'category_ids'=>[$category['public_id']]]);$expectedHashes[$event['public_id']]=CalendarInlineCopyInput::fingerprint($event);
            $pdo->prepare('INSERT INTO qa_calendar_events(public_id,status,timezone,starts_at,ends_at,starts_local,ends_local,all_day,first_published_at,series_ends_at,payload_json,fingerprint,lock_version,created_at,updated_at) VALUES(?,?,?,?,?,?,?,0,?,?,?,?,2,?,?)')->execute([$event['public_id'],$status,$event['timezone'],$event['starts_at'],$event['ends_at'],$event['starts_local'],$event['ends_local'],$stamp,$event['ends_at'],json_encode($event,JSON_THROW_ON_ERROR),str_repeat('a',64),$stamp,$stamp]);
            foreach($copies as $locale=>$copy)$pdo->prepare('INSERT INTO qa_calendar_locales(event_public_id,locale,slug,title,description) VALUES(?,?,?,?,?)')->execute([$event['public_id'],$locale,$copy['slug'],$copy['title'],$copy['description']]);$pdo->prepare('INSERT INTO qa_calendar_links VALUES(?,?)')->execute([$event['public_id'],$category['public_id']]);
        }
        return [new PdoCalendarRepository($pdo,WebAdminTableNames::fromPdo($pdo,'qa_')),$category,$expectedHashes];
    }
    public function testScopedNativeReadPrefersRequestedVariantWithoutDuplicatesOrPrivateRows():void
    {
        [$repository,$category,$expectedHashes]=$this->fixture();$from=new DateTimeImmutable('2026-11-11T00:00:00Z');$to=new DateTimeImmutable('2026-11-12T00:00:00Z');
        $off=$repository->occurrencesInCategories($from,$to,'eu',[$category['public_id']]);self::assertSame(['Ekitaldia 1'],array_column($off,'title'));
        $on=$repository->occurrencesInCategories($from,$to,'eu',[$category['public_id']],2000,'es');self::assertSame(['Ekitaldia 1','Evento 2'],array_column($on,'title'));self::assertSame(['eu','es'],array_column($on,'locale'));self::assertCount(2,array_unique(array_column($on,'public_id')));
        foreach($on as $row)self::assertSame($expectedHashes[$row['public_id']],$row['_calendar_copy_hash']);
        self::assertSame([],$repository->occurrencesInCategories($from,$to,'eu',[calendarCollectionFixtureCategories()[2]['public_id']],2000,'es'));
    }
    public function testGlobalFallbackUsesTheNativeReaderWithoutWeakeningExactDetailOrInventoryReads():void
    {
        [$repository,$category]=$this->fixture();$config=calendarCollectionFixtureConfig();$clock=new CalendarPublicNativeFixtureClock();
        $strict=new \App\Core\WebAdmin\Calendar\Public\CalendarPublicPdoReader($repository);
        $off=new \App\Core\WebAdmin\Calendar\Public\CalendarPublicPageBuilder($strict,$config,$clock);self::assertSame(['Ekitaldia 1'],array_column($off->index('eu',['date'=>'2026-11-11'])->upcoming,'title'));
        $reader=new \App\Core\WebAdmin\Calendar\Public\CalendarPublicPdoReader($repository,'es');$builder=new \App\Core\WebAdmin\Calendar\Public\CalendarPublicPageBuilder($reader,$config,$clock);
        $page=$builder->index('eu',['date'=>'2026-11-11']);self::assertSame('eu',$page->locale);self::assertSame('/eu/ekitaldiak/',$page->canonicalPath);self::assertSame('Al',$page->data['labels']['days'][0]);
        self::assertSame(['Ekitaldia 1','Evento 2'],array_column($page->upcoming,'title'));self::assertSame(['eu','es'],array_column($page->upcoming,'content_locale'));self::assertStringStartsWith('/eu/ekitaldia/ekitaldia-1/',$page->upcoming[0]['url']);self::assertStringStartsWith('/evento/evento-2/',$page->upcoming[1]['url']);self::assertCount(2,array_unique(array_column($page->upcoming,'slug')));
        self::assertSame(['Ekitaldia 1','Evento 2'],array_column($builder->upcoming('eu'),'title'));
        $gridCount=0;foreach($page->data['periods'] as $period)foreach($period['days'] as $day)$gridCount+=count($day['events']);self::assertSame(2,$gridCount);
        self::assertNull($reader->findPublished('eu','evento-2'));self::assertSame('Evento 2',$reader->findPublished('es','evento-2')['title']);self::assertSame(['Ekitaldia 1'],array_column($reader->publishedEvents('eu'),'title'));
        self::assertSame('Evento 2',$builder->event('es','evento-2')->title);try{$builder->event('eu','evento-2');self::fail('An EU detail must never be invented by fallback');}catch(RuntimeException $error){self::assertSame('calendar.public.not_found',$error->getMessage());}
        // A collection's explicit OFF remains authoritative despite a global
        // fallback configured on the same reader.
        self::assertSame(['Ekitaldia 1'],array_column($builder->collection(calendarCollectionFixtureDefinition(),'eu',['date'=>'2026-11-11'])->upcoming,'title'));
        [$esOnly]=$this->fixture(false);$withoutFallback=new \App\Core\WebAdmin\Calendar\Public\CalendarPublicPageBuilder(new \App\Core\WebAdmin\Calendar\Public\CalendarPublicPdoReader($esOnly),$config,$clock);$withFallback=new \App\Core\WebAdmin\Calendar\Public\CalendarPublicPageBuilder(new \App\Core\WebAdmin\Calendar\Public\CalendarPublicPdoReader($esOnly,'es'),$config,$clock);
        self::assertSame([],$withoutFallback->index('eu',['date'=>'2026-11-11'])->upcoming);self::assertSame(['Evento 1','Evento 2'],array_column($withFallback->index('eu',['date'=>'2026-11-11'])->upcoming,'title'));
    }
}
