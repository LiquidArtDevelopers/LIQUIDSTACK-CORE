<?php

declare(strict_types=1);

use App\Core\Forms\FileFormDefinitionProvider;
use App\Core\Forms\FormActionRegistry;
use App\Core\Forms\FormDefinition;
use App\Core\Forms\FormExamples;
use App\Core\Forms\FormService;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\WebAdmin\WebAdminRatesProvider;
use App\Core\Routing\ModuleRouteCollection;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationRepository;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationService;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Authorization\WebAdminMutationActorGate;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Forms\FormsService;
use App\Core\WebAdmin\Forms\Http\FormsHttpController;
use App\Core\WebAdmin\Forms\Http\FormsHttpRuntime;
use App\Core\WebAdmin\Forms\Http\FormsHttpRuntimeFactoryInterface;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalogFactory;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Rates\PricedForms;
use App\Core\WebAdmin\Rates\PublishedRates;
use App\Core\WebAdmin\Rates\RateCatalog;
use App\Core\WebAdmin\Rates\RateMoney;
use App\Core\WebAdmin\Rates\RateStore;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Forms/FormsFixture.php';

final class RateAdminTest extends TestCase
{
    private FormsFixture $f;
    private string $root;
    private ModuleRouteCollection $routes;
    private FileFormDefinitionProvider $files;
    private RateCatalog $catalog;
    private FormsHttpRuntime $runtime;

    protected function setUp(): void
    {
        $this->f = new FormsFixture();
        $this->root = sys_get_temp_dir() . '/rates-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/App/config/forms', 0700, true);
        mkdir($this->root . '/App/config/languages/home', 0700, true);
        file_put_contents($this->root . '/composer.json', '{"require":{"liquidstack/webadmin":"*"}}');
        file_put_contents($this->root . '/App/config/langs.php', "<?php return ['es','eu'];");
        $definition = FormExamples::contact();
        foreach (['es','eu'] as $lang) {
            $definition['copy'][$lang]['intro'] = '40,50 €';
            file_put_contents($this->root . '/App/config/languages/home/' . $lang . '.json',
                json_encode(['body' => ['text' => '<td>40,50 € / 405 euros</td>']], JSON_THROW_ON_ERROR));
        }
        file_put_contents($this->root . '/App/config/forms/contact.json', json_encode($definition, JSON_THROW_ON_ERROR));
        $targets = [];
        foreach (['es','eu'] as $lang) {
            $targets['form:contact_basic'][$lang]['intro'] = ['month'];
            $targets['catalog:home'][$lang]['body.text'] = ['month', ['month' => 10]];
        }
        $groups = ['classes' => [
            'label' => 'Clases <test>', 'category' => 'Club', 'items' => ['month' => 'Mensualidad'], 'targets' => $targets,
        ]];
        self::assertFalse($this->hasMenu());
        file_put_contents($this->root . '/App/config/webadmin-rates.php', '<?php return ' . var_export($groups, true) . ';');
        self::assertTrue($this->hasMenu());
        $this->files = new FileFormDefinitionProvider($this->root, ['contact_basic'=>'App/config/forms/contact.json']);
        $this->catalog = new RateCatalog($this->root, $this->files);
        $config = WebAdminConfig::defaults();
        $tables = WebAdminTableNames::fromPdo($this->f->pdo, 'wa_');
        $runtime = $this->runtime = new FormsHttpRuntime($config,
            new WebAdminAuthenticationService(new WebAdminAuthenticationRepository($this->f->pdo, $tables), $config, $this->f->securityKey, $this->f->clock, new RandomUuidV4Generator()),
            new WebAdminAuthorizationService($this->f->pdo, $tables, $this->f->clock), $this->f->repository, $this->f->service,
            WebAdminNavigationCatalogFactory::fromRegistry(ModuleRegistry::forProject($this->root)),
            ['es', 'eu'], ['contact'], $this->files
        );
        $factory = $this->createStub(FormsHttpRuntimeFactoryInterface::class);
        $factory->method('create')->willReturn($runtime);
        $this->routes = new ModuleRouteCollection();
        $this->routes->claimPrefix('webadmin', '/admin', static fn() => new Response(404), static fn() => new Response(405));
        (new WebAdminRatesProvider($factory))->registerRoutes($this->routes, new ModuleRuntimeContext(
            $this->root, ['RAIZ'=>'https://example.test','DEV_MODE'=>'0']
        ));
    }

    private function hasMenu(): bool
    {
        $nav = WebAdminNavigationCatalogFactory::fromRegistry(ModuleRegistry::forProject($this->root));
        return in_array('/rates', array_map(static fn($item) => $item->suffix(), $nav->items()), true);
    }

    protected function tearDown(): void
    {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    private function dispatch(string $method, array $values = [], bool $auth = true, string $origin = 'https://example.test'): Response
    {
        $post = $method === 'POST';
        $request = Request::fromInput(
            ['REQUEST_METHOD'=>$method, 'REQUEST_URI'=>'/admin/rates' . ($post ? '/save' : ''), 'HTTPS'=>'on', 'REMOTE_ADDR'=>'127.0.0.1'],
            $post ? [] : $values, $post ? $values : [], $auth ? ['LS_WEBADMIN_SID'=>$this->f->sid] : [],
            ['Host'=>'example.test', 'Origin'=>$origin, 'Content-Type'=>'application/x-www-form-urlencoded']
        );
        return $this->routes->dispatch($request);
    }

    private function payload(string $amount): array
    {
        return [
            'group'=>'classes', 'version'=>$this->catalog->detail('classes')['version'],
            'csrf'=>$this->f->csrf, 'changes'=>json_encode(['month'=>$amount], JSON_THROW_ON_ERROR),
        ];
    }

    public function testNoAnonymousCrossOriginUntrustedOrReadOnlyWrites(): void
    {
        $post = $this->payload('39');
        self::assertSame(303, $this->dispatch('GET', [], false)->status());
        self::assertSame(401, $this->dispatch('POST', $post, false)->status());
        self::assertSame(400, $this->dispatch('POST', $post, true, 'https://other.example')->status());
        self::assertSame(400, $this->dispatch('POST', $post + ['path'=>'other'])->status());
        self::assertSame(403, $this->dispatch('POST', ['csrf'=>'no'] + $post)->status());
        self::assertSame(400, $this->dispatch('GET', ['group'=>'../other'])->status());
        self::assertSame(404, $this->dispatch('GET', ['group'=>'unknown'])->status());
        self::assertSame('', $this->dispatch('HEAD')->body());
        self::assertStringContainsString('Clases &lt;test&gt;', $this->dispatch('GET')->body());
        self::assertStringContainsString('1 grupo · 1 importe vinculado a la web', $this->dispatch('GET')->body());
        self::assertStringContainsString('href="/admin/rates" aria-current="page"', $this->dispatch('GET')->body());
        self::assertStringContainsString('data-rate-save', $this->dispatch('GET', ['group'=>'classes'])->body());
        $this->f->pdo->exec("DELETE FROM wa_role_capabilities WHERE capability_id=(SELECT id FROM wa_capabilities WHERE code='webadmin.forms.publish')");
        self::assertStringNotContainsString('data-rate-save', $this->dispatch('GET', ['group'=>'classes'])->body());
        self::assertSame(403, $this->dispatch('POST', $post)->status());
        $this->f->pdo->exec("DELETE FROM wa_role_capabilities WHERE capability_id=(SELECT id FROM wa_capabilities WHERE code='webadmin.forms.view')");
        self::assertSame(403, $this->dispatch('GET', ['group'=>'classes'])->status());
        self::assertSame(403, $this->dispatch('HEAD')->status());
        self::assertSame(403, $this->dispatch('POST', $post)->status());
        self::assertSame([], (new RateStore($this->root))->load()['groups']);
    }

    public function testConcurrentEditsValidationTranslationsAndRestore(): void
    {
        foreach (['-1', '23.345', '+5', '<img>', '4e2', '1,5.5', '999999,99'] as $bad) {
            self::assertSame(422, $this->dispatch('POST', $this->payload($bad))->status(), $bad);
        }
        $post = $this->payload('43.5');
        self::assertSame(422, $this->dispatch('POST', ['changes'=>'{"other":"45"}'] + $post)->status());
        self::assertSame(200, $this->dispatch('POST', $post)->status());
        self::assertSame(409, $this->dispatch('POST', $post)->status());
        foreach (['es','eu'] as $lang) {
            $input = json_decode(file_get_contents($this->root . '/App/config/languages/home/' . $lang . '.json'));
            self::assertSame('<td>43,50 € / 435,00 euros</td>', PublishedRates::catalog($this->root, 'home', $lang, $input)->body->text);
            self::assertSame('43,50 €', (new PricedForms($this->files, $this->root))->get('contact_basic')->copy($lang)['intro']);
        }
        self::assertSame('40,50 €', $this->files->get('contact_basic')->copy('es')['intro']);
        self::assertSame(200, $this->dispatch('POST', $this->payload(''))->status());
        self::assertSame(4050, $this->catalog->detail('classes')['rows']['month']['amount']);
        self::assertCount(2, $this->catalog->detail('classes')['history']);
        self::assertSame([7700, 22800], RateMoney::read('77 + 228€ (c)'));
        self::assertSame([null], RateMoney::read('Kontsultatu'));
        self::assertSame([0], RateMoney::read('DOAN'));
    }

    public function testSourceChangeBlocksOldSnapshotAndPreservesCurrentPrice(): void
    {
        $post = $this->payload('45');
        file_put_contents($this->root . '/App/config/languages/home/eu.json', json_encode(['body'=>['text'=>'41 € / 410 €']]));
        self::assertSame(409, $this->dispatch('POST', $post)->status());
        self::assertTrue($this->catalog->detail('classes')['rows']['month']['mixed']);
        self::assertSame(200, $this->dispatch('POST', $this->payload('45'))->status());
        file_put_contents($this->root . '/App/config/languages/home/es.json', json_encode(['body'=>['text'=>'Revisar']]));
        self::assertTrue($this->catalog->detail('classes')['broken']);
        self::assertTrue($this->catalog->detail('classes')['stale']);
    }

    public function testInlineEditsKeepProjectedAmountsOutOfSourceAndRejectConflictingPrices(): void
    {
        self::assertSame(200, $this->dispatch('POST', $this->payload('39.25'))->status());
        $rates = PublishedRates::forProject($this->root);
        $source = ['body'=>['text'=>'<td>40,50 € / 405 euros</td>']];
        $changes = ['body'=>['text'=>'<td>Clases · 39,25 € / 392,50 euros</td>']];
        $clean = $rates->catalogUpdates('home', 'es', $source, $changes);
        self::assertSame('<td>Clases · 40,50 € / 405,00 euros</td>', $clean['body']['text']);
        self::assertSame($source, $rates->catalogUpdates('home', 'es', $source, ['body'=>['text'=>'<td>39,25 € / 392,50 euros</td>']]));
        $form = new PricedForms($this->files, $this->root);
        $saved = $form->saveCopy('contact_basic', 'es', 'intro', 'Desde 39,25 €', $form->get('contact_basic')->hash());
        self::assertSame('Desde 39,25 €', $saved->copy('es')['intro']);
        self::assertSame('Desde 40,50 €', $this->files->get('contact_basic')->copy('es')['intro']);
        $this->expectException(\App\Core\Forms\FormDefinitionException::class);
        $rates->catalogUpdates('home', 'es', $source, ['body'=>['text'=>'<td>1 € / 10 euros</td>']]);
    }

    public function testInlineHttpUsesEffectiveHashAndProtectsCodeAndAdoptedCopy(): void
    {
        self::assertSame(200, $this->dispatch('POST', $this->payload('43'))->status());
        $tables = WebAdminTableNames::fromPdo($this->f->pdo, 'wa_');
        $gate = new WebAdminMutationActorGate($this->f->pdo, $tables, $this->runtime->config, $this->f->securityKey, $this->f->clock);
        $prices = PublishedRates::forProject($this->root);
        $service = new FormsService($this->f->repository, $gate, ['contact'], ['es','eu'], $this->f->clock, $prices);
        $controller = new FormsHttpController(new FormsHttpRuntime(
            $this->runtime->config, $this->runtime->authentication, $this->runtime->authorization,
            $this->runtime->repository, $service, $this->runtime->navigation, ['es','eu'], ['contact'], $this->files, true
        ));
        $run = function (?array $data = null) use ($controller): Response {
            $params = ['locale'=>'es', 'key'=>'contact_basic'];
            $request = Request::fromInput(
                ['REQUEST_METHOD'=>$data ? 'POST' : 'GET', 'REQUEST_URI'=>'/admin/forms/inline', 'HTTPS'=>'on', 'REMOTE_ADDR'=>'127.0.0.1'],
                $data ? [] : $params, $data ? $params + $data + ['csrf'=>$this->f->csrf, 'path'=>'intro'] : [],
                ['LS_WEBADMIN_SID'=>$this->f->sid], ['Host'=>'example.test', 'Origin'=>'https://example.test']
            );
            return $data ? $controller->inline($request) : $controller->inlineContext($request);
        };
        foreach (['code', 'admin'] as $owner) {
            $raw = $this->files->get('contact_basic');
            if ($owner === 'admin') {
                $service->adopt($raw, $this->f->sid, $this->f->csrf);
                $raw = FormDefinition::fromArray($this->f->repository->record('contact_basic')['published']);
            }
            $context = json_decode($run()->body(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($owner, $context['owner']);
            self::assertSame($prices->form($raw)->hash(), $context['hash']);
            $check = ['expected_revision'=>(string) $context['revision'], 'expected_hash'=>$context['hash']];
            self::assertSame(409, $run($check + ['value'=>'1 €'])->status());
            $saved = $run($check + ['value'=>$owner . ' 43,00 €']);
            self::assertSame(200, $saved->status(), $saved->body());
            $source = $owner === 'admin'
                ? FormDefinition::fromArray($this->f->repository->record('contact_basic')['published'])
                : $this->files->get('contact_basic');
            self::assertSame($owner . ' 40,50 €', $source->copy('es')['intro']);
            self::assertSame($prices->form($source)->hash(), json_decode($saved->body(), true)['hash']);
        }
    }

    public function testOpenRequestRequiresReviewAndThenDispatchesPublishedAmount(): void
    {
        $sent = [];
        $actions = new FormActionRegistry(['contact'=>static function (array $fields, string $locale, FormDefinition $definition) use (&$sent) {
            $sent[] = $definition->copy($locale)['intro'];
        }]);
        $service = new FormService(new PricedForms($this->files, $this->root), $actions);
        $session = [];
        $state = $service->state($session, 'contact_basic', 'es', [], 1700000000);
        self::assertSame(200, $this->dispatch('POST', $this->payload('48'))->status());
        $send = static function (array $state) use ($service, &$session): array {
            $challenge = array_sum(array_map('intval', explode(' + ', $state['challenge'])));
            $request = Request::fromInput(['REQUEST_METHOD'=>'POST', 'REQUEST_URI'=>'/_liquidstack/forms/submit', 'HTTPS'=>'on', 'REMOTE_ADDR'=>'127.0.0.1'],
                [], [
                    'form_key'=>'contact_basic', 'lang'=>'es', 'csrf'=>$state['csrf'], 'nonce'=>$state['nonce'], 'captcha_answer'=>(string) $challenge,
                    'fields'=>['name'=>'Demo', 'email'=>'demo@example.test', 'privacy'=>'1', 'message'=>'Prueba sin envío'],
                ], [], ['Host'=>'example.test', 'Origin'=>'https://example.test', 'Content-Type'=>'application/x-www-form-urlencoded']);
            return $service->submit($request, $session, 'https://example.test', 1700000010);
        };
        self::assertSame(409, $send($state)['http']);
        self::assertSame([], $sent);
        $next = $service->state($session, 'contact_basic', 'es', [], 1700000005);
        self::assertSame(200, $send($next)['http']);
        self::assertSame(['48,00 €'], $sent);
    }
}
