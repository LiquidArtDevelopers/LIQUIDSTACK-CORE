<?php
declare(strict_types=1);

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\WebAdmin\WebAdminRouteProvider;
use App\Core\Routing\ModuleRouteCollection;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationRepository;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationService;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Http\WebAdminHttpRuntime;
use App\Core\WebAdmin\Http\WebAdminHttpRuntimeFactoryInterface;
use App\Core\WebAdmin\Http\WebAdminInlineContentDispatcher;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

require_once dirname(__DIR__) . '/Forms/FormsFixture.php';

final class WebAdminInlineContentDispatcherTest extends TestCase
{
    private string $root;
    private Filesystem $fs;
    private array $environment = ['RAIZ' => 'https://inline.example.test', 'DEV_MODE' => '0'];
    protected function setUp(): void
    {
        ini_set('zend.exception_ignore_args', '1');
        $this->root = sys_get_temp_dir() . '/inline-admin-' . bin2hex(random_bytes(6));
        $this->fs = new Filesystem();
        $this->fs->mkdir([$this->root . '/App/config', $this->root . '/App/app']);
        file_put_contents($this->root . '/App/config/langs.php', "<?php return ['es','eu'];");
        $GLOBALS['inline_adapter_loaded'] = 0;
        $GLOBALS['inline_configuration_loaded'] = 0;
    }
    protected function tearDown(): void
    {
        $this->fs->remove($this->root);
        unset($GLOBALS['inline_adapter_loaded'], $GLOBALS['inline_configuration_loaded'], $GLOBALS['inline_runtime_id']);
    }
    private function request(array $headers = [], array $cookies = [], string $path = '/admin/inline/content', string $method = 'POST', array $query = []): Request
    {
        return Request::fromInput(['REQUEST_METHOD' => $method, 'REQUEST_URI' => $path, 'HTTPS' => 'on'], $query,
            ['mode' => 'context'], $cookies, array_replace(['Host' => 'inline.example.test', 'Origin' => 'https://inline.example.test', 'Content-Type' => 'application/x-www-form-urlencoded'], $headers));
    }
    private function runtime(FormsFixture $fixture, WebAdminConfig $config): WebAdminHttpRuntime
    {
        $tables = WebAdminTableNames::fromPdo($fixture->pdo, 'wa_');
        return new WebAdminHttpRuntime($config,
            new WebAdminAuthenticationService(new WebAdminAuthenticationRepository($fixture->pdo, $tables), $config, $fixture->securityKey, $fixture->clock, new RandomUuidV4Generator()),
            new WebAdminAuthorizationService($fixture->pdo, $tables, $fixture->clock));
    }
    private function factory(?WebAdminHttpRuntime $runtime = null): WebAdminHttpRuntimeFactoryInterface
    {
        return new class($runtime) implements WebAdminHttpRuntimeFactoryInterface {
            public int $calls = 0;
            public function __construct(private readonly ?WebAdminHttpRuntime $runtime) {}
            public function create(ModuleRuntimeContext $context, WebAdminConfig $config): WebAdminHttpRuntime
            {
                $this->calls++;
                return $this->runtime ?? throw new RuntimeException('Factory must not run.');
            }
        };
    }
    private function adapter(array $overrides = []): void
    {
        $class = 'InlineFixtureH' . bin2hex(random_bytes(5));
        $settings = array_replace(['capability' => 'webadmin.users.capabilities.manage', 'handler_file' => 'app/handler.php', 'handler_class' => $class], $overrides);
        file_put_contents($this->root . '/App/config/webadmin-inline.php', '<?php $GLOBALS["inline_configuration_loaded"]++; return ' . var_export($settings, true) . ';');
        file_put_contents($this->root . '/App/app/handler.php', '<?php $GLOBALS["inline_adapter_loaded"]++; final class ' . $class . ' implements \\App\\Core\\WebAdmin\\Http\\WebAdminInlineContentHandlerInterface {
            public function handleInline(\\App\\Core\\Http\\Request $request, string $projectRoot, array $environment, \\App\\Core\\WebAdmin\\Http\\WebAdminHttpRuntime $runtime): \\App\\Core\\Http\\Response {
                $GLOBALS["inline_runtime_id"] = spl_object_id($runtime);
                return new \\App\\Core\\Http\\Response(200, "{\\"ok\\":true,\\"owner\\":\\"fixture\\"}", ["Cache-Control"=>"public", "Content-Type"=>"text/html"]);
            }
        }');
    }
    public function testAnonymousMalformedAndForeignRequestsNeverLoadFactoryOrProjectPhp(): void
    {
        $this->adapter(); $factory = $this->factory();
        $dispatcher = new WebAdminInlineContentDispatcher($factory);
        $context = new ModuleRuntimeContext($this->root, $this->environment); $config = WebAdminConfig::defaults();
        foreach ([[$this->request(), 401], [$this->request([], [$config->cookieName() => 'malformed']), 401],
            [$this->request(['Origin' => 'https://foreign.test']), 403], [$this->request(['Content-Type' => 'application/json']), 403],
            [$this->request([], [], '/outside/inline/content'), 403], [$this->request([], [], '/admin/inline/content', 'GET'), 403],
            [$this->request([], [], '/admin/inline/content', 'POST', ['handler' => 'x']), 403],
            [$this->request(['Sec-Fetch-Site' => 'cross-site']), 403]] as [$request, $status]) {
            $response = $dispatcher->handle($request, $context, $config);
            self::assertSame($status, $response->status()); self::assertStringContainsString('no-store', $response->headers()['Cache-Control']);
            self::assertArrayNotHasKey('Set-Cookie', $response->headers());
        }
        self::assertSame(0, $factory->calls); self::assertSame(0, $GLOBALS['inline_adapter_loaded']); self::assertSame(0, $GLOBALS['inline_configuration_loaded']);
    }
    public function testAuthorizedOptInUsesExactlyOneNativeRuntimeAndAClosedPrivateResponse(): void
    {
        $this->adapter(); $fixture = new FormsFixture(); $config = WebAdminConfig::defaults();
        $runtime = $this->runtime($fixture, $config); $factory = $this->factory($runtime);
        $response = (new WebAdminInlineContentDispatcher($factory))->handle($this->request([], [$config->cookieName() => $fixture->sid]), new ModuleRuntimeContext($this->root, $this->environment), $config);
        self::assertSame(200, $response->status()); self::assertSame(['ok' => true, 'owner' => 'fixture'], json_decode($response->body(), true));
        self::assertSame(1, $factory->calls); self::assertSame(1, $GLOBALS['inline_adapter_loaded']);
        self::assertSame(spl_object_id($runtime), $GLOBALS['inline_runtime_id']);
        self::assertSame('private, no-store', $response->headers()['Cache-Control']);
        self::assertSame('application/json; charset=utf-8', $response->headers()['Content-Type']);
        self::assertSame('noindex, nofollow', $response->headers()['X-Robots-Tag']);
        self::assertSame('Cookie, Accept', $response->headers()['Vary']);
    }
    public function testRevokedPermissionAndInvalidConfigurationNeverExecuteAdapter(): void
    {
        $fixture = new FormsFixture(); $config = WebAdminConfig::defaults();
        $context = new ModuleRuntimeContext($this->root, $this->environment); $request = $this->request([], [$config->cookieName() => $fixture->sid]);
        foreach ([['capability' => 'fixture.no.permission'], ['handler_file' => '../handler.php'], ['handler_file' => 'app/../../handler.php'], ['handler_file' => '/absolute.php'], ['handler_class' => 'stdClass'], ['unknown' => true]] as $settings) {
            $this->adapter($settings);
            $response = (new WebAdminInlineContentDispatcher($this->factory($this->runtime($fixture, $config))))->handle($request, $context, $config);
            self::assertContains($response->status(), [403, 503]);
        }
        self::assertSame(0, $GLOBALS['inline_adapter_loaded']);
        $this->adapter(); $fixture->pdo->exec('DELETE FROM wa_user_roles WHERE user_id=1');
        $response = (new WebAdminInlineContentDispatcher($this->factory($this->runtime($fixture, $config))))->handle($request, $context, $config);
        self::assertSame(403, $response->status());self::assertSame(0, $GLOBALS['inline_adapter_loaded']);
    }
    public function testNativeRouteRespectsCustomAdminPrefixAndRejectsGuestsWithoutFactory(): void
    {
        $factory = $this->factory(); $provider = new WebAdminRouteProvider(runtimeFactory: $factory);
        $this->fs->mkdir(dirname($this->root . '/' . WebAdminConfig::PROJECT_CONFIG_PATH));
        file_put_contents($this->root . '/' . WebAdminConfig::PROJECT_CONFIG_PATH, "<?php return ['path'=>'/backoffice'];");
        $routes = new ModuleRouteCollection();$provider->registerRoutes($routes,new ModuleRuntimeContext($this->root,$this->environment));
        $response = $routes->dispatch($this->request([], [], '/backoffice/inline/content'));
        self::assertSame(401, $response?->status()); self::assertSame(0, $factory->calls);
        self::assertSame(405, $routes->dispatch($this->request([], [], '/backoffice/inline/content', 'GET'))?->status());
        self::assertNull($routes->dispatch($this->request()));
    }
    public function testLoopbackDevelopmentUsesItsNativeNamespacedAdminCookie(): void
    {
        $this->adapter(); $fixture = new FormsFixture(); $projectId = str_repeat('a', 24);
        $config = WebAdminConfig::defaults($projectId);
        $environment = ['RAIZ' => 'http://localhost:1309', 'DEV_MODE' => '1', 'LIQUIDSTACK_DEV_PROJECT_ID' => $projectId];
        $context = new ModuleRuntimeContext($this->root, $environment);
        $request = Request::fromInput(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/inline/content', 'REMOTE_ADDR' => '127.0.0.1'], [],
            ['mode' => 'context'], [$config->cookieName() => $fixture->sid], ['Host' => 'localhost:1309', 'Origin' => 'http://localhost:1309', 'Content-Type' => 'application/x-www-form-urlencoded']);
        $factory = $this->factory($this->runtime($fixture, $config));
        $response = (new WebAdminInlineContentDispatcher($factory))->handle($request, $context, $config);
        self::assertSame(200, $response->status()); self::assertSame(1, $factory->calls);
        self::assertNotSame('LS_WEBADMIN_SID', $config->cookieName());
        self::assertArrayNotHasKey('Set-Cookie', $response->headers());
    }
    public function testUnexpectedConfigurationOutputIsNeverExposed(): void
    {
        $this->adapter();$fixture = new FormsFixture();$config = WebAdminConfig::defaults();
        $filename = $this->root . '/App/config/webadmin-inline.php';
        $source = file_get_contents($filename);
        file_put_contents($filename, str_replace('<?php', '<?php echo "PRIVATE FIXTURE OUTPUT";', $source));
        $response = (new WebAdminInlineContentDispatcher($this->factory($this->runtime($fixture, $config))))->handle(
            $this->request([], [$config->cookieName() => $fixture->sid]), new ModuleRuntimeContext($this->root, $this->environment), $config);
        self::assertSame(503, $response->status());self::assertStringNotContainsString('PRIVATE FIXTURE OUTPUT', $response->body());
        self::assertSame(['ok', 'message'], array_keys(json_decode($response->body(), true)));
        self::assertSame(0, $GLOBALS['inline_adapter_loaded']);
    }
}
