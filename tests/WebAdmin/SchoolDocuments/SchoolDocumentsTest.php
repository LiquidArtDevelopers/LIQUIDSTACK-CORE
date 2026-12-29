<?php

declare(strict_types=1);

use App\Core\Accounts\Domain\AccountPrincipal;
use App\Core\Accounts\Http\AccountsFileResponder;
use App\Core\Accounts\Http\AccountsProjectLoader;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\UploadedFile;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\WebAdmin\WebAdminSchoolDocumentsProvider;
use App\Core\Modules\WebAdmin\WebAdminSchoolDocumentsPublicProvider;
use App\Core\Routing\ModulePublicRouteDispatcher;
use App\Core\Routing\ModuleRouteCollection;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationRepository;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationService;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Http\WebAdminHttpRuntime;
use App\Core\WebAdmin\Http\WebAdminHttpRuntimeFactoryInterface;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalogFactory;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\SchoolDocuments\FamilyDocumentStore;
use App\Core\WebAdmin\SchoolDocuments\FamilySchoolDocuments;
use App\Core\WebAdmin\SchoolDocuments\PublishedSchoolDocuments;
use App\Core\WebAdmin\SchoolDocuments\SchoolDocumentStore;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Forms/FormsFixture.php';

final class SchoolDocumentsTest extends TestCase implements WebAdminHttpRuntimeFactoryInterface
{
    private string $root;
    private FormsFixture $f;
    private ModuleRouteCollection $routes;
    private array $env;
    private WebAdminHttpRuntime $runtime;

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', sys_get_temp_dir()) . '/school-documents-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/App/config/modules', 0700, true);
        mkdir($this->root . '/App/config/routes', 0700, true);
        mkdir($this->root . '/public', 0700, true);
        file_put_contents($this->root . '/composer.json', '{"require":{"liquidstack/webadmin":"*"}}');
        file_put_contents($this->root . '/App/config/langs.php', "<?php return ['es','eu'];");
        file_put_contents($this->root . '/App/config/routes/get.php', "<?php return ['es'=>[], 'eu'=>[]];");
        $this->configure(['enabled' => true, 'kinds' => ['calendar', 'hh', 'lh']]);
        $this->env = ['RAIZ' => 'https://example.test', 'DEV_MODE' => '0',
            'LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT' => $this->root . '/shared/media'];
        $f = $this->f = new FormsFixture();
        $tables = WebAdminTableNames::fromPdo($f->pdo, 'wa_');
        $config = WebAdminConfig::defaults();
        $this->runtime = new WebAdminHttpRuntime(
            $config,
            new WebAdminAuthenticationService(
                new WebAdminAuthenticationRepository($f->pdo, $tables), $config,
                $f->securityKey, $f->clock, new RandomUuidV4Generator()
            ),
            new WebAdminAuthorizationService($f->pdo, $tables, $f->clock),
            navigation: WebAdminNavigationCatalogFactory::fromRegistry(ModuleRegistry::forProject($this->root))
        );
        $this->register();
    }

    private function register(): void
    {
        $this->routes = new ModuleRouteCollection();
        $this->routes->claimPrefix('webadmin', '/admin', static fn() => new Response(404), static fn() => new Response(405));
        (new WebAdminSchoolDocumentsProvider($this))->registerRoutes($this->routes, new ModuleRuntimeContext($this->root, $this->env));
    }

    private function configure(array $config): void
    {
        file_put_contents($this->root . '/App/config/modules/school-documents.php', '<?php return ' . var_export($config, true) . ';');
    }

    private function enableAccounts(): void
    {
        file_put_contents($this->root . '/composer.json', '{"require":{"liquidstack/webadmin":"*", "liquidstack/accounts":"*"}}');
        file_put_contents($this->root . '/App/config/accounts-access.php', "<?php return ['permissions'=>['portal'=>['label'=>'Familias']]];");
        mkdir($this->root . '/App/app', 0700, true);
        file_put_contents($this->root . '/App/app/accounts-files.php',
            '<?php return new \App\Core\WebAdmin\SchoolDocuments\FamilySchoolDocuments(dirname(__DIR__,2), ' . var_export($this->env, true) . ');');
    }

    private function enableGenericDocuments(): FamilyDocumentStore
    {
        $this->enableAccounts();
        unlink($this->root . '/App/config/modules/school-documents.php');
        file_put_contents($this->root . '/App/config/modules/documents.php', "<?php return [
            'enabled' => true,
            'private' => ['permission' => 'portal', 'role' => 'member', 'audiences' => true],
        ];");
        $this->register();
        $store = FamilyDocumentStore::forProject($this->root, $this->env);
        self::assertNotNull($store);
        return $store;
    }

    private function enableFamilies(): AccountPrincipal
    {
        $this->enableAccounts();
        $this->configure(['enabled' => true, 'kinds' => ['calendar'], 'private' => [
            'levels' => ['hh', 'lh', 'hh2', 'hh3', 'hh4', 'hh5', 'lh1', 'lh2', 'lh3', 'lh4', 'lh5', 'lh6'],
            'permission' => 'portal',
        ]]);
        $this->register();
        return new AccountPrincipal('fake', 'family@example.test', 'Family', ['portal']);
    }

    private function familyFile(string $url, AccountPrincipal $principal, bool $head = false): Response
    {
        $file = (new AccountsProjectLoader())->files($this->root);
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        return (new AccountsFileResponder())->respond($file, $principal, $params['id'], $head);
    }

    private function familyForm(string $level = 'hh', string $type = 'timetable'): array
    {
        return ['csrf' => $this->f->csrf, 'version' => 'initial', 'year' => '2026', 'level' => $level,
            'id' => 'new', 'type' => $type, 'title_eu' => '', 'title_es' => ''];
    }

    protected function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function create(ModuleRuntimeContext $context, WebAdminConfig $config): WebAdminHttpRuntime
    {
        return $this->runtime;
    }

    private function upload(string $pdf): array
    {
        $tmp = $this->root . '/test-upload';
        file_put_contents($tmp, $pdf);
        clearstatcache(true, $tmp);
        return ['name' => '../../foreign.pdf', 'type' => 'application/pdf', 'tmp_name' => $tmp, 'size' => strlen($pdf), 'error' => UPLOAD_ERR_OK];
    }

    private function admin(string $action = '', array $data = [], ?string $pdf = null,
        bool $session = true, string $origin = 'https://example.test'): Response
    {
        $post = $action !== '';
        $files = $pdf === null ? [] : ['pdf' => $this->upload($pdf)];
        return $this->routes->dispatch(Request::fromInput(
            ['REQUEST_METHOD' => $post ? 'POST' : 'GET', 'REQUEST_URI' => '/admin/school-documents' . $action,
                'HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'],
            $post ? [] : $data, $post ? $data : [],
            $session ? ['LS_WEBADMIN_SID' => $this->f->sid] : [],
            ['Host' => 'example.test', 'Origin' => $origin, 'Content-Type' => $files ?
                'multipart/form-data; boundary=example' : 'application/x-www-form-urlencoded'],
            files: $files
        ));
    }

    private function deliver(string $url, string $method = 'GET'): ?Response
    {
        return ModulePublicRouteDispatcher::forProject($this->root, $this->env)
            ->dispatchBeforeLegacy(Request::fromInput(['REQUEST_METHOD' => $method, 'REQUEST_URI' => $url]));
    }

    private function form(string $year = '2026', string $kind = 'calendar'): array
    {
        $version = (new SchoolDocumentStore($this->root, $this->env))->read((int) $year, $kind)['version'];
        return ['csrf' => $this->f->csrf, 'version' => $version, 'year' => $year, 'kind' => $kind];
    }

    private function pdf(string $comment = 'first'): string
    {
        $data = "%PDF-1.4\n% $comment\n";
        $table = "xref\n0 4\n0000000000 65535 f \n";
        $objects = [
            '/Type /Catalog /Pages 2 0 R',
            '/Type /Pages /Kids [3 0 R] /Count 1',
            '/Type /Page /Parent 2 0 R /MediaBox [0 0 200 200]',
        ];
        foreach ($objects as $i => $body) {
            $table .= sprintf("%010d 00000 n \n", strlen($data));
            $data .= ($i + 1) . " 0 obj\n<< $body >>\nendobj\n";
        }
        return $data . $table . "trailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n" . strlen($data) . "\n%%EOF\n";
    }

    public function testOptInShellAndIndependentProviderRegistration(): void
    {
        $result = $this->admin('', ['year' => '2026']);
        self::assertSame(200, $result->status());
        self::assertStringContainsString('no-store', $result->headers()['Cache-Control']);
        self::assertStringContainsString('href="/admin/school-documents"', $result->body());
        self::assertStringContainsString('Curso 2026/2027', $result->body());
        self::assertSame(3, substr_count($result->body(), 'name="pdf"'));
        self::assertStringContainsString('webadmin-school-documents.css', $result->body());
        self::assertDirectoryDoesNotExist($this->root . '/shared');
        foreach ([true, false] as $enabled) {
            if (!$enabled) {
                unlink($this->root . '/App/config/modules/school-documents.php');
            }
            $registry = ModuleRegistry::forProject($this->root);
            self::assertSame($enabled, in_array(WebAdminSchoolDocumentsProvider::class, array_column($registry->routeProviders(), 'class'), true));
            self::assertSame($enabled, in_array(WebAdminSchoolDocumentsProvider::class, array_column($registry->webAdminNavigationProviders(), 'class'), true));
            self::assertSame($enabled, in_array(WebAdminSchoolDocumentsPublicProvider::class, array_column($registry->publicRouteProviders(), 'class'), true));
        }
    }

    public function testUploadDownloadReplaceWithdrawAndRetainOtherYears(): void
    {
        $initial = $this->form();
        self::assertNull(PublishedSchoolDocuments::find($this->root, 2026, 'calendar', $this->env));
        $pdf = $this->pdf();
        $response = $this->admin('/save', $initial, $pdf);
        self::assertSame(303, $response->status(), $response->body());
        self::assertSame('/admin/school-documents?year=2026&done=saved', $response->headers()['Location']);
        $links = PublishedSchoolDocuments::find($this->root, 2026, 'calendar', $this->env);
        self::assertSame(hash('sha256', $pdf), $links['sha256']);
        $view = $this->deliver($links['open']);
        self::assertNotNull($view);
        self::assertSame(200, $view->status());
        self::assertSame('application/pdf', $view->headers()['Content-Type']);
        self::assertStringStartsWith('inline;', $view->headers()['Content-Disposition']);
        self::assertSame($pdf, $view->body());
        self::assertSame('', $this->deliver($links['open'], 'HEAD')->body());
        self::assertStringStartsWith('attachment;', $this->deliver($links['download'])->headers()['Content-Disposition']);
        self::assertSame(409, $this->admin('/save', $initial, $pdf)->status());
        self::assertSame(303, $this->admin('/save', $this->form('2027', 'hh'), $pdf)->status());
        self::assertSame(303, $this->admin('/save', $this->form('2027', 'lh'), $pdf)->status());
        self::assertSame([2027, 2026], PublishedSchoolDocuments::years($this->root, $this->env));
        self::assertSame(303, $this->admin('/save', $this->form(), $this->pdf('second'))->status());
        self::assertSame(404, $this->deliver($links['open'])->status());
        $updated = PublishedSchoolDocuments::find($this->root, 2026, 'calendar', $this->env);
        self::assertSame($this->pdf('second'), $this->deliver($updated['download'])->body());
        self::assertSame(400, $this->admin('/remove', $this->form())->status());
        self::assertSame(303, $this->admin('/remove', ['confirm' => '1'] + $this->form())->status());
        self::assertSame([2027], PublishedSchoolDocuments::years($this->root, $this->env));
        self::assertSame(404, $this->deliver($updated['download'])->status());
        self::assertNull(PublishedSchoolDocuments::find($this->root, 2026, 'calendar', $this->env));
        self::assertSame(409, $this->admin('/save', $initial, $pdf)->status());
        self::assertNotNull(PublishedSchoolDocuments::find($this->root, 2027, 'hh', $this->env));
        self::assertNotNull(PublishedSchoolDocuments::find($this->root, 2027, 'lh', $this->env));
    }

    public function testExcludingTimetablesRevokesBothLinksAndExistingFormsWithoutDeletingRecords(): void
    {
        $pdf = $this->pdf();
        self::assertSame(303, $this->admin('/save', $this->form(), $pdf)->status());
        $calendar = PublishedSchoolDocuments::find($this->root, 2026, 'calendar', $this->env);
        foreach (['hh', 'lh'] as $kind) {
            self::assertSame(303, $this->admin('/save', $this->form('2027', $kind), $pdf)->status());
            $forms[$kind] = $this->form('2027', $kind);
            $links[$kind] = PublishedSchoolDocuments::find($this->root, 2027, $kind, $this->env);
            self::assertSame(200, $this->deliver($links[$kind]['open'])->status());
        }
        foreach ([['enabled' => true], ['enabled' => true, 'kinds' => ['calendar']]] as $config) {
            $this->configure($config);
            self::assertSame(['calendar'], array_keys(PublishedSchoolDocuments::kinds($this->root)));
            $html = $this->admin('', ['year' => '2027'])->body();
            self::assertSame(1, substr_count($html, 'name="pdf"'));
            self::assertStringContainsString('id="pdf-calendar"', $html);
            self::assertSame([2026], PublishedSchoolDocuments::years($this->root, $this->env));
            self::assertSame($pdf, $this->deliver($calendar['download'])->body());
            foreach (['hh', 'lh'] as $kind) {
                self::assertNull(PublishedSchoolDocuments::find($this->root, 2027, $kind, $this->env));
                self::assertStringNotContainsString('id="pdf-' . $kind . '"', $html);
                self::assertSame(403, $this->admin('/save', $forms[$kind], $this->pdf('replacement'))->status());
                self::assertSame(403, $this->admin('/remove', ['confirm' => '1'] + $forms[$kind])->status());
                foreach (['open', 'download'] as $operation) {
                    $url = $links[$kind][$operation];
                    self::assertStringNotContainsString($url, $html);
                    self::assertSame(404, $this->deliver($url)->status());
                    self::assertSame(404, $this->deliver($url, 'HEAD')->status());
                }
            }
        }
        $this->configure(['enabled' => true, 'kinds' => ['hh']]);
        self::assertSame([2027], PublishedSchoolDocuments::years($this->root, $this->env));
        self::assertSame($pdf, $this->deliver($links['hh']['download'])->body());
        self::assertSame(404, $this->deliver($links['lh']['open'])->status());
        self::assertSame(404, $this->deliver($calendar['open'])->status());
    }

    public function testMalformedOrEmptyAllowlistDoesNotActivatePublication(): void
    {
        foreach ([null, false, 'hh', [], ['typo'], ['calendar', 'unknown'], ['hh' => true], [['lh']]] as $kinds) {
            $this->configure(['enabled' => true, 'kinds' => $kinds]);
            self::assertFalse(PublishedSchoolDocuments::enabled($this->root));
            self::assertSame([], PublishedSchoolDocuments::kinds($this->root));
        }
    }

    public function testGenericDocumentsRequireBothRoleAndPermissionAndHaveNoPublicCalendar(): void
    {
        $calendarForm = $this->form();
        $store = $this->enableGenericDocuments();
        self::assertSame([], $store->levels);
        self::assertTrue($store->accepts('general', 'document'));
        self::assertFalse($store->accepts('general', 'timetable'));
        self::assertFalse($store->accepts('hh', 'document'));
        self::assertTrue(WebAdminSchoolDocumentsProvider::availableIn($this->root));
        self::assertFalse(WebAdminSchoolDocumentsPublicProvider::availableIn($this->root));
        self::assertSame([], PublishedSchoolDocuments::kinds($this->root));
        self::assertSame(403, $this->admin('/save', $calendarForm, $this->pdf())->status());

        $form = ['title_es' => 'Acta', 'scope' => 'all'] + $this->familyForm('general', 'document');
        self::assertTrue($store->publish($form, 1, UploadedFile::fromTestInput($this->upload($this->pdf()))));
        $member = new AccountPrincipal('a', 'a@example.test', 'A', ['portal'], ['member']);
        $rows = FamilySchoolDocuments::all($this->root, $member, $this->env);
        self::assertCount(1, $rows);
        self::assertSame($this->pdf(), $this->familyFile($rows[0]['open'], $member)->body());
        foreach ([
            new AccountPrincipal('b', 'b@example.test', 'B', ['portal'], ['guest']),
            new AccountPrincipal('c', 'c@example.test', 'C', [], ['member']),
        ] as $denied) {
            self::assertSame([], FamilySchoolDocuments::all($this->root, $denied, $this->env));
            self::assertSame(404, $this->familyFile($rows[0]['open'], $denied)->status());
            self::assertSame(404, $this->familyFile($rows[0]['download'], $denied, true)->status());
        }
    }

    public function testGenericDocumentsRejectInvalidAudiencesBeforeWriting(): void
    {
        $store = $this->enableGenericDocuments();
        $form = ['title_es' => 'Acta'] + $this->familyForm('general', 'document');
        $upload = UploadedFile::fromTestInput($this->upload($this->pdf()));
        $key = 'c' . str_repeat('a', 32);
        foreach ([
            [],
            ['scope' => 'keep'],
            ['scope' => 'all', 'categories' => [$key]],
            ['scope' => 'categories', 'categories' => []],
            ['scope' => 'categories', 'categories' => ['invalid']],
            ['scope' => 'categories', 'categories' => [$key, $key]],
            ['scope' => 'categories', 'categories' => ['key' => $key]],
        ] as $selection) {
            try {
                $store->publish($selection + $form, 1, $upload);
                self::fail('An invalid selection must not publish the document.');
            } catch (InvalidArgumentException) {
                self::assertSame([], $store->records());
            }
        }
        self::assertDirectoryDoesNotExist($this->root . '/shared');
    }

    public function testReplacingPdfPreservesExistingAudienceAndCannotWidenAccess(): void
    {
        $store = $this->enableGenericDocuments();
        $form = ['title_es' => 'Acta'] + $this->familyForm('general', 'document');
        self::assertTrue($store->publish(['scope' => 'all'] + $form, 1, UploadedFile::fromTestInput($this->upload($this->pdf()))));

        // Seed an existing restricted snapshot without a live Accounts database.
        $original = $store->records()[0];
        $original['audience'] = [
            'categories' => ['c' . str_repeat('a', 32)],
            'grants' => [hash('sha256', 'fixture') => true],
            'count' => 1,
        ];
        $dir = (new SchoolDocumentStore($this->root, $this->env))->familyRoot(false);
        file_put_contents($dir . '/2026-' . $original['id'] . '.json', json_encode($original, JSON_THROW_ON_ERROR));
        $replace = ['id' => $original['id'], 'version' => $original['version']] + $form;
        $next = UploadedFile::fromTestInput($this->upload($this->pdf('second')));
        foreach ([
            [],
            ['scope' => 'all'],
            ['scope' => 'categories', 'categories' => ['c' . str_repeat('b', 32)]],
            ['scope' => 'keep', 'categories' => $original['audience']['categories']],
        ] as $selection) {
            try {
                $store->publish($selection + $replace, 1, $next);
                self::fail('Replacing a PDF must not change its audience.');
            } catch (InvalidArgumentException) {
                self::assertSame([$original], $store->records());
            }
        }
        self::assertTrue($store->publish(['scope' => 'keep'] + $replace, 1, $next));
        $updated = $store->records()[0];
        self::assertSame($original['audience'], $updated['audience']);
        self::assertNotSame($original['version'], $updated['version']);
        self::assertSame(hash('sha256', $this->pdf('second')), $updated['sha256']);
        self::assertFalse($store->publish(['scope' => 'all'] + $replace, 1, null, true));
        self::assertSame([$updated], $store->records());

        $changeAccess = ['scope' => 'all', 'version' => $updated['version']] + $replace;
        self::assertTrue($store->publish($changeAccess, 1, null, true));
        $shared = $store->records()[0];
        self::assertArrayNotHasKey('audience', $shared);
        self::assertSame($updated['sha256'], $shared['sha256']);
        self::assertNotSame($updated['version'], $shared['version']);
    }

    public function testFamilyDocumentsUseAccountsOnlyAndCanBeReplacedAndRevoked(): void
    {
        $form = $this->familyForm();
        $pdf = $this->pdf('school');
        self::assertSame(404, $this->admin('/family-save', $form, $pdf)->status());
        $family = $this->enableFamilies();
        $noAccess = new AccountPrincipal('other', 'account@example.test', 'Other', []);
        $html = $this->admin('', ['year' => '2026'])->body();
        self::assertStringContainsString('action="/admin/school-documents/family-save"', $html);
        self::assertStringNotContainsString('id="pdf-calendar"', $html);
        self::assertStringContainsString('id="webadmin-nav-documents"', $html);
        self::assertStringNotContainsString('Documentos escolares', $html);
        $public = $this->admin('', ['year' => '2026', 'view' => 'public'])->body();
        self::assertStringContainsString('id="pdf-calendar"', $public);
        self::assertStringNotContainsString('id="pdf-hh"', $public);
        self::assertStringNotContainsString('/family-save', $public);
        self::assertSame(403, $this->admin('/family-save', ['csrf' => 'bad'] + $form, $pdf)->status());
        self::assertSame(403, $this->admin('/family-save', ['level' => 'hh1'] + $form, $pdf)->status());
        self::assertSame(400, $this->admin('/family-save', $form, $pdf, true, 'https://other.example.test')->status());
        self::assertSame(422, $this->admin('/family-save', $form, '%PDF-1.6 incomplete')->status());
        $response = $this->admin('/family-save', $form, $pdf);
        self::assertSame(303, $response->status(), $response->body());
        self::assertSame('/admin/school-documents?year=2026&done=family-saved', $response->headers()['Location']);
        self::assertSame(422, $this->admin('/family-save', $form, $pdf)->status());
        self::assertSame([], FamilySchoolDocuments::all($this->root, $noAccess, $this->env));
        self::assertSame([], PublishedSchoolDocuments::years($this->root, $this->env));
        self::assertNull(PublishedSchoolDocuments::find($this->root, 2026, 'hh', $this->env));
        self::assertSame(404, $this->deliver('/_liquidstack/school-documents/2026/hh/' . hash('sha256', $pdf) . '/open.pdf')->status());

        $rows = FamilySchoolDocuments::all($this->root, $family, $this->env);
        self::assertCount(1, $rows);
        $row = $rows[0];
        self::assertSame('HH · 2026/2027', $row['title']['eu']);
        self::assertSame(['year', 'level', 'type', 'title', 'bytes', 'open', 'download'], array_keys($row));
        self::assertStringStartsWith('/_liquidstack/accounts/file?id=school-2026-', $row['open']);
        self::assertSame(404, $this->familyFile($row['open'], $noAccess)->status());
        self::assertSame(404, $this->familyFile($row['open'] . 'x', $family)->status());
        $download = $this->familyFile($row['download'], $family);
        self::assertSame(200, $download->status());
        self::assertSame($pdf, $download->body());
        self::assertStringContainsString('no-store', $download->headers()['Cache-Control']);
        self::assertStringStartsWith('attachment;', $download->headers()['Content-Disposition']);
        self::assertStringStartsWith('inline;', $this->familyFile($row['open'], $family)->headers()['Content-Disposition']);
        self::assertSame('', $this->familyFile($row['open'], $family, true)->body());

        $html = $this->admin('', ['year' => '2026'])->body();
        self::assertStringContainsString('HH · 2026/2027', $html);
        self::assertStringNotContainsString($row['open'], $html);
        self::assertSame(1, preg_match('~name="id" value="([a-f0-9]{24})"><input type="hidden" name="version" value="([a-f0-9]{32})"~', $html, $m));
        $replace = ['id' => $m[1], 'version' => $m[2]] + $form;
        self::assertSame(303, $this->admin('/family-save', $replace, $this->pdf('second'))->status());
        self::assertSame(404, $this->familyFile($row['open'], $family)->status());
        self::assertSame(409, $this->admin('/family-save', $replace, $this->pdf('stale'))->status());
        $next = FamilySchoolDocuments::all($this->root, $family, $this->env)[0];
        self::assertSame($this->pdf('second'), $this->familyFile($next['open'], $family)->body());
        preg_match('~name="id" value="([a-f0-9]{24})"><input type="hidden" name="version" value="([a-f0-9]{32})"~',
            $this->admin('', ['year' => '2026'])->body(), $m);
        $remove = ['id' => $m[1], 'version' => $m[2]] + $form;
        unset($remove['title_eu'], $remove['title_es']);
        self::assertSame(400, $this->admin('/family-remove', $remove)->status());
        self::assertSame(303, $this->admin('/family-remove', ['confirm' => '1'] + $remove)->status());
        self::assertSame(404, $this->familyFile($next['download'], $family)->status());
        self::assertSame([], FamilySchoolDocuments::all($this->root, $family, $this->env));
    }

    public function testFamiliesShareLevelsAndAdditionalPdfTitlesWithoutPublicFallback(): void
    {
        $family = $this->enableFamilies();
        $pdf = $this->pdf();
        $form = $this->familyForm('hh2', 'document');
        self::assertSame(422, $this->admin('/family-save', $form, $pdf)->status());
        self::assertSame(422, $this->admin('/family-save', ['title_eu' => '<tag>'] + $form, $pdf)->status());
        self::assertSame(303, $this->admin('/family-save', ['title_eu' => 'Liburuak'] + $form, $pdf)->status());
        self::assertSame(303, $this->admin('/family-save', ['title_eu' => 'Irteerak', 'title_es' => 'Excursiones'] + $form, $pdf)->status());
        foreach (['hh','lh','hh2','hh3','hh4','hh5','lh1','lh2','lh3','lh4','lh5','lh6'] as $level) {
            self::assertSame(303, $this->admin('/family-save', $this->familyForm($level), $pdf)->status());
        }
        self::assertSame(303, $this->admin('/family-save', ['year' => '2027'] + $this->familyForm('lh6'), $pdf)->status());
        $all = FamilySchoolDocuments::all($this->root, $family, $this->env);
        self::assertCount(15, $all);
        self::assertSame(2027, $all[0]['year']);
        self::assertContains(['eu' => 'Irteerak', 'es' => 'Excursiones'], array_column($all, 'title'));
        self::assertContains(['eu' => 'Liburuak', 'es' => 'Liburuak'], array_column($all, 'title'));
        $this->configure(['enabled' => true, 'kinds' => ['calendar', 'hh', 'lh'], 'private' => ['levels' => ['hh'], 'permission' => 'portal']]);
        self::assertSame(['calendar'], array_keys(PublishedSchoolDocuments::kinds($this->root)));
        self::assertCount(1, FamilySchoolDocuments::all($this->root, $family, $this->env));
        self::assertSame(404, $this->familyFile($all[0]['download'], $family)->status());
        self::assertSame(303, $this->admin('/save', $this->form(), $pdf)->status());
        self::assertSame([2026], PublishedSchoolDocuments::years($this->root, $this->env));
        file_put_contents($this->root . '/composer.json', '{"require":{"liquidstack/webadmin":"*"}}');
        self::assertSame([], FamilySchoolDocuments::all($this->root, $family, $this->env));
        self::assertSame(404, $this->familyFile($all[1]['open'], $family)->status());
        self::assertSame(403, $this->admin('/family-save', $this->familyForm(), $pdf)->status());
        $this->register();
        self::assertStringNotContainsString('/family-save', $this->admin()->body());
    }

    private function assertDocumentRedirect(Response $response, string $done): void
    {
        self::assertSame(303, $response->status(), $done);
        self::assertSame('/admin/school-documents?year=2026&done=' . $done, $response->headers()['Location']);
    }

    public function testPublicLibraryUsesDedicatedHttpActionsAndKeepsTheCalendarIntact(): void
    {
        $fields = ['placement' => 'fixed', 'date' => '', 'title_es' => 'Guía'] + $this->familyForm('general', 'document');
        $pdf = $this->pdf('public');
        self::assertSame(404, $this->admin('/library-save', $fields, $pdf)->status());
        $this->configure(['enabled' => true, 'kinds' => ['calendar'], 'public_library' => true]);
        $this->register();
        $this->assertDocumentRedirect($this->admin('/save', $this->form(), $this->pdf('calendar')), 'saved');
        $calendar = PublishedSchoolDocuments::find($this->root, 2026, 'calendar', $this->env);
        $store = FamilyDocumentStore::forPublicProject($this->root, $this->env);
        self::assertNotNull($store);
        $html = $this->admin('', ['view' => 'public', 'year' => '2026'])->body();
        self::assertStringContainsString('action="/admin/school-documents/library-save"', $html);
        self::assertStringContainsString('id="pdf-calendar"', $html);
        self::assertStringNotContainsString('/family-save', $html);
        self::assertStringNotContainsString('name="scope"', $html);
        self::assertSame(403, $this->admin('/library-save', ['csrf' => 'invalid'] + $fields, $pdf)->status());
        self::assertSame(400, $this->admin('/library-save', $fields, $pdf, true, 'https://other.example.test')->status());
        foreach ([
            ['scope' => 'all'], ['categories' => ['c' . str_repeat('a', 32)]],
            ['type' => 'timetable', 'level' => 'hh'], ['level' => 'lh'],
            ['placement' => 'dated', 'date' => '2026-02-29'],
        ] as $invalid) {
            self::assertContains($this->admin('/library-save', $invalid + $fields, $pdf)->status(), [400, 403, 422]);
        }
        self::assertSame([], $store->records());
        $this->assertDocumentRedirect($this->admin('/library-save', $fields, $pdf), 'library-saved');
        $record = $store->records()[0];
        $first = $store->publicLinks($record);
        $html = $this->admin('', ['done' => 'library-saved', 'year' => '2026'])->body();
        self::assertStringContainsString('action="/admin/school-documents/library-edit"', $html);
        self::assertStringContainsString('action="/admin/school-documents/library-remove"', $html);
        self::assertStringContainsString('href="' . $first['open'] . '"', $html);
        self::assertSame($pdf, $this->deliver($first['download'])->body());
        $edit = ['id' => $record['id'], 'version' => $record['version'], 'placement' => 'dated',
            'date' => '2027-01-17', 'title_es' => 'Guía actualizada'] + $fields;
        self::assertSame(400, $this->admin('/library-edit', $edit, $pdf)->status());
        self::assertSame(400, $this->admin('/library-edit', $edit + ['confirm' => '1'])->status());
        self::assertSame(400, $this->admin('/library-edit', $edit + ['scope' => 'all'])->status());
        self::assertSame(400, $this->admin('/library-edit', array_diff_key($edit, ['placement' => true]))->status());
        self::assertSame(403, $this->admin('/library-edit', ['csrf' => 'expired'] + $edit)->status());
        self::assertSame([$record], $store->records());
        $this->assertDocumentRedirect($this->admin('/library-edit', $edit), 'library-edited');
        self::assertSame(409, $this->admin('/library-edit', $edit)->status());
        self::assertSame(404, $this->deliver($first['open'])->status());
        $updated = PublishedSchoolDocuments::library($this->root, $this->env)[0];
        self::assertSame('Guía actualizada', $updated['title']['es']);
        self::assertSame('dated', $updated['placement']);
        self::assertSame('2027-01-17', $updated['date']);
        self::assertSame($pdf, $this->deliver($updated['open'])->body());
        $remove = array_intersect_key($edit, array_flip(['csrf', 'year', 'id', 'type', 'level']));
        $remove['version'] = $store->records()[0]['version'];
        self::assertSame(400, $this->admin('/library-remove', $remove)->status());
        self::assertSame(400, $this->admin('/library-remove', $remove + ['confirm' => '0'])->status());
        $this->assertDocumentRedirect($this->admin('/library-remove', $remove + ['confirm' => '1']), 'library-removed');
        self::assertSame(404, $this->deliver($updated['download'])->status());
        self::assertSame([], $store->records());
        self::assertSame($this->pdf('calendar'), $this->deliver($calendar['open'])->body());
    }

    public function testPrivateMetadataEditMaintainsRolePermissionAndScopeBoundaries(): void
    {
        $this->enableAccounts();
        $this->configure(['enabled' => true, 'kinds' => [], 'public_library' => true,
            'private' => ['permission' => 'portal', 'role' => 'member', 'levels' => ['hh']]]);
        $this->register();
        $public = FamilyDocumentStore::forPublicProject($this->root, $this->env);
        $private = FamilyDocumentStore::forProject($this->root, $this->env);
        $publicForm = ['title_es' => 'Información general', 'placement' => 'fixed', 'date' => '']
            + $this->familyForm('general', 'document');
        $privateForm = ['title_es' => 'Acta interna', 'placement' => 'dated', 'date' => '2026-12-14']
            + $this->familyForm('hh', 'document');
        $this->assertDocumentRedirect($this->admin('/library-save', $publicForm, $this->pdf('web')), 'library-saved');
        $this->assertDocumentRedirect($this->admin('/family-save', $privateForm, $this->pdf('internal')), 'family-saved');
        $web = $public->records()[0];
        $internal = $private->records()[0];
        $webRef = array_intersect_key($web, ['id' => true, 'version' => true]);
        $privateRef = array_intersect_key($internal, ['id' => true, 'version' => true]);
        $member = new AccountPrincipal('a', 'member@example.test', 'A', ['portal'], ['member']);
        $first = FamilySchoolDocuments::all($this->root, $member, $this->env)[0];
        self::assertSame(409, $this->admin('/library-edit', $privateRef + $publicForm)->status());
        self::assertSame(409, $this->admin('/family-edit', $webRef + $privateForm)->status());
        self::assertSame(409, $this->admin('/library-save', $privateRef + $publicForm, $this->pdf('new'))->status());
        self::assertSame(409, $this->admin('/family-save', $webRef + $privateForm, $this->pdf('new'))->status());
        $remove = ['confirm' => '1', 'year' => '2026', 'type' => 'document', 'csrf' => $this->f->csrf];
        self::assertSame(409, $this->admin('/library-remove', $privateRef + $remove + ['level' => 'general'])->status());
        self::assertSame(409, $this->admin('/family-remove', $webRef + $remove + ['level' => 'hh'])->status());
        self::assertSame([$web], $public->records());
        self::assertSame([$internal], $private->records());
        $edit = ['placement' => 'fixed', 'date' => '', 'title_eu' => 'Akta'] + $privateRef + $privateForm;
        foreach ([['scope' => 'all'], ['categories' => ['c' . str_repeat('a', 32)]], ['confirm' => '1']] as $extra) {
            self::assertSame(400, $this->admin('/family-edit', $edit + $extra)->status());
        }
        self::assertSame(400, $this->admin('/family-edit', $edit, $this->pdf())->status());
        self::assertSame(400, $this->admin('/family-edit', ['type' => 'timetable'] + $edit)->status());
        $this->assertDocumentRedirect($this->admin('/family-edit', $edit), 'family-edited');
        self::assertSame(409, $this->admin('/family-edit', $edit)->status());
        self::assertSame(404, $this->familyFile($first['open'], $member)->status());
        $next = FamilySchoolDocuments::all($this->root, $member, $this->env)[0];
        self::assertSame('fixed', $next['placement']);
        self::assertSame('Akta', $next['title']['eu']);
        self::assertSame($this->pdf('internal'), $this->familyFile($next['download'], $member)->body());
        foreach ([
            new AccountPrincipal('b', 'guest@example.test', 'B', ['portal'], ['guest']),
            new AccountPrincipal('c', 'other@example.test', 'C', [], ['member']),
        ] as $denied) {
            self::assertSame([], FamilySchoolDocuments::all($this->root, $denied, $this->env));
            self::assertSame(404, $this->familyFile($next['open'], $denied)->status());
            self::assertSame(404, $this->familyFile($next['download'], $denied, true)->status());
        }
        $result = $this->admin('', ['year' => '2026', 'done' => 'family-edited'])->body();
        self::assertStringContainsString('/family-edit', $result);
        self::assertStringNotContainsString('/library-edit', $result);
        $website = $this->admin('', ['year' => '2026', 'view' => 'public'])->body();
        self::assertStringNotContainsString('Acta interna', $website);
        self::assertSame(['Información general'], array_column(array_column(PublishedSchoolDocuments::library($this->root, $this->env), 'title'), 'es'));
        $this->f->pdo->exec("DELETE FROM wa_role_capabilities WHERE capability_id IN (SELECT id FROM wa_capabilities WHERE code='webadmin.calendar.publish')");
        self::assertSame(403, $this->admin('/family-edit', $edit)->status());
        self::assertSame(403, $this->admin('/library-edit', $webRef + $publicForm)->status());
    }

    public function testEditingATargetedDocumentOverHttpCannotRefreshOrExpandItsAudience(): void
    {
        $store = $this->enableGenericDocuments();
        $form = ['placement' => 'fixed', 'date' => '', 'title_es' => 'Circular'] + $this->familyForm('general', 'document');
        $this->assertDocumentRedirect($this->admin('/family-save', $form + ['scope' => 'all'], $this->pdf()), 'family-saved');
        // A stored grant from an earlier publication. A metadata edit must not query or recompute recipients.
        $record = $store->records()[0];
        $record['audience'] = ['categories' => ['c' . str_repeat('a', 32)],
            'grants' => [hash('sha256', 'fixture') => true], 'count' => 1];
        $dir = (new SchoolDocumentStore($this->root, $this->env))->familyRoot(false);
        file_put_contents($dir . '/2026-' . $record['id'] . '.json', json_encode($record, JSON_THROW_ON_ERROR));
        $edit = ['id' => $record['id'], 'version' => $record['version'], 'title_es' => 'Circular revisada',
            'placement' => 'dated', 'date' => '2025-11-02'] + $form;
        self::assertSame(400, $this->admin('/family-edit', $edit + ['scope' => 'all'])->status());
        self::assertSame(400, $this->admin('/family-edit', $edit + ['categories' => $record['audience']['categories']])->status());
        $this->assertDocumentRedirect($this->admin('/family-edit', $edit), 'family-edited');
        $edited = $store->records()[0];
        self::assertSame($record['audience'], $edited['audience']);
        self::assertSame($record['sha256'], $edited['sha256']);
        self::assertNotSame($record['version'], $edited['version']);
        self::assertSame('2025-11-02', $edited['date']);
        self::assertSame('Circular revisada', $edited['title']['es']);
        $this->f->pdo->exec("DELETE FROM wa_role_capabilities WHERE capability_id IN (SELECT id FROM wa_capabilities WHERE code='webadmin.users.capabilities.manage')");
        self::assertSame(403, $this->admin('/family-edit', ['version' => $edited['version']] + $edit)->status());
        self::assertSame([$edited], $store->records());
    }

    public function testNoWritesWithInvalidScopeSessionOriginCsrfOrPermission(): void
    {
        $form = $this->form();
        $pdf = $this->pdf();
        self::assertSame(303, $this->admin('/save', $form, $pdf, false)->status());
        self::assertSame(400, $this->admin('/save', $form, $pdf, true, 'https://other.example.test')->status());
        self::assertSame(403, $this->admin('/save', ['csrf' => 'invalid'] + $form, $pdf)->status());
        self::assertSame(400, $this->admin('/save', ['kind' => '../bad'] + $form, $pdf)->status());
        self::assertSame(400, $this->admin('/save', ['year' => '1999'] + $form, $pdf)->status());
        self::assertSame(400, $this->admin('/save', $form)->status());
        $this->f->pdo->exec("DELETE FROM wa_role_capabilities WHERE capability_id IN (SELECT id FROM wa_capabilities WHERE code='webadmin.calendar.publish')");
        self::assertSame(403, $this->admin('/save', $form, $pdf)->status());
        self::assertStringNotContainsString('name="pdf"', $this->admin()->body());
        self::assertDirectoryDoesNotExist($this->root . '/shared');
    }

    public function testUntrustedOrIncompleteFilesDoNotReplaceLastPublication(): void
    {
        self::assertSame(303, $this->admin('/save', $this->form(), $this->pdf())->status());
        foreach (['<html>Hello</html>', '%PDF-1.4 truncated', $this->pdf('/JavaScript'), $this->pdf('/J#53'),
            $this->pdf('/EmbeddedFile /Subtype /text'), $this->pdf('long') . str_repeat('X', 5 * 1024 * 1024)] as $pdf) {
            self::assertSame(422, $this->admin('/save', $this->form(), $pdf)->status());
        }
        $published = PublishedSchoolDocuments::find($this->root, 2026, 'calendar', $this->env);
        self::assertSame(hash('sha256', $this->pdf()), $published['sha256']);
        file_put_contents($this->root . '/shared/school-documents/2026-calendar.record', 'broken');
        self::assertNull(PublishedSchoolDocuments::find($this->root, 2026, 'calendar', $this->env));
        self::assertSame(503, $this->deliver($published['open'])->status());
    }
}
