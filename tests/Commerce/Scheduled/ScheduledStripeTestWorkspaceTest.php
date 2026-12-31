<?php

declare(strict_types=1);

use App\Core\Commerce\Scheduled\{Console, Kernel, StripeTest, StripeTestPortal};
use App\Core\Commerce\Scheduled\Payments\RemoteGateway;
use App\Core\Commerce\Scheduled\Simulation\{Practice, Workspace};
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ScheduledStripeTestWorkspaceTest extends TestCase
{
    private string $fixture;
    private string $root;
    private string $directory;
    private array $env;

    protected function setUp(): void
    {
        $this->fixture = realpath(sys_get_temp_dir()) . '/scheduled-test-' . bin2hex(random_bytes(10));
        $this->root = $this->fixture . '/project';
        $this->directory = $this->fixture . '/private';
        $fs = new Filesystem();
        $fs->dumpFile($this->root . '/App/config/langs.php', "<?php return ['es','eu'];");
        $fs->dumpFile($this->root . '/App/config/scheduled.php', <<<'PHP'
            <?php
            return [
                'timezone' => 'Europe/Madrid', 'country_code' => '34',
                'stripe_test' => ['seed' => static function ($kernel) {
                    if ($kernel->configured() || $kernel->hub->enabled()) throw new LogicException('unsafe_seed');
                    $kernel->s->run("INSERT INTO sc_settings(name,value) VALUES ('fixture','test')");
                }],
                'simulation' => ['seed' => static function ($kernel) {
                    $kernel->s->run("INSERT INTO sc_settings(name,value) VALUES ('fixture','simulation')");
                }],
            ];
            PHP);
        $this->env = [
            'SCHEDULED_ADMIN_ENABLED' => '1',
            'SCHEDULED_STRIPE_TEST_DIR' => $this->directory,
            'SCHEDULED_PLATFORM_URL' => 'https://payments.example.test',
            'SCHEDULED_PLATFORM_MODE' => 'test',
            'SCHEDULED_PLATFORM_TENANT' => 'tenant',
            'SCHEDULED_PLATFORM_KEY' => str_repeat('a', 64),
            'LIQUIDSTACK_WEBADMIN_SECURITY_KEY' => str_repeat('w', 43),
        ];
    }

    protected function tearDown(): void
    {
        gc_collect_cycles();
        (new Filesystem())->remove($this->fixture);
    }

    public function testTheTrialRequiresAnExclusiveRemoteTestProfile(): void
    {
        self::assertTrue(StripeTest::enabled($this->env));
        foreach ([
            'SCHEDULED_ADMIN_ENABLED' => '0',
            'SCHEDULED_ENABLED' => '1',
            'SCHEDULED_SALES_ENABLED' => '1',
            'SCHEDULED_STRIPE_TEST_DIR' => ' ',
            'SCHEDULED_PLATFORM_MODE' => 'live',
            'SCHEDULED_PLATFORM_KEY' => 'invalid',
            'SCHEDULED_STRIPE_SECRET_KEY' => 'mixed',
        ] as $key => $value) {
            self::assertFalse(StripeTest::enabled([$key => $value] + $this->env), $key);
        }
        $this->expectException(DomainException::class);
        StripeTest::environment(['SCHEDULED_PLATFORM_MODE' => 'live'] + $this->env);
    }

    public function testReducedEnvironmentCannotReachProductionOrSimulatorServices(): void
    {
        $extra = [
            'MAIL_PASSWORD' => 'unused', 'SCHEDULED_MAIL_ENABLED' => '1', 'SCHEDULED_PUSH_ENABLED' => '1',
            'SCHEDULED_SIMULATION' => '1', 'SCHEDULED_SIMULATION_DIR' => 'unused', 'DB_HOST' => 'unused',
            'SCHEDULED_PUSH_PRIVATE_KEY' => 'unused', 'LIQUIDSTACK_ACCOUNTS_SECURITY_KEY' => 'original',
            'SCHEDULED_WS_URL' => 'wss://api.example.test/scheduled/ws',
        ];
        $env = StripeTest::environment($this->env + $extra);
        self::assertSame('1', $env['SCHEDULED_STRIPE_TEST']);
        self::assertSame('1', $env['SCHEDULED_SALES_ENABLED']);
        self::assertSame('0', $env['SCHEDULED_MAIL_ENABLED']);
        self::assertSame('0', $env['SCHEDULED_PUSH_ENABLED']);
        self::assertSame($extra['SCHEDULED_WS_URL'], $env['SCHEDULED_WS_URL']);
        self::assertNotSame('original', $env['LIQUIDSTACK_ACCOUNTS_SECURITY_KEY']);
        self::assertNotSame(Practice::environment($this->env)['LIQUIDSTACK_ACCOUNTS_SECURITY_KEY'], $env['LIQUIDSTACK_ACCOUNTS_SECURITY_KEY']);
        foreach (['MAIL_PASSWORD', 'SCHEDULED_SIMULATION', 'SCHEDULED_SIMULATION_DIR', 'DB_HOST',
            'SCHEDULED_PUSH_PRIVATE_KEY', 'SCHEDULED_STRIPE_ACCOUNT_ID', 'LIQUIDSTACK_WEBADMIN_SECURITY_KEY'] as $name) {
            self::assertArrayNotHasKey($name, $env);
        }
    }

    public function testBothInventoriesAreIsolatedEvenInsideTheSamePrivateDirectory(): void
    {
        $practice = Practice::environment($this->env);
        Workspace::install($this->root, $practice, $this->directory);
        $env = StripeTest::environment($this->env);
        StripeTest::install($this->root, $env);
        $simulation = Workspace::open($this->root, $practice, $this->directory);
        $test = StripeTest::open($this->root, $env);
        $seed = "SELECT value FROM sc_settings WHERE name='fixture'";
        $table = "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='sc_sim_intents'";
        self::assertSame('simulation', $simulation->query($seed)->fetchColumn());
        self::assertSame('test', $test->query($seed)->fetchColumn());
        self::assertSame(1, (int)$simulation->query($table)->fetchColumn());
        self::assertSame(0, (int)$test->query($table)->fetchColumn());
        $kernel = new Kernel($test, $this->root, $env);
        self::assertTrue($kernel->stripeTest());
        self::assertFalse($kernel->simulation());
        self::assertSame('test', $kernel->inventoryMode());
        self::assertSame('', $kernel->accountId());
        self::assertFalse(StripeTest::ready($kernel));
        $linked = new Kernel($test, $this->root, ['SCHEDULED_STRIPE_ACCOUNT_ID' => 'acct_fixture'] + $env);
        self::assertTrue($linked->acceptsPayments());
        self::assertInstanceOf(RemoteGateway::class, $linked->stripe());
        self::assertSame('test', $linked->stripe()->mode());
        try {
            StripeTest::install($this->root, $env);
            self::fail('A second install must never overwrite an existing workspace.');
        } catch (RuntimeException) {
            self::assertSame('test', $test->query($seed)->fetchColumn());
        }
        $test->exec("UPDATE sc_settings SET value='live' WHERE name='inventory_mode'");
        self::assertFalse($linked->stripeTest());
        self::assertFalse($linked->acceptsPayments());
        self::assertFalse(StripeTest::ready($linked));
        $this->expectException(RuntimeException::class);
        StripeTest::open($this->root, $env);
    }

    public function testSimulatorFileRenamedToTheTestPathIsRejected(): void
    {
        Workspace::install($this->root, Practice::environment($this->env), $this->directory);
        gc_collect_cycles();
        copy($this->directory . '/workspace.sqlite', $this->directory . '/stripe-test.sqlite');
        $this->expectException(RuntimeException::class);
        StripeTest::open($this->root, StripeTest::environment($this->env));
    }

    public function testPublicOrProjectRelativeDirectoryCannotBeUsed(): void
    {
        $this->expectException(RuntimeException::class);
        StripeTest::install($this->root, StripeTest::environment(['SCHEDULED_STRIPE_TEST_DIR' => $this->root . '/public'] + $this->env));
    }

    public function testCliProvisionCheckReconcileAndRestoreWithoutRealConnections(): void
    {
        file_put_contents($this->root . '/.env', "DEV_MODE=0\n");
        $original = $_ENV;
        $display = ini_get('display_errors');
        try {
            $_ENV = $this->env + [
                'SCHEDULED_WS_URL' => '', 'SCHEDULED_STRIPE_ACCOUNT_ID' => '',
                'SCHEDULED_ENABLED' => '0', 'SCHEDULED_SALES_ENABLED' => '0',
                'SCHEDULED_STRIPE_SECRET_KEY' => '', 'SCHEDULED_STRIPE_PUBLISHABLE_KEY' => '',
                'SCHEDULED_STRIPE_WEBHOOK_SECRET' => '',
            ];
            self::assertTrue($this->cli('stripe-test-install', 0)['installed']);
            $check = $this->cli('stripe-test-check', 1);
            self::assertFalse($check['ready']);
            self::assertFalse($check['linked']);
            self::assertFalse($this->cli('stripe-test-restore', 1)['restored']);
            self::assertTrue($this->cli('stripe-test-reconcile', 0)['reconciled']);
            $_ENV['SCHEDULED_STRIPE_ACCOUNT_ID'] = 'acct_fixture';
            self::assertTrue($this->cli('stripe-test-reconcile', 0)['reconciled']);
        } finally {
            $_ENV = $original;
            ini_set('display_errors', (string)$display);
        }
    }

    public function testTheTrialNeverReplacesADifferentPortalOrUsesDelegatedAccess(): void
    {
        $routes = [
            'admin' => '/admin/courses', 'admin_login' => '/admin/login', 'admin_home' => '/admin',
            'home' => ['es' => '/'], 'privacy' => ['es' => '/privacy/'], 'channels' => ['workshops' => 'Talleres'],
            'paths' => ['es' => '/courses/'],
            'simulation' => ['admin' => '/admin/practice', 'public_paths' => ['es' => '/practice/']],
            'stripe_test' => ['admin' => '/admin/test', 'paths' => ['es' => '/trial/']],
        ];
        self::assertTrue(StripeTestPortal::available($routes, $this->env));
        self::assertTrue(StripeTestPortal::matches($routes, '/trial/'));
        self::assertFalse(StripeTestPortal::matches($routes, '/courses/'));
        self::assertFalse(StripeTestPortal::available(['admin_access' => 'site_admin'] + $routes, $this->env));
        foreach (['/admin/courses', '/courses/', '/practice/', '/admin/practice', '/admin/test', '/', '//host', '/a/../'] as $path) {
            $routes['stripe_test']['paths']['es'] = $path;
            self::assertFalse(StripeTestPortal::available($routes, $this->env), $path);
        }
        foreach (['simulate', 'practice-access', 'stripe-test-access', 'connect-session', 'refund', 'chat.subscribe'] as $action) {
            self::assertFalse(StripeTestPortal::allows($action));
        }
        foreach (['practice-login', 'hold', 'release', 'intent', 'check'] as $action) {
            self::assertTrue(StripeTestPortal::allows($action));
        }
    }

    public function testOpeningADemoCatalogDoesNotEnablePaymentsAndClosingWorksOffline(): void
    {
        $env = StripeTest::environment($this->env);
        StripeTest::install($this->root, $env);
        $db = StripeTest::open($this->root, $env);
        $kernel = new Kernel($db, $this->root, $env);
        $preview = ['stripe_test' => ['public_open_by_default' => true]];
        self::assertFalse(StripeTestPortal::isOpen($db, $kernel->config));
        self::assertTrue(StripeTestPortal::isOpen($db, $preview));
        self::assertFalse(StripeTestPortal::payments($kernel));
        StripeTestPortal::change($kernel, 1, false);
        self::assertFalse(StripeTestPortal::isOpen($db, $preview));
        self::assertFalse(StripeTestPortal::payments($kernel));
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('offline');
        StripeTestPortal::change($kernel, 1, true);
    }

    private function cli(string $command, int $expected): array
    {
        ob_start();
        try {
            $result = Console::run($this->root, ['cli.php', $command]);
        } finally {
            $out = ob_get_clean();
        }
        self::assertSame($expected, $result, $command);
        foreach (['acct_fixture', 'payments.example.test', $this->directory, $this->env['SCHEDULED_PLATFORM_KEY']] as $private) {
            self::assertStringNotContainsString($private, $out);
        }
        return json_decode($out, true, 16, JSON_THROW_ON_ERROR);
    }
}
