<?php

declare(strict_types=1);

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\WebAdmin\WebAdminMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminRouteProvider;
use App\Core\Routing\ModuleRouteCollection;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationRepository;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationService;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Http\WebAdminAuthHtmlRenderer;
use App\Core\WebAdmin\Http\WebAdminHtmlRenderer;
use App\Core\WebAdmin\Http\WebAdminHttpRuntime;
use App\Core\WebAdmin\Http\WebAdminHttpRuntimeFactoryInterface;
use App\Core\WebAdmin\Http\WebAdminUi;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Profile\WebAdminPublicProfile;
use App\Core\WebAdmin\Profile\WebAdminTimeZone;
use App\Core\WebAdmin\Security\SecurityKey;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;
use App\Core\WebAdmin\Support\SystemClock;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class WebAdminUiTest extends TestCase
{
    private string $project;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/webadmin-ui-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->project);
    }

    private function configure(array $languages): void
    {
        $brand = ['name'=>'School', 'locale'=>'eu', 'panel_languages'=>$languages];
        (new Filesystem())->dumpFile($this->project . '/App/config/webadmin-brand.php',
            '<?php return ' . var_export($brand, true) . ';');
    }

    private function request(string $uri, ?string $cookie = null, string $method = 'GET', bool $secure = true): Request
    {
        parse_str(parse_url($uri, PHP_URL_QUERY) ?? '', $query);
        return Request::fromInput(
            ['REQUEST_METHOD'=>$method, 'REQUEST_URI'=>$uri, 'HTTPS'=>$secure ? 'on' : 'off'],
            query: $query,
            cookies: $cookie === null ? [] : ['ls_wa_lang'=>$cookie]
        );
    }

    /** The child is owned by a different module and receives no separate language middleware. */
    private function routes(): ModuleRouteCollection
    {
        $routes = new ModuleRouteCollection();
        $missing = static fn () => new Response(404, '');
        $denied = static fn () => new Response(405, '');
        $render = static fn () => new Response(200, WebAdminUi::language() . WebAdminUi::switcher());
        $routes->claimPrefix('webadmin', '/panel', $missing, $denied, WebAdminUi::forProject($this->project, '/panel', []));
        $routes->claimChildPrefix('blog', 'webadmin', '/panel', '/panel/blog', $missing, $denied);
        $routes->add('blog', 'GET', '/panel/blog', $render);
        $routes->add('blog', 'POST', '/panel/blog', $render);
        $routes->claimPrefix('public', '/news', $missing, $denied);
        $routes->add('public', 'GET', '/news', $render);
        return $routes;
    }

    public function testLanguageOnLoginRedirectsBeforeStartingWebAdminAndUsesPrivateScopedCookie(): void
    {
        $this->configure(['eu', 'es']);
        $routes = new ModuleRouteCollection();
        (new WebAdminRouteProvider())->registerRoutes($routes, new ModuleRuntimeContext($this->project, [], false));
        $response = $routes->dispatch($this->request('/admin/login?wa_lang=es'));
        self::assertSame(303, $response->status());
        self::assertSame('', $response->body());
        self::assertSame(['/admin/login'], $response->headerValues('Location'));
        self::assertSame(['private, no-store'], $response->headerValues('Cache-Control'));
        self::assertSame(['no-referrer'], $response->headerValues('Referrer-Policy'));
        self::assertSame(['ls_wa_lang=es; Path=/admin; HttpOnly; SameSite=Lax; Secure'], $response->headerValues('Set-Cookie'));
    }

    public function testCommerceLanguageLinksKeepOnlyTheExpectedIdentifiersOnEachPrivateRoute(): void
    {
        $this->configure(['eu', 'es']);
        $routes = $this->routes();
        $routes->claimChildPrefix('commerce', 'webadmin', '/panel', '/panel/commerce',
            static fn () => new Response(404), static fn () => new Response(405));
        foreach (['/products/edit', '/inquiries/detail', '/taxonomies', '/inquiries'] as $path) {
            $routes->add('commerce', 'GET', '/panel/commerce' . $path, static fn () => new Response(200, WebAdminUi::switcher()));
        }
        $uuid = '10000000-0000-4000-8000-000000000001';
        foreach ([
            '/panel/commerce/products/edit?product=' . $uuid . '&locale=eu&q=A%20%26%20B&page=2',
            '/panel/commerce/inquiries/detail?inquiry=' . $uuid,
            '/panel/commerce/inquiries?q=Ane&status=pending&page=2',
            '/panel/commerce/taxonomies?tab=categories',
            '/panel/commerce/taxonomies?tab=tags',
            '/panel/commerce/taxonomies?tab=attributes',
        ] as $uri) {
            $html = $routes->dispatch($this->request($uri, 'eu'))->body();
            self::assertStringContainsString($uri . '&wa_lang=es', html_entity_decode($html, ENT_QUOTES, 'UTF-8'));
            $switch = $routes->dispatch($this->request($uri . '&wa_lang=es', 'eu'));
            self::assertSame(303, $switch->status());
            self::assertSame([$uri], $switch->headerValues('Location'));
        }
        foreach ([
            '/panel/commerce/products/edit?product=secret',
            '/panel/commerce/inquiries/detail?inquiry[]=secret',
            '/panel/commerce/inquiries/detail?inquiry=' . $uuid . '&token=secret',
            '/panel/commerce/inquiries/detail?product=' . $uuid,
            '/panel/commerce/taxonomies?tab=secret',
            '/panel/blog?tab=tags',
            '/panel/blog?inquiry=' . $uuid,
        ] as $uri) {
            $switch = $routes->dispatch($this->request($uri . '&wa_lang=es', 'eu'));
            self::assertSame(['/panel'], $switch->headerValues('Location'), $uri);
        }
    }

    public function testDeclaredChildUsesTheParentPreferenceAndKeepsContentLocaleAndSearch(): void
    {
        $this->configure(['eu', 'es']);
        $routes = $this->routes();
        $uri = '/panel/blog?locale=eu&q=A%20%26%20B&page=2';
        $initial = $routes->dispatch($this->request($uri, 'unsupported'))->body();
        self::assertStringStartsWith('eu<nav', $initial);
        self::assertStringContainsString('aria-label="Panelaren hizkuntza"', $initial);
        self::assertStringContainsString('aria-current="true" lang="eu"', $initial);
        self::assertStringContainsString('href="/panel/blog?locale=eu&amp;q=A%20%26%20B&amp;page=2&amp;wa_lang=es"', $initial);
        $change = $routes->dispatch($this->request($uri . '&wa_lang=es'));
        self::assertSame(303, $change->status());
        self::assertSame([$uri], $change->headerValues('Location'));
        self::assertStringContainsString('ls_wa_lang=es; Path=/panel;', $change->headerValues('Set-Cookie')[0]);
        $next = $routes->dispatch($this->request($uri, 'es'))->body();
        self::assertStringStartsWith('es<nav', $next);
        self::assertStringContainsString('aria-label="Idioma del panel"', $next);
        self::assertStringContainsString('aria-current="true" lang="es"', $next);
        self::assertSame('es', $routes->dispatch($this->request('/news?wa_lang=eu', 'eu'))->body());
        self::assertSame('', WebAdminUi::switcher());
        self::assertSame('es', WebAdminUi::language());
    }

    public function testReusingTheSameRouterDoesNotFreezeTheLanguageOfTheFirstLogin(): void
    {
        $this->configure(['eu', 'es']);
        $factory = new class implements WebAdminHttpRuntimeFactoryInterface {
            public function create(ModuleRuntimeContext $context, WebAdminConfig $config): WebAdminHttpRuntime
            {
                $pdo = new PDO('sqlite::memory:');
                $pdo->exec('PRAGMA foreign_keys = ON');
                $scope = MigrationScope::forTablePrefix('webadmin', $config->tablePrefix());
                foreach (WebAdminMigrationProvider::migrations() as $migration) {
                    if ($migration->id() !== '0001_webadmin_identity_and_access') continue;
                    foreach ($migration->statementsFor('sqlite', $scope) as $sql) $pdo->exec($sql);
                }
                $tables = WebAdminTableNames::fromPdo($pdo, $config->tablePrefix());
                $auth = new WebAdminAuthenticationService(new WebAdminAuthenticationRepository($pdo, $tables),
                    $config, SecurityKey::fromRawBytes(random_bytes(32)), new SystemClock(), new RandomUuidV4Generator());
                return new WebAdminHttpRuntime($config, $auth, new WebAdminAuthorizationService($pdo, $tables));
            }
        };
        $routes = new ModuleRouteCollection();
        (new WebAdminRouteProvider(runtimeFactory: $factory))->registerRoutes($routes, new ModuleRuntimeContext($this->project));
        foreach (['es', 'eu', 'es'] as $language) {
            $response = $routes->dispatch($this->request('/admin/login', $language));
            self::assertSame(200, $response->status());
            self::assertStringContainsString('<html lang="' . $language . '">', $response->body());
            self::assertStringContainsString('aria-current="true" lang="' . $language . '"', $response->body());
        }
    }

    public function testMissingOrInvalidConfigurationIsOptInAndSingleLanguageHasNoSwitcher(): void
    {
        self::assertNull(WebAdminUi::forProject($this->project, '/panel', []));
        foreach ([[], ['code'=>'eu'], ['en', false, null]] as $invalid) {
            $this->configure($invalid);
            self::assertNull(WebAdminUi::forProject($this->project, '/panel', []));
        }
        $this->configure(['fr', 'eu', 'eu']);
        self::assertSame('eu', $this->routes()->dispatch($this->request('/panel/blog?wa_lang=es', 'es'))->body());
        self::assertSame('fr', WebAdminUi::language('fr'));
    }

    public function testUnsafeQueriesNeverReachLinksAndOnlySecureGetCanSetThePreference(): void
    {
        $this->configure(['eu', 'es']);
        $routes = $this->routes();
        foreach (['token', 'ticket', 'csrf', 'return_url'] as $name) {
            $body = $routes->dispatch($this->request('/panel/blog?page=3&' . $name . '=private-value'))->body();
            self::assertStringNotContainsString('private-value', $body);
            self::assertStringContainsString('href="/panel?wa_lang=es"', $body);
            $change = $routes->dispatch($this->request('/panel/blog?wa_lang=es&' . $name . '=private-value'));
            self::assertSame(['/panel'], $change->headerValues('Location'));
        }
        foreach ([
            $this->request('/panel/blog?wa_lang=es', secure: false),
            $this->request('/panel/blog?wa_lang=es', method: 'POST'),
            $this->request('/panel/blog?wa_lang=es', method: 'HEAD'),
            $this->request('/panel/blog?wa_lang=fr'),
        ] as $request) {
            $response = $routes->dispatch($request);
            self::assertSame(200, $response->status());
            self::assertSame([], $response->headerValues('Location'));
            self::assertSame([], $response->headerValues('Set-Cookie'));
        }
    }

    public function testNestedDispatchAndExceptionsRestoreThePreviousLanguage(): void
    {
        $this->configure(['eu', 'es']);
        $routes = $this->routes();
        $routes->add('webadmin', 'GET', '/panel/inner', static function (): Response {
            self::assertSame('es', WebAdminUi::language());
            throw new RuntimeException('fixture');
        });
        $routes->add('webadmin', 'GET', '/panel/outer', function () use ($routes): Response {
            self::assertSame('eu', WebAdminUi::language());
            try {
                $routes->dispatch($this->request('/panel/inner', 'es'));
                self::fail('Expected the inner request to throw.');
            } catch (RuntimeException $error) {
                self::assertSame('fixture', $error->getMessage());
            }
            return new Response(200, WebAdminUi::language());
        });
        self::assertSame('eu', $routes->dispatch($this->request('/panel/outer'))->body());
        self::assertSame('es', WebAdminUi::language());
        self::assertSame('', WebAdminUi::switcher());
    }

    public function testProfileHelpAndPasswordFormFollowThePanelLanguageEvenWhenTheBrandUsesBasque(): void
    {
        $this->configure(['eu', 'es']);
        $routes = $this->routes();
        $routes->add('webadmin', 'GET', '/panel/profile', function (): Response {
            $renderer = new WebAdminHtmlRenderer(authRenderer: WebAdminAuthHtmlRenderer::forProject($this->project, []));
            $profile = new WebAdminPublicProfile('fixture', 'A & B', 'editor', 'Editor', WebAdminTimeZone::utc(), false, 4);
            return new Response(200, $renderer->profile('/panel', 'test-csrf', $profile,
                account: 'editor@example.test', passwordError: 'passwordMismatch'));
        });
        foreach ([
            'eu'=>['Nire profila', 'Zertarako da profila?', 'Aldatu pasahitza', 'Oraingo pasahitza', 'Bi pasahitz berriak ez datoz bat.'],
            'es'=>['Mi perfil', 'Cómo se usa tu perfil', 'Cambiar contraseña', 'Contraseña actual', 'Las dos contraseñas nuevas no coinciden.'],
        ] as $language => $labels) {
            $html = $routes->dispatch($this->request('/panel/profile', $language))->body();
            $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            foreach ($labels as $label) {
                self::assertStringContainsString($label, $text);
            }
            foreach (['<html lang="' . $language . '">', 'class="webadminHelp" data-webadmin-dialog',
                'class="webadminPasswordChange" lang="' . $language . '" open', 'Europe/Madrid', 'UTC', 'editor@example.test',
                'value="A &amp; B"', 'action="/panel/profile/password"', 'name="current_password"', 'name="new_password"'] as $value) {
                self::assertStringContainsString($value, $html);
            }
        }
    }
}
