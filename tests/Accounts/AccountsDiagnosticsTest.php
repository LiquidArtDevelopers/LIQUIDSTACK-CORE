<?php
declare(strict_types=1);
use App\Core\Accounts\Diagnostics\AccountsDiagnosticService;
use App\Core\Accounts\Configuration\AccountsConfig;
use App\Core\Modules\Accounts\AccountsMigrationProvider;
use App\Core\Modules\Migrations\MigrationScope;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class AccountsDiagnosticsTest extends TestCase
{
    private string $root;
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/accounts-diagnostic-' . bin2hex(random_bytes(8));
        (new Filesystem())->mkdir([$this->root . '/App/config/modules', $this->root . '/App/app']);
        $paths = array_combine(AccountsConfig::PUBLIC_PATH_NAMES, array_map(static fn ($name) => '/account/' . $name . '/', AccountsConfig::PUBLIC_PATH_NAMES));
        file_put_contents($this->root . '/App/config/modules/accounts.php', '<?php return ' . var_export(['public_paths' => ['en' => $paths]], true) . ';');
        // Diagnostics must not execute the provider or call mail/API factories.
        file_put_contents($this->root . '/App/app/accounts-providers.php', '<?php throw new RuntimeException("must-not-run");');
    }
    protected function tearDown(): void { (new Filesystem())->remove($this->root); }
    private function environment(): array { return ['RAIZ' => 'https://accounts.example.invalid', 'DEV_MODE' => '0', 'LIQUIDSTACK_ACCOUNTS_SECURITY_KEY' => rtrim(strtr(base64_encode(str_repeat('k', 32)), '+/', '-_'), '=')]; }
    public function testReadOnlyWithoutDatabaseDoesNotClaimRuntimeReadyOrExecuteProviders(): void
    {
        $report = (new AccountsDiagnosticService())->inspect($this->root, $this->environment(), false, null);
        self::assertSame([], $report['issues']);
        self::assertNull($report['readiness']['runtime_ready']);
        self::assertSame('not_checked', $report['readiness']['database_connection']);
    }
    public function testOnlyTheCompleteReadOnlySchemaPassesTheDatabaseGate(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA foreign_keys=ON');
        $diagnostic = new AccountsDiagnosticService();
        self::assertFalse($diagnostic->inspect($this->root, $this->environment(), true, $pdo)['readiness']['runtime_ready']);
        foreach (AccountsMigrationProvider::migrations() as $migration) foreach ($migration->statementsFor('sqlite', MigrationScope::forTablePrefix('accounts', 'ls_accounts_')) as $sql) $pdo->exec($sql);
        $before = $pdo->query("SELECT name, sql FROM sqlite_master ORDER BY name")->fetchAll();
        self::assertTrue($diagnostic->inspect($this->root, $this->environment(), true, $pdo)['readiness']['runtime_ready']);
        self::assertSame($before, $pdo->query("SELECT name, sql FROM sqlite_master ORDER BY name")->fetchAll());
    }
    public function testInvalidKeyIsReportedWithoutRevealingItsValue(): void
    {
        $secret = 'not-a-valid-key-must-not-leak';
        $report = (new AccountsDiagnosticService())->inspect($this->root, ['LIQUIDSTACK_ACCOUNTS_SECURITY_KEY' => $secret], false, null);
        self::assertContains('accounts.security_key_missing_or_invalid', $report['issues']);
        self::assertStringNotContainsString($secret, json_encode($report));
    }
    public function testInvalidRuntimeProfileIsReportedWithoutExecutingProviders():void
    {
        $report=(new AccountsDiagnosticService())->inspect($this->root,array_replace($this->environment(),['RAIZ'=>'http://remote.example.invalid']),false,null);
        self::assertContains('accounts.runtime_profile_invalid',$report['issues']);self::assertFalse($report['readiness']['runtime_profile_ready']);self::assertSame('not_executed',$report['readiness']['providers_contract']);self::assertFalse($report['readiness']['runtime_ready']);
    }
    public function testBaseOnlySchemaIsReportedAsPendingRolesWithoutInvokingProjectFactory():void
    {
        $pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$pdo->exec('PRAGMA foreign_keys=ON');
        foreach(AccountsMigrationProvider::migrations()as$m){if($m->id()!==AccountsMigrationProvider::ID){continue;}foreach($m->statementsFor('sqlite',MigrationScope::forTablePrefix('accounts','ls_accounts_'))as$sql){$pdo->exec($sql);}}
        $before=$pdo->query('SELECT name,sql FROM sqlite_master ORDER BY name')->fetchAll();$report=(new AccountsDiagnosticService())->inspect($this->root,$this->environment(),true,$pdo);
        self::assertTrue($report['readiness']['schema_ready']);self::assertFalse($report['readiness']['roles_schema_ready']);self::assertFalse($report['readiness']['runtime_ready']);self::assertContains('accounts.roles_schema_not_ready',$report['issues']);self::assertSame('not_executed',$report['readiness']['providers_contract']);self::assertSame($before,$pdo->query('SELECT name,sql FROM sqlite_master ORDER BY name')->fetchAll());
    }
}
