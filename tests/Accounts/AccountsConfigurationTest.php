<?php
declare(strict_types=1);

use App\Core\Accounts\Configuration\AccountsConfig;
use App\Core\Accounts\Configuration\AccountsConfigException;
use App\Core\Accounts\Configuration\AccountsConfigLoader;
use App\Core\Modules\ConfiguredModuleDatabaseConnectionResolver;
use App\Core\Modules\Migrations\ConfiguredMigrationScopeFactory;
use App\Core\Modules\ModuleRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class AccountsConfigurationTest extends TestCase
{
    private string $root;
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/accounts-config-' . bin2hex(random_bytes(8));
        (new Filesystem())->mkdir($this->root . '/project/App/config/modules');
    }
    protected function tearDown(): void { (new Filesystem())->remove($this->root); }
    private function config(string $php): void { file_put_contents($this->root . '/project/' . AccountsConfig::PROJECT_CONFIG_PATH, $php); }

    public function testAbsentConfigurationIsDataOnlyAndDoesNotInventPublicPages(): void
    {
        $config = (new AccountsConfigLoader())->load($this->root . '/project');
        self::assertSame('/_liquidstack/accounts', $config->basePath());
        self::assertSame('shared', $config->databaseConnection());
        self::assertSame([], $config->locales());
        self::assertSame('/', $config->cookiePath());
        self::assertNotSame($config->cookieName(), $config->preAuthenticationCookieName());
        self::assertNotSame($config->cookieName(), $config->actionCookieName());
        self::assertNull($config->registrationMode());
        self::assertNull($config->acceptanceVersion());
        self::assertNull($config->acceptance('es'));
    }

    public function testActivationConfigurationRequiresLocalLinksVersionAndAllLocales(): void
    {
        $paths = array_combine(AccountsConfig::PUBLIC_PATH_NAMES, array_map(static fn ($name) => '/account/' . $name . '/', AccountsConfig::PUBLIC_PATH_NAMES));
        $copy = ['prefix' => 'Acepto las', 'terms_label' => 'condiciones', 'terms_url' => '/uso/#familias',
            'between' => 'y he leído la', 'privacy_label' => 'información de privacidad', 'privacy_url' => '/privacidad/', 'suffix' => '.'];
        $data = ['public_paths' => ['es' => $paths], 'registration_mode' => 'invitation', 'acceptance_version' => '2026.1', 'acceptance' => ['es' => $copy]];
        $load = function (array $input): AccountsConfig {
            $this->config('<?php return ' . var_export($input, true) . ';');
            return (new AccountsConfigLoader())->load($this->root . '/project');
        };
        $config = $load($data);
        self::assertSame('invitation', $config->registrationMode());
        self::assertSame('2026.1', $config->acceptanceVersion());
        self::assertSame($copy, $config->acceptance('es'));
        self::assertNull($config->acceptance('eu'));
        foreach ([
            ['registration_mode' => 'open'], ['acceptance_version' => 'v 1'], ['acceptance_version' => ''], ['acceptance' => []],
            ['acceptance' => ['eu' => $copy]], ['acceptance' => ['es' => $copy, 'eu' => $copy]],
            ['acceptance' => ['es' => ['prefix' => '<a>'] + $copy]],
            ['acceptance' => ['es' => ['terms_label' => ''] + $copy]],
            ['acceptance' => ['es' => ['privacy_url' => '//outside.test/'] + $copy]],
            ['acceptance' => ['es' => ['privacy_url' => '/page/?redirect=elsewhere'] + $copy]],
            ['acceptance' => ['es' => ['privacy_url' => '/page/#bad/fragment'] + $copy]],
            ['acceptance' => ['es' => ['privacy_url' => 'javascript:alert()'] + $copy]],
        ] as $invalid) {
            try {
                $load($invalid + $data);
                self::fail('Unexpected activation configuration accepted.');
            } catch (AccountsConfigException $error) {
                self::assertStringStartsWith('config.invalid_', $error->issueCode());
            }
        }
    }

    public function testUnknownKeysNullsTypesOutputAndCookieCollisionsFailWithoutEchoingSecrets(): void
    {
        $secret = 'sensitive-value-must-not-escape';
        foreach ([
            "<?php return ['unexpected' => '$secret'];",
            "<?php return ['session' => ['cookie_name' => null]];",
            "<?php return ['session' => ['idle_ttl_seconds' => '300']];",
            "<?php echo '$secret'; return [];",
            "<?php throw new RuntimeException('$secret');",
            "<?php return ['session' => ['cookie_name' => 'LS_WEBADMIN_SID']];",
            "<?php return ['session' => ['cookie_name' => 'LS_ACCOUNTS_PREAUTH']];",
        ] as $php) {
            $this->config($php);
            ob_start();
            try {
                (new AccountsConfigLoader())->load($this->root . '/project');
                self::fail('Invalid configuration accepted');
            } catch (AccountsConfigException $e) {
                self::assertStringNotContainsString($secret, (string) $e);
            } finally {
                self::assertSame('', ob_get_clean());
            }
        }
    }

    public function testDevelopmentCookieIsolationRequiresTheNativeLoopbackProfile(): void
    {
        $id = str_repeat('a', 24);
        $environment = ['LIQUIDSTACK_DEV_PROJECT_ID' => $id, 'DEV_MODE' => '1', 'RAIZ' => 'http://localhost:1309'];
        $config = (new AccountsConfigLoader())->load($this->root . '/project', $environment);
        self::assertSame('LS_ACCOUNTS_SID_D_' . $id, $config->cookieName());
        self::assertSame('LS_ACCOUNTS_ACTION_D_' . $id, $config->actionCookieName());
        $this->expectException(AccountsConfigException::class);
        (new AccountsConfigLoader())->load($this->root . '/project', array_replace($environment, ['DEV_MODE' => '0']));
    }

    public function testPublicPathsMustBeCompleteInternalDistinctAndOutsideBackend(): void
    {
        $valid = array_combine(AccountsConfig::PUBLIC_PATH_NAMES, array_map(static fn ($name) => '/account/' . $name . '/', AccountsConfig::PUBLIC_PATH_NAMES));
        self::assertSame('/account/login/', (new AccountsConfig(publicPaths: ['en' => $valid]))->publicPath('en', 'login'));
        foreach ([array_slice($valid, 1), array_replace($valid, ['login' => '//evil.example/']), array_replace($valid, ['login' => '/account/home/']), array_replace($valid, ['login' => '/_liquidstack/accounts/login/'])] as $paths) {
            try {
                new AccountsConfig(publicPaths: ['en' => $paths]);
                self::fail('Invalid public paths accepted');
            } catch (AccountsConfigException $e) { self::assertSame('config.invalid_public_paths', $e->issueCode()); }
        }
    }

    public function testAccountsOnlyUsesNativeDatabaseResolverAndMigrationScope(): void
    {
        (new Filesystem())->mkdir($this->root . '/modules/accounts');
        file_put_contents($this->root . '/modules/accounts/module.json', json_encode(['schema' => 1, 'id' => 'accounts', 'package' => 'liquidstack/accounts', 'requires' => [], 'providers' => [], 'project_files' => []], JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/project/composer.json', '{"require":{"liquidstack/core":"*","liquidstack/accounts":"*"}}');
        $this->config("<?php return ['database' => ['connection' => 'liquidstack', 'table_prefix' => 'tenant_accounts_']];");
        $registry = ModuleRegistry::forProject($this->root . '/project', $this->root);
        self::assertTrue($registry->isEnabled('accounts'));
        self::assertFalse($registry->isEnabled('webadmin'));
        self::assertSame('liquidstack', (new ConfiguredModuleDatabaseConnectionResolver())->resolve($registry, $this->root . '/project'));
        self::assertSame('tenant_accounts_', (new ConfiguredMigrationScopeFactory())->create($registry, $this->root . '/project')->get('accounts')->tablePrefix());
    }
}
