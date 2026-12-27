<?php
declare(strict_types=1);
namespace Tests\Accounts;

use App\Core\Accounts\AccountsService;
use App\Core\Accounts\Configuration\{AccountsConfig,AccountsConfigLoader};
use App\Core\Accounts\Http\AccountsProviderContext;
use App\Core\Accounts\Domain\{AccountPrincipal,AccountsPolicy,AdmissionProvider,Admission,MailDelivery,ResetMessage};
use App\Core\Accounts\Http\{AccountsAuthHtmlRenderer,AccountsCookieFactory,AccountsDownloadFile,AccountsFileLocator,AccountsFileResponder,AccountsHttpController,AccountsHttpRuntime,AccountsHttpRuntimeFactoryInterface,AccountsPageBootstrap,AccountsPageState,AccountsProjectLoader,AccountsRequestPolicy};
use App\Core\Accounts\Persistence\AccountsRepository;
use App\Core\Accounts\Security\LocalCredentialVerifier;
use App\Core\Accounts\Support\Clock;
use App\Core\Environment\ProjectRuntimeProfile;
use App\Core\Http\{Request,Response};
use App\Core\Modules\Accounts\{AccountsMigrationProvider,AccountsRouteProvider};
use App\Core\Modules\Accounts\AccountsAdminRouteProvider;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\Migrations\{ConfiguredMigrationScopeFactory,MigrationCatalog};
use App\Core\Routing\ModuleRouteCollection;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class AccountsHttpClock implements Clock
{
    public int $timestamp;
    public function __construct() { $this->timestamp = time(); }
    public function now(): DateTimeImmutable { return new DateTimeImmutable('@' . $this->timestamp); }
}
final class AccountsHttpMail implements MailDelivery
{
    public array $messages = [];
    public function deliver(ResetMessage $message): void { $this->messages[] = $message; }
}
final class AccountsHttpAdmission implements AdmissionProvider
{
    public int $calls = 0;
    public function admit(string $canonicalEmail): ?Admission { $this->calls++; return null; }
}
final class AccountsHttpTest extends TestCase
{
    private string $root;
    private PDO $pdo;
    private AccountsRepository $repository;
    private AccountsService $service;
    private AccountsHttpClock $clock;
    private AccountsHttpMail $mail;
    private AccountsHttpAdmission $admission;
    private AccountsConfig $config;
    private AccountsHttpRuntime $runtime;
    private AccountsHttpRuntimeFactoryInterface $factory;
    private array $environment = ['RAIZ' => 'https://portal.example.invalid', 'DEV_MODE' => 'false'];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/ls-accounts-http-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/App/config/modules', 0777, true);
        mkdir($this->root . '/App/app', 0777, true);
        $paths = [
            'es' => ['home' => '/area-socio/', 'login' => '/area-socio/acceso/', 'recover' => '/area-socio/recuperar-acceso/', 'reset' => '/area-socio/restablecer-contrasena/', 'documents' => '/area-socio/documentos-club/', 'communications' => '/area-socio/comunicados-socios/'],
            'eu' => ['home' => '/eu/bazkide-gunea/', 'login' => '/eu/bazkide-gunea/sarbidea/', 'recover' => '/eu/bazkide-gunea/sarbidea-berreskuratu/', 'reset' => '/eu/bazkide-gunea/pasahitza-berrezarri/', 'documents' => '/eu/bazkide-gunea/klubeko-dokumentuak/', 'communications' => '/eu/bazkide-gunea/oharrak-bazkideentzat/'],
        ];
        file_put_contents($this->root . '/App/config/modules/accounts.php', '<?php return ' . var_export(['public_paths' => $paths], true) . ';');
        $this->config = new AccountsConfig(publicPaths: $paths);
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('PRAGMA foreign_keys=ON');
        $scope = MigrationScope::forTablePrefix('accounts', 'ls_accounts_');
        foreach (AccountsMigrationProvider::migrations() as $migration) foreach ($migration->statementsFor('sqlite', $scope) as $sql) $this->pdo->exec($sql);
        $this->repository = new AccountsRepository($this->pdo);
        $this->clock = new AccountsHttpClock(); $this->mail = new AccountsHttpMail();
        $this->admission = new AccountsHttpAdmission();
        $this->service = new AccountsService($this->repository, new LocalCredentialVerifier(), $this->admission, $this->mail, new AccountsPolicy(str_repeat('h', 32)), $this->clock);
        $this->buildRuntime();
    }
    private function buildRuntime(): void
    {
        $this->runtime = new AccountsHttpRuntime($this->config, $this->service, ProjectRuntimeProfile::fromEnvironment($this->environment), $this->root);
        $runtime = $this->runtime;
        $this->factory = new class($runtime) implements AccountsHttpRuntimeFactoryInterface {
            public int $calls = 0;
            public function __construct(private AccountsHttpRuntime $runtime) {}
            public function create(ModuleRuntimeContext $context, AccountsConfig $config): AccountsHttpRuntime { $this->calls++; return $this->runtime; }
        };
    }
    protected function tearDown(): void
    {
        $temp = realpath(sys_get_temp_dir()); $root = realpath($this->root);
        if ($temp !== false && $root !== false && dirname($root) === $temp && str_starts_with(basename($root), 'ls-accounts-http-')) $this->removeFixture($root);
    }
    private function removeFixture(string $path): void
    {
        foreach (new \DirectoryIterator($path) as $entry) if (!$entry->isDot()) {
            if ($entry->isDir() && !$entry->isLink()) $this->removeFixture($entry->getPathname()); else unlink($entry->getPathname());
        }
        rmdir($path);
    }
    private function request(string $method, string $path, array $form = [], array $cookies = [], array $query = [], array $headers = []): Request
    {
        return Request::fromInput(['REQUEST_METHOD' => $method, 'REQUEST_URI' => $path, 'HTTPS' => 'on', 'HTTP_HOST' => 'portal.example.invalid', 'REMOTE_ADDR' => '127.0.0.1'], $query, $form, $cookies, $headers + ($method === 'POST' ? ['content-type' => 'application/x-www-form-urlencoded', 'origin' => 'https://portal.example.invalid'] : []), $method === 'POST' ? http_build_query($form) : '');
    }
    private function controller(): AccountsHttpController { return new AccountsHttpController($this->runtime); }
    private function routes(?AccountsHttpRuntimeFactoryInterface $factory = null, ?ModuleRuntimeContext $context = null): ModuleRouteCollection
    {
        $routes = new ModuleRouteCollection();
        (new AccountsRouteProvider($factory ?? $this->factory))->registerRoutes($routes, $context ?? new ModuleRuntimeContext($this->root, $this->environment));
        return $routes;
    }
    private function databaseSnapshot(): string
    {
        $snapshot = [];
        foreach (array_merge(\App\Core\Accounts\Persistence\AccountsTableNames::TABLES, \App\Core\Accounts\Persistence\AccountsTableNames::OPTIONAL_TABLES) as $table) {
            $snapshot[$table] = $this->pdo->query('SELECT * FROM ls_accounts_' . $table . ' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC);
        }
        return json_encode($snapshot, JSON_THROW_ON_ERROR);
    }
    private function assertPrivateContextResponse(Response $response, int $status = 200): void
    {
        self::assertSame($status, $response->status());
        self::assertSame([], $response->headerValues('Set-Cookie'));
        self::assertSame('private, no-store, max-age=0', $response->headers()['Cache-Control']);
        self::assertSame('Cookie, Accept', $response->headers()['Vary']);
        self::assertStringContainsString('noindex', $response->headers()['X-Robots-Tag']);
    }
    private function provision(array $permissions = ['portal']): void
    {
        $this->repository->provision('11111111-1111-4111-8111-111111111111', 'member@example.invalid', 'Test Member', (new LocalCredentialVerifier())->hash('ValidPassword!42'), $permissions, $this->clock->timestamp);
    }
    private function login(): \App\Core\Accounts\Domain\AccountsSession
    {
        $pre = $this->service->beginSession('127.0.0.1');
        return $this->service->login($pre->token(), $pre->csrfToken(), 'member@example.invalid', 'ValidPassword!42', '127.0.0.1');
    }
    private function bootstrap(string $kind, string $path, string $method = 'GET', array $cookies = [], array $query = []): AccountsPageState|Response
    {
        return (new AccountsPageBootstrap($this->factory))->prepare(new ModuleRuntimeContext($this->root, $this->environment), $this->request($method, $path, cookies: $cookies, query: $query), $kind);
    }
    public function testLogoutFromPublicShellUsesSeparateReadOnlyForm(): void
    {
        $path = '/_liquidstack/accounts/logout-form';
        $routes = $this->routes();
        $headers = ['x-liquidstack-locale' => 'eu', 'sec-fetch-site' => 'same-origin'];
        $this->assertPrivateContextResponse($routes->dispatch($this->request('GET', $path, headers: $headers)), 401);
        $this->provision();
        $session = $this->login();
        $cookie = [$this->config->cookieName() => $session->token()];
        $before = $this->databaseSnapshot();
        foreach ([[], ['x-liquidstack-locale' => 'zz'], ['origin' => 'https://other.invalid'] + $headers,
            ['sec-fetch-site' => 'cross-site'] + $headers] as $wrong) {
            $this->assertPrivateContextResponse($routes->dispatch($this->request('GET', $path, cookies: $cookie, headers: $wrong)), 400);
        }
        $response = $routes->dispatch($this->request('GET', $path, cookies: $cookie, headers: $headers));
        $this->assertPrivateContextResponse($response);
        self::assertStringContainsString('Amaitu saioa', $response->body());
        self::assertStringContainsString($session->csrfToken(), $response->body());
        self::assertStringNotContainsString($session->token(), $response->body());
        self::assertStringNotContainsString('member@example.invalid', $response->body());
        self::assertSame('', $routes->dispatch($this->request('HEAD', $path, cookies: $cookie, headers: $headers))->body());
        self::assertSame($before, $this->databaseSnapshot());
        $this->service->logout($session->token(), $session->csrfToken());
        $this->assertPrivateContextResponse($routes->dispatch($this->request('GET', $path, cookies: $cookie, headers: $headers)), 401);
    }

    public function testAuthFormUsesCanonicalResourceAndEscapesRetainedEmailWithoutPasswordEcho(): void
    {
        $page = new AccountsPageState($this->config, 'es', 'login', str_repeat('a', 64), '\"><script>alert(1)</script>', 'Mensaje <seguro>', 'error');
        $html = $page->form();
        self::assertStringContainsString('moduleFormAuthLogin02', $html);
        self::assertStringContainsString('data-accounts-form', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringNotContainsString('<script>alert', $html);
        self::assertStringNotContainsString('{email', $html);
        self::assertStringContainsString('value="' . str_repeat('a', 64) . '"', $html);
        self::assertStringContainsString('autocomplete="current-password"', $html);
        self::assertStringContainsString('maxlength="1024"', $html);
        $reset = (new AccountsPageState($this->config, 'eu', 'reset', str_repeat('a', 64)))->form();
        self::assertStringContainsString('data-auth02-password-policy', $reset);
        self::assertStringContainsString('Pasahitza', $reset);
        $unavailable = (new AccountsPageState($this->config, 'eu', 'reset', str_repeat('a', 64), canSubmit: false))->form();
        self::assertStringNotContainsString('<form', $unavailable);
        self::assertStringNotContainsString('<input', $unavailable);
        self::assertStringContainsString('href="/eu/bazkide-gunea/sarbidea-berreskuratu/"', $unavailable);
    }
    public function testAnonymousGetCreatesOnlyPreauthAndHeadCreatesNothing(): void
    {
        $head = $this->bootstrap('login', '/area-socio/acceso/', 'HEAD');
        self::assertInstanceOf(Response::class, $head); self::assertSame(200, $head->status()); self::assertSame('', $head->body());
        self::assertSame([], $head->headerValues('Set-Cookie'));
        self::assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM ls_accounts_sessions')->fetchColumn());
        $page = $this->bootstrap('login', '/area-socio/acceso/');
        self::assertInstanceOf(AccountsPageState::class, $page); self::assertSame(64, strlen($page->csrfToken()));
        self::assertNull($page->principal()); self::assertCount(1, $page->cookieHeaders());
        self::assertStringStartsWith('LS_ACCOUNTS_PREAUTH=', $page->cookieHeaders()[0]);
        self::assertStringContainsString('; Secure', $page->cookieHeaders()[0]);
        self::assertStringContainsString('; Path=/; HttpOnly; SameSite=Lax', $page->cookieHeaders()[0]);
        self::assertStringNotContainsString('Domain=', $page->cookieHeaders()[0]);
    }
    public function testPrivatePagesDenyTechnicalPhpAndAdminCookiesAndGuardPermissions(): void
    {
        $response = $this->bootstrap('private', '/area-socio/documentos-club/', cookies: ['PHPSESSID' => 'legacy', 'LS_WEBADMIN_SID' => str_repeat('a', 43)]);
        self::assertInstanceOf(Response::class, $response); self::assertSame(303, $response->status());
        self::assertSame('/area-socio/acceso/', $response->headers()['Location']);
        $head = $this->bootstrap('private', '/area-socio/', 'HEAD'); self::assertSame([], $head->headerValues('Set-Cookie'));
        $this->provision([]); $session = $this->login();
        $denied = $this->bootstrap('private', '/area-socio/', cookies: [$this->config->cookieName() => $session->token()]);
        self::assertInstanceOf(Response::class, $denied); self::assertSame(403, $denied->status());
    }
    public function testAuthenticatedHeadDoesNotTouchSessionButGetProducesPrivateVm(): void
    {
        $this->provision(); $session = $this->login(); $this->clock->timestamp += 100;
        $before = $this->pdo->query('SELECT last_seen_at FROM ls_accounts_sessions WHERE account_id IS NOT NULL')->fetchColumn();
        $head = $this->bootstrap('private', '/eu/bazkide-gunea/', 'HEAD', [$this->config->cookieName() => $session->token()]);
        self::assertSame(200, $head->status()); self::assertSame([], $head->headerValues('Set-Cookie'));
        self::assertSame($before, $this->pdo->query('SELECT last_seen_at FROM ls_accounts_sessions WHERE account_id IS NOT NULL')->fetchColumn());
        $page = $this->bootstrap('private', '/eu/bazkide-gunea/', cookies: [$this->config->cookieName() => $session->token()]);
        self::assertInstanceOf(AccountsPageState::class, $page); self::assertSame('eu', $page->locale());
        self::assertSame('member@example.invalid', $page->principal()->email());
        self::assertSame('/_liquidstack/accounts/logout', $page->path('logout'));
        self::assertSame($this->clock->timestamp, (int)$this->pdo->query('SELECT last_seen_at FROM ls_accounts_sessions WHERE account_id IS NOT NULL')->fetchColumn());
    }
    public function testLoginHasNative303OrTypedJsonAndDoesNotUsePhpIdentity(): void
    {
        $this->provision(); $pre = $this->service->beginSession('127.0.0.1');
        $request = $this->request('POST', '/_liquidstack/accounts/login', ['locale' => 'eu', 'csrf' => $pre->csrfToken(), 'email' => 'member@example.invalid', 'password' => 'ValidPassword!42'], [$this->config->preAuthenticationCookieName() => $pre->token()], headers: ['accept' => 'application/json']);
        $response = $this->controller()->handle('login', $request);
        self::assertSame(200, $response->status()); $data = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($data['ok']); self::assertSame('/eu/bazkide-gunea/', $data['redirect_url']);
        self::assertCount(3, $response->headerValues('Set-Cookie'));
        self::assertStringContainsString('SameSite=Strict; Secure', $response->headerValues('Set-Cookie')[0]);
        self::assertStringNotContainsString('PHPSESSID', implode(' ', $response->headerValues('Set-Cookie')));
        self::assertNull($this->service->preAuthenticationSession($pre->token()));
        $pre = $this->service->beginSession('127.0.0.1');
        $response = $this->controller()->handle('login', $this->request('POST', '/_liquidstack/accounts/login', ['locale' => 'es', 'csrf' => $pre->csrfToken(), 'email' => 'member@example.invalid', 'password' => 'ValidPassword!42'], [$this->config->preAuthenticationCookieName() => $pre->token()]));
        self::assertSame(303, $response->status()); self::assertSame('/area-socio/', $response->headers()['Location']);
    }
    public function testSsrInvalidCredentialsKeepsEmailButNeverPasswordAndIsPrivate(): void
    {
        $pre = $this->service->beginSession('127.0.0.1');
        $response = $this->controller()->handle('login', $this->request('POST', '/_liquidstack/accounts/login', ['locale' => 'es', 'csrf' => $pre->csrfToken(), 'email' => 'missing@example.invalid', 'password' => 'WrongUniqueSecret!42'], [$this->config->preAuthenticationCookieName() => $pre->token()]));
        self::assertSame(401, $response->status()); self::assertStringContainsString('value="missing@example.invalid"', $response->body());
        self::assertStringNotContainsString('WrongUniqueSecret', $response->body());
        self::assertSame('private, no-store, max-age=0', $response->headers()['Cache-Control']);
        self::assertSame('same-origin', $response->headers()['Referrer-Policy']); self::assertStringContainsString('noindex', $response->headers()['X-Robots-Tag']);
    }
    public function testExpiredPreauthReturns403NewCsrfAndKeepsInputsForFetch(): void
    {
        $response = $this->controller()->handle('login', $this->request('POST', '/_liquidstack/accounts/login', ['locale' => 'es', 'csrf' => str_repeat('0', 64), 'email' => 'member@example.invalid', 'password' => 'Unknown!42'], headers: ['accept' => 'application/json']));
        self::assertSame(403, $response->status()); $data = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('csrf', $data['code']); self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $data['csrf_token']);
        self::assertCount(1, $response->headerValues('Set-Cookie'));
    }
    public function testRecoverUnknownAddressIsGenericAndUsesLocalizedCleanRedirect(): void
    {
        $pre = $this->service->beginSession('127.0.0.1');
        $response = $this->controller()->handle('recover', $this->request('POST', '/_liquidstack/accounts/recover', ['locale' => 'eu', 'csrf' => $pre->csrfToken(), 'email' => 'missing@example.invalid'], [$this->config->preAuthenticationCookieName() => $pre->token()]));
        self::assertSame(303, $response->status()); self::assertSame('/eu/bazkide-gunea/sarbidea/?status=requested', $response->headers()['Location']);
        self::assertSame([], $this->mail->messages); self::assertSame([], $response->headerValues('Set-Cookie'));
        $page = $this->bootstrap('login', '/eu/bazkide-gunea/sarbidea/', query: ['status' => 'requested']);
        self::assertInstanceOf(AccountsPageState::class, $page); self::assertStringContainsString('argibideak', $page->feedback());
    }
    public function testResetHandoffStripsTokenWithoutConsumptionAndPostRequiresActionCookie(): void
    {
        $this->provision(); $pre = $this->service->beginSession('127.0.0.1');
        $this->service->requestPasswordReset($pre->token(), $pre->csrfToken(), 'member@example.invalid', '127.0.0.1', 'es');
        $token = $this->mail->messages[0]->token();
        $head = $this->bootstrap('reset', '/area-socio/restablecer-contrasena/', 'HEAD', query: ['token' => $token]);
        self::assertSame([], $head->headerValues('Set-Cookie')); self::assertTrue($this->service->resetTokenIsValid($token));
        $handoff = $this->bootstrap('reset', '/area-socio/restablecer-contrasena/', query: ['token' => $token]);
        self::assertSame(303, $handoff->status()); self::assertSame('/area-socio/restablecer-contrasena/', $handoff->headers()['Location']);
        self::assertStringContainsString('LS_ACCOUNTS_ACTION=' . $token, $handoff->headerValues('Set-Cookie')[0]);
        self::assertSame('', $handoff->body()); self::assertTrue($this->service->resetTokenIsValid($token));
        $page = $this->bootstrap('reset', '/area-socio/restablecer-contrasena/', cookies: [$this->config->actionCookieName() => $token, $this->config->preAuthenticationCookieName() => $pre->token()]);
        self::assertInstanceOf(AccountsPageState::class, $page); self::assertTrue($page->canSubmit()); self::assertStringNotContainsString($token, $page->form());
        $response = $this->controller()->handle('reset', $this->request('POST', '/_liquidstack/accounts/reset', ['locale' => 'es', 'csrf' => $pre->csrfToken(), 'password' => 'ChangedPassword!42', 'password_confirmation' => 'ChangedPassword!42'], [$this->config->preAuthenticationCookieName() => $pre->token(), $this->config->actionCookieName() => $token]));
        self::assertSame(303, $response->status()); self::assertSame('/area-socio/acceso/?status=reset', $response->headers()['Location']);
        self::assertFalse($this->service->resetTokenIsValid($token));
        foreach ($response->headerValues('Set-Cookie') as $cookie) self::assertStringContainsString('Max-Age=0', $cookie);
    }
    public function testInvitationActivationRequiresExplicitCurrentAcceptanceAndNeverRepeatsOnRecovery(): void
    {
        $es = ['prefix' => 'Acepto las', 'terms_label' => 'condiciones de uso', 'terms_url' => '/uso/#familias', 'between' => 'y he leído la',
            'privacy_label' => 'información de privacidad', 'privacy_url' => '/privacidad/#familias', 'suffix' => '.'];
        $eu = ['prefix' => '', 'terms_label' => 'Erabilera-baldintzak', 'terms_url' => '/eu/erabilera/#familiak', 'between' => 'onartzen ditut eta',
            'privacy_label' => 'pribatutasunari buruzko informazioa', 'privacy_url' => '/eu/pribatutasuna/#familiak', 'suffix' => ' irakurri dut.'];
        $settings = ['public_paths' => ['es' => $this->config->publicPaths('es'), 'eu' => $this->config->publicPaths('eu')],
            'registration_mode' => 'invitation', 'acceptance_version' => 'v2', 'acceptance' => ['es' => $es, 'eu' => $eu]];
        file_put_contents($this->root . '/' . AccountsConfig::PROJECT_CONFIG_PATH, '<?php return ' . var_export($settings, true) . ';');
        $this->config = (new AccountsConfigLoader())->load($this->root);
        $env = [AccountsConfig::SECURITY_KEY_ENV => rtrim(base64_encode(str_repeat('h', 32)), '=')];
        $policy = (new AccountsProjectLoader())->policy(new AccountsProviderContext($this->root, $env, $this->config));
        self::assertTrue($policy->invitationOnly);
        self::assertSame('v2', $policy->acceptanceVersion);
        $this->service = new AccountsService($this->repository, new LocalCredentialVerifier(), $this->admission, $this->mail, $policy, $this->clock);
        $this->buildRuntime();
        $routes = $this->routes();
        $pre = $this->service->beginSession('127.0.0.1');
        $this->service->requestPasswordReset($pre->token(), $pre->csrfToken(), 'uninvited@example.invalid', '127.0.0.1');
        self::assertSame(0, $this->admission->calls);
        self::assertSame([], $this->mail->messages);
        $this->service->invite('guest@example.invalid', 'eu', ['portal'], static fn() => null, 'Office only');
        $token = $this->mail->messages[0]->token();
        $cookies = [$this->config->preAuthenticationCookieName() => $pre->token(), $this->config->actionCookieName() => $token];
        foreach (['es' => $es, 'eu' => $eu] as $locale => $copy) {
            $page = $this->bootstrap('reset', $this->config->publicPath($locale, 'reset'), cookies: $cookies);
            self::assertInstanceOf(AccountsPageState::class, $page);
            $html = $page->form();
            self::assertSame(1, substr_count($html, 'type="checkbox" name="accepted" value="1" autocomplete="off" required'));
            self::assertStringContainsString('name="acceptance_version" value="v2"', $html);
            self::assertStringNotContainsString(' checked', $html);
            self::assertStringNotContainsString('Office only', $html);
            self::assertStringNotContainsString($token, $html);
            foreach (['terms', 'privacy'] as $name) {
                self::assertStringContainsString('href="' . $copy[$name . '_url'] . '" target="_blank" rel="noopener noreferrer">' . $copy[$name . '_label'] . '</a>', $html);
            }
        }
        $path = $this->config->backendPath() . '/reset';
        $fields = ['locale' => 'eu', 'csrf' => $pre->csrfToken(), 'password' => 'ValidPassword!42', 'password_confirmation' => 'ValidPassword!42', 'acceptance_version' => 'v2'];
        $post = fn(array $form, bool $json = false) => $routes->dispatch($this->request('POST', $path, $form, $cookies, headers: $json ? ['accept' => 'application/json'] : []));
        self::assertSame(400, $post(['accepted' => 'yes'] + $fields)->status());
        self::assertSame(400, $post(['accepted' => ['1']] + $fields)->status());
        self::assertSame(400, $post(['acceptance_version' => '<tag>'] + $fields)->status());
        self::assertSame(403, $post(['csrf' => 'wrong', 'accepted' => '1'] + $fields)->status());
        $missing = $post($fields);
        self::assertSame(422, $missing->status());
        self::assertStringContainsString('markatu laukia', $missing->body());
        self::assertStringContainsString('name="accepted"', $missing->body());
        self::assertStringNotContainsString($fields['password'], $missing->body());
        $stale = $post(['accepted' => '1', 'acceptance_version' => 'v1'] + $fields, true);
        self::assertSame(422, $stale->status());
        self::assertSame('acceptanceRequired', json_decode($stale->body(), true, flags: JSON_THROW_ON_ERROR)['code']);
        self::assertStringContainsString('Eguneratu orria', $stale->body());
        self::assertTrue($this->service->resetTokenIsValid($token));
        self::assertSame('pending', $this->repository->credentialByEmail('guest@example.invalid')['status']);
        $accepted = $post(['accepted' => '1'] + $fields, true);
        self::assertSame(200, $accepted->status());
        self::assertSame($this->config->publicPath('eu', 'login') . '?status=reset', json_decode($accepted->body(), true)['redirect_url']);
        self::assertFalse($this->service->resetTokenIsValid($token));
        $this->service->requestPasswordReset($pre->token(), $pre->csrfToken(), 'guest@example.invalid', '127.0.0.1');
        $cookies[$this->config->actionCookieName()] = $this->mail->messages[1]->token();
        $reset = $this->bootstrap('reset', $this->config->publicPath('eu', 'reset'), cookies: $cookies);
        self::assertInstanceOf(AccountsPageState::class, $reset);
        self::assertStringNotContainsString('name="accepted"', $reset->form());
        self::assertStringNotContainsString('name="acceptance_version"', $reset->form());
        unset($fields['acceptance_version']);
        self::assertSame(303, $routes->dispatch($this->request('POST', $path, $fields, $cookies))->status());
    }
    public function testInvalidResetIsNonSubmittableAndDoesNotEchoToken(): void
    {
        $token = str_repeat('x', 43);
        $response = $this->bootstrap('reset', '/area-socio/restablecer-contrasena/', query: ['token' => $token]);
        self::assertSame('/area-socio/restablecer-contrasena/?status=invalid', $response->headers()['Location']);
        self::assertStringNotContainsString($token, $response->body());
        $page = $this->bootstrap('reset', '/area-socio/restablecer-contrasena/');
        self::assertInstanceOf(AccountsPageState::class, $page); self::assertFalse($page->canSubmit());
        self::assertStringNotContainsString('<form', $page->form());
        self::assertStringNotContainsString('<input', $page->form());
        self::assertStringContainsString('href="/area-socio/recuperar-acceso/"', $page->form());
    }
    private function passwordChangeFields(string $csrf): array
    {
        return [
            'locale' => 'eu', 'csrf' => $csrf, 'current_password' => 'ValidPassword!42',
            'password' => 'UpdatedPass!73', 'password_confirmation' => 'UpdatedPass!73',
        ];
    }

    public function testPasswordChangeUsesAuth02AndRevokesSessionsAndOutstandingLinks(): void
    {
        $this->provision();
        $session = $this->login();
        $other = $this->login();
        $cookies = [$this->config->cookieName() => $session->token()];
        $pre = $this->service->beginSession('127.0.0.1');
        $this->service->requestPasswordReset($pre->token(), $pre->csrfToken(), 'member@example.invalid', '127.0.0.1');
        $link = $this->mail->messages[0]->token();
        self::assertTrue($this->service->resetTokenIsValid($link));
        $page = $this->bootstrap('private', $this->config->publicPath('eu', 'home'), cookies: $cookies);
        self::assertInstanceOf(AccountsPageState::class, $page);
        $html = $page->passwordChangeForm();
        self::assertSame('', (new AccountsPageState($this->config, 'eu', 'login'))->passwordChangeForm());
        self::assertStringContainsString('moduleFormAuthPassword02', $html);
        self::assertStringContainsString('data-accounts-form', $html);
        self::assertStringContainsString('Oraingo pasahitza', $html);
        self::assertStringContainsString('autocomplete="current-password"', $html);
        self::assertSame(2, substr_count($html, 'autocomplete="new-password"'));
        self::assertSame(3, substr_count($html, 'type="password" maxlength="1024"'));
        self::assertSame(6, substr_count($html, 'data-auth02-rule='));
        self::assertStringContainsString('value="' . $session->csrfToken() . '"', $html);
        self::assertStringContainsString('action="/_liquidstack/accounts/change-password"', $html);
        self::assertDoesNotMatchRegularExpression('/\{[a-zA-Z0-9-]+\}/', $html);
        $response = $this->routes()->dispatch($this->request('POST', $page->path('change-password'), $this->passwordChangeFields($page->csrfToken()), $cookies));
        self::assertSame(303, $response->status());
        self::assertSame([$this->config->publicPath('eu', 'login') . '?status=reset'], $response->headerValues('Location'));
        self::assertCount(3, $response->headerValues('Set-Cookie'));
        foreach ($response->headerValues('Set-Cookie') as $cookie) {
            self::assertStringStartsWith('LS_ACCOUNTS_', $cookie);
            self::assertStringContainsString('Max-Age=0', $cookie);
        }
        self::assertNull($this->service->sessionReadonly($session->token()));
        self::assertNull($this->service->sessionReadonly($other->token()));
        self::assertFalse($this->service->resetTokenIsValid($link));
        self::assertCount(1, $this->mail->messages);
        $fresh = $this->service->login($pre->token(), $pre->csrfToken(), 'member@example.invalid', 'UpdatedPass!73', '127.0.0.1');
        self::assertTrue($fresh->isAuthenticated());
        $this->expectException(\App\Core\Accounts\Domain\InvalidCredentials::class);
        $this->login();
    }

    public function testPasswordChangeChecksSessionAndCurrentPasswordWithoutCreatingPreauth(): void
    {
        $this->provision();
        $session = $this->login();
        $path = '/_liquidstack/accounts/change-password';
        $routes = $this->routes();
        $cookies = [$this->config->cookieName() => $session->token()];
        $fields = $this->passwordChangeFields($session->csrfToken());
        $backup = $this->databaseSnapshot();
        foreach ([['LS_WEBADMIN_SID' => $session->token()], []] as $wrong) {
            $denied = $routes->dispatch($this->request('POST', $path, $fields, $wrong));
            self::assertSame(403, $denied->status());
            self::assertStringNotContainsString('type="password"', $denied->body());
            self::assertSame([], $denied->headerValues('Set-Cookie'));
        }
        $denied = $routes->dispatch($this->request('POST', $path, ['csrf' => str_repeat('z', 64)] + $fields, $cookies));
        self::assertSame(403, $denied->status());
        self::assertSame($backup, $this->databaseSnapshot());
        foreach ([
            [['current_password' => 'Incorrect!77'], 401, 'invalidCurrent'],
            [['password' => 'different'], 422, 'invalidPassword'],
            [['password' => 'short', 'password_confirmation' => 'short'], 422, 'invalidPassword'],
            [['password' => $fields['current_password'], 'password_confirmation' => $fields['current_password']], 422, 'invalidPassword'],
        ] as [$changes, $status, $code]) {
            $response = $routes->dispatch($this->request('POST', $path, $changes + $fields, $cookies, headers: ['accept' => 'application/json']));
            self::assertSame($status, $response->status());
            $data = json_decode($response->body(), true, 8, JSON_THROW_ON_ERROR);
            self::assertSame($code, $data['code']);
            self::assertNull($data['csrf_token']);
            self::assertStringNotContainsString($fields['password'], $response->body());
            self::assertSame([], $response->headerValues('Set-Cookie'));
        }
        $html = $routes->dispatch($this->request('POST', $path, ['locale' => 'es', 'current_password' => 'Incorrect!77'] + $fields, $cookies));
        self::assertSame(401, $html->status());
        self::assertStringContainsString('Comprueba tu contraseña actual', $html->body());
        self::assertStringContainsString('name="current_password"', $html->body());
        self::assertStringNotContainsString('Incorrect!77', $html->body());
        self::assertStringNotContainsString($fields['password'], $html->body());
        $blocked = $routes->dispatch($this->request('POST', $path, $fields, $cookies));
        self::assertSame(429, $blocked->status());
        self::assertSame(['900'], $blocked->headerValues('Retry-After'));
        self::assertNotNull($this->service->sessionReadonly($session->token()));
        $this->clock->timestamp += 901;
        $ok = $routes->dispatch($this->request('POST', $path, $fields, $cookies, headers: ['accept' => 'application/json']));
        self::assertSame(200, $ok->status());
        self::assertSame(['ok' => true, 'redirect_url' => $this->config->publicPath('eu', 'login') . '?status=reset'], json_decode($ok->body(), true));
    }

    public static function passwordChangeInterleavings(): iterable
    {
        yield 'session expired during hashing' => ['expired', \App\Core\Accounts\Domain\InvalidCsrf::class];
        yield 'logout while hashing' => ['logout', \App\Core\Accounts\Domain\InvalidCsrf::class];
        yield 'credential rehashed in another request' => ['rehash', \App\Core\Accounts\Domain\InvalidCredentials::class];
        yield 'session revocation cannot be committed' => ['rollback', \App\Core\Accounts\Domain\AccountsStorageException::class];
    }

    #[DataProvider('passwordChangeInterleavings')]
    public function testPasswordChangeRevalidatesInsideTransactionAndRollsBackOnFailure(string $interleaving, string $expected): void
    {
        $this->provision();
        $session = $this->login();
        $account = $this->repository->credentialByEmail('member@example.invalid');
        $proof = $this->pdo->query('SELECT * FROM ls_accounts_sessions WHERE account_id IS NOT NULL AND revoked_at IS NULL')->fetch(PDO::FETCH_ASSOC);
        $verifier = new LocalCredentialVerifier();
        $replacement = $verifier->hash('UpdatedPass!73');
        switch ($interleaving) {
            case 'expired':
                $this->clock->timestamp = (int)$proof['idle_expires_at'];
                break;
            case 'logout':
                $this->service->logout($session->token(), $session->csrfToken());
                break;
            case 'rehash':
                $this->pdo->prepare('UPDATE ls_accounts_credentials SET password_hash=? WHERE account_id=?')
                    ->execute([$verifier->hash('ValidPassword!42'), $account['id']]);
                break;
            case 'rollback':
                $this->pdo->exec("CREATE TRIGGER fail_rotation BEFORE UPDATE ON ls_accounts_sessions BEGIN SELECT RAISE(ABORT,'rollback'); END");
                break;
        }
        $before = $this->databaseSnapshot();
        $this->expectException($expected);
        try {
            $this->repository->changePassword(
                $account['id'], (int)$account['auth_version'], $account['password_hash'],
                $proof['token_hash'], $proof['csrf_hash'], $replacement, $this->clock
            );
        } finally {
            self::assertSame($before, $this->databaseSnapshot());
        }
    }

    public function testPasswordChangeRejectsOtherAccountsFieldsAndCrossOriginBeforeOpeningRuntime(): void
    {
        $routes = $this->routes();
        $path = '/_liquidstack/accounts/change-password';
        $fields = $this->passwordChangeFields(str_repeat('b', 64));
        foreach ([
            $this->request('POST', $path, $fields + ['email' => 'other@example.invalid']),
            $this->request('POST', $path, $fields, headers: ['origin' => 'https://other.example.invalid']),
            $this->request('POST', $path, ['current_password' => str_repeat('a', 1025)] + $fields),
            $this->request('POST', $path, array_diff_key($fields, ['current_password' => true])),
        ] as $request) {
            self::assertSame(400, $routes->dispatch($request)->status());
        }
        self::assertSame(405, $routes->dispatch($this->request('GET', $path))->status());
        self::assertSame(0, $this->factory->calls);
    }

    public function testLogoutRevokesSessionAndClearsOnlyAccountsCookies(): void
    {
        $this->provision(); $session = $this->login();
        $response = $this->controller()->handle('logout', $this->request('POST', '/_liquidstack/accounts/logout', ['locale' => 'es', 'csrf' => $session->csrfToken()], [$this->config->cookieName() => $session->token(), 'LS_WEBADMIN_SID' => str_repeat('z', 43)]));
        self::assertSame(303, $response->status()); self::assertNull($this->service->sessionReadonly($session->token()));
        foreach ($response->headerValues('Set-Cookie') as $cookie) { self::assertStringStartsWith('LS_ACCOUNTS_', $cookie); self::assertStringContainsString('Max-Age=0', $cookie); }
    }
    public function testPolicyAndRoutesRejectHostileRequestsBeforeRuntimeIsConstructed(): void
    {
        $routes = new ModuleRouteCollection();
        (new AccountsRouteProvider($this->factory))->registerRoutes($routes, new ModuleRuntimeContext($this->root, $this->environment));
        $good = ['locale' => 'es', 'csrf' => str_repeat('0', 64), 'email' => 'x@example.invalid', 'password' => 'invalid'];
        foreach ([
            $this->request('POST', '/_liquidstack/accounts/login', $good, headers: ['origin' => 'https://attacker.example.invalid']),
            $this->request('POST', '/_liquidstack/accounts/login', $good, headers: ['origin' => 'null']),
            $this->request('POST', '/_liquidstack/accounts/login', $good, headers: ['host' => 'wrong.example.invalid']),
            $this->request('POST', '/_liquidstack/accounts/login', $good, headers: ['sec-fetch-site' => 'cross-site']),
            $this->request('POST', '/_liquidstack/accounts/login', $good + ['return' => 'https://attacker.example.invalid']),
            $this->request('POST', '/_liquidstack/accounts/login', $good, headers: ['content-type' => 'application/json']),
            $this->request('POST', '/_liquidstack/accounts/login', array_replace($good, ['email' => ['array']])),
        ] as $request) self::assertSame(400, $routes->dispatch($request)->status());
        self::assertSame(0, $this->factory->calls);
        self::assertSame(405, $routes->dispatch($this->request('GET', '/_liquidstack/accounts/logout'))->status());
        self::assertSame(404, $routes->dispatch($this->request('GET', '/_liquidstack/accounts/unknown'))->status());
        self::assertSame(0, $this->factory->calls);
    }
    public function testPrivateFileRouteRequiresIndependentSessionAndHeadHasNoBody(): void
    {
        $routes = new ModuleRouteCollection();
        (new AccountsRouteProvider($this->factory))->registerRoutes($routes, new ModuleRuntimeContext($this->root, $this->environment));
        $response = $routes->dispatch($this->request('GET', '/_liquidstack/accounts/file', cookies: ['PHPSESSID' => 'legacy'], query: ['id' => 'pdf-safe']));
        self::assertSame(401, $response->status());
        $response = $routes->dispatch($this->request('GET', '/_liquidstack/accounts/file', query: ['id' => '../private']));
        self::assertSame(400, $response->status());
    }
    public function testGuestContextNeverConstructsRuntimeOrCreatesSessionEvenForOtherIdentityCookies(): void
    {
        $routes = $this->routes();
        $before = $this->databaseSnapshot();
        foreach ([
            [],
            ['PHPSESSID' => 'legacy', 'LS_WEBADMIN_SID' => str_repeat('a', 43), $this->config->preAuthenticationCookieName() => str_repeat('b', 43)],
            [$this->config->cookieName() => ''],
            [$this->config->cookieName() => str_repeat('a', 42)],
            [$this->config->cookieName() => str_repeat('a', 44)],
            [$this->config->cookieName() => str_repeat('a', 42) . '+'],
        ] as $cookies) {
            foreach (['GET', 'HEAD'] as $method) {
                $response = $routes->dispatch($this->request($method, '/_liquidstack/accounts/context', cookies: $cookies));
                $this->assertPrivateContextResponse($response);
                if ($method === 'HEAD') self::assertSame('', $response->body());
                else {
                    self::assertSame('application/json; charset=UTF-8', $response->headers()['Content-Type']);
                    self::assertSame(['authenticated' => false, 'permissions' => []], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
                }
            }
        }
        self::assertSame(0, $this->factory->calls);
        self::assertSame($before, $this->databaseSnapshot());
        self::assertSame(0, $this->admission->calls);
        self::assertSame([], $this->mail->messages);
    }
    public function testContextReturnsOnlyCurrentPermissionsWithoutTouchingTheAuthenticatedSession(): void
    {
        $this->provision(['portal', 'documents.read']); $session = $this->login();
        $routes = $this->routes(); $this->clock->timestamp += 100;
        $before = $this->databaseSnapshot();
        foreach (['GET', 'HEAD'] as $method) {
            $response = $routes->dispatch($this->request($method, '/_liquidstack/accounts/context', cookies: [$this->config->cookieName() => $session->token()]));
            $this->assertPrivateContextResponse($response);
            if ($method === 'HEAD') self::assertSame('', $response->body());
            else {
                self::assertSame(['authenticated' => true, 'permissions' => ['documents.read', 'portal']], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
                foreach ([$session->token(), $session->csrfToken(), 'member@example.invalid', 'Test Member', '11111111-1111-4111-8111-111111111111', 'csrf', 'roles', 'cookie'] as $secret) self::assertStringNotContainsString($secret, $response->body());
            }
        }
        self::assertSame($before, $this->databaseSnapshot());
        // A validly shaped but unknown session remains anonymous and read-only.
        $response = $routes->dispatch($this->request('GET', '/_liquidstack/accounts/context', cookies: [$this->config->cookieName() => str_repeat('z', 43)]));
        self::assertSame(['authenticated' => false, 'permissions' => []], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame($before, $this->databaseSnapshot());
        // Simulate a permission-store update in this ephemeral fixture, without
        // caching the principal from the previous context response.
        $this->pdo->exec("DELETE FROM ls_accounts_permissions WHERE permission='documents.read'");
        $this->pdo->exec("INSERT INTO ls_accounts_permissions(account_id,permission) VALUES ('11111111-1111-4111-8111-111111111111','communications.read')");
        $changed = $this->databaseSnapshot();
        $response = $routes->dispatch($this->request('GET', '/_liquidstack/accounts/context', cookies: [$this->config->cookieName() => $session->token()]));
        self::assertSame(['authenticated' => true, 'permissions' => ['communications.read', 'portal']], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame($changed, $this->databaseSnapshot());
        self::assertSame(1, $this->factory->calls);
        self::assertSame(0, $this->admission->calls); self::assertSame([], $this->mail->messages);
    }
    public function testContextDistinguishesAnAuthenticatedCustomerFromPortalAccessAndRechecksRevocation(): void
    {
        $this->provision([]); $session = $this->login(); $routes = $this->routes();
        $request = $this->request('GET', '/_liquidstack/accounts/context', cookies: [$this->config->cookieName() => $session->token()]);
        $response = $routes->dispatch($request);
        self::assertSame(['authenticated' => true, 'permissions' => []], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
        $this->service->logout($session->token(), $session->csrfToken());
        $before = $this->databaseSnapshot(); $response = $routes->dispatch($request);
        $this->assertPrivateContextResponse($response);
        self::assertSame(['authenticated' => false, 'permissions' => []], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame($before, $this->databaseSnapshot());
        self::assertSame(0, $this->admission->calls); self::assertSame([], $this->mail->messages);
    }
    public function testContextRechecksIdleExpiryAndInactiveAccountsWithoutMutatingTheirRows(): void
    {
        $this->provision(); $session = $this->login(); $routes = $this->routes();
        $this->clock->timestamp += $this->config->idleTtlSeconds();
        $before = $this->databaseSnapshot();
        $response = $routes->dispatch($this->request('GET', '/_liquidstack/accounts/context', cookies: [$this->config->cookieName() => $session->token()]));
        self::assertSame(['authenticated' => false, 'permissions' => []], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame($before, $this->databaseSnapshot());
        $session = $this->login();
        // A changed account state is read anew on every request; the context
        // operation does not reactivate it or expire browser cookies itself.
        foreach (['pending', 'suspended'] as $status) {
            $this->pdo->prepare('UPDATE ls_accounts_accounts SET status=?')->execute([$status]);
            $before = $this->databaseSnapshot();
            $response = $routes->dispatch($this->request('HEAD', '/_liquidstack/accounts/context', cookies: [$this->config->cookieName() => $session->token()]));
            $this->assertPrivateContextResponse($response); self::assertSame('', $response->body());
            self::assertSame($before, $this->databaseSnapshot());
            $response = $routes->dispatch($this->request('GET', '/_liquidstack/accounts/context', cookies: [$this->config->cookieName() => $session->token()]));
            self::assertSame(['authenticated' => false, 'permissions' => []], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
            self::assertSame($before, $this->databaseSnapshot());
        }
    }
    public function testContextRejectsHostileMethodsShapeOriginAndTransportBeforeRuntime(): void
    {
        $routes = $this->routes();
        foreach (['GET', 'HEAD'] as $method) {
            foreach ([
                $this->request($method, '/_liquidstack/accounts/context', query: ['locale' => 'eu']),
                $this->request($method, '/_liquidstack/accounts/context', form: ['unexpected' => 'value']),
                $this->request($method, '/_liquidstack/accounts/context', headers: ['host' => 'wrong.example.invalid']),
                $this->request($method, '/_liquidstack/accounts/context', headers: ['origin' => 'https://attacker.example.invalid']),
                $this->request($method, '/_liquidstack/accounts/context', headers: ['origin' => 'null']),
                $this->request($method, '/_liquidstack/accounts/context', headers: ['sec-fetch-site' => 'cross-site']),
                $this->request($method, '/_liquidstack/accounts/context', headers: ['sec-fetch-site' => 'same-site']),
                $this->request($method, '/_liquidstack/accounts/context', headers: ['referer' => 'https://attacker.example.invalid/page']),
                Request::fromInput(['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/_liquidstack/accounts/context', 'HTTPS' => 'on', 'HTTP_HOST' => 'portal.example.invalid'], [], [], [], [], 'unexpected'),
                Request::fromInput(['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/_liquidstack/accounts/context', 'HTTP_HOST' => 'portal.example.invalid']),
            ] as $request) {
                $response = $routes->dispatch($request); $this->assertPrivateContextResponse($response, 400);
                if ($method === 'HEAD') self::assertSame('', $response->body());
            }
        }
        foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
            $response = $routes->dispatch($this->request($method, '/_liquidstack/accounts/context'));
            self::assertSame(405, $response->status()); self::assertSame('GET, HEAD', $response->headers()['Allow']);
            self::assertSame([], $response->headerValues('Set-Cookie'));
        }
        self::assertSame(404, $routes->dispatch($this->request('GET', '/_liquidstack/accounts/context/'))->status());
        self::assertSame(0, $this->factory->calls);
        self::assertSame(0, $this->admission->calls); self::assertSame([], $this->mail->messages);
    }
    public function testContextConfigurationOrAuthenticatedRuntimeFailuresArePrivateAndFailClosed(): void
    {
        $unusable = $this->routes(context: new ModuleRuntimeContext($this->root, $this->environment, false));
        foreach (['GET', 'HEAD'] as $method) {
            $response = $unusable->dispatch($this->request($method, '/_liquidstack/accounts/context'));
            $this->assertPrivateContextResponse($response, 503);
            if ($method === 'HEAD') self::assertSame('', $response->body());
        }
        file_put_contents($this->root . '/App/config/modules/accounts.php', "<?php return ['path' => 'invalid'];");
        $invalidConfig = $this->routes();
        $response = $invalidConfig->dispatch($this->request('GET', '/_liquidstack/accounts/context'));
        $this->assertPrivateContextResponse($response, 503); self::assertSame(0, $this->factory->calls);
        file_put_contents($this->root . '/App/config/modules/accounts.php', '<?php return [];');
        $broken = new class implements AccountsHttpRuntimeFactoryInterface {
            public int $calls = 0;
            public function create(ModuleRuntimeContext $context, AccountsConfig $config): AccountsHttpRuntime { $this->calls++; throw new \RuntimeException('Sensitive test detail must never be returned.'); }
        };
        $routes = $this->routes($broken);
        // Missing session remains a cheap guest even when authenticated storage
        // would be unavailable. A plausible session cannot become auth=true.
        $guest = $routes->dispatch($this->request('GET', '/_liquidstack/accounts/context'));
        self::assertSame(['authenticated' => false, 'permissions' => []], json_decode($guest->body(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(0, $broken->calls);
        foreach (['GET', 'HEAD'] as $method) {
            $response = $routes->dispatch($this->request($method, '/_liquidstack/accounts/context', cookies: [$this->config->cookieName() => str_repeat('a', 43)], headers: ['accept' => 'application/json']));
            $this->assertPrivateContextResponse($response, 503);
            self::assertStringNotContainsString('Sensitive test detail', $response->body());
            if ($method === 'HEAD') self::assertSame('', $response->body());
        }
        self::assertSame(2, $broken->calls);
        self::assertSame(0, $this->admission->calls); self::assertSame([], $this->mail->messages);
    }
    public function testFileResponderChecksPermissionContainmentMimeAndIntegrityForGetAndHead(): void
    {
        mkdir($this->root . '/storage/documents', 0777, true);
        $bytes = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\n%%EOF\n";
        file_put_contents($this->root . '/storage/documents/example.pdf', $bytes);
        $file = new AccountsDownloadFile($this->root . '/storage', 'documents/example.pdf', 'Documento 2026.pdf', 'application/pdf', expectedBytes: strlen($bytes), expectedSha256: hash('sha256', $bytes));
        $locator = new class($file) implements AccountsFileLocator { public function __construct(public AccountsDownloadFile $file) {} public function locate(AccountPrincipal $principal, string $id): ?AccountsDownloadFile { return $id === 'pdf-safe' ? $this->file : null; } };
        $principal = new AccountPrincipal('11111111-1111-4111-8111-111111111111', 'member@example.invalid', 'Member', ['portal']);
        $responder = new AccountsFileResponder();
        $response = $responder->respond($locator, $principal, 'pdf-safe'); self::assertSame(200, $response->status()); self::assertSame($bytes, $response->body());
        self::assertSame('application/pdf', $response->headers()['Content-Type']); self::assertStringContainsString("filename*=UTF-8''Documento%202026.pdf", $response->headers()['Content-Disposition']);
        $head = $responder->respond($locator, $principal, 'pdf-safe', true); self::assertSame(200, $head->status()); self::assertSame('', $head->body()); self::assertSame((string)strlen($bytes), $head->headers()['Content-Length']);
        $noPermission = new AccountPrincipal($principal->id(), $principal->email(), 'Member', []); self::assertSame(404, $responder->respond($locator, $noPermission, 'pdf-safe')->status());
        self::assertSame(404, $responder->respond($locator, $principal, 'unknown')->status());
        $locator->file = new AccountsDownloadFile($this->root . '/storage', 'documents/../../outside.pdf', 'file.pdf', 'application/pdf'); self::assertSame(404, $responder->respond($locator, $principal, 'pdf-safe')->status());
        $locator->file = new AccountsDownloadFile($this->root . '/storage', 'documents/example.pdf', 'file.pdf', 'image/avif'); self::assertSame(404, $responder->respond($locator, $principal, 'pdf-safe')->status());
        $locator->file = new AccountsDownloadFile($this->root . '/storage', 'documents/example.pdf', 'file.pdf', 'application/pdf', expectedSha256: str_repeat('0', 64)); self::assertSame(404, $responder->respond($locator, $principal, 'pdf-safe')->status());
        $locator->file = new AccountsDownloadFile($this->root . '/storage', 'documents/example.pdf', "file\r\nInjected.pdf", 'application/pdf'); self::assertSame(404, $responder->respond($locator, $principal, 'pdf-safe')->status());
    }
    public function testPublishedAssetsWorkWithoutRuntimeAndUnknownAssetsCannotReadFiles(): void
    {
        $routes = new ModuleRouteCollection();
        (new AccountsRouteProvider($this->factory))->registerRoutes($routes, new ModuleRuntimeContext($this->root, $this->environment));
        foreach (['accounts.js', 'accounts.css', 'standalone.js', 'auth02.js'] as $name) {
            $response = $routes->dispatch($this->request('GET', '/_liquidstack/accounts/assets/' . $name)); self::assertSame(200, $response->status()); self::assertNotSame('', $response->body());
            $response = $routes->dispatch($this->request('HEAD', '/_liquidstack/accounts/assets/' . $name)); self::assertSame(200, $response->status()); self::assertSame('', $response->body());
        }
        self::assertSame(0, $this->factory->calls);
        self::assertSame(404, $routes->dispatch($this->request('GET', '/_liquidstack/accounts/assets/private.env'))->status());
    }
    public function testExtensionLoaderRejectsOutputAndUntypedProviderInsteadOfLeakingIt(): void
    {
        file_put_contents($this->root . '/App/app/accounts-providers.php', '<?php echo "secret_output"; return new stdClass();');
        ob_start();
        try { (new AccountsProjectLoader())->providers($this->root); self::fail('Unsafe extension loaded.'); }
        catch (\RuntimeException $error) { self::assertSame('accounts.extension_unavailable', $error->getMessage()); }
        finally { self::assertSame('', ob_get_clean()); }
        file_put_contents($this->root . '/App/app/accounts-providers.php', '<?php return new stdClass();');
        $this->expectExceptionMessage('accounts.provider_unavailable'); (new AccountsProjectLoader())->providers($this->root);
    }
    /** @return iterable<string,array{list<string>,bool}> */
    public static function moduleCombinations(): iterable
    {
        yield 'Accounts only' => [['accounts'], true];
        yield 'Accounts plus Admin' => [['accounts', 'webadmin'], true];
        yield 'Accounts plus Blog and Commerce' => [['accounts', 'blog', 'commerce'], true];
        yield 'Blog and Commerce without Accounts' => [['blog', 'commerce'], false];
        yield 'Core without Accounts' => [[], false];
    }
    #[DataProvider('moduleCombinations')]
    public function testNativeModuleSelectionControlsNamespaceProvidersAndMigrationScope(array $selectors, bool $accountsEnabled): void
    {
        $require = ['liquidstack/core' => '*'];
        foreach ($selectors as $selector) $require['liquidstack/' . $selector] = '*';
        file_put_contents($this->root . '/composer.json', json_encode(['require' => $require], JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/App/config/langs.php', "<?php return ['es','eu'];");
        $registry = ModuleRegistry::forProject($this->root, dirname(__DIR__, 2));
        self::assertSame($accountsEnabled, $registry->isEnabled('accounts'));
        if ($selectors === ['accounts']) {
            self::assertFalse($registry->isEnabled('webadmin')); self::assertFalse($registry->isEnabled('blog')); self::assertFalse($registry->isEnabled('commerce'));
            self::assertSame([['module' => 'accounts', 'class' => AccountsRouteProvider::class], ['module' => 'accounts', 'class' => AccountsAdminRouteProvider::class]], $registry->routeProviders());
            self::assertSame([], $registry->webAdminNavigationProviders());
        }
        $scopes = (new ConfiguredMigrationScopeFactory())->create($registry, $this->root);
        self::assertSame($accountsEnabled, $scopes->get('accounts') !== null);
        $accountMigrations = array_filter(MigrationCatalog::fromRegistry($registry)->entries(), static fn(array $entry): bool => $entry['module'] === 'accounts');
        self::assertCount($accountsEnabled ? 3 : 0, $accountMigrations);
        $routes = new ModuleRouteCollection();
        foreach ($registry->routeProviders() as $provider) {
            $instance = $provider['class'] === AccountsRouteProvider::class ? new AccountsRouteProvider($this->factory) : new $provider['class']();
            $instance->registerRoutes($routes, new ModuleRuntimeContext($this->root, $this->environment));
        }
        $response = $routes->dispatch($this->request('GET', '/_liquidstack/accounts/login'));
        if ($accountsEnabled) {
            self::assertInstanceOf(Response::class, $response); self::assertSame(405, $response->status()); self::assertSame('POST', $response->headers()['Allow']);
            self::assertSame(200, $routes->dispatch($this->request('HEAD', '/_liquidstack/accounts/assets/accounts.js'))->status());
            self::assertSame(200, $routes->dispatch($this->request('GET', '/_liquidstack/accounts/context'))->status());
        } else {
            self::assertNull($response);
            self::assertNull($routes->dispatch($this->request('GET', '/_liquidstack/accounts/assets/accounts.js')));
            self::assertNull($routes->dispatch($this->request('GET', '/_liquidstack/accounts/file', query: ['id' => 'pdf-safe'])));
            self::assertNull($routes->dispatch($this->request('GET', '/_liquidstack/accounts/context')));
        }
        self::assertSame(0, $this->factory->calls);
    }
    public function testHeadAndPrivateAuthorityFailuresNeverEmitBodyOrCreateSession(): void
    {
        $this->provision([]); $session = $this->login();
        $denied = $this->bootstrap('private', '/area-socio/', 'HEAD', [$this->config->cookieName() => $session->token()]);
        self::assertSame(403, $denied->status()); self::assertSame('', $denied->body()); self::assertSame([], $denied->headerValues('Set-Cookie'));
        $this->factory->calls = 0;
        $request = $this->request('HEAD', '/area-socio/', headers: ['host' => 'wrong.example.invalid']);
        $response = (new AccountsPageBootstrap($this->factory))->prepare(new ModuleRuntimeContext($this->root, $this->environment), $request, 'private');
        self::assertInstanceOf(Response::class, $response); self::assertSame(400, $response->status()); self::assertSame('', $response->body()); self::assertSame([], $response->headerValues('Set-Cookie'));
        self::assertSame(0, $this->factory->calls);
        $request = $this->request('HEAD', '/area-socio/acceso/', query: ['unexpected' => 'value']);
        $response = (new AccountsPageBootstrap($this->factory))->prepare(new ModuleRuntimeContext($this->root, $this->environment), $request, 'login');
        self::assertSame(400, $response->status()); self::assertSame('', $response->body()); self::assertSame(0, $this->factory->calls);
    }
    public function testAuthenticatedAccountWithoutPortalHasLocalized403AndCanLogOutWithoutJavascript(): void
    {
        $this->provision([]);
        foreach (['es', 'eu'] as $locale) {
            $session = $this->login();
            $denied = $this->bootstrap('private', $this->config->publicPath($locale, 'home'), cookies: [$this->config->cookieName() => $session->token()]);
            self::assertInstanceOf(Response::class, $denied); self::assertSame(403, $denied->status());
            self::assertSame('private, no-store, max-age=0', $denied->headers()['Cache-Control']);
            self::assertStringContainsString('lang="' . $locale . '"', $denied->body());
            self::assertStringContainsString($locale === 'eu' ? 'Gune honek baimena behar du' : 'Esta zona requiere autorización', $denied->body());
            self::assertStringContainsString('href="/"', $denied->body());
            self::assertStringNotContainsString('accounts/documents', $denied->body());
            self::assertStringNotContainsString('type="password"', $denied->body());
            $document = new \DOMDocument();
            $document->loadHTML($denied->body(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new \DOMXPath($document); $forms = $xpath->query('//form'); self::assertCount(1, $forms);
            self::assertSame('post', $forms[0]->getAttribute('method'));
            self::assertSame('/_liquidstack/accounts/logout', $forms[0]->getAttribute('action'));
            $fields = [];
            foreach ($xpath->query('.//input', $forms[0]) as $input) $fields[$input->getAttribute('name')] = $input->getAttribute('value');
            self::assertSame($session->csrfToken(), $fields['csrf']); self::assertSame($locale, $fields['locale']);
            $logout = $this->controller()->handle('logout', $this->request('POST', $forms[0]->getAttribute('action'), $fields, [$this->config->cookieName() => $session->token()]));
            self::assertSame(303, $logout->status());
            self::assertSame($this->config->publicPath($locale, 'login') . '?status=logout', $logout->headers()['Location']);
            self::assertNull($this->service->sessionReadonly($session->token()));
        }
    }
    public function testInvalidResetPostIs410WithOnlyFeedbackAndRecoveryLink(): void
    {
        $pre = $this->service->beginSession('127.0.0.1');
        $response = $this->controller()->handle('reset', $this->request('POST', '/_liquidstack/accounts/reset', ['locale' => 'es', 'csrf' => $pre->csrfToken(), 'password' => 'ValidPassword!42', 'password_confirmation' => 'ValidPassword!42'], [$this->config->preAuthenticationCookieName() => $pre->token(), $this->config->actionCookieName() => str_repeat('x', 43)]));
        self::assertSame(410, $response->status());
        self::assertStringContainsString('href="/area-socio/recuperar-acceso/"', $response->body());
        self::assertStringContainsString('El enlace no está disponible o ha caducado', $response->body());
        self::assertStringNotContainsString('<form', $response->body());
        self::assertStringNotContainsString('<input', $response->body());
        self::assertStringNotContainsString('ValidPassword!42', $response->body());
        self::assertStringNotContainsString('data-auth02-password-policy', $response->body());
        $unavailableLogin = (new AccountsPageState($this->config, 'eu', 'login', canSubmit: false))->form();
        self::assertStringNotContainsString('<form', $unavailableLogin);
        self::assertStringContainsString('href="/eu/bazkide-gunea/sarbidea/"', $unavailableLogin);
        self::assertStringContainsString('Saiatu berriro sartzen', $unavailableLogin);
    }
}
