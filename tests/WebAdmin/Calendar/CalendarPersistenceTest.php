<?php
declare(strict_types=1);

use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\WebAdmin\WebAdminCalendarMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarDayMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarEndMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminMediaQuarantineMigrationPostconditionVerifier;
use App\Core\WebAdmin\Authorization\WebAdminMutationActorGate;
use App\Core\WebAdmin\Calendar\CalendarException;
use App\Core\WebAdmin\Calendar\CalendarDayPlan;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicCollectionRegistry;
use App\Core\WebAdmin\Calendar\PdoCalendarDayPlans;
use App\Core\WebAdmin\Calendar\CalendarEventInput;
use App\Core\WebAdmin\Calendar\CalendarMigrationVerifier;
use App\Core\WebAdmin\Calendar\CalendarService;
use App\Core\WebAdmin\Calendar\PdoCalendarRepository;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Security\PasswordHasher;
use App\Core\WebAdmin\Security\SecurityKey;
use App\Core\WebAdmin\Support\ClockInterface;
use PHPUnit\Framework\TestCase;

final class CalendarQueryCountingPdo extends PDO
{
    public int $queries=0;
    public function prepare(string $query,array $options=[]): PDOStatement|false {$this->queries++;return parent::prepare($query,$options);}
    public function query(string $query,?int $fetchMode=null,mixed ...$fetchModeArgs): PDOStatement|false {$this->queries++;return $fetchMode===null?parent::query($query):parent::query($query,$fetchMode,...$fetchModeArgs);}
}
final class CalendarPersistenceTest extends TestCase
{
    private PDO $pdo;
    private CalendarService $service;
    private PdoCalendarRepository $repository;
    private string $sid;
    private string $csrf;
    protected function setUp(): void
    {
        $this->pdo=new CalendarQueryCountingPdo('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);$this->pdo->exec('PRAGMA foreign_keys=ON');
        $scope=MigrationScope::forTablePrefix('webadmin','wa_');
        foreach(WebAdminMigrationProvider::migrations() as $migration)foreach($migration->statementsFor('sqlite',$scope)as$sql)$this->pdo->exec($sql);
        foreach(WebAdminCalendarMigrationProvider::migrations() as $migration)foreach($migration->statementsFor('sqlite',$scope)as$sql)$this->pdo->exec($sql);
        $this->sid=rtrim(strtr(base64_encode(str_repeat('A',32)),'+/','-_'),'=');
        $key=SecurityKey::fromRawBytes(str_repeat('K',32));$this->csrf=$key->deriveToken('csrf.session',$this->sid);
        $this->pdo->exec("INSERT INTO wa_users(public_id,email_canonical,status,auth_version,activated_at) VALUES('10000000-0000-4000-8000-000000000001','calendar@example.test','active',1,'2030-01-01 00:00:00.000000')");
        $this->pdo->prepare("INSERT INTO wa_credentials(user_id,password_hash,password_set_at) VALUES(1,?,'2030-01-01 00:00:00.000000')")->execute([PasswordHasher::productive()->verificationDummyHash()]);
        $this->pdo->exec("INSERT INTO wa_user_roles(user_id,role_id,source) SELECT 1,id,'manual' FROM wa_roles WHERE code='site_admin'");
        $this->pdo->prepare("INSERT INTO wa_sessions(public_id,user_id,session_type,token_hash,csrf_token_hash,auth_version,created_at,last_seen_at,idle_expires_at,absolute_expires_at) VALUES('20000000-0000-4000-8000-000000000002',1,'authenticated',?,?,1,'2030-01-01 00:00:00.000000','2030-01-01 00:05:00.000000','2030-01-01 00:20:00.000000','2030-01-01 01:00:00.000000')")->execute([hash('sha256',$this->sid),hash('sha256',$this->csrf)]);
        $clock=new class implements ClockInterface {public function now(): DateTimeImmutable{return new DateTimeImmutable('2030-01-01T00:10:00Z');}};
        $tables=WebAdminTableNames::fromPdo($this->pdo,'wa_');
        $this->repository=new PdoCalendarRepository($this->pdo,$tables);
        $gate=new WebAdminMutationActorGate($this->pdo,$tables,WebAdminConfig::defaults(),$key,$clock);
        $collections = new CalendarPublicCollectionRegistry(['sala-norte' => [
            'paths' => ['es' => '/sala-norte/'], 'content' => ['es' => 'norte'],
            'category_slugs' => ['primera'],
            'copy_keys' => ['heading' => 'title', 'intro' => 'intro', 'upcoming' => 'next', 'empty' => 'empty'],
        ]]);
        $this->service=new CalendarService($this->repository,$gate,$clock,collections:$collections,dayLocales:['es','eu']);
    }
    private function installDays(): void
    {
        $scope = MigrationScope::forTablePrefix('webadmin', 'wa_');
        foreach (WebAdminCalendarDayMigrationProvider::migrations() as $migration) {
            foreach ($migration->statementsFor('sqlite', $scope) as $sql) $this->pdo->exec($sql);
        }
    }

    public function testDayPlansAreIndependentOfEventsAndOtherCalendarsAndAuditOnlyCommittedWrites(): void
    {
        $plans = $this->repository->dayPlans();
        self::assertNull($plans->find(''), 'Pending day migration does not block the ordinary calendar.');
        $this->installDays();
        $save = fn (array $plan): array => $this->service->saveDayPlan($plan, $this->sid, $this->csrf);
        $plan = [
            'scope' => '', 'lock_version' => 0,
            'types' => [[
                'id' => 'morning', 'symbol' => 'star', 'color' => '#f3aabb',
                'labels' => ['es' => 'Solo mañana', 'eu' => 'Goizez'],
                'notes' => ['es' => 'Horario de verano'], 'hours' => [['09:30', '13:00']],
            ]],
            'ranges' => [[
                'start' => '2030-06-01', 'end' => '2030-06-30', 'weekdays' => [1,2,3,4,5], 'type' => 'morning',
            ]],
        ];
        $created = $save($plan);
        self::assertSame(1, $created['lock_version']);
        self::assertSame($created, $save($plan));
        self::assertSame($created, (new PdoCalendarDayPlans($this->pdo, 'wa_'))->find(''));
        self::assertNull($plans->find('sala-norte'));
        $section = $save(CalendarDayPlan::blank('sala-norte'));
        self::assertSame($section, $plans->find('sala-norte'));
        $change = $created;
        $change['ranges'] = [];
        $updated = $save($change);
        self::assertSame(2, $updated['lock_version']);
        foreach ([$created, $plan] as $stale) {
            try {
                $save($stale);
                self::fail('A stale request must not overwrite the latest ranges.');
            } catch (CalendarException $error) {
                self::assertSame('calendar.conflict', $error->errorCode());
            }
        }
        self::assertSame($updated, $plans->find(''));
        self::assertSame($section, $plans->find('sala-norte'));
        self::assertSame([], $this->repository->listEvents());
        $log = $this->pdo->query("SELECT * FROM wa_audit_log WHERE event_code='webadmin.calendar.day_plan.saved' ORDER BY id")->fetchAll();
        self::assertCount(3, $log);
        self::assertSame($log[0]['target_public_id'], $log[2]['target_public_id']);
        self::assertNotSame($log[0]['target_public_id'], $log[1]['target_public_id']);
        self::assertSame('calendar_day_plan', $log[0]['target_type']);
        self::assertSame('20000000-0000-4000-8000-000000000002', $log[0]['actor_session_public_id']);
        self::assertSame(1, (int) $log[0]['actor_user_id']);
        self::assertNull($log[0]['metadata_json']);
        self::assertSame('2030-01-01 00:10:00.000000', $log[0]['occurred_at']);
    }

    public function testDayWritesRollBackOnMissingPermissionUnknownScopeOrFailedAudit(): void
    {
        $this->installDays();
        $reject = function (string $scope, string $csrf, string $code): void {
            try {
                $this->service->saveDayPlan(CalendarDayPlan::blank($scope), $this->sid, $csrf);
                self::fail('Rejected write expected.');
            } catch (CalendarException $error) {
                self::assertSame($code, $error->errorCode());
            }
            self::assertNull($this->repository->dayPlans()->find($scope));
            self::assertFalse($this->pdo->inTransaction());
        };
        $reject('unknown', $this->csrf, 'calendar.not_found');
        $reject('', 'invalid', 'calendar.unauthorized');
        $this->pdo->exec("CREATE TRIGGER reject_audit BEFORE INSERT ON wa_audit_log BEGIN SELECT RAISE(ABORT,'test'); END");
        $reject('', $this->csrf, 'calendar.conflict');
        $this->pdo->exec('DROP TRIGGER reject_audit');
        $this->pdo->exec("DELETE FROM wa_role_capabilities WHERE capability_id=(SELECT id FROM wa_capabilities WHERE code='webadmin.calendar.publish')");
        $reject('sala-norte', $this->csrf, 'calendar.unauthorized');
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM wa_audit_log')->fetchColumn());
    }

    public function testInvalidStoredDayPlanDoesNotBecomeAnEmptyEditablePlan(): void
    {
        $this->installDays();
        $this->service->saveDayPlan(CalendarDayPlan::blank(''), $this->sid, $this->csrf);
        $this->pdo->exec("UPDATE wa_calendar_days SET payload_json='{}'");
        $this->expectExceptionMessage('calendar.storage');
        $this->repository->dayPlans()->find('');
    }

    private function input(array $replace=[]): array
    {
        return array_replace(['public_id'=>'30000000-0000-4000-8000-000000000003','lock_version'=>0,'status'=>'published','timezone'=>'Europe/Madrid',
            'starts_local'=>'2026-11-10T17:00','ends_local'=>'2026-11-10T18:00','all_day'=>false,
            'localizations'=>['es'=>['title'=>'Evento','slug'=>'evento','description'=>'<p>Información segura.</p>']],
            'recurrence'=>['frequency'=>'weekly','count'=>3]],$replace);
    }
    private function save(array $input): array{return $this->service->saveEvent($input,$this->sid,$this->csrf);}
    private function endSchema():void
    {
        $scope=MigrationScope::forTablePrefix('webadmin','wa_');$this->pdo->beginTransaction();
        try{foreach(WebAdminCalendarEndMigrationProvider::migrations() as $migration)foreach($migration->statementsFor('sqlite',$scope) as $sql)$this->pdo->exec($sql);$this->pdo->commit();}
        catch(Throwable $error){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $error;}
    }
    public function testUnknownAndInstantEndsPersistWithoutInventedDatesAndReplayIdempotently():void
    {
        $this->endSchema();
        $input=$this->input(['starts_local'=>'2026-11-10T00:00','ends_local'=>null,'recurrence'=>['frequency'=>'none']]);
        $event=$this->save($input);self::assertNull($event['ends_local']);self::assertNull($event['ends_at']);
        $raw=$this->pdo->query('SELECT starts_at,ends_at,ends_local,series_ends_at,payload_json FROM wa_calendar_events')->fetch();
        self::assertNull($raw['ends_at']);self::assertNull($raw['ends_local']);self::assertSame($raw['starts_at'],$raw['series_ends_at']);self::assertNull(json_decode($raw['payload_json'],true)['ends_at']);
        self::assertSame(1,$this->save($input)['lock_version']);
        $input['lock_version']=1;$input['ends_local']=$input['starts_local'];$instant=$this->save($input);
        self::assertSame($instant['starts_local'],$instant['ends_local']);self::assertSame($instant['starts_at'],$instant['ends_at']);
        $input['lock_version']=2;$input['ends_local']=null;self::assertNull($this->save($input)['ends_at']);
        self::assertSame(3,$this->repository->event($event['public_id'])['lock_version']);
    }
    public function testMovedOccurrencesCanDeclareUnknownOrInstantEndsWithoutWeakeningAllDay():void
    {
        $this->endSchema();$event=$this->save($this->input(['starts_local'=>'2026-11-10T00:00','ends_local'=>null]));
        $move=['event_public_id'=>$event['public_id'],'lock_version'=>0,'occurrence_key'=>'2026-11-10T00:00','action'=>'move','starts_local'=>'2026-11-11T00:00','ends_local'=>null];
        $this->service->saveException($move,$this->sid,$this->csrf);$stored=$this->repository->event($event['public_id']);
        self::assertNull($stored['exceptions'][0]['ends_local']);self::assertNull($stored['exceptions'][0]['ends_at']);
        try{$this->save($this->input(['lock_version'=>1,'starts_local'=>'2026-11-10T00:00','ends_local'=>'2026-11-11T00:00','all_day'=>true]));self::fail('Unknown moved end cannot become all-day');}
        catch(CalendarException $error){self::assertSame(['all_day'=>'incompatible_exception'],$error->fieldErrors());}
        self::assertSame(1,$this->repository->event($event['public_id'])['lock_version']);
        $move['lock_version']=1;$move['ends_local']=$move['starts_local'];$this->service->saveException($move,$this->sid,$this->csrf);
        $exception=$this->repository->event($event['public_id'])['exceptions'][0];self::assertSame($exception['starts_at'],$exception['ends_at']);
    }
    public function testAllDayMoveRejectsUnknownAndZeroEndWithNoPartialExceptionWrite():void
    {
        $this->endSchema();$event=$this->save($this->input(['starts_local'=>'2026-11-10T00:00','ends_local'=>'2026-11-11T00:00','all_day'=>true]));
        foreach([[null,'required_end'],['2026-11-12T00:00','all_day_zero_interval']] as [$ending,$reason]){
            try{$this->service->saveException(['event_public_id'=>$event['public_id'],'lock_version'=>0,'occurrence_key'=>'2026-11-10T00:00','action'=>'move','starts_local'=>'2026-11-12T00:00','ends_local'=>$ending],$this->sid,$this->csrf);self::fail('Invalid all-day move');}
            catch(CalendarException $error){self::assertSame(['ends_local'=>$reason],$error->fieldErrors());}
        }
        self::assertSame([],$this->repository->event($event['public_id'])['exceptions']);
    }
    public function testCreateReplayUpdateAndStaleVersionAreAtomic(): void
    {
        $event=$this->save($this->input());self::assertSame(1,$event['lock_version']);self::assertSame('2026-11-10T16:00:00Z',$event['starts_at']);
        self::assertSame(1,$this->save($this->input())['lock_version']);self::assertSame(1,(int)$this->pdo->query('SELECT COUNT(*) FROM wa_calendar_events')->fetchColumn());
        self::assertSame(1,(int)$this->pdo->query("SELECT COUNT(*) FROM wa_audit_log WHERE event_code='webadmin.calendar.event.saved'")->fetchColumn());
        self::assertArrayNotHasKey('_fingerprint',$event);
        $changed=$this->save($this->input(['lock_version'=>1,'phone'=>'+34 000 000 000']));self::assertSame(2,$changed['lock_version']);
        try{$this->save($this->input(['lock_version'=>1]));self::fail('Stale update');}catch(CalendarException $error){self::assertSame('calendar.conflict',$error->errorCode());}
        self::assertSame('+34 000 000 000',$this->repository->event($event['public_id'])['phone']);
        self::assertSame(2,(int)$this->pdo->query("SELECT COUNT(*) FROM wa_audit_log WHERE event_code='webadmin.calendar.event.saved'")->fetchColumn());
        $audit=$this->pdo->query('SELECT metadata_json,ip_hash,user_agent_hash FROM wa_audit_log')->fetchAll();foreach($audit as $row)self::assertSame(['metadata_json'=>null,'ip_hash'=>null,'user_agent_hash'=>null],$row);
    }
    public function testDirectoriesReferencesAndBilingualSlugUniqueness(): void
    {
        $category=$this->service->saveDirectory('categories',['name'=>'Natación','slug'=>'natacion','color'=>'#1266AA'],$this->sid,$this->csrf);
        $organizer=$this->service->saveDirectory('organizers',['name'=>'Organización','phone'=>'123456789','email'=>'event@example.test'],$this->sid,$this->csrf);
        $venue=$this->service->saveDirectory('venues',['name'=>'Sede','address'=>'Dirección pública','latitude'=>43.3,'longitude'=>-1.9],$this->sid,$this->csrf);
        $event=$this->save($this->input(['category_ids'=>[$category['public_id']],'organizer_id'=>$organizer['public_id'],'venue_id'=>$venue['public_id'],'localizations'=>[
            'es'=>['title'=>'Prueba ES','slug'=>'mismo-slug','description'=>'<p>Descripción.</p>'],
            'eu'=>['title'=>'EU titulua','slug'=>'mismo-slug','description'=>'<p>Azalpena.</p>'],
        ]]));
        self::assertSame('#1266aa',$event['categories'][0]['color']);self::assertSame('123456789',$event['organizer']['phone']);self::assertSame(43.3,$event['venue']['latitude']);
        self::assertCount(1,$this->repository->publishedEvents('eu',$category['slug']));self::assertSame('EU titulua',$this->repository->findPublished('eu','mismo-slug')['title']);
        try{$this->save($this->input(['public_id'=>'40000000-0000-4000-8000-000000000004','localizations'=>['es'=>['title'=>'Duplicado','slug'=>'mismo-slug','description'=>'']]]));self::fail('Duplicate slug');}catch(CalendarException $error){self::assertSame('calendar.conflict',$error->errorCode());}
        self::assertSame(1,(int)$this->pdo->query('SELECT COUNT(*) FROM wa_calendar_events')->fetchColumn());
        self::assertSame($event['public_id'],$this->repository->listEvents('Prueba')[0]['public_id']);
    }
    public function testUnauthorizedCsrfRevocationAndPublishCapabilityRollback(): void
    {
        $before=$this->pdo->query('SELECT last_seen_at FROM wa_sessions')->fetchColumn();
        try{$this->service->saveEvent($this->input(),$this->sid,'invalid');self::fail('Invalid CSRF');}catch(CalendarException $error){self::assertSame('calendar.unauthorized',$error->errorCode());}
        self::assertSame($before,$this->pdo->query('SELECT last_seen_at FROM wa_sessions')->fetchColumn());
        $this->pdo->exec("DELETE FROM wa_role_capabilities WHERE capability_id=(SELECT id FROM wa_capabilities WHERE code='webadmin.calendar.publish')");
        try{$this->save($this->input());self::fail('Missing publish');}catch(CalendarException $error){self::assertSame('calendar.unauthorized',$error->errorCode());}
        self::assertSame($before,$this->pdo->query('SELECT last_seen_at FROM wa_sessions')->fetchColumn());
        self::assertSame(0,(int)$this->pdo->query('SELECT COUNT(*) FROM wa_calendar_events')->fetchColumn());
        self::assertSame('draft',$this->save($this->input(['status'=>'draft']))['status']);
        $this->pdo->exec("UPDATE wa_sessions SET revoked_at='2030-01-01 00:09:00.000000'");
        try{$this->service->saveDirectory('venues',['name'=>'Invisible'],$this->sid,$this->csrf);self::fail('Revoked session');}catch(CalendarException $error){self::assertSame('calendar.unauthorized',$error->errorCode());}
        self::assertSame([],$this->repository->directories('venues'));
    }
    public function testSingleExceptionMoveCancelAndStaleVersion(): void
    {
        $event=$this->save($this->input());
        $exception=['event_public_id'=>$event['public_id'],'lock_version'=>0,'occurrence_key'=>'2026-11-10T17:00','action'=>'move','starts_local'=>'2027-05-01T09:00','ends_local'=>'2027-05-01T10:00'];
        $saved=$this->service->saveException($exception,$this->sid,$this->csrf);self::assertSame(1,$saved['lock_version']);
        self::assertSame(1,$this->service->saveException($exception,$this->sid,$this->csrf)['lock_version']);
        self::assertCount(1,$this->repository->occurrences(new DateTimeImmutable('2027-05-01 UTC'),new DateTimeImmutable('2027-05-02 UTC'),'es'));
        $exception=['event_public_id'=>$event['public_id'],'lock_version'=>1,'occurrence_key'=>'2026-11-10T17:00','action'=>'cancel'];
        self::assertSame(2,$this->service->saveException($exception,$this->sid,$this->csrf)['lock_version']);
        self::assertSame('cancelled',$this->repository->occurrences(new DateTimeImmutable('2026-11-10 UTC'),new DateTimeImmutable('2026-11-11 UTC'),'es')[0]['status']);
        try{$this->service->saveException($exception,$this->sid,$this->csrf);self::fail('Stale exception');}catch(CalendarException $error){self::assertSame('calendar.conflict',$error->errorCode());}
        $exception['lock_version']=2;$exception['action']='restore';
        self::assertSame(3,$this->service->saveException($exception,$this->sid,$this->csrf)['lock_version']);
        $row=$this->repository->occurrences(new DateTimeImmutable('2026-11-10 UTC'),new DateTimeImmutable('2026-11-11 UTC'),'es')[0];
        self::assertSame('published',$row['status']);self::assertSame('2026-11-10T17:00',$row['starts_local']);
        $replay=$exception;$replay['lock_version']=0;self::assertSame(3,$this->service->saveException($replay,$this->sid,$this->csrf)['lock_version']);
        try{$this->service->saveException($exception,$this->sid,$this->csrf);self::fail('Stale restore');}catch(CalendarException $error){self::assertSame('calendar.conflict',$error->errorCode());}
    }
    public function testDraftArchivedArePrivateButCancelledKeepsPublicUrl(): void
    {
        $this->save($this->input(['status'=>'draft']));self::assertNull($this->repository->findPublished('es','evento'));self::assertSame([],$this->repository->publishedEvents('es'));
        $this->save($this->input(['status'=>'cancelled','lock_version'=>1]));self::assertSame('cancelled',$this->repository->findPublished('es','evento')['status']);
        $this->save($this->input(['status'=>'archived','lock_version'=>2]));self::assertNull($this->repository->findPublished('es','evento'));
    }
    public function testMissingMediaAndUnsafeHtmlNeverMutate(): void
    {
        try{$this->save($this->input(['featured_media_id'=>'40000000-0000-4000-8000-000000000004']));self::fail('Missing media');}catch(CalendarException $error){self::assertSame(['featured_media_id'=>'not_ready'],$error->fieldErrors());}
        try{$this->save($this->input(['localizations'=>['es'=>['title'=>'Unsafe','slug'=>'unsafe','description'=>'<script>alert(1)</script>']]]));self::fail('Unsafe');}catch(CalendarException $error){self::assertSame('calendar.validation',$error->errorCode());}
        self::assertSame(0,(int)$this->pdo->query('SELECT COUNT(*) FROM wa_calendar_events')->fetchColumn());self::assertSame(0,(int)$this->pdo->query('SELECT COUNT(*) FROM wa_audit_log')->fetchColumn());
    }
    public function testUpgradePreservesAuthMediaAndCanonicalSeeds(): void
    {
        $scope=MigrationScope::forTablePrefix('webadmin','wa_');
        self::assertTrue((new WebAdminMediaQuarantineMigrationPostconditionVerifier())->verify($this->pdo,$scope));
        self::assertSame([],(new CalendarMigrationVerifier())->issueCodes($this->pdo,$scope));
        $before=$this->pdo->query('SELECT COUNT(*) FROM wa_capabilities')->fetchColumn();
        foreach(WebAdminCalendarMigrationProvider::migrations() as $migration){self::assertFalse($migration->isDestructive());foreach($migration->statementsFor('sqlite',$scope)as$sql)$this->pdo->exec($sql);}
        self::assertSame($before,$this->pdo->query('SELECT COUNT(*) FROM wa_capabilities')->fetchColumn());
        $this->pdo->exec("UPDATE wa_capabilities SET is_delegable=0 WHERE code='webadmin.calendar.view'");self::assertFalse((new CalendarMigrationVerifier())->verify($this->pdo,$scope));
    }
    /** Static tokens only. Generated FK/CHECK names need a separate engine matrix. */
    public function testExplicitCalendarMySqlTokensFitPrefix47WithoutProvingGeneratedNames(): void
    {
        $prefix=str_repeat('a',46).'_';$scope=MigrationScope::forTablePrefix('webadmin',$prefix);
        foreach(WebAdminCalendarMigrationProvider::migrations() as $migration)foreach($migration->statementsFor('mysql',$scope) as $sql){preg_match_all('/`([a-z_]+)`/',$sql,$matches);foreach($matches[1] as $name)self::assertLessThanOrEqual(64,strlen($name));}
    }
    public function testPublishedSlugsStayImmutableAfterArchiveAndCannotLoseLocale(): void
    {
        $this->save($this->input());
        $this->save($this->input(['lock_version'=>1,'status'=>'archived']));
        try{$this->save($this->input(['lock_version'=>2,'localizations'=>['es'=>['title'=>'Renamed','slug'=>'different','description'=>'']]]));self::fail('Published URL changed');}
        catch(CalendarException $error){self::assertSame(['localizations.es.slug'=>'published_slug_immutable'],$error->fieldErrors());}
        self::assertSame('evento',$this->repository->event('30000000-0000-4000-8000-000000000003')['localizations']['es']['slug']);
    }
    public function testMissingForeignKeyUniqueOrCheckIsRejectedEvenWithEmptyTables(): void
    {
        $scope=MigrationScope::forTablePrefix('webadmin','wa_');
        foreach(['foreign','unique','check','type','nullable'] as $mutation) {
            $table=$mutation==='unique'?'wa_calendar_locales':'wa_calendar_events';
            $original=$this->pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='$table'")->fetchColumn();
            $changed=match($mutation) {
                'foreign'=>preg_replace('/, FOREIGN KEY\(featured_media_id\) REFERENCES [^ ]+\(public_id\) ON DELETE RESTRICT/','',$original),
                'unique'=>str_replace('UNIQUE(locale,slug), ','',$original),
                'check'=>str_replace('CHECK(ends_at > starts_at), ','',$original),
                'type'=>str_replace('timezone VARCHAR(64)','timezone TEXT',$original),
                'nullable'=>str_replace('timezone VARCHAR(64) NOT NULL','timezone VARCHAR(64) NULL',$original),
            };
            self::assertNotSame($original,$changed);
            $this->pdo->exec('PRAGMA foreign_keys=OFF');$this->pdo->exec('DROP TABLE '.$table);$this->pdo->exec($changed);$this->pdo->exec('PRAGMA foreign_keys=ON');
            if($table==='wa_calendar_events')$this->pdo->exec('CREATE INDEX IF NOT EXISTS wa_ix_cal_window ON wa_calendar_events(status,series_ends_at,starts_at)');
            self::assertContains('webadmin.calendar.schema_contract_invalid',(new CalendarMigrationVerifier())->issueCodes($this->pdo,$scope),$mutation);
            $this->pdo->exec('PRAGMA foreign_keys=OFF');$this->pdo->exec('DROP TABLE '.$table);$this->pdo->exec($original);$this->pdo->exec('PRAGMA foreign_keys=ON');
            if($table==='wa_calendar_events')$this->pdo->exec('CREATE INDEX IF NOT EXISTS wa_ix_cal_window ON wa_calendar_events(status,series_ends_at,starts_at)');
            self::assertTrue((new CalendarMigrationVerifier())->verify($this->pdo,$scope));
        }
        $this->pdo->exec('DROP INDEX wa_ix_cal_window');self::assertFalse((new CalendarMigrationVerifier())->verify($this->pdo,$scope));
    }
    public function testMediaReadinessUsageAndForeignKeyProtectEveryStatus(): void
    {
        $id='40000000-0000-4000-8000-000000000004';$hash=str_repeat('a',64);
        $this->pdo->prepare('INSERT INTO wa_media_assets(public_id,label,source_mime,source_width,source_height,source_bytes,source_sha256,created_by_user_id) VALUES (?,\'Fixture\',\'image/avif\',100,100,100,?,1)')->execute([$id,$hash]);
        try{$this->save($this->input(['featured_media_id'=>$id]));self::fail('No ready variant');}catch(CalendarException $error){self::assertSame(['featured_media_id'=>'not_ready'],$error->fieldErrors());}
        $asset=(int)$this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO wa_media_variants(asset_id,width,height,bytes,sha256,storage_key,mime) VALUES(?,100,100,100,?,\'fixture/100.avif\',\'image/avif\')')->execute([$asset,$hash]);
        $this->save($this->input(['featured_media_id'=>$id,'status'=>'archived']));
        self::assertSame([$id],$this->repository->usedPublicIds([$id]));
        try{$this->pdo->prepare('DELETE FROM wa_media_assets WHERE public_id=?')->execute([$id]);self::fail('Referenced asset deleted');}catch(PDOException $error){self::assertSame('23000',$error->getCode());}
        $this->pdo->prepare('INSERT INTO wa_media_quarantines(asset_id,public_id,state,asset_version,original_storage_prefix,quarantine_storage_prefix,manifest_storage_key,manifest_json,manifest_sha256,request_id,quarantined_by_user_id) VALUES(?,\'50000000-0000-4000-8000-000000000005\',\'quarantined\',?,\'assets/40000000-0000-4000-8000-000000000004\',\'quarantine/fixture\',\'quarantine/fixture/manifest.json\',\'{}\',?,\'60000000-0000-4000-8000-000000000006\',1)')->execute([$asset,$hash,$hash]);
        try{$this->save($this->input(['public_id'=>'70000000-0000-4000-8000-000000000007','featured_media_id'=>$id]));self::fail('Quarantined media');}catch(CalendarException $error){self::assertSame(['featured_media_id'=>'not_ready'],$error->fieldErrors());}
    }
    public function testWindowSkipsThousandsOfHistoricalRowsAndHydratesFiftyOneInSixQueries(): void
    {
        $category=$this->service->saveDirectory('categories',['name'=>'Deporte','color'=>'#123456'],$this->sid,$this->csrf);
        $organizer=$this->service->saveDirectory('organizers',['name'=>'Organizador'],$this->sid,$this->csrf);
        $venue=$this->service->saveDirectory('venues',['name'=>'Lugar'],$this->sid,$this->csrf);
        $event=$this->save($this->input(['category_ids'=>[$category['public_id']],'organizer_id'=>$organizer['public_id'],'venue_id'=>$venue['public_id']]));
        $original=$this->pdo->query('SELECT * FROM wa_calendar_events')->fetch(PDO::FETCH_ASSOC);unset($original['id']);
        $fields=array_keys($original);$insert=$this->pdo->prepare('INSERT INTO wa_calendar_events('.implode(',',$fields).') VALUES(:'.implode(',:',$fields).')');
        $copy=$this->pdo->prepare('INSERT INTO wa_calendar_locales(event_public_id,locale,slug,title,description) VALUES(?,\'es\',?,\'Evento\',\'\')');
        $link=$this->pdo->prepare('INSERT INTO wa_calendar_links(event_public_id,category_public_id) VALUES(?,?)');
        $this->pdo->beginTransaction();
        for($i=1;$i<=2051;$i++){
            $id=sprintf('8%07d-0000-4000-8000-000000000008',$i);$row=$original;$row['public_id']=$id;
            $input=$this->input(['public_id'=>$id]);
            if($i<=2001){$input['starts_local']='2010-01-01T17:00';$input['ends_local']='2010-01-01T18:00';$input['recurrence']=$i%2===0?['frequency'=>'weekly','count'=>3]:['frequency'=>'none'];}
            $validated=CalendarEventInput::event($input);$row['payload_json']=json_encode($validated,JSON_THROW_ON_ERROR);
            foreach(['starts_local','ends_local','starts_at','ends_at'] as $key)$row[$key]=$validated[$key];
            $row['series_ends_at']=$i<=2001?(new App\Core\WebAdmin\Calendar\CalendarRecurrenceExpander())->seriesEndsAt($validated):$original['series_ends_at'];
            $insert->execute($row);$copy->execute([$id,'fixture-'.$i]);$link->execute([$id,$category['public_id']]);
        }
        $this->pdo->commit();$this->pdo->queries=0;
        $rows=$this->repository->occurrences(new DateTimeImmutable('2026-11-10 UTC'),new DateTimeImmutable('2026-11-11 UTC'),'es');
        self::assertCount(51,$rows);self::assertSame(6,$this->pdo->queries);
        foreach($rows as $row){self::assertSame($organizer['name'],$row['organizer']['name']);self::assertSame($venue['name'],$row['venue']['name']);self::assertCount(1,$row['categories']);}
        $this->pdo->queries=0;
        self::assertSame([],$this->repository->occurrences(new DateTimeImmutable('2027-06-01 UTC'),new DateTimeImmutable('2027-07-01 UTC'),'es'));
        self::assertSame(1,$this->pdo->queries);
    }
    public function testLongestNativeLowercaseLocalePersistsAndCanQueryOccurrences(): void
    {
        $this->save($this->input(['localizations'=>['en-abcdefgh'=>['title'=>'Native locale','slug'=>'native-locale','description'=>'']]]));
        self::assertSame('Native locale',$this->repository->publishedEvents('en-abcdefgh')[0]['title']);
        self::assertSame('Native locale',$this->repository->findPublished('en-abcdefgh','native-locale')['title']);
        self::assertCount(1,$this->repository->occurrences(new DateTimeImmutable('2026-11-10 UTC'),new DateTimeImmutable('2026-11-11 UTC'),'en-abcdefgh'));
    }
}
