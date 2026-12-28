<?php

declare(strict_types=1);

use App\Core\Modules\Migrations\MigrationApplyOptions;
use App\Core\Modules\Migrations\MigrationCatalog;
use App\Core\Modules\Migrations\MigrationRunner;
use App\Core\Modules\Migrations\MigrationScopeCollection;
use App\Core\Modules\ModuleCatalog;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleSelection;
use App\Core\Modules\WebAdmin\WebAdminCalendarSchemaGate;
use App\Core\Modules\WebAdmin\WebAdminFormsSchemaGate;
use App\Core\WebAdmin\Calendar\CalendarEndMigrationVerifier;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizedActor;
use App\Core\WebAdmin\Calendar\CalendarDayPlan;
use App\Core\WebAdmin\Calendar\CalendarException;
use App\Core\WebAdmin\Calendar\PdoCalendarRepository;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/MySqlTestDatabase.php';

#[Group('mysql-integration')]
final class CalendarPrefixMySqlIntegrationTest extends TestCase
{
    use MySqlTestDatabaseGuard;

    public function testFullWebAdminAtMaximumSupportedPrefix(): void
    {
        if (getenv('LIQUIDSTACK_TEST_MYSQL_INTEGRATION') !== '1') {
            self::markTestSkipped('An opt-in empty disposable MySQL database is required.');
        }

        $configuration = MySqlTestDatabase::fromProcess();
        $database = $configuration->database();
        $pdo = $this->connect($configuration);
        $this->assertSelectedDatabase($pdo, $database);
        $lock = $this->acquireGuardLock($pdo, $database);
        $prefix = str_repeat('w', WebAdminConfig::MAX_TABLE_PREFIX_LENGTH - 1) . '_';

        try {
            $this->assertDatabaseIsEmpty($pdo, $database);
            try {
                $this->migrateAndVerify($pdo, $prefix);
            } finally {
                $this->dropOnlyExpectedTables($pdo, $database, MySqlTestDatabase::webAdminTables($prefix));
            }
        } finally {
            $this->releaseGuardLock($pdo, $lock);
        }
    }

    private function migrateAndVerify(PDO $pdo, string $prefix): void
    {
        $modules = ModuleCatalog::fromCoreRoot(dirname(__DIR__, 2));
        $registry = ModuleRegistry::fromSelection(ModuleSelection::fromRequirementNames(
            $modules, ['liquidstack/webadmin']
        ));
        $scopes = MigrationScopeCollection::fromTablePrefixes(['webadmin' => $prefix]);
        $scope = $scopes->get('webadmin');
        self::assertNotNull($scope);

        $catalog = MigrationCatalog::fromRegistry($registry);
        $runner = new MigrationRunner();
        $options = new MigrationApplyOptions(allowDestructive: true, backupConfirmed: true);
        $result = $runner->apply($pdo, $catalog, $scopes, $options);
        self::assertContains('0006_webadmin_calendar', array_column($result->applied(), 'id'));
        self::assertTrue((new CalendarEndMigrationVerifier())->verify($pdo, $scope));
        self::assertTrue((new WebAdminCalendarSchemaGate())->isReady($pdo, $registry, $scopes));
        self::assertTrue((new WebAdminCalendarSchemaGate())->dayPlansReady($pdo, $registry, $scopes));
        self::assertTrue((new WebAdminFormsSchemaGate())->isReady($pdo, $registry, $scopes));
        self::assertFalse($runner->apply($pdo, $catalog, $scopes, $options)->changed());

        $query = $pdo->query("SELECT TABLE_NAME, CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
            WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_TYPE IN ('CHECK', 'FOREIGN KEY')");
        $names = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $constraint) {
            if (!str_starts_with($constraint['TABLE_NAME'], $prefix . 'calendar_')) {
                continue;
            }
            $name = $constraint['CONSTRAINT_NAME'];
            self::assertStringStartsWith($prefix, $name);
            self::assertLessThanOrEqual(64, strlen($name));
            $names[] = $name;
        }
        self::assertCount(19, $names);
        self::assertSame($names, array_unique($names));
        $this->verifyDayPlans($pdo, $prefix);
    }

    private function verifyDayPlans(PDO $pdo, string $prefix): void
    {
        $tables = WebAdminTableNames::fromPdo($pdo, $prefix);
        $ids = new RandomUuidV4Generator();
        $user = $ids->generateV4();
        $pdo->prepare('INSERT INTO ' . $tables->table('users')
            . " (public_id,email_canonical,status) VALUES (?, 'days@example.test', 'active')")->execute([$user]);
        $actor = new WebAdminAuthorizedActor((int) $pdo->lastInsertId(), $user, $ids->generateV4());
        $repository = new PdoCalendarRepository($pdo, $tables);
        $plans = $repository->dayPlans();
        $save = fn (array $plan): array => $repository->transaction(
            fn (): array => $plans->save($plan, $actor, new DateTimeImmutable(), $ids->generateV4())
        );
        $main = $save(CalendarDayPlan::blank(''));
        $scope = str_repeat('x', 180);
        $collection = $save(CalendarDayPlan::blank($scope));
        $new = $main;
        $new['types'][] = ['id' => 'summer', 'labels' => ['es' => 'Mañana'], 'color' => '#116688', 'symbol' => 'star'];
        $updated = $save($new);
        self::assertSame(2, $updated['lock_version']);
        try {
            $save($main);
            self::fail('A stale plan should not replace a more recent one.');
        } catch (CalendarException $error) {
            self::assertSame('calendar.conflict', $error->errorCode());
        }
        self::assertSame($updated, $plans->find(''));
        self::assertSame($collection, $plans->find($scope));
        self::assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM ' . $tables->table('audit_log')
            . " WHERE event_code='webadmin.calendar.day_plan.saved'")->fetchColumn());
    }
}
