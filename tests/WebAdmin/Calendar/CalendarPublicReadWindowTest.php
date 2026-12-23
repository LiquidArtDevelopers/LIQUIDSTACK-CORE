<?php
declare(strict_types=1);
use App\Core\WebAdmin\Calendar\{CalendarEventInput,PdoCalendarRepository};
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use PHPUnit\Framework\TestCase;

/** Minimal SQLite candidate rows only; no project config, migration or server. */
final class CalendarPublicReadWindowTest extends TestCase
{
    private PDO $pdo;private PdoCalendarRepository $repository;
    protected function setUp():void
    {
        $this->pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);$this->pdo->exec('PRAGMA foreign_keys=ON');
        $this->pdo->exec('CREATE TABLE qa_calendar_events(public_id TEXT PRIMARY KEY,status TEXT,starts_at TEXT,ends_at TEXT,series_ends_at TEXT)');
        $this->pdo->exec('CREATE TABLE qa_calendar_locales(event_public_id TEXT,locale TEXT)');
        $this->pdo->exec('CREATE TABLE qa_calendar_except(event_public_id TEXT,action TEXT,starts_at TEXT,ends_at TEXT)');
        $this->pdo->exec('CREATE TABLE qa_calendar_links(event_public_id TEXT,category_public_id TEXT)');
        $this->repository=new PdoCalendarRepository($this->pdo,WebAdminTableNames::fromPdo($this->pdo,'qa_'));
    }
    private function stamp(string $date):string{return CalendarEventInput::utc(new DateTimeImmutable($date));}
    private function row(string $key,string $start,?string $end,?string $seriesEnd=null):void
    {
        $this->pdo->prepare('INSERT INTO qa_calendar_events VALUES(?,?,?,?,?)')->execute([$key,'published',$this->stamp($start),$end===null?null:$this->stamp($end),$seriesEnd===null?null:$this->stamp($seriesEnd)]);$this->pdo->prepare('INSERT INTO qa_calendar_locales VALUES(?,?)')->execute([$key,'es']);
    }
    private function read(?array $scope=null):array
    {
        return(new ReflectionMethod(PdoCalendarRepository::class,'publicRows'))->invoke($this->repository,'es',null,new DateTimeImmutable('2026-11-11T00:00:00Z'),new DateTimeImmutable('2026-11-12T00:00:00Z'),$scope);
    }
    public function testUnknownAndInstantCandidatesIncludeTheLowerBoundButExcludeTheUpperBound():void
    {
        $this->row('unknown-from','2026-11-11T00:00:00Z',null,'2026-11-11T00:00:00Z');$this->row('instant-from','2026-11-11T00:00:00Z','2026-11-11T00:00:00Z','2026-11-11T00:00:00Z');
        $this->row('unknown-to','2026-11-12T00:00:00Z',null,'2026-11-12T00:00:00Z');$this->row('ended-at-from','2026-11-10T23:00:00Z','2026-11-11T00:00:00Z','2026-11-11T00:00:00Z');$this->row('past-unknown','2026-11-09T00:00:00Z',null,'2026-11-09T00:00:00Z');
        self::assertSame(['instant-from','unknown-from'],array_column($this->read(),'public_id'));
    }
    public function testAMovedUnknownEndCanBeSelectedOutsideItsOriginalSeriesWindow():void
    {
        $this->row('moved','2026-10-01T10:00:00Z','2026-10-01T11:00:00Z','2026-10-01T11:00:00Z');$this->pdo->prepare('INSERT INTO qa_calendar_except VALUES(?,?,?,?)')->execute(['moved','move',$this->stamp('2026-11-11T00:00:00Z'),null]);self::assertSame(['moved'],array_column($this->read(),'public_id'));
    }
    public function testScopedCategoryUnionUsesOneExistsAndNeverDuplicatesAMultiplyCategorizedEvent():void
    {
        foreach(['one','two','both','outside'] as $id)$this->row($id,'2026-11-11T10:00:00Z','2026-11-11T11:00:00Z','2026-11-11T11:00:00Z');
        foreach([['one','a'],['two','b'],['both','a'],['both','b'],['outside','c']] as $binding)$this->pdo->prepare('INSERT INTO qa_calendar_links VALUES(?,?)')->execute($binding);
        self::assertSame(['both','one','two'],array_column($this->read(['a','b']),'public_id'));self::assertSame(['both','two'],array_column($this->read(['b']),'public_id'));
    }
    public function testFallbackCandidatesRemainUniqueAndExcludeEveryNonPublicStatus():void
    {
        foreach(['both','es-only','draft','archived','eu-only'] as $id)$this->row($id,'2026-11-11T10:00:00Z','2026-11-11T11:00:00Z','2026-11-11T11:00:00Z');
        foreach(['both','eu-only'] as $id)$this->pdo->prepare('INSERT INTO qa_calendar_locales VALUES(?,?)')->execute([$id,'eu']);
        $this->pdo->exec("DELETE FROM qa_calendar_locales WHERE event_public_id='eu-only' AND locale='es'");$this->pdo->exec("UPDATE qa_calendar_events SET status=public_id WHERE public_id IN ('draft','archived')");
        $read=new ReflectionMethod(PdoCalendarRepository::class,'publicRows');
        $args=['eu',null,new DateTimeImmutable('2026-11-11T00:00:00Z'),new DateTimeImmutable('2026-11-12T00:00:00Z'),null];
        self::assertSame(['both','eu-only'],array_column($read->invoke($this->repository,...$args),'public_id'));
        self::assertSame(['both','es-only','eu-only'],array_column($read->invoke($this->repository,...[...$args,'es']),'public_id'));
    }
}
