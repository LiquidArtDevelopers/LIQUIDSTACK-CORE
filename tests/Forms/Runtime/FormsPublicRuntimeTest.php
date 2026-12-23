<?php
declare(strict_types=1);
namespace LiquidStack\Tests\Forms\Runtime;

use App\Core\Environment\ProjectRuntimeProfile;
use App\Core\Forms\FileFormDefinitionProvider;
use App\Core\Forms\FormDefinition;
use App\Core\Forms\FormExamples;
use App\Core\Forms\Runtime\FormsPublicBootstrap;
use App\Core\Forms\Runtime\FormsPublicHttpController;
use App\Core\Http\Request;
use App\Core\Http\Response;
use PHPUnit\Framework\TestCase;

/** Entirely synthetic consumer root. No application env, SQL, mail or admin. */
final class FormsPublicRuntimeTest extends TestCase
{
    private string $root;
    private array $environment;

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', sys_get_temp_dir()) . '/liquidstack-forms-runtime-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/App/config/forms', 0777, true);
        $this->environment = ['RAIZ' => 'http://localhost:1309', 'DEV_MODE' => '1', 'DB_DSN' => 'invalid:must-never-connect'];
        file_put_contents($this->root . '/composer.json', json_encode(['require' => ['liquidstack/core' => '*']], JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/App/config/forms/contact.json', json_encode(FormExamples::contact(), JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/App/config/forms.php', "<?php return ['contact_basic' => 'App/config/forms/contact.json'];\n");
        file_put_contents($this->root . '/App/config/forms-actions.php', '<?php return ["contact" => static function(array $values, string $locale) { $GLOBALS["formsRuntimeCalls"][] = [$values, $locale]; }];');
        file_put_contents($this->root . '/App/config/forms-public.php', "<?php return ['endpoint' => '/_liquidstack/forms/submit', 'return_paths' => ['contact_basic' => ['es' => '/contacto/#form', 'eu' => '/eu/kontaktua/#form']]];\n");
        $GLOBALS['formsRuntimeCalls'] = [];
    }

    protected function tearDown(): void
    {
        // Exact fixture files only; no recursive or computed external deletion.
        $resolved = str_replace('\\', '/', (string) realpath($this->root));
        self::assertStringStartsWith(str_replace('\\', '/', (string) realpath(sys_get_temp_dir())) . '/liquidstack-forms-runtime-', $resolved);
        foreach (['App/config/forms/contact.json.lock', 'App/config/forms/contact.json', 'App/config/forms.php', 'App/config/forms-actions.php', 'App/config/forms-public.php', 'App/config/modules/webadmin.php', 'App/config/langs.php', 'App/config/routes/get.php', 'App/config/routes/post.php', 'composer.json'] as $file) {
            if (is_file($this->root . '/' . $file)) unlink($this->root . '/' . $file);
        }
        foreach (['App/config/forms', 'App/config/modules', 'App/config/routes', 'App/config', 'App', ''] as $directory) {
            $path = $this->root . ($directory === '' ? '' : '/' . $directory);
            if (is_dir($path)) rmdir($path);
        }
        unset($GLOBALS['formsRuntimeCalls']);
    }

    private function bootstrap(): FormsPublicBootstrap { return new FormsPublicBootstrap($this->root, $this->environment); }
    private function controller(?FormsPublicBootstrap $bootstrap = null, ?ProjectRuntimeProfile $profile = null): FormsPublicHttpController
    {
        return new FormsPublicHttpController($bootstrap ?? $this->bootstrap(), $profile ?? ProjectRuntimeProfile::fromEnvironment($this->environment),
            static fn (array $state): string => '<div data-rendered-form="' . $state['definition']['revision'] . '"></div>');
    }
    private function state(FormsPublicBootstrap $bootstrap, array &$session): array
    {
        return $bootstrap->service()->state($session, 'contact_basic', 'es', [], time() - 5);
    }
    private function fields(): array { return ['name' => 'Persona de prueba', 'email' => 'runtime@example.invalid', 'message' => 'Mensaje sintético.', 'privacy' => '1']; }
    private function submitRequest(array $state, array $fields, array $overrides = [], array $headers = [], bool $json = true): Request
    {
        $form = array_replace(['form_key' => 'contact_basic', 'lang' => 'es', 'nonce' => $state['nonce'], 'csrf' => $state['csrf'],
            'captcha_answer' => (string) array_sum(array_map('intval', explode(' + ', $state['challenge']))), 'website' => '', 'fields' => $fields], $overrides);
        return Request::fromInput(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/_liquidstack/forms/submit', 'HTTP_HOST' => 'localhost:1309'], [], $form, [],
            array_replace(['Content-Type' => 'application/x-www-form-urlencoded', 'Origin' => 'http://localhost:1309', 'Accept' => $json ? 'application/json' : 'text/html'], $headers));
    }
    private function inlineRequest(array $state, array $changes = [], array $headers = [], string $method = 'POST', array $query = []): Request
    {
        $payload = array_replace(['key' => 'contact_basic', 'locale' => 'es', 'nonce' => $state['nonce'], 'csrf' => $state['csrf'], 'path' => 'title',
            'value' => 'Contacto actualizado', 'expected_hash' => $state['definition_hash'], 'expected_revision' => $state['definition']['revision']], $changes);
        return Request::fromInput(['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/_liquidstack/forms/inline', 'HTTP_HOST' => 'localhost:1309'], $query, [], [],
            array_replace(['Content-Type' => 'application/json', 'Origin' => 'http://localhost:1309'], $headers), json_encode($payload, JSON_THROW_ON_ERROR));
    }
    private function payload(Response $response): array { return json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR); }

    public function testFileOnlyBootstrapNeedsNoAdminDatabaseOrOtherModule(): void
    {
        $bootstrap = $this->bootstrap();
        self::assertInstanceOf(FileFormDefinitionProvider::class, $bootstrap->provider());
        self::assertSame($bootstrap->service(), $bootstrap->service());
        $session = []; $state = $this->state($bootstrap, $session);
        self::assertSame('code', $state['owner']); self::assertSame('contact_basic', $state['definition']['key']);
        self::assertSame('/_liquidstack/forms/submit', $state['action']);
        self::assertArrayHasKey('eu', $state['ui_by_locale']);
        self::assertSame([], $GLOBALS['formsRuntimeCalls']);
    }

    public function testManagedInlineMetadataUsesCustomAdminBaseWithoutOpeningDatabase(): void
    {
        mkdir($this->root . '/App/config/modules');
        file_put_contents($this->root . '/App/config/modules/webadmin.php', "<?php return ['path' => '/backoffice'];\n");
        file_put_contents($this->root . '/App/config/langs.php', "<?php return ['es', 'eu'];\n");
        // decorateState does not call provider()/service(); the invalid DB DSN
        // remains untouched even when the supplied state is owned by Admin.
        $bootstrap = $this->bootstrap();
        $state = $bootstrap->decorateState(['owner' => 'admin', 'definition_hash' => 'unchanged']);
        self::assertSame('/backoffice/forms/inline/context', $state['inline']['context']);
        self::assertSame('/backoffice/forms/inline', $state['inline']['save']);
        self::assertSame('unchanged', $state['definition_hash']);
        self::assertSame([], $bootstrap->decorateState([]));
    }

    public function testInlineMetadataFollowsNativeCollisionFallbackAndFileOwnerSkipsAdmin(): void
    {
        mkdir($this->root . '/App/config/modules'); mkdir($this->root . '/App/config/routes');
        file_put_contents($this->root . '/App/config/modules/webadmin.php', "<?php return ['path' => '/backoffice'];\n");
        file_put_contents($this->root . '/App/config/routes/get.php', "<?php return ['/backoffice' => ['view' => 'public.php']];\n");
        file_put_contents($this->root . '/App/config/routes/post.php', "<?php return [];\n");
        $bootstrap = $this->bootstrap();
        $fallback = $bootstrap->decorateState(['owner' => 'admin']);
        self::assertSame(['context' => '/admin/forms/inline/context', 'save' => '/admin/forms/inline'], $fallback['inline']);
        file_put_contents($this->root . '/App/config/routes/post.php', "<?php return ['/admin/action' => ['view' => 'public.php']];\n");
        $unavailable = $bootstrap->decorateState(['owner' => 'admin']);
        self::assertSame(['context' => '', 'save' => ''], $unavailable['inline']);
        file_put_contents($this->root . '/App/config/modules/webadmin.php', "<?php throw new RuntimeException('Admin configuration must not load for file-owned metadata.');\n");
        $fileOwned = $bootstrap->decorateState(['owner' => 'code']);
        self::assertSame(['context' => '', 'save' => '/_liquidstack/forms/inline'], $fileOwned['inline']);
    }

    public function testJsonSubmitUsesClosedProtocolAndDoesNotReflectPrivateInput(): void
    {
        $bootstrap = $this->bootstrap(); $session = []; $state = $this->state($bootstrap, $session);
        $response = $this->controller($bootstrap)->submit($this->submitRequest($state, $this->fields()), $session);
        self::assertSame(200, $response->status()); self::assertTrue($this->payload($response)['ok']);
        self::assertSame(1, count($GLOBALS['formsRuntimeCalls']));
        self::assertStringNotContainsString('runtime@example.invalid', $response->body());
        self::assertStringNotContainsString('Persona de prueba', $response->body());
        self::assertArrayNotHasKey('values', $this->payload($response)['state']);
        self::assertSame(['no-store, private'], $response->headerValues('Cache-Control'));
        self::assertSame(['nosniff'], $response->headerValues('X-Content-Type-Options'));
        $replay = $this->controller($bootstrap)->submit($this->submitRequest($state, $this->fields()), $session);
        self::assertSame(200, $replay->status()); self::assertCount(1, $GLOBALS['formsRuntimeCalls']);
    }

    public function testNoJavascriptUsesPrgAndReturnsCorrectibleErrorsAndValuesOnce(): void
    {
        $bootstrap = $this->bootstrap(); $session = []; $state = $this->state($bootstrap, $session);
        $response = $this->controller($bootstrap)->submit($this->submitRequest($state, array_replace($this->fields(), ['email' => 'incorrecto']), [], [], false), $session);
        self::assertSame(303, $response->status()); self::assertSame(['/contacto/#form'], $response->headerValues('Location'));
        $fresh = $bootstrap->service()->state($session, 'contact_basic', 'es');
        self::assertSame('invalid', $fresh['status']); self::assertSame('Persona de prueba', $fresh['values']['name']);
        self::assertArrayHasKey('email', $fresh['errors']); self::assertSame([], $GLOBALS['formsRuntimeCalls']);
        $later = $bootstrap->service()->state($session, 'contact_basic', 'es');
        self::assertSame('idle', $later['status']); self::assertSame([], $later['values']);
    }

    public function testDefinitionConflictReturnsNewSsrFragmentButKeepsPersonalValuesOutOfJson(): void
    {
        $bootstrap = $this->bootstrap(); $session = []; $state = $this->state($bootstrap, $session);
        $data = FormExamples::contact(); $data['revision'] = 2; $data['copy']['es']['title'] = 'Nueva revisión';
        file_put_contents($this->root . '/App/config/forms/contact.json', json_encode($data, JSON_THROW_ON_ERROR));
        $response = $this->controller($bootstrap)->submit($this->submitRequest($state, $this->fields()), $session);
        self::assertSame(409, $response->status()); $payload = $this->payload($response);
        self::assertSame('<div data-rendered-form="2"></div>', $payload['state']['html']);
        self::assertNotSame($state['nonce'], $payload['state']['nonce']);
        self::assertStringNotContainsString('Persona de prueba', $response->body());
        self::assertSame([], $GLOBALS['formsRuntimeCalls']);
    }

    public function testSubmitRejectsCrossOriginAndInvalidSessionBeforeDispatch(): void
    {
        foreach ([['Origin' => 'https://other.invalid'], ['Sec-Fetch-Site' => 'cross-site']] as $headers) {
            $bootstrap = $this->bootstrap(); $session = []; $state = $this->state($bootstrap, $session);
            $response = $this->controller($bootstrap)->submit($this->submitRequest($state, $this->fields(), [], $headers), $session);
            self::assertSame(403, $response->status());
        }
        $response = $this->controller($bootstrap)->submit($this->submitRequest($state, $this->fields(), ['csrf' => str_repeat('0', 64)]), $session);
        self::assertSame(403, $response->status()); self::assertSame([], $GLOBALS['formsRuntimeCalls']);
    }

    public function testInlineDeveloperEditingRequiresLoopbackOriginAndSessionContext(): void
    {
        $bootstrap = $this->bootstrap(); $session = []; $state = $this->state($bootstrap, $session);
        $controller = $this->controller($bootstrap); $original = file_get_contents($this->root . '/App/config/forms/contact.json');
        foreach ([
            $this->inlineRequest($state, [], ['Origin' => 'https://other.invalid']),
            $this->inlineRequest($state, [], ['Sec-Fetch-Site' => 'cross-site']),
            $this->inlineRequest($state, [], ['Content-Type' => 'text/plain']),
            $this->inlineRequest($state, [], [], 'GET'),
            $this->inlineRequest($state, [], [], 'POST', ['lang' => 'eu']),
        ] as $request) self::assertSame(403, $controller->inline($request, $session)->status());
        self::assertSame(409, $controller->inline($this->inlineRequest($state, ['csrf' => str_repeat('0', 64)]), $session)->status());
        self::assertSame(409, $controller->inline($this->inlineRequest($state, ['nonce' => str_repeat('0', 32)]), $session)->status());
        $production = ProjectRuntimeProfile::fromEnvironment(['RAIZ' => 'https://consumer.example', 'DEV_MODE' => '1']);
        self::assertSame(403, $this->controller($bootstrap, $production)->inline($this->inlineRequest($state), $session)->status());
        self::assertSame($original, file_get_contents($this->root . '/App/config/forms/contact.json'));
    }

    public function testInlineWritesOnlyKnownCopyWithCasAndIssuesFreshSubmissionContext(): void
    {
        $bootstrap = $this->bootstrap(); $session = []; $state = $this->state($bootstrap, $session); $controller = $this->controller($bootstrap);
        self::assertSame(422, $controller->inline($this->inlineRequest($state, ['path' => 'fields.email.required', 'value' => 'false']), $session)->status());
        $response = $controller->inline($this->inlineRequest($state), $session); self::assertSame(200, $response->status());
        $payload = $this->payload($response);
        self::assertSame('Contacto actualizado', $payload['definition']['copy']['es']['title']);
        self::assertNotSame($state['nonce'], $payload['state']['nonce']);
        self::assertSame(2, $payload['definition']['revision']);
        self::assertSame(409, $controller->inline($this->inlineRequest($state), $session)->status());
        self::assertSame('Contacto actualizado', $bootstrap->provider()->get('contact_basic')->copy('es')['title']);
    }
}
