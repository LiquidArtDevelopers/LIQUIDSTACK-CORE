<?php
declare(strict_types=1);
namespace Tests\Accounts;
use App\Core\Accounts\{AccountsSchemaInspector,RoleSchemaInspector};
use App\Core\Accounts\Persistence\{AccountsRepository,AccountsRoleRepository};
use App\Core\Accounts\Domain\AccountsStorageException;
use App\Core\Modules\Accounts\{AccountsMigrationProvider,AccountsRolesMigrationProvider,AccountsActivationMigrationProvider};
use App\Core\Modules\Migrations\{MigrationProviderInterface,MigrationCatalog,MigrationRunner,MigrationScopeCollection};
use App\Core\Modules\ModuleRegistry;
use PDO;
use PHPUnit\Framework\TestCase;

final class AccountsInitialOnlyFixtureProvider implements MigrationProviderInterface
{
    public static function moduleId():string{return 'accounts';}
    public static function migrations():iterable
    {
        foreach(AccountsMigrationProvider::migrations()as$m){if($m->id()===AccountsMigrationProvider::ID){yield $m;return;}}
    }
}
final class AccountsThroughRolesFixtureProvider implements MigrationProviderInterface
{
    public static function moduleId(): string { return 'accounts'; }
    public static function migrations(): iterable
    {
        yield from AccountsInitialOnlyFixtureProvider::migrations();
        yield from AccountsRolesMigrationProvider::migrations();
    }
}
final class AccountsRolesMigrationTest extends TestCase
{
    private string $root;
    protected function setUp():void
    {
        $this->root=sys_get_temp_dir().'/ls-accounts-migrations-'.bin2hex(random_bytes(8));
        mkdir($this->root.'/modules/accounts',0777,true);mkdir($this->root.'/project');
        file_put_contents($this->root.'/project/composer.json','{"require":{"liquidstack/core":"*","liquidstack/accounts":"*"}}');
    }
    protected function tearDown():void
    {
        foreach([$this->root.'/project/composer.json',$this->root.'/modules/accounts/module.json']as$path){if(is_file($path)){unlink($path);}}
        foreach([$this->root.'/project',$this->root.'/modules/accounts',$this->root.'/modules',$this->root]as$path){if(is_dir($path)){rmdir($path);}}
    }
    private function catalog(bool $initialOnly, bool $throughRoles = false):MigrationCatalog
    {
        $provider=$initialOnly?AccountsInitialOnlyFixtureProvider::class:AccountsMigrationProvider::class;
        if ($throughRoles) $provider = AccountsThroughRolesFixtureProvider::class;
        file_put_contents($this->root.'/modules/accounts/module.json',json_encode(['schema'=>1,'id'=>'accounts','package'=>'liquidstack/accounts','requires'=>[],'providers'=>['migrations'=>[$provider]],'project_files'=>[]],JSON_THROW_ON_ERROR));
        return MigrationCatalog::fromRegistry(ModuleRegistry::forProject($this->root.'/project',$this->root));
    }
    private function pdo():PDO{$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$pdo->exec('PRAGMA foreign_keys=ON');return $pdo;}
    public function testFreshNativeRunnerAppliesAllDefinitionsAndSecondApplyIsReadOnly():void
    {
        $pdo=$this->pdo();$catalog=$this->catalog(false);$scopes=MigrationScopeCollection::fromTablePrefixes(['accounts'=>'ls_accounts_']);$runner=new MigrationRunner();
        $result=$runner->apply($pdo,$catalog,$scopes);self::assertCount(3,$result->applied());self::assertTrue((new RoleSchemaInspector())->isReady($pdo));
        self::assertTrue((new AccountsSchemaInspector())->isActivationReady($pdo));
        $before=$pdo->query('SELECT * FROM ls_module_migrations ORDER BY migration_id')->fetchAll(PDO::FETCH_ASSOC);
        self::assertFalse($runner->apply($pdo,$catalog,$scopes)->changed());self::assertSame($before,$pdo->query('SELECT * FROM ls_module_migrations ORDER BY migration_id')->fetchAll(PDO::FETCH_ASSOC));
    }
    public function testNativeUpgradePreservesInitialChecksumAndExistingAccounts():void
    {
        $pdo=$this->pdo();$scopes=MigrationScopeCollection::fromTablePrefixes(['accounts'=>'ls_accounts_']);$runner=new MigrationRunner();
        $runner->apply($pdo,$this->catalog(true),$scopes);
        $checksum=$pdo->query('SELECT checksum FROM ls_module_migrations')->fetchColumn();
        $repo=new AccountsRepository($pdo);$repo->provision('11111111-1111-4111-8111-111111111111','fixture@example.invalid','Matrix',null,['portal'],1800000000);
        $result=$runner->apply($pdo,$this->catalog(false),$scopes);self::assertCount(2,$result->applied());self::assertSame(AccountsRolesMigrationProvider::ID,$result->applied()[0]['id']);
        self::assertSame(AccountsActivationMigrationProvider::ID, $result->applied()[1]['id']);
        self::assertSame($checksum,$pdo->query("SELECT checksum FROM ls_module_migrations WHERE migration_id='0001_accounts_identity_and_access'")->fetchColumn());
        self::assertSame(['portal'],$repo->permissions('11111111-1111-4111-8111-111111111111'));self::assertSame(1,(int)$pdo->query('SELECT COUNT(*) FROM ls_accounts_accounts')->fetchColumn());self::assertTrue((new RoleSchemaInspector())->isReady($pdo));
    }

    public function testUpgradeFromRolesPreservesChecksumsAndDoesNotInventAccessHistory(): void
    {
        $pdo = $this->pdo();
        $scopes = MigrationScopeCollection::fromTablePrefixes(['accounts' => 'project_accounts_']);
        $runner = new MigrationRunner();
        $runner->apply($pdo, $this->catalog(false, true), $scopes);
        $before = $pdo->query('SELECT migration_id,checksum FROM ls_module_migrations ORDER BY migration_id')->fetchAll(PDO::FETCH_ASSOC);
        $repo = new AccountsRepository($pdo, 'project_accounts_');
        $id = '11111111-1111-4111-8111-111111111111';
        $repo->provision($id, 'fixture@example.invalid', 'Fixture', null, ['portal'], 1800000000);
        $roles = new AccountsRoleRepository($pdo, 'project_accounts_');
        self::assertSame('', $roles->account($id)['admin_alias']);
        self::assertNull($roles->account($id)['last_login_at']);
        try {
            $roles->setAdminAlias($id, 'Fixture', 1);
            self::fail('An unmigrated installation must not persist aliases.');
        } catch (AccountsStorageException) {}
        $result = $runner->apply($pdo, $this->catalog(false), $scopes);
        self::assertSame([AccountsActivationMigrationProvider::ID], array_column($result->applied(), 'id'));
        self::assertSame($before, $pdo->query('SELECT migration_id,checksum FROM ls_module_migrations ORDER BY migration_id LIMIT 2')->fetchAll(PDO::FETCH_ASSOC));
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM project_accounts_activation')->fetchColumn());
        $roles->setAdminAlias($id, 'Fixture', 1);
        self::assertNull($roles->account($id)['accepted_at']);
        self::assertSame('Fixture', $roles->account($id)['admin_alias']);
        try {
            $pdo->exec('UPDATE project_accounts_activation SET accepted_at=1800000001');
            self::fail('The database must reject incomplete acceptance records.');
        } catch (\PDOException) {}
        $pdo->exec('DELETE FROM project_accounts_accounts');
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM project_accounts_activation')->fetchColumn());
    }

    public function testInvalidActivationSchemaFailsClosedWithoutInvalidatingPreviousContracts(): void
    {
        $pdo = $this->pdo();
        (new MigrationRunner())->apply($pdo, $this->catalog(false), MigrationScopeCollection::fromTablePrefixes(['accounts'=>'ls_accounts_']));
        $pdo->exec('ALTER TABLE ls_accounts_activation ADD COLUMN accidental_column TEXT');
        self::assertTrue((new RoleSchemaInspector())->isReady($pdo));
        self::assertFalse((new AccountsSchemaInspector())->isActivationReady($pdo));
        $this->expectException(AccountsStorageException::class);
        (new AccountsRoleRepository($pdo))->listAccounts('', '', 1, 30);
    }
}
