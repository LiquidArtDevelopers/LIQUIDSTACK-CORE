<?php
declare(strict_types=1);
namespace Tests\Accounts;
use App\Core\Accounts\Http\Admin\{AccountsAdminRuntime,AccountsAdminRuntimeFactory};
use App\Core\Database\PdoConnectionFactoryInterface;
use App\Core\Modules\{ModuleRegistry,ModuleRuntimeContext};
use App\Core\Modules\Migrations\{ConfiguredMigrationScopeFactory,MigrationApplyOptions,MigrationCatalog,MigrationRunner};
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use PDO;
use PHPUnit\Framework\TestCase;

final class AccountsAdminMetadataCountingPdo extends PDO
{
    public array $metadata = [];
    public function __construct()
    {
        parent::__construct('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); $this->exec('PRAGMA foreign_keys=ON');
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        if (str_starts_with($query, 'PRAGMA table_info(')) $this->metadata[] = $query;
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}
final class AccountsAdminRuntimeFactoryTest extends TestCase
{
    private AccountsAdminMetadataCountingPdo $pdo;
    private string $root;
    private string $core;
    private ModuleRuntimeContext $context;
    protected function setUp(): void
    {
        $this->core = dirname(__DIR__, 2); $this->root = sys_get_temp_dir() . '/ls-accounts-runtime-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/App/config', 0777, true);
        file_put_contents($this->root . '/composer.json', json_encode(['require' => ['liquidstack/core' => '*', 'liquidstack/accounts' => '*', 'liquidstack/webadmin' => '*']], JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/App/config/langs.php', "<?php return ['es','eu'];");
        $this->context = new ModuleRuntimeContext($this->root, ['RAIZ' => 'https://portal.example.invalid', 'DEV_MODE' => 'false', 'LIQUIDSTACK_WEBADMIN_SECURITY_KEY' => rtrim(strtr(base64_encode(str_repeat('K', 32)), '+/', '-_'), '=')]);
        $this->pdo = new AccountsAdminMetadataCountingPdo();
        $registry = ModuleRegistry::forProject($this->root, $this->core);
        $catalog = MigrationCatalog::fromRegistry($registry); $scopes = (new ConfiguredMigrationScopeFactory())->create($registry, $this->root);
        (new MigrationRunner())->apply($this->pdo, $catalog, $scopes, new MigrationApplyOptions(allowDestructive: true, backupConfirmed: true));
        $this->pdo->metadata = [];
    }
    protected function tearDown(): void
    {
        $root = realpath($this->root); $temp = realpath(sys_get_temp_dir());
        if ($root !== false && $temp !== false && dirname($root) === $temp && str_starts_with(basename($root), 'ls-accounts-runtime-')) $this->remove($root);
    }
    private function remove(string $path): void { foreach (new \DirectoryIterator($path) as $entry) if (!$entry->isDot()) { if ($entry->isDir() && !$entry->isLink()) $this->remove($entry->getPathname()); else unlink($entry->getPathname()); } rmdir($path); }
    private function factory(): AccountsAdminRuntimeFactory
    {
        $pdo = $this->pdo;
        return new AccountsAdminRuntimeFactory($this->core, static fn() => new class($pdo) implements PdoConnectionFactoryInterface { public function __construct(private readonly PDO $pdo) {} public function connect(): PDO { return $this->pdo; } });
    }
    private function reads(string $table): int { return count(array_filter($this->pdo->metadata, static fn(string $query): bool => $query === 'PRAGMA table_info("ls_accounts_' . $table . '")')); }
    public function testCompleteAccountsSchemaIsInspectedOncePerRuntimeWithoutCachingOrBypassingTheRepositoryGate(): void
    {
        $factory = $this->factory();
        self::assertInstanceOf(AccountsAdminRuntime::class, $factory->create($this->context, WebAdminConfig::defaults()));
        foreach (['accounts', 'credentials', 'external_links', 'permissions', 'sessions', 'action_tokens', 'rate_limits', 'roles', 'role_permissions', 'account_roles', 'profiles'] as $table) self::assertSame(1, $this->reads($table), $table);
        $this->pdo->metadata = [];
        self::assertInstanceOf(AccountsAdminRuntime::class, $factory->create($this->context, WebAdminConfig::defaults()));
        self::assertSame(1, $this->reads('accounts')); self::assertSame(1, $this->reads('roles'));
    }
    public function testOptionalCategoryLabelsAreAvailableEvenWithoutInvitations(): void
    {
        $path = $this->root . '/App/config/accounts-access.php';
        file_put_contents($path, "<?php return ['permissions' => [], 'categories' => ['Club A', 'Club B']];");
        $runtime = $this->factory()->create($this->context, WebAdminConfig::defaults());
        self::assertSame(['Club A', 'Club B'], array_values($runtime->categories->directory([])['labels']));
        self::assertSame([], $runtime->invitationLocales());
        self::assertSame([], $runtime->roles->knownPermissions());
        file_put_contents($path, "<?php return ['permissions' => [], 'categories' => ['Club A', ' club  a']];");
        $this->expectException(\RuntimeException::class);
        $this->factory()->create($this->context, WebAdminConfig::defaults());
    }

    public function testActivationSchemaIsRequiredOnlyForProjectsTrackingInvitations(): void
    {
        $configPath = $this->root . '/App/config/modules/accounts.php';
        mkdir(dirname($configPath));
        file_put_contents($configPath, "<?php return ['registration_mode' => 'invitation'];");
        $runtime = $this->factory()->create($this->context, WebAdminConfig::defaults());
        $runtime->roles->listAccounts('', '', 1, 30);
        self::assertSame(1, $this->reads('activation'));
        $this->pdo->exec('DROP TABLE ls_accounts_activation');
        file_put_contents($configPath, '<?php return [];');
        self::assertFalse($this->factory()->create($this->context, WebAdminConfig::defaults())->tracksActivation());
        file_put_contents($configPath, "<?php return ['registration_mode' => 'invitation'];");
        $this->expectException(\RuntimeException::class);
        $this->factory()->create($this->context, WebAdminConfig::defaults());
    }

    public function testMissingRolesExtensionFailsClosedAfterTheBaseGate(): void
    {
        foreach (['profiles', 'account_roles', 'role_permissions', 'roles'] as $table) $this->pdo->exec('DROP TABLE ls_accounts_' . $table);
        $this->pdo->metadata = [];
        try { $this->factory()->create($this->context, WebAdminConfig::defaults()); self::fail('Missing 0002 was accepted.'); }
        catch (\RuntimeException $error) { self::assertSame('accounts.admin.runtime_unavailable', $error->getMessage()); }
        self::assertSame(1, $this->reads('accounts')); self::assertSame(1, $this->reads('roles'));
    }
    public function testOptInResolvesTheProjectMailerLazilyOnTheOperatorConnection(): void
    {
        mkdir($this->root . '/App/config/modules');
        mkdir($this->root . '/App/app');
        $paths = [];
        foreach (['eu', 'es'] as $locale) {
            foreach (\App\Core\Accounts\Configuration\AccountsConfig::PUBLIC_PATH_NAMES as $name) {
                $paths[$locale][$name] = "/$locale/area/$name/";
            }
        }
        file_put_contents($this->root . '/App/config/modules/accounts.php', '<?php return ' . var_export(['public_paths' => $paths], true) . ';');
        file_put_contents($this->root . '/App/config/accounts-access.php', "<?php return ['permissions' => ['portal' => ['label' => 'Portal']], 'invitations' => ['permissions' => ['portal']]];");
        $environment = $this->context->environment();
        $environment['LIQUIDSTACK_ACCOUNTS_SECURITY_KEY'] = rtrim(strtr(base64_encode(str_repeat('A', 32)), '+/', '-_'), '=');
        $runtime = $this->factory()->create(new ModuleRuntimeContext($this->root, $environment), WebAdminConfig::defaults());
        self::assertSame(['eu', 'es'], $runtime->invitationLocales());
        // Listing accounts doesn't load the provider. Install it only now.
        file_put_contents($this->root . '/App/app/accounts-providers.php', <<<'PHP'
<?php
use App\Core\Accounts\Http\{AccountsProviderContext,AccountsProviderFactory,AccountsProviderSet};
use App\Core\Accounts\Domain\{Admission,AdmissionProvider,MailDelivery,ResetMessage};
return new class implements AccountsProviderFactory, AdmissionProvider, MailDelivery {
    public function create(AccountsProviderContext $context): AccountsProviderSet { return new AccountsProviderSet($this, $this); }
    public function admit(string $canonicalEmail): ?Admission { throw new LogicException(); }
    public function deliver(ResetMessage $message): void
    {
        if (!$message->isInvitation() || $message->locale() !== 'eu') throw new LogicException();
    }
};
PHP);
        $service = ($runtime->invitationService)();
        $id = $service->invite('family@example.invalid', 'eu', $runtime->catalog->invitationPermissions(), fn() => $this->pdo->inTransaction());
        self::assertSame('pending', $runtime->roles->account($id)['status']);
        self::assertSame(['portal'], $runtime->roles->accountRoles($id)->effectivePermissions());
        self::assertSame(1, $this->reads('accounts'));
        self::assertFalse($this->pdo->inTransaction());
    }
    public function testPartialRolesExtensionFailsClosedWithoutRepeatingTheBaseGate(): void
    {
        $this->pdo->exec('DROP TABLE ls_accounts_role_permissions'); $this->pdo->metadata = [];
        try { $this->factory()->create($this->context, WebAdminConfig::defaults()); self::fail('Partial 0002 was accepted.'); }
        catch (\RuntimeException $error) { self::assertSame('accounts.admin.runtime_unavailable', $error->getMessage()); }
        self::assertSame(1, $this->reads('accounts')); self::assertSame(1, $this->reads('roles')); self::assertSame(1, $this->reads('role_permissions'));
    }
}
