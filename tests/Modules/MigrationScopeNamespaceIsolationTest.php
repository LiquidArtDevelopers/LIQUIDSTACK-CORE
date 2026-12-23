<?php
declare(strict_types=1);

use App\Core\Accounts\Configuration\AccountsConfig;
use App\Core\Accounts\Http\AccountsHttpRuntimeFactory;
use App\Core\Composer\{MigrationCommandRuntimeFactory,MigrationCommandRuntimeException};
use App\Core\Modules\{ModuleRegistry,ModuleRuntimeContext};
use App\Core\Modules\Migrations\{ConfiguredMigrationScopeFactory,MigrationScopeCollection};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MigrationScopeNamespaceIsolationTest extends TestCase
{
    private string $projectRoot;
    private string $coreRoot;
    protected function setUp(): void
    {
        $this->coreRoot = dirname(__DIR__, 2);
        $this->projectRoot = sys_get_temp_dir() . '/ls-namespace-isolation-' . bin2hex(random_bytes(8));
        mkdir($this->projectRoot . '/App/config/modules', 0777, true);
        mkdir($this->projectRoot . '/App/app', 0777, true);
        file_put_contents($this->projectRoot . '/App/config/langs.php', "<?php return ['es','eu'];");
    }
    protected function tearDown(): void
    {
        $root = realpath($this->projectRoot); $temporary = realpath(sys_get_temp_dir());
        if ($root !== false && $temporary !== false && dirname($root) === $temporary && str_starts_with(basename($root), 'ls-namespace-isolation-')) $this->removeFixture($root);
    }
    private function removeFixture(string $path): void
    {
        foreach (new DirectoryIterator($path) as $entry) if (!$entry->isDot()) {
            if ($entry->isDir() && !$entry->isLink()) $this->removeFixture($entry->getPathname()); else unlink($entry->getPathname());
        }
        rmdir($path);
    }
    private function configure(array $prefixes): ModuleRegistry
    {
        $requirements = ['liquidstack/core' => '*'];
        foreach ($prefixes as $module => $prefix) {
            $requirements['liquidstack/' . $module] = '*';
            file_put_contents($this->projectRoot . '/App/config/modules/' . $module . '.php', '<?php return ' . var_export(['database' => ['table_prefix' => $prefix]], true) . ';');
        }
        file_put_contents($this->projectRoot . '/composer.json', json_encode(['require' => $requirements], JSON_THROW_ON_ERROR));
        return ModuleRegistry::forProject($this->projectRoot, $this->coreRoot);
    }
    public static function conflictingPrefixes(): iterable
    {
        yield 'Accounts and Admin same namespace' => [['accounts' => 'tenant_shared_', 'webadmin' => 'tenant_shared_']];
        yield 'Accounts and Blog same namespace' => [['accounts' => 'tenant_shared_', 'blog' => 'tenant_shared_']];
        yield 'Accounts and Commerce same namespace' => [['accounts' => 'tenant_shared_', 'commerce' => 'tenant_shared_']];
        yield 'Admin and Blog same namespace' => [['webadmin' => 'tenant_shared_', 'blog' => 'tenant_shared_']];
        yield 'Admin and Commerce same namespace' => [['webadmin' => 'tenant_shared_', 'commerce' => 'tenant_shared_']];
        yield 'Blog and Commerce same namespace' => [['blog' => 'tenant_shared_', 'commerce' => 'tenant_shared_']];
        yield 'Accounts contains Admin' => [['accounts' => 'tenant_', 'webadmin' => 'tenant_admin_']];
        yield 'Admin contains Accounts reversed order' => [['webadmin' => 'tenant_', 'accounts' => 'tenant_accounts_']];
        yield 'Blog contains Commerce without Accounts' => [['blog' => 'tenant_', 'commerce' => 'tenant_shop_']];
    }
    #[DataProvider('conflictingPrefixes')]
    public function testGenericCollectionRejectsIdenticalAndNestedPrefixes(array $prefixes): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('sus namespaces de migración se solapan');
        MigrationScopeCollection::fromTablePrefixes($prefixes);
    }
    #[DataProvider('conflictingPrefixes')]
    public function testConfiguredActiveScopesRejectTheSameConflicts(array $prefixes): void
    {
        $registry = $this->configure($prefixes);
        $this->expectException(InvalidArgumentException::class);
        (new ConfiguredMigrationScopeFactory())->create($registry, $this->projectRoot);
    }
    #[DataProvider('conflictingPrefixes')]
    public function testMigrationRuntimeRejectsBeforeResolvingAConnectionOrOpeningPdo(array $prefixes): void
    {
        $this->configure($prefixes); $connectionResolutions = 0;
        $factory = new MigrationCommandRuntimeFactory(connectionFactoryResolver: static function () use (&$connectionResolutions): never {
            $connectionResolutions++;
            throw new LogicException('A connection must never be resolved for conflicting namespaces.');
        });
        try { $factory->create($this->projectRoot, $this->coreRoot); self::fail('Conflicting namespaces reached a migration runtime.'); }
        catch (MigrationCommandRuntimeException $error) { self::assertSame('migrate.runtime_unavailable', $error->issueCode()); }
        self::assertSame(0, $connectionResolutions);
    }
    public function testIndependentSiblingPrefixesRemainValidAndSorted(): void
    {
        $prefixes = ['accounts' => 'tenant_accounts_', 'webadmin' => 'tenant_admin_', 'blog' => 'tenant_blog_', 'commerce' => 'tenant_commerce_'];
        $registry = $this->configure($prefixes);
        $scopes = (new ConfiguredMigrationScopeFactory())->create($registry, $this->projectRoot);
        self::assertSame(['accounts', 'blog', 'commerce', 'webadmin'], array_map(static fn($scope): string => $scope->moduleId(), $scopes->all()));
        foreach ($prefixes as $module => $prefix) self::assertSame($prefix, $scopes->get($module)->tablePrefix());
        self::assertSame([], MigrationScopeCollection::fromTablePrefixes([])->all());
        self::assertCount(1, MigrationScopeCollection::fromTablePrefixes(['accounts' => 'tenant_'])->all());
        self::assertCount(2, MigrationScopeCollection::fromTablePrefixes(['blog' => 'tenant_blog_', 'commerce' => 'tenant_blog2_'])->all());
    }
    public function testInactiveConflictingModuleConfigDoesNotClaimANamespace(): void
    {
        $registry = $this->configure(['accounts' => 'tenant_']);
        file_put_contents($this->projectRoot . '/App/config/modules/webadmin.php', "<?php return ['database'=>['table_prefix'=>'tenant_']];");
        $scopes = (new ConfiguredMigrationScopeFactory())->create($registry, $this->projectRoot);
        self::assertNotNull($scopes->get('accounts')); self::assertNull($scopes->get('webadmin'));
    }
    public function testAccountsRuntimeRejectsBeforeProvidersAndPdoForAnOverlappingActiveModule(): void
    {
        $this->configure(['accounts' => 'tenant_', 'webadmin' => 'tenant_admin_']);
        $providerMarker = $this->projectRoot . '/provider-was-loaded';
        file_put_contents($this->projectRoot . '/App/app/accounts-providers.php', '<?php file_put_contents(' . var_export($providerMarker, true) . ', "loaded"); throw new RuntimeException("Must not run");');
        $connectionResolutions = 0;
        $factory = new AccountsHttpRuntimeFactory($this->coreRoot, static function () use (&$connectionResolutions): never { $connectionResolutions++; throw new LogicException(); });
        $environment = ['RAIZ' => 'https://portal.example.invalid', 'DEV_MODE' => 'false', AccountsConfig::SECURITY_KEY_ENV => rtrim(strtr(base64_encode(str_repeat('k', 32)), '+/', '-_'), '=')];
        try { $factory->create(new ModuleRuntimeContext($this->projectRoot, $environment), new AccountsConfig(tablePrefix: 'tenant_')); self::fail('Conflicting namespaces reached the Accounts runtime.'); }
        catch (RuntimeException $error) { self::assertSame('accounts.runtime_unavailable', $error->getMessage()); }
        self::assertSame(0, $connectionResolutions); self::assertFileDoesNotExist($providerMarker);
    }
}
