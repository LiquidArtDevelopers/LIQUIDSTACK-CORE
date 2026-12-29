<?php
declare(strict_types=1);

use App\Core\Modules\Migrations\MigrationApplyOptions;
use App\Core\Modules\Migrations\MigrationCatalog;
use App\Core\Modules\Migrations\MigrationDatabasePlanner;
use App\Core\Modules\Migrations\MigrationRegistry;
use App\Core\Modules\Migrations\MigrationRunner;
use App\Core\Modules\Migrations\MigrationScopeCollection;
use App\Core\Modules\ModuleCatalog;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleSelection;
use App\Core\Modules\WebAdmin\WebAdminCalendarSchemaGate;
use App\Core\Modules\WebAdmin\WebAdminCalendarDayMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarEndMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminDelegatedAdminMigrationProvider;
use App\Core\WebAdmin\Calendar\CalendarDayMigrationVerifier;
use App\Core\Modules\WebAdmin\WebAdminFormsSchemaGate;
use App\Core\Modules\WebAdmin\WebAdminHttpSchemaGate;
use App\Core\Modules\WebAdmin\WebAdminMediaHttpSchemaGate;
use App\Core\WebAdmin\Diagnostics\WebAdminDatabaseDiagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** Upgrade proof uses only SQLite memory and a private temporary old manifest. */
final class CalendarUpgradeRunnerTest extends TestCase
{
    private string $oldCore;
    private const BASE_IDS=['0001_webadmin_identity_and_access','0002_webadmin_media_library','0003_webadmin_media_avif_source','0004_webadmin_profile_preferences','0005_webadmin_media_quarantine'];
    private const FEATURE_IDS=['0006_webadmin_calendar','0007_webadmin_forms','0008_webadmin_calendar_end','0009_webadmin_calendar_days','0010_webadmin_delegated_admin'];
    protected function setUp(): void
    {
        $this->oldCore=sys_get_temp_dir().'/ls-calendar-upgrade-'.bin2hex(random_bytes(8));
        mkdir($this->oldCore.'/modules/webadmin',0700,true);
        $manifest=json_decode(file_get_contents(dirname(__DIR__,3).'/modules/webadmin/module.json'),true,32,JSON_THROW_ON_ERROR);
        // Reconstruct the historical five-migration Admin, not a current
        // Forms installation with only Calendar accidentally removed.
        foreach($manifest['providers'] as $kind=>$providers) $manifest['providers'][$kind]=array_values(array_filter($providers,static fn(string $provider):bool=>!str_contains($provider,'Calendar')&&!str_contains($provider,'Forms')&&$provider!==WebAdminDelegatedAdminMigrationProvider::class));
        $manifest['resources']=array_values(array_filter($manifest['resources'],static fn(string $resource):bool=>!str_contains($resource,'Calendar')));
        $manifest['project_files']=array_values(array_filter($manifest['project_files'],static fn(array $file):bool=>!str_contains($file['source']??'','Calendar')));
        file_put_contents($this->oldCore.'/modules/webadmin/module.json',json_encode($manifest,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT));
    }
    protected function tearDown(): void
    {
        $resolved=realpath($this->oldCore);$temporary=realpath(sys_get_temp_dir());
        if($resolved!==false&&$temporary!==false&&str_starts_with(str_replace('\\','/',$resolved),rtrim(str_replace('\\','/',$temporary),'/').'/ls-calendar-upgrade-'))(new Filesystem())->remove($resolved);
    }
    public static function prefixes(): iterable
    {
        yield 'short prefix'=>['wa_'];yield 'maximum native SQLite prefix'=>[str_repeat('a',37).'_'];
    }
    private function registry(string $root): ModuleRegistry
    {
        return ModuleRegistry::fromSelection(ModuleSelection::fromRequirementNames(ModuleCatalog::fromCoreRoot($root),['liquidstack/webadmin']));
    }
    private function database(): PDO
    {
        $pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);$pdo->exec('PRAGMA foreign_keys=ON');return $pdo;
    }
    private function rows(PDO $pdo): array
    {
        return $pdo->query('SELECT * FROM '.MigrationRegistry::TABLE.' ORDER BY module_id,migration_id')->fetchAll(PDO::FETCH_ASSOC);
    }
    private function assertGates(PDO $pdo,ModuleRegistry $registry,MigrationScopeCollection $scopes,bool $calendar): void
    {
        $scope=$scopes->get('webadmin');self::assertNotNull($scope);
        self::assertTrue((new WebAdminHttpSchemaGate())->isReady($pdo,$registry,$scope),'Native auth schema gate');
        self::assertTrue((new WebAdminMediaHttpSchemaGate())->isReady($pdo,$registry,$scope),'Native Media schema gate');
        self::assertSame($calendar,(new WebAdminCalendarSchemaGate())->isReady($pdo,$registry,$scopes),'Calendar schema gate');
        self::assertSame($calendar,(new WebAdminFormsSchemaGate())->isReady($pdo,$registry,$scopes),'Forms schema gate');
    }
    #[DataProvider('prefixes')]
    public function testUpgradeHistoricalFiveToCalendarAndFormsKeepsChecksumsAndOldGates(string $prefix): void
    {
        $pdo=$this->database();$runner=new MigrationRunner();
        $scopes=MigrationScopeCollection::fromTablePrefixes(['webadmin'=>$prefix]);
        $old=$this->registry($this->oldCore);$oldCatalog=MigrationCatalog::fromRegistry($old);
        self::assertSame(self::BASE_IDS,array_map(static fn(array $entry):string=>$entry['migration']->id(),$oldCatalog->entries()));
        $first=$runner->apply($pdo,$oldCatalog,$scopes,new MigrationApplyOptions(allowDestructive:true,backupConfirmed:true));
        self::assertCount(5,$first->applied());self::assertSame([], $first->deferred());
        $before=$this->rows($pdo);self::assertCount(5,$before);
        $new=$this->registry(dirname(__DIR__,3));$catalog=MigrationCatalog::fromRegistry($new);
        self::assertSame(array_merge(self::BASE_IDS,self::FEATURE_IDS),array_map(static fn(array $entry):string=>$entry['migration']->id(),$catalog->entries()));
        // Pending Calendar/Forms must not disable initialized Auth or Media.
        $this->assertGates($pdo,$new,$scopes,false);
        $upgraded=$runner->apply($pdo,$catalog,$scopes,new MigrationApplyOptions(allowDestructive:true,backupConfirmed:true));
        self::assertSame(self::FEATURE_IDS,array_column($upgraded->applied(),'id'));
        self::assertSame(array_fill(0, count(self::FEATURE_IDS), 'webadmin'),array_column($upgraded->applied(),'module'));
        $after=$this->rows($pdo);self::assertSame($before,array_slice($after,0,count(self::BASE_IDS)),'Historical ledger rows and checksums must remain identical.');self::assertCount(10,$after);
        $this->assertGates($pdo,$new,$scopes,true);
        $replayed=$runner->apply($pdo,$catalog,$scopes);self::assertSame([],$replayed->applied());self::assertFalse($replayed->changed());self::assertSame($after,$this->rows($pdo));
        self::assertFalse($new->isEnabled('blog'));self::assertFalse($new->isEnabled('commerce'));self::assertFalse($new->isEnabled('calendar'));
        $tables=$pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        self::assertNotContains('ls_blog_posts',$tables);self::assertNotContains('ls_commerce_products',$tables);
    }
    #[DataProvider('prefixes')]
    public function testFreshAdminOnlyInstallationAppliesCalendarAndFormsIdempotently(string $prefix): void
    {
        $pdo=$this->database();$scopes=MigrationScopeCollection::fromTablePrefixes(['webadmin'=>$prefix]);
        $registry=$this->registry(dirname(__DIR__,3));$catalog=MigrationCatalog::fromRegistry($registry);
        $runner=new MigrationRunner();$result=$runner->apply($pdo,$catalog,$scopes,new MigrationApplyOptions(allowDestructive:true,backupConfirmed:true));
        self::assertSame(array_merge(self::BASE_IDS,self::FEATURE_IDS),array_column($result->applied(),'id'));self::assertCount(10,$this->rows($pdo));$this->assertGates($pdo,$registry,$scopes,true);
        self::assertFalse($runner->apply($pdo,$catalog,$scopes)->changed());
    }
    public function testDayPlansUpgradeIsOptionalForEventsAndRequiresRecordedScopeAndColumns(): void
    {
        $path = $this->oldCore . '/modules/webadmin/module.json';
        $manifest = json_decode(file_get_contents(dirname(__DIR__, 3) . '/modules/webadmin/module.json'), true, 32, JSON_THROW_ON_ERROR);
        $manifest['providers']['migrations'] = array_values(array_diff(
            $manifest['providers']['migrations'], [WebAdminCalendarDayMigrationProvider::class, WebAdminDelegatedAdminMigrationProvider::class]
        ));
        file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));
        $pdo = $this->database();
        $scopes = MigrationScopeCollection::fromTablePrefixes(['webadmin' => 'custom_']);
        $runner = new MigrationRunner();
        $runner->apply($pdo, MigrationCatalog::fromRegistry($this->registry($this->oldCore)), $scopes,
            new MigrationApplyOptions(allowDestructive: true, backupConfirmed: true));
        $before = $this->rows($pdo);
        self::assertCount(8, $before);
        $current = $this->registry(dirname(__DIR__, 3));
        $gate = new WebAdminCalendarSchemaGate();
        $catalog = MigrationCatalog::fromRegistry($current);
        $planner = new App\Core\Modules\Migrations\MigrationDatabasePlanner();
        $plan = $planner->plan($pdo, $catalog, $scopes);
        self::assertSame([], $plan->blockers());
        $upgrade = [WebAdminCalendarDayMigrationProvider::ID, WebAdminDelegatedAdminMigrationProvider::ID];
        self::assertSame($upgrade, array_column($plan->pendingEntries(), 'id'));
        self::assertTrue($gate->isReady($pdo, $current, $scopes));
        self::assertFalse($gate->dayPlansReady($pdo, $current, $scopes));
        self::assertSame($before, $this->rows($pdo));
        self::assertFalse((new CalendarDayMigrationVerifier())->verify($pdo, $scopes->get('webadmin')));
        $applied = $runner->apply($pdo, $catalog, $scopes);
        self::assertSame($upgrade, array_column($applied->applied(), 'id'));
        self::assertSame($before, array_slice($this->rows($pdo), 0, count($before)));
        self::assertTrue($gate->dayPlansReady($pdo, $current, $scopes));
        self::assertFalse($runner->apply($pdo, $catalog, $scopes)->changed());
        $pdo->exec('ALTER TABLE custom_calendar_days RENAME COLUMN payload_json TO old_payload');
        self::assertFalse($gate->dayPlansReady($pdo, $current, $scopes));
        self::assertTrue($gate->isReady($pdo, $current, $scopes));
        self::assertContains(['code' => 'migration.postcondition_drift', 'module' => 'webadmin',
            'migration' => WebAdminCalendarDayMigrationProvider::ID], $planner->plan($pdo, $catalog, $scopes)->blockers());
    }

    public function testUpgradeFromNinePreservesExistingAssignmentsAndKeepsRuntimeAvailable(): void
    {
        $path = '/modules/webadmin/module.json';
        $manifest = json_decode(file_get_contents(dirname(__DIR__, 3) . $path), true, 32, JSON_THROW_ON_ERROR);
        $manifest['providers']['migrations'] = array_values(array_diff(
            $manifest['providers']['migrations'], [WebAdminDelegatedAdminMigrationProvider::class]
        ));
        file_put_contents($this->oldCore . $path, json_encode($manifest, JSON_THROW_ON_ERROR));
        $pdo = $this->database();
        $scopes = MigrationScopeCollection::fromTablePrefixes(['webadmin' => 'custom_']);
        $runner = new MigrationRunner();
        $runner->apply($pdo, MigrationCatalog::fromRegistry($this->registry($this->oldCore)), $scopes,
            new MigrationApplyOptions(allowDestructive: true, backupConfirmed: true));
        $before = $this->rows($pdo);
        self::assertCount(9, $before);
        $pdo->exec("INSERT INTO custom_users (public_id, email_canonical, status) VALUES "
            . "('11111111-1111-4111-8111-111111111111', 'one@example.invalid', 'active'), "
            . "('22222222-2222-4222-8222-222222222222', 'two@example.invalid', 'active')");
        $pdo->exec("INSERT INTO custom_user_roles (user_id, role_id, source) "
            . "SELECT CASE code WHEN 'site_admin' THEN 1 ELSE 2 END, id, 'bootstrap' "
            . 'FROM custom_roles WHERE is_protected = 1');
        $pdo->exec("UPDATE custom_state SET value_text = 'completed' WHERE state_key = 'bootstrap.initial_accounts'");
        $snapshot = static fn (): array => [
            $pdo->query('SELECT * FROM custom_users ORDER BY id')->fetchAll(),
            $pdo->query('SELECT * FROM custom_user_roles ORDER BY user_id, role_id')->fetchAll(),
            $pdo->query('SELECT * FROM custom_state ORDER BY state_key')->fetchAll(),
            $pdo->query("SELECT * FROM custom_roles WHERE code <> 'delegated_admin' ORDER BY id")->fetchAll(),
            $pdo->query("SELECT rc.* FROM custom_role_capabilities rc JOIN custom_roles r ON r.id=rc.role_id "
                . "WHERE r.code <> 'delegated_admin' ORDER BY rc.role_id, rc.capability_id")->fetchAll(),
        ];
        $existing = $snapshot();
        self::assertCount(2, $existing[1]);
        $current = $this->registry(dirname(__DIR__, 3));
        $catalog = MigrationCatalog::fromRegistry($current);
        $planner = new MigrationDatabasePlanner();
        $plan = $planner->plan($pdo, $catalog, $scopes);
        self::assertSame([], $plan->blockers());
        $upgrade = [WebAdminDelegatedAdminMigrationProvider::ID];
        self::assertSame($upgrade, array_column($plan->pendingEntries(), 'id'));
        $diagnostic = WebAdminDatabaseDiagnostic::fromPlan($plan);
        self::assertTrue($diagnostic->migrationsReady());
        self::assertSame($upgrade, $diagnostic->toArray()['migrations']['features']['pending']);
        $this->assertGates($pdo, $current, $scopes, true);
        self::assertTrue((new WebAdminCalendarSchemaGate())->dayPlansReady($pdo, $current, $scopes));

        $applied = $runner->apply($pdo, $catalog, $scopes);
        self::assertSame($upgrade, array_column($applied->applied(), 'id'));
        self::assertSame($existing, $snapshot());
        self::assertSame($before, array_slice($this->rows($pdo), 0, count($before)));
        self::assertFalse($runner->apply($pdo, $catalog, $scopes)->changed());
        $this->assertGates($pdo, $current, $scopes, true);
        self::assertTrue((new WebAdminCalendarSchemaGate())->dayPlansReady($pdo, $current, $scopes));
        $plan = $planner->plan($pdo, $catalog, $scopes);
        self::assertSame([], $plan->blockers());
        self::assertTrue(WebAdminDatabaseDiagnostic::fromPlan($plan)->toArray()['migrations']['features']['ready']);

        // An unexpected grant must be reported against 0010 alone.
        $pdo->exec('INSERT INTO custom_role_capabilities (role_id, capability_id) '
            . 'SELECT r.id, c.id FROM custom_roles r CROSS JOIN custom_capabilities c '
            . "WHERE r.code = 'delegated_admin' AND c.code = 'webadmin.users.capabilities.manage'");
        $plan = $planner->plan($pdo, $catalog, $scopes);
        self::assertSame([['code' => 'migration.postcondition_drift', 'module' => 'webadmin',
            'migration' => WebAdminDelegatedAdminMigrationProvider::ID]], $plan->blockers());
        self::assertTrue(WebAdminDatabaseDiagnostic::fromPlan($plan)->migrationsReady());
    }

    public function testPrefix47LimitationAlreadyExistsInLegacySqliteAvifMigration(): void
    {
        $pdo=$this->database();$old=$this->registry($this->oldCore);$catalog=MigrationCatalog::fromRegistry($old);
        self::assertCount(5,$catalog->entries());$scopes=MigrationScopeCollection::fromTablePrefixes(['webadmin'=>str_repeat('a',46).'_']);
        $plan=(new App\Core\Modules\Migrations\MigrationDatabasePlanner())->plan($pdo,$catalog,$scopes);
        self::assertContains(['code'=>'migration.sql_contract_invalid','module'=>'webadmin','migration'=>'0003_webadmin_media_avif_source'],$plan->blockers());
        self::assertFalse((new MigrationRegistry())->exists($pdo));
        try{(new MigrationRunner())->apply($pdo,$catalog,$scopes,new MigrationApplyOptions(allowDestructive:true,backupConfirmed:true));self::fail('Legacy SQLite prefix contract must fail before writes');}
        catch(App\Core\Modules\Migrations\MigrationException $error){self::assertSame('migration.sql_contract_invalid',$error->issueCode());self::assertSame('0003_webadmin_media_avif_source',$error->migrationId());}
        self::assertFalse((new MigrationRegistry())->exists($pdo));
    }
    public function testDatabasePlanDryReadAndApplyRejectConsumerIndexBeforeAnyMutation():void
    {
        $sevenRoot=$this->oldCore.'/seven';mkdir($sevenRoot.'/modules/webadmin',0700,true);
        $manifest=json_decode(file_get_contents(dirname(__DIR__,3).'/modules/webadmin/module.json'),true,32,JSON_THROW_ON_ERROR);
        $manifest['providers']['migrations'] = array_values(array_diff($manifest['providers']['migrations'], [
            WebAdminCalendarEndMigrationProvider::class,
            WebAdminCalendarDayMigrationProvider::class,
            WebAdminDelegatedAdminMigrationProvider::class,
        ]));
        file_put_contents($sevenRoot.'/modules/webadmin/module.json',json_encode($manifest,JSON_THROW_ON_ERROR));
        $pdo=$this->database();$scopes=MigrationScopeCollection::fromTablePrefixes(['webadmin'=>'wa_']);$runner=new MigrationRunner();$options=new MigrationApplyOptions(allowDestructive:true,backupConfirmed:true);
        $runner->apply($pdo,MigrationCatalog::fromRegistry($this->registry($sevenRoot)),$scopes,$options);
        $pdo->exec("INSERT INTO wa_calendar_events(public_id,status,timezone,starts_at,ends_at,starts_local,ends_local,all_day,payload_json,fingerprint,lock_version,created_at,updated_at) VALUES('10000000-0000-4000-8000-000000000041','published','Europe/Madrid','2026-11-12T17:00:00Z','2026-11-12T18:00:00Z','2026-11-12T18:00','2026-11-12T19:00',0,'{}','".str_repeat('a',64)."',1,'original-created','original-updated')");
        $pdo->exec('CREATE INDEX consumer_calendar_timezone ON wa_calendar_events(timezone)');
        $schema=$pdo->query('SELECT type,name,tbl_name,sql FROM sqlite_master ORDER BY name')->fetchAll();$rows=$pdo->query('SELECT * FROM wa_calendar_events')->fetchAll();$ledger=$this->rows($pdo);
        $catalog=MigrationCatalog::fromRegistry($this->registry(dirname(__DIR__,3)));
        $dry=(new App\Core\Modules\Migrations\MigrationDatabasePlanner())->plan($pdo,$catalog,$scopes);
        self::assertSame([['code'=>'migration.schema_consumer_index_present','module'=>'webadmin','migration'=>'0008_webadmin_calendar_end']],$dry->blockers());
        self::assertSame($schema,$pdo->query('SELECT type,name,tbl_name,sql FROM sqlite_master ORDER BY name')->fetchAll());self::assertSame($ledger,$this->rows($pdo));
        try{$runner->apply($pdo,$catalog,$scopes,$options);self::fail('Apply must stop during read-only preflight');}
        catch(App\Core\Modules\Migrations\MigrationException $error){self::assertSame('migration.schema_consumer_index_present',$error->issueCode());}
        self::assertSame($schema,$pdo->query('SELECT type,name,tbl_name,sql FROM sqlite_master ORDER BY name')->fetchAll());self::assertSame($rows,$pdo->query('SELECT * FROM wa_calendar_events')->fetchAll());self::assertSame($ledger,$this->rows($pdo));
    }
}
