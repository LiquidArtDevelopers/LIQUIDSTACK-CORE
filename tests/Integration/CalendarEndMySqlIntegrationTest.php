<?php
declare(strict_types=1);

use App\Core\Modules\Migrations\MigrationApplyOptions;
use App\Core\Modules\Migrations\MigrationCatalog;
use App\Core\Modules\Migrations\MigrationDatabasePlanner;
use App\Core\Modules\Migrations\MigrationException;
use App\Core\Modules\Migrations\MigrationRegistry;
use App\Core\Modules\Migrations\MigrationRunner;
use App\Core\Modules\Migrations\MigrationScopeCollection;
use App\Core\Modules\ModuleCatalog;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleSelection;
use App\Core\Modules\WebAdmin\WebAdminCalendarEndMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarDayMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminDelegatedAdminMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarSchemaGate;
use App\Core\Modules\WebAdmin\WebAdminFormsSchemaGate;
use App\Core\Modules\WebAdmin\WebAdminHttpSchemaGate;
use App\Core\Modules\WebAdmin\WebAdminMediaHttpSchemaGate;
use App\Core\WebAdmin\Calendar\CalendarEndMigrationVerifier;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/MySqlTestDatabase.php';

/** No .env: explicitly enabled disposable DB, never a consumer connection. */
#[Group('mysql-integration')]
final class CalendarEndMySqlIntegrationTest extends TestCase
{
    use MySqlTestDatabaseGuard;

    public function testNativeUpgradeAndRetryAfterOneCommittedAlterKeepsRowsAndLedger():void
    {
        if (getenv('LIQUIDSTACK_TEST_MYSQL_INTEGRATION') !== '1') {
            self::markTestSkipped('Set LIQUIDSTACK_TEST_MYSQL_INTEGRATION=1 for a disposable, empty database.');
        }
        $configuration = MySqlTestDatabase::fromProcess();
        $database = $configuration->database();
        $guard = $this->connect($configuration);
        $this->assertSelectedDatabase($guard, $database);
        $lock = $this->acquireGuardLock($guard, $database);
        try {
            $this->assertDatabaseIsEmpty($guard, $database);
            try {
                $this->verifyRetry($configuration);
            } finally {
                $this->dropOnlyExpectedTables($guard, $database, MySqlTestDatabase::webAdminTables('wa_'));
            }
        } finally {
            $this->releaseGuardLock($guard, $lock);
        }
    }

    private function verifyRetry(#[\SensitiveParameter] MySqlTestDatabase $configuration): void
    {
        $database = $configuration->database();
        // Only the fault-injecting connection needs a PDO subclass.
        $pdo = new class(
            'mysql:host=' . $configuration->host() . ';port=' . $configuration->port() . ';dbname=' . $database . ';charset=utf8mb4',
            $configuration->username(),
            $configuration->password(),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
        ) extends PDO {
            public bool $failNextExceptionAlter=false;
            public function exec(string $statement):int|false {
                if($this->failNextExceptionAlter && str_starts_with($statement,'ALTER TABLE `wa_calendar_except`')){$this->failNextExceptionAlter=false;throw new PDOException('Injected isolated failure before second table ALTER.');}
                return parent::exec($statement);
            }
        };
        (new App\Core\Database\MySqlSessionContract())->enforce($pdo);
        self::assertSame($database,$pdo->query('SELECT DATABASE()')->fetchColumn());
        self::assertSame([], $pdo->query('SHOW TABLES')->fetchAll(),'The TEST database must start empty.');
        $temporary=sys_get_temp_dir().'/ls-calendar-end-mysql-'.bin2hex(random_bytes(8));
        mkdir($temporary.'/modules/webadmin',0700,true);
        $manifest=json_decode(file_get_contents(dirname(__DIR__,2).'/modules/webadmin/module.json'),true,32,JSON_THROW_ON_ERROR);
        $manifest['providers']['migrations'] = array_values(array_diff($manifest['providers']['migrations'], [
            WebAdminCalendarEndMigrationProvider::class,
            WebAdminCalendarDayMigrationProvider::class,
            WebAdminDelegatedAdminMigrationProvider::class,
        ]));
        file_put_contents($temporary.'/modules/webadmin/module.json',json_encode($manifest,JSON_THROW_ON_ERROR));
        $registry=static fn(string $root):ModuleRegistry=>ModuleRegistry::fromSelection(ModuleSelection::fromRequirementNames(ModuleCatalog::fromCoreRoot($root),['liquidstack/webadmin']));
        $scopes=MigrationScopeCollection::fromTablePrefixes(['webadmin'=>'wa_']);$scope=$scopes->get('webadmin');self::assertNotNull($scope);
        $runner=new MigrationRunner();$options=new MigrationApplyOptions(allowDestructive:true,backupConfirmed:true);
        try {
            $old=$registry($temporary);$result=$runner->apply($pdo,MigrationCatalog::fromRegistry($old),$scopes,$options);self::assertCount(7,$result->applied());
            $pdo->exec("INSERT INTO wa_calendar_events(id,public_id,status,timezone,starts_at,ends_at,starts_local,ends_local,all_day,first_published_at,series_ends_at,payload_json,fingerprint,lock_version,created_at,updated_at) VALUES(41,'10000000-0000-4000-8000-000000000041','published','Europe/Madrid','2026-11-12T17:00:00Z','2026-11-12T18:00:00Z','2026-11-12T18:00','2026-11-12T19:00',0,'2026-11-01T00:00:00Z','2026-11-12T18:00:00Z','{\"fixture\":\"original\"}','".str_repeat('a',64)."',3,'original-created','original-updated')");
            $pdo->exec("INSERT INTO wa_calendar_locales VALUES('10000000-0000-4000-8000-000000000041','es','original-url','Título original','<p>Datos originales.</p>')");
            $pdo->exec("INSERT INTO wa_calendar_except(id,public_id,event_public_id,occurrence_key,action,fingerprint,lock_version,created_at,updated_at) VALUES(91,'20000000-0000-4000-8000-000000000091','10000000-0000-4000-8000-000000000041','2026-11-12T18:00','cancel','".str_repeat('b',64)."',2,'original-created','original-updated')");
            $before=$pdo->query('SELECT * FROM wa_calendar_events')->fetchAll();$beforeLocale=$pdo->query('SELECT * FROM wa_calendar_locales')->fetchAll();$beforeException=$pdo->query('SELECT * FROM wa_calendar_except')->fetchAll();
            $ledger=$pdo->query('SELECT * FROM '.MigrationRegistry::TABLE.' ORDER BY migration_id')->fetchAll();
            $current=$registry(dirname(__DIR__,2));$catalog=MigrationCatalog::fromRegistry($current);
            $planned=(new MigrationDatabasePlanner())->plan($pdo,$catalog,$scopes);
            $upgrade = [WebAdminCalendarEndMigrationProvider::ID, WebAdminCalendarDayMigrationProvider::ID, WebAdminDelegatedAdminMigrationProvider::ID];
            self::assertSame([], $planned->blockers());self::assertSame($upgrade,array_column($planned->pendingEntries(),'id'));
            self::assertSame($ledger,$pdo->query('SELECT * FROM '.MigrationRegistry::TABLE.' ORDER BY migration_id')->fetchAll(),'Planning is read-only.');
            $pdo->failNextExceptionAlter=true;
            try{$runner->apply($pdo,$catalog,$scopes,$options);self::fail('Expected isolated interruption');}catch(MigrationException $error){self::assertSame('migration.execution_failed',$error->issueCode());self::assertSame(WebAdminCalendarEndMigrationProvider::ID,$error->migrationId());}
            self::assertSame($ledger,$pdo->query('SELECT * FROM '.MigrationRegistry::TABLE.' ORDER BY migration_id')->fetchAll(),'A partial DDL must not claim the new ledger entry.');
            self::assertTrue((new CalendarEndMigrationVerifier())->canResume($pdo,$scope),'Exact v2 events plus v1 exceptions is a verified resumable state.');
            self::assertFalse((new CalendarEndMigrationVerifier())->verify($pdo,$scope));
            $replanned=(new MigrationDatabasePlanner())->plan($pdo,$catalog,$scopes);self::assertSame([],$replanned->blockers());
            foreach(WebAdminCalendarEndMigrationProvider::migrations() as $definition) {
                $remaining=$definition->executionStatementsFor($pdo,'mysql',$scope);self::assertCount(1,$remaining);self::assertStringStartsWith('ALTER TABLE `wa_calendar_except`',$remaining[0]);
            }
            $finished=$runner->apply($pdo,$catalog,$scopes,$options);self::assertSame($upgrade,array_column($finished->applied(),'id'));
            self::assertSame($before,$pdo->query('SELECT * FROM wa_calendar_events')->fetchAll());self::assertSame($beforeLocale,$pdo->query('SELECT * FROM wa_calendar_locales')->fetchAll());self::assertSame($beforeException,$pdo->query('SELECT * FROM wa_calendar_except')->fetchAll());
            $after=$pdo->query('SELECT * FROM '.MigrationRegistry::TABLE.' ORDER BY migration_id')->fetchAll();self::assertSame($ledger,array_slice($after,0,7));self::assertCount(10,$after);
            self::assertTrue((new CalendarEndMigrationVerifier())->verify($pdo,$scope));self::assertFalse($runner->apply($pdo,$catalog,$scopes,$options)->changed());
            self::assertTrue((new WebAdminCalendarSchemaGate())->isReady($pdo,$current,$scopes));self::assertTrue((new WebAdminFormsSchemaGate())->isReady($pdo,$current,$scopes));self::assertTrue((new WebAdminHttpSchemaGate())->isReady($pdo,$current,$scope));self::assertTrue((new WebAdminMediaHttpSchemaGate())->isReady($pdo,$current,$scope));
            $pdo->exec("UPDATE wa_calendar_events SET ends_at=NULL,ends_local=NULL WHERE id=41");self::assertNull($pdo->query('SELECT ends_at FROM wa_calendar_events WHERE id=41')->fetchColumn());
            $pdo->exec('UPDATE wa_calendar_events SET ends_at=starts_at,ends_local=starts_local WHERE id=41');self::assertTrue((new CalendarEndMigrationVerifier())->verify($pdo,$scope));
            try{$pdo->exec('UPDATE wa_calendar_events SET ends_local=NULL WHERE id=41');self::fail('Unpaired end must fail');}catch(PDOException){self::assertTrue(true);}
            try{$pdo->exec('UPDATE wa_calendar_events SET all_day=1 WHERE id=41');self::fail('All-day instant must fail');}catch(PDOException){self::assertTrue(true);}
            // Drift must not be hidden by the resumable schema proof.
            $pdo->exec('ALTER TABLE wa_calendar_events ADD COLUMN unexpected INTEGER NULL');self::assertFalse((new CalendarEndMigrationVerifier())->canResume($pdo,$scope));
        } finally {
            $resolved=realpath($temporary);$tempRoot=realpath(sys_get_temp_dir());if($resolved!==false&&$tempRoot!==false&&str_starts_with(str_replace('\\','/',$resolved),rtrim(str_replace('\\','/',$tempRoot),'/').'/ls-calendar-end-mysql-'))(new Symfony\Component\Filesystem\Filesystem())->remove($resolved);
        }
    }
}
