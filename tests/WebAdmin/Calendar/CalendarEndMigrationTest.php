<?php
declare(strict_types=1);

use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\WebAdmin\WebAdminCalendarEndMigrationProvider as EndProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminFormsMigrationProvider;
use App\Core\WebAdmin\Calendar\CalendarEndMigrationVerifier;
use App\Core\WebAdmin\Calendar\CalendarMigrationVerifier;
use PHPUnit\Framework\TestCase;

final class CalendarEndMigrationTest extends TestCase
{
    private PDO $pdo; private MigrationScope $scope;
    protected function setUp(): void
    {
        $this->pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $this->pdo->exec('PRAGMA foreign_keys=ON');$this->scope=MigrationScope::forTablePrefix('webadmin','wa_');
        foreach([WebAdminMigrationProvider::class,WebAdminCalendarMigrationProvider::class,WebAdminFormsMigrationProvider::class] as $provider)
            foreach($provider::migrations() as $migration)foreach($migration->statementsFor('sqlite',$this->scope) as $sql)$this->pdo->exec($sql);
    }
    private function upgrade():void
    {
        $this->pdo->beginTransaction();
        try { foreach(EndProvider::migrations() as $migration)foreach($migration->statementsFor('sqlite',$this->scope) as $sql)$this->pdo->exec($sql);$this->pdo->commit(); }
        catch(Throwable $error){$this->pdo->rollBack();throw $error;}
    }
    private function event(int $id=31,?string $end='2026-11-10T18:00:00Z',?string $local='2026-11-10T19:00',int $allDay=0): void
    {
        $this->pdo->prepare('INSERT INTO wa_calendar_events (id,public_id,status,timezone,starts_at,ends_at,starts_local,ends_local,all_day,first_published_at,series_ends_at,organizer_id,venue_id,featured_media_id,payload_json,fingerprint,lock_version,created_at,updated_at) VALUES (?,?,\'published\',\'Europe/Madrid\',\'2026-11-10T17:00:00Z\',?, ?, ?, ?,\'2026-11-01T00:00:00Z\',?,NULL,NULL,NULL,\'{"original":"á literal"}\',?,3,\'original-created\',\'original-updated\')')
            ->execute([$id,sprintf('10000000-0000-4000-8000-%012d',$id),$end,'2026-11-10T18:00',$local,$allDay,$end,str_repeat('a',64)]);
    }
    public function testPreservesEveryRowAndIdentityIncludingDeletedHighSequences():void
    {
        $this->event();$this->event(700);$this->pdo->exec('DELETE FROM wa_calendar_events WHERE id=700');
        $this->pdo->exec("INSERT INTO wa_calendar_cats(id,public_id,name,slug,color,payload_json,fingerprint,lock_version,created_at,updated_at) VALUES(12,'20000000-0000-4000-8000-000000000012','Natación','natacion','#246a93','{}','".str_repeat('b',64)."',1,'created','updated')");
        $this->pdo->exec("INSERT INTO wa_calendar_locales VALUES('10000000-0000-4000-8000-000000000031','es','evento-original','Título á original','<table><tr><td>Texto intacto</td></tr></table>')");
        $this->pdo->exec("INSERT INTO wa_calendar_links VALUES('10000000-0000-4000-8000-000000000031','20000000-0000-4000-8000-000000000012')");
        $this->pdo->exec("INSERT INTO wa_calendar_except (id,public_id,event_public_id,occurrence_key,action,starts_local,ends_local,starts_at,ends_at,fingerprint,lock_version,created_at,updated_at) VALUES(99,'30000000-0000-4000-8000-000000000099','10000000-0000-4000-8000-000000000031','2026-11-10T18:00','move','2026-11-11T18:00','2026-11-11T19:00','2026-11-11T17:00:00Z','2026-11-11T18:00:00Z','".str_repeat('c',64)."',2,'exception-created','exception-updated')");
        $before=[];foreach(CalendarMigrationVerifier::TABLES as $table=>$columns)$before[$table]=$this->pdo->query('SELECT * FROM wa_'.$table)->fetchAll();
        $this->upgrade();
        foreach($before as $table=>$rows)self::assertSame($rows,$this->pdo->query('SELECT * FROM wa_'.$table)->fetchAll(),$table);
        self::assertSame('700',(string)$this->pdo->query("SELECT seq FROM sqlite_sequence WHERE name='wa_calendar_events'")->fetchColumn());
        self::assertSame('99',(string)$this->pdo->query("SELECT seq FROM sqlite_sequence WHERE name='wa_calendar_except'")->fetchColumn());
        self::assertSame([], (new CalendarEndMigrationVerifier())->issueCodes($this->pdo,$this->scope));
        self::assertFalse((new CalendarMigrationVerifier())->verify($this->pdo,$this->scope),'Old strict schema is retired, not rewritten.');
        self::assertSame(false,$this->pdo->query('PRAGMA foreign_key_check')->fetch());
        self::assertSame([], $this->pdo->query("SELECT name FROM sqlite_master WHERE name GLOB 'wa_cal_*'")->fetchAll());
    }
    public function testNewChecksAllowUnknownAndInstantButRejectBrokenPairsAndNegativeIntervals():void
    {
        $this->upgrade();$this->event(1,null,null);$this->event(2,'2026-11-10T17:00:00Z','2026-11-10T18:00');
        self::assertSame(2,(int)$this->pdo->query('SELECT COUNT(*) FROM wa_calendar_events')->fetchColumn());
        foreach([[null,'2026-11-10T18:00',0],['2026-11-10T17:00:00Z',null,0],['2026-11-10T16:59:00Z','2026-11-10T17:59',0],[null,null,1],['2026-11-10T17:00:00Z','2026-11-10T18:00',1]] as $invalid) {
            try {$this->event(3,...$invalid);self::fail('Invalid interval accepted');}catch(PDOException){self::assertTrue(true);}
        }
        self::assertSame(2,(int)$this->pdo->query('SELECT COUNT(*) FROM wa_calendar_events')->fetchColumn());
    }
    public function testUnknownExternalForeignKeyFailsAndTransactionRestoresOriginalSchemaAndRows():void
    {
        $this->event();$this->pdo->exec('CREATE TABLE consumer_private_reference (event TEXT NOT NULL REFERENCES wa_calendar_events(public_id) ON DELETE CASCADE)');
        $this->pdo->exec("INSERT INTO consumer_private_reference VALUES('10000000-0000-4000-8000-000000000031')");
        $before=$this->pdo->query('SELECT * FROM wa_calendar_events')->fetchAll();
        try{$this->upgrade();self::fail('Unknown incoming FK must block rebuild');}catch(PDOException){self::assertTrue(true);}
        self::assertSame($before,$this->pdo->query('SELECT * FROM wa_calendar_events')->fetchAll());
        self::assertSame(1,(int)$this->pdo->query('SELECT COUNT(*) FROM consumer_private_reference')->fetchColumn());
        self::assertTrue((new CalendarMigrationVerifier())->verify($this->pdo,$this->scope));
        self::assertSame([], $this->pdo->query("SELECT name FROM sqlite_master WHERE name GLOB 'wa_cal_*'")->fetchAll());
    }
    public function testConsumerIndexIsRejectedAndSurvivesTheGuardedRebuild():void
    {
        $this->event();$this->pdo->exec('CREATE INDEX consumer_calendar_timezone ON wa_calendar_events(timezone)');
        self::assertSame(['migration.schema_consumer_index_present'],(new CalendarEndMigrationVerifier())->preflightIssueCodes($this->pdo,$this->scope));
        $before=$this->pdo->query('SELECT * FROM wa_calendar_events')->fetchAll();
        try{$this->upgrade();self::fail('Consumer index must not be silently dropped');}catch(PDOException){self::assertTrue(true);}
        self::assertSame($before,$this->pdo->query('SELECT * FROM wa_calendar_events')->fetchAll());
        self::assertSame('consumer_calendar_timezone',$this->pdo->query("SELECT name FROM sqlite_master WHERE name='consumer_calendar_timezone'")->fetchColumn());
        self::assertTrue((new CalendarMigrationVerifier())->verify($this->pdo,$this->scope));
    }
    public function testPlatformGuardRejectsOldSqliteBeforeInspectingOrWritingSchema():void
    {
        $pdo=new class extends PDO {
            public function __construct(){}
            public function getAttribute(int $attribute):mixed {return $attribute===PDO::ATTR_DRIVER_NAME?'sqlite':null;}
            public function query(string $query,?int $fetchMode=null,mixed ...$fetchModeArgs):PDOStatement|false {
                if($query!=='SELECT sqlite_version()')throw new LogicException('Unexpected preflight query');
                return new class extends PDOStatement {public function fetchColumn(int $column=0):mixed{return '3.36.0';}};
            }
        };
        self::assertSame(['migration.sqlite_version_unsupported'],(new CalendarEndMigrationVerifier())->preflightIssueCodes($pdo,$this->scope));
    }
}
