<?php

declare(strict_types=1);

use App\Core\Commerce\Admin\CommerceAdminReadRepository;
use App\Core\Commerce\Admin\CommerceAdminInquiryReplyService;
use App\Core\Commerce\Admin\CommerceAdminMediaRepository;
use App\Core\Commerce\Admin\CommerceAdminTaxonomyRepository;
use App\Core\Commerce\CommerceCapabilities;
use App\Core\Commerce\CommerceCatalogService;
use App\Core\Commerce\Configuration\CommerceConfig;
use App\Core\Commerce\Http\CommerceAdminHtmlRenderer;
use App\Core\Commerce\Http\CommerceAdminHttpController;
use App\Core\Commerce\Http\CommerceAdminHttpRuntime;
use App\Core\Commerce\Persistence\CommerceTableNames;
use App\Core\Commerce\Persistence\PdoCommerceCatalogRepository;
use App\Core\Http\Request;
use App\Core\Modules\Commerce\CommerceMigrationProvider;
use App\Core\Modules\Migrations\MigrationDefinition;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\WebAdmin\WebAdminMigrationProvider;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationRepository;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationService;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Authorization\WebAdminMutationActorGate;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalog;
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;
use App\Core\WebAdmin\Media\MediaService;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Profile\PdoWebAdminProfileRepository;
use App\Core\WebAdmin\Security\PasswordHasher;
use App\Core\WebAdmin\Security\SecureTokenGenerator;
use App\Core\WebAdmin\Security\SecurityKey;
use App\Core\WebAdmin\Support\ClockInterface;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/CommerceProductEditorScenarios.php';
require_once __DIR__ . '/CommerceInquiryReplyScenarios.php';
require_once __DIR__ . '/CommerceInquiryListingScenarios.php';

final class CommerceAdminTestClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2030-01-01 10:00:00 UTC');
    }
}

final class CommerceAdminControllerTest extends TestCase
{
    use CommerceProductEditorScenarios;
    use CommerceInquiryReplyScenarios;
    use CommerceInquiryListingScenarios;

    private PDO $pdo;
    private CommerceAdminHttpController $controller;
    private CommerceAdminHttpRuntime $runtime;
    private string $session;
    private string $csrf;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $webScope = MigrationScope::forTablePrefix('webadmin', 'ls_webadmin_');
        $commerceScope = MigrationScope::forTablePrefix('commerce', 'ls_commerce_');
        foreach (WebAdminMigrationProvider::migrations() as $migration) {
            $this->apply($migration, $webScope);
        }
        foreach (CommerceMigrationProvider::migrations() as $migration) {
            $this->apply(
                $migration,
                $migration->targetScopeModuleId() === 'webadmin'
                    ? $webScope : $commerceScope
            );
        }

        $clock = new CommerceAdminTestClock();
        $config = new WebAdminConfig(
            '/admin',
            'ls_webadmin_',
            'LS_WEBADMIN_SID',
            300,
            3600,
            'test'
        );
        $key = SecurityKey::fromRawBytes(str_repeat('K', 32));
        $tokens = new SecureTokenGenerator();
        $this->session = rtrim(strtr(base64_encode(str_repeat('S', 32)), '+/', '-_'), '=');
        $this->csrf = $key->deriveToken('csrf.session', $this->session);
        $this->seedActor($tokens);
        $webTables = WebAdminTableNames::fromPdo($this->pdo, 'ls_webadmin_');
        $commerceTables = CommerceTableNames::fromPdo($this->pdo, 'ls_commerce_');
        $hasher = PasswordHasher::productive();
        $authentication = new WebAdminAuthenticationService(
            new WebAdminAuthenticationRepository($this->pdo, $webTables),
            $config,
            $key,
            $clock,
            new RandomUuidV4Generator(),
            $hasher,
            $tokens
        );
        $authorization = new WebAdminAuthorizationService(
            $this->pdo,
            $webTables,
            $clock,
            $tokens,
            $hasher
        );
        $commerceConfig = CommerceConfig::defaults(['es', 'eu']);
        $repository = new PdoCommerceCatalogRepository($this->pdo, $commerceTables);
        $mutationGate = new WebAdminMutationActorGate(
            $this->pdo,
            $webTables,
            $config,
            $key,
            $clock,
            $tokens,
            $hasher
        );
        $runtime = new CommerceAdminHttpRuntime(
            ['es', 'eu'],
            $commerceConfig,
            $config,
            new CommerceCatalogService($repository, 'es', ['es', 'eu']),
            new CommerceAdminReadRepository(
                $this->pdo,
                $commerceTables,
                $webTables,
                true
            ),
            $authentication,
            $authorization,
            new WebAdminNavigationCatalog([
                new WebAdminNavigationItem(
                    'commerce',
                    'Productos',
                    '/commerce',
                    CommerceCapabilities::PRODUCTS_VIEW
                ),
                new WebAdminNavigationItem(
                    'commerce',
                    'Categorías y atributos',
                    '/commerce/taxonomies',
                    CommerceCapabilities::TAXONOMIES_VIEW
                ),
            ]),
            $this->pdo,
            $mutationGate,
            $clock,
            new CommerceAdminMediaRepository(
                $this->pdo,
                $commerceTables,
                $webTables,
                $mutationGate,
                true
            ),
            new CommerceAdminTaxonomyRepository(
                $this->pdo,
                $commerceTables,
                $mutationGate
            ),
            new CommerceAdminInquiryReplyService($this->pdo, $commerceTables, $mutationGate),
            new PdoWebAdminProfileRepository($this->pdo, $webTables)
        );
        $this->runtime = $runtime;
        $this->controller = new CommerceAdminHttpController($runtime);
    }

    public function testProductSearchPrecedesPaginationAndTreatsWildcardsLiterally(): void
    {
        for ($i = 1; $i <= 26; ++$i) {
            $form = $this->productForm();
            $form['sku'] = 'S-' . $i;
            $form['title'] = 'Serie Norte ' . $i;
            $form['slug'] = 'serie-norte-' . $i;
            self::assertSame(303, $this->controller->create($this->post('/admin/commerce/products/create', $form))->status());
        }
        $list = fn(array $query) => $this->controller->index($this->get('/admin/commerce', 'GET', $query))->body();
        $first = $list(['q' => 'serie norte']);
        self::assertSame(25, substr_count($first, '<th scope="row">'));
        self::assertStringContainsString('rel="next" href="/admin/commerce?q=serie%20norte&amp;page=2"', $first);
        self::assertStringContainsString('Disponible', $first);
        self::assertStringContainsString('Borrador', $first);
        self::assertStringNotContainsString('>active<', $first);
        self::assertStringContainsString('>Español<', $first);
        $second = $list(['page' => '2', 'q' => 'serie norte']);
        self::assertSame(1, substr_count($second, '<th scope="row">'));
        self::assertStringContainsString('rel="prev"', $second);
        self::assertStringNotContainsString('rel="next"', $second);
        self::assertStringContainsString('Serie Norte 1<', $second);
        self::assertSame(1, preg_match('~href="/admin/commerce/products/edit\?([^"]+)"~', $second, $match));
        parse_str(html_entity_decode($match[1]), $params);
        self::assertSame('serie norte', $params['q']);
        self::assertSame('2', $params['page']);
        $edit = fn (array $query) => $this->controller->edit($this->get('/admin/commerce/products/edit', 'GET', $query));
        $editor = $edit($params);
        self::assertSame(200, $editor->status());
        self::assertStringContainsString('data-webadmin-return href="/admin/commerce?q=serie%20norte&amp;page=2"', $editor->body());
        self::assertStringContainsString('data-webadmin-dialog-close href="/admin/commerce?q=serie%20norte&amp;page=2"', $editor->body());
        self::assertStringContainsString('&amp;locale=eu&amp;q=serie%20norte&amp;page=2"', $editor->body());
        foreach (['page' => '0', 'q' => "a\nb", 'return' => '/admin', 'status' => 'sent'] as $key => $value) {
            self::assertSame(400, $edit([$key => $value] + $params)->status(), $key);
        }
        self::assertStringContainsString('Serie Norte 1<', $list(['q' => ' s-1 ']));
        self::assertStringContainsString('No hay productos que coincidan', $list(['q' => '%_']));
        $invalid = $list(['q' => '"><img src=x>']);
        self::assertStringNotContainsString('<img src=x>', $invalid);
        self::assertStringContainsString('&quot;&gt;&lt;img src=x&gt;', $invalid);
        $head = $this->controller->index($this->get('/admin/commerce', 'HEAD', ['q' => 'serie']));
        self::assertSame(200, $head->status());
        self::assertSame('', $head->body());
    }

    public function testProductSearchCountsCharactersAndRejectsControlCodes(): void
    {
        $status = fn (string $q) => $this->controller
            ->index($this->get('/admin/commerce', 'GET', ['q' => $q]))->status();
        self::assertSame(200, $status(str_repeat('á', 240)));
        self::assertSame(400, $status(str_repeat('á', 241)));
        self::assertSame(400, $status("test\n"));
        self::assertSame(400, $status("\xFF"));
    }

    public function testReadOnlyCatalogRetainsDataWithoutMutationLinks(): void
    {
        $body = (new CommerceAdminHtmlRenderer())->products('/privado/commerce', [[
            'title' => 'Modelo <5>', 'sku' => 'A & B', 'locale' => 'eu',
            'editorial_status' => 'active', 'availability_status' => 'reserved',
            'price_minor' => null,
        ]], false, new WebAdminShellContext('/privado', null));
        foreach (['Modelo &lt;5&gt;', 'A &amp; B', 'Euskera', 'Activo', 'Reservado', 'A consultar', 'Solo lectura'] as $label) {
            self::assertStringContainsString($label, $body);
        }
        self::assertStringNotContainsString('data-webadmin-dialog-url', $body);
        self::assertStringNotContainsString('/media/file', $body);
        foreach (['/products/new', '/products/edit', '/commerce/settings'] as $uri) {
            self::assertStringNotContainsString($uri, $body);
        }
    }

    public function testNewProductExplainsDraftAndPrimaryLanguage(): void
    {
        $body = $this->controller->newProduct($this->get('/admin/commerce/products/new'))->body();
        self::assertStringContainsString('borrador en <strong>Español</strong>', $body);
        self::assertStringContainsString('Referencia (SKU)', $body);
        self::assertStringContainsString('Dirección web (slug)', $body);
        self::assertStringContainsString('Guardar borrador', $body);
        self::assertStringContainsString('data-webadmin-dialog-content', $body);
        self::assertStringContainsString('data-webadmin-panel="Ficha"', $body);
        self::assertStringContainsString('data-webadmin-panel="Venta"', $body);
        self::assertStringNotContainsString('data-webadmin-panel="Imágenes"', $body);
        self::assertStringNotContainsString('data-webadmin-panel="Clasificación"', $body);
        self::assertStringNotContainsString('fallback', $body);
        self::assertStringContainsString('data-commerce-add-category', $body);
        self::assertStringContainsString('<select name="canonical"><option value="">Elegir más adelante</option>', $body);
        self::assertStringContainsString('aria-label="Nueva categoría"', $body);
        self::assertStringContainsString('action="/admin/commerce/taxonomies/categories/create"', $body);
        self::assertStringContainsString('data-commerce-cancel-category', $body);
        self::assertStringNotContainsString('>Gestionar categorías</a>', $body);
    }

    public function testQuickCategoryCreationReturnsOnlyTheIdAndLinksTheFirstDraft(): void
    {
        $path = '/admin/commerce/taxonomies/categories/create';
        $fields = ['csrf' => $this->csrf, 'name' => 'Furgonetas', 'slug' => 'furgonetas', 'parent' => ''];
        $badToken = $this->post($path, ['csrf' => str_repeat('x', 43)] + $fields, json: true);
        self::assertSame(403, $this->controller->createCategory($badToken)->status());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ls_commerce_categories')->fetchColumn());

        $response = $this->controller->createCategory($this->post($path, $fields, json: true));
        self::assertSame(201, $response->status());
        self::assertStringStartsWith('application/json', $response->headers()['Content-Type']);
        self::assertSame('Accept', $response->headers()['Vary']);
        self::assertStringContainsString('no-store', $response->headers()['Cache-Control']);
        $data = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['id'], array_keys($data));
        self::assertMatchesRegularExpression('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $data['id']);
        self::assertSame([$data['id']], $this->pdo->query('SELECT public_id FROM ls_commerce_categories')->fetchAll(PDO::FETCH_COLUMN));
        $body = $this->controller->newProduct($this->get('/admin/commerce/products/new'))->body();
        self::assertStringContainsString('<option value="' . $data['id'] . '">Furgonetas</option>', $body);
        self::assertStringContainsString('data-commerce-add-category', $body);

        $created = $this->controller->create($this->post(
            '/admin/commerce/products/create', ['canonical' => $data['id']] + $this->productForm()
        ));
        self::assertSame(303, $created->status());
        $assigned = $this->pdo->query('SELECT c.public_id, p.lock_version FROM ls_commerce_products p '
            . 'JOIN ls_commerce_product_categories pc ON pc.product_id = p.id AND pc.category_id = p.canonical_category_id '
            . 'JOIN ls_commerce_categories c ON c.id = pc.category_id');
        self::assertSame([['public_id' => $data['id'], 'lock_version' => 1]], $assigned->fetchAll());
    }

    public function testInvalidOrMissingInitialCategoryLeavesNoPartialDraftAndEmptyIsAllowed(): void
    {
        $path = '/admin/commerce/products/create';
        $before = $this->editorSnapshot();
        foreach ([
            ['malformed', 400, 'invalid'],
            ['00000000-0000-4000-8000-000000000001', 404, 'missing'],
        ] as [$id, $status, $reason]) {
            $request = $this->post($path, ['canonical' => $id] + $this->productForm());
            $this->editorFailure($this->controller->create($request), $status, $reason);
            self::assertSame($before, $this->editorSnapshot());
        }
        $empty = $this->post($path, ['canonical' => ''] + $this->productForm());
        self::assertSame(303, $this->controller->create($empty)->status());
        self::assertSame([null], $this->pdo->query('SELECT canonical_category_id FROM ls_commerce_products')
            ->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame([], $this->editorSnapshot()['product_categories']);
    }

    public function testProductCreationCanUseAnExistingCategoryOnlyWithTaxonomyViewPermission(): void
    {
        $id = $this->editorCategory('vehiculos');
        $revoke = $this->pdo->prepare('DELETE FROM ls_webadmin_user_capabilities WHERE capability_id IN '
            . '(SELECT id FROM ls_webadmin_capabilities WHERE code = :code)');
        self::assertTrue($revoke->execute(['code' => CommerceCapabilities::TAXONOMIES_EDIT]));
        $body = $this->controller->newProduct($this->get('/admin/commerce/products/new'))->body();
        self::assertStringContainsString('name="canonical"', $body);
        self::assertStringContainsString('<option value="' . $id . '">Vehiculos</option>', $body);
        self::assertStringNotContainsString('data-commerce-add-category', $body);
        self::assertStringNotContainsString('/taxonomies/categories/create', $body);
        $quick = $this->post('/admin/commerce/taxonomies/categories/create', [
            'csrf' => $this->csrf, 'name' => 'Otra', 'slug' => 'otra', 'parent' => '',
        ], json: true);
        self::assertSame(403, $this->controller->createCategory($quick)->status());
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ls_commerce_categories')->fetchColumn());
        $path = '/admin/commerce/products/create';
        $fields = ['canonical' => $id] + $this->productForm();
        self::assertSame(303, $this->controller->create($this->post($path, $fields))->status());

        self::assertTrue($revoke->execute(['code' => CommerceCapabilities::TAXONOMIES_VIEW]));
        $body = $this->controller->newProduct($this->get('/admin/commerce/products/new'))->body();
        self::assertStringNotContainsString('name="canonical"', $body);
        self::assertStringNotContainsString('data-commerce-add-category', $body);
        $catalog = $this->controller->index($this->get('/admin/commerce'));
        self::assertSame(200, $catalog->status());
        self::assertStringNotContainsString('/commerce/taxonomies', $catalog->body());
        self::assertStringNotContainsString('Secciones de Productos', $catalog->body());
        self::assertSame(403, $this->controller->taxonomies($this->get('/admin/commerce/taxonomies'))->status());
        $before = $this->editorSnapshot();
        $forged = $this->post($path, ['sku' => 'MATRIX-02', 'slug' => 'otra'] + $fields);
        $this->editorFailure($this->controller->create($forged), 403, 'forbidden');
        self::assertSame($before, $this->editorSnapshot());
    }

    public function testEmptyTaxonomiesHaveNoScrollRegionOrEmptyTable(): void
    {
        foreach (['categories' => 'Categorías', 'tags' => 'Etiquetas', 'attributes' => 'Atributos'] as $tab => $title) {
            $query = $tab === 'categories' ? [] : ['tab' => $tab];
            $response = $this->controller->taxonomies($this->get('/admin/commerce/taxonomies', query: $query));
            self::assertSame(200, $response->status());
            $body = $response->body();
            $this->assertProductSections($body, $title);
            self::assertStringContainsString('<h1>' . $title . '</h1>', $body);
            self::assertStringNotContainsString('<table', $body);
            self::assertStringNotContainsString('webadminTableWrap', $body);
            self::assertStringContainsString('Aún no hay ' . lcfirst($title) . '.', $body);
            self::assertStringContainsString('/admin/commerce/taxonomies/' . $tab . '/create', $body);
            self::assertSame(1, substr_count($body, '<details data-webadmin-dialog>'));
            self::assertSame(1, substr_count($body, 'data-webadmin-panel='));
            $helpCount = $tab === 'attributes' ? 2 : 1;
            self::assertSame($helpCount, substr_count($body, 'class="webadminHelp"'));
            self::assertSame(1 + $helpCount, substr_count($body, '<div data-webadmin-dialog-body>'));
            self::assertSame($tab === 'attributes', str_contains($body, '¿Qué tipo de atributo necesito?'));
            self::assertSame($tab === 'attributes', str_contains($body, 'Unidad, filtros, orden y código'));
        }
    }

    public function testTaxonomyNavigationRejectsUnsupportedQueriesAndSupportsHead(): void
    {
        $path = '/admin/commerce/taxonomies';
        foreach ([['tab' => ''], ['tab' => 'unknown'], ['tab' => 'tags', 'extra' => '1'], ['other' => 'tags']] as $query) {
            self::assertSame(400, $this->controller->taxonomies($this->get($path, query: $query))->status());
        }
        foreach (['categories', 'tags', 'attributes'] as $tab) {
            $response = $this->controller->taxonomies($this->get($path, 'HEAD', ['tab' => $tab]));
            self::assertSame(200, $response->status());
            self::assertSame('', $response->body());
        }
    }

    private function assertProductSections(string $body, string $current): void
    {
        $dom = new DOMDocument();
        self::assertTrue($dom->loadHTML($body, LIBXML_NOERROR | LIBXML_NONET));
        $xpath = new DOMXPath($dom);
        $links = '//nav[@aria-label="Secciones de Productos"]//a';
        $sections = [];
        foreach ($xpath->query($links) as $link) {
            $sections[trim($link->textContent)] = $link->getAttribute('href');
        }
        self::assertSame([
            'Catálogo' => '/admin/commerce',
            'Categorías' => '/admin/commerce/taxonomies',
            'Etiquetas' => '/admin/commerce/taxonomies?tab=tags',
            'Atributos' => '/admin/commerce/taxonomies?tab=attributes',
        ], $sections);
        self::assertCount(1, $xpath->query($links . '[@aria-current="page"]'));
        self::assertSame($current, $xpath->evaluate('normalize-space(' . $links . '[@aria-current="page"])'));
    }

    public function testTaxonomyListsRespectReadOnlyAccessAndTranslateAttributeTypes(): void
    {
        $renderer = new CommerceAdminHtmlRenderer();
        $context = new WebAdminShellContext('/manage', null);
        $category = ['public_id' => 'c', 'locale' => 'es', 'name' => '<modelo>', 'slug' => 'modelo'];
        $attribute = ['name' => 'Carga', 'code' => 'carga', 'type' => 'select', 'public_id' => 'a',
            'options' => [['label' => '<750 kg']]];
        foreach (['categories', 'tags', 'attributes'] as $tab) {
            $html = $renderer->taxonomies('/manage/commerce', [$category], [$category], 'csrf', false, $context,
                languages: ['es', 'eu'], attributes: [$attribute], tab: $tab);
            self::assertSame(1, substr_count($html, '<table '));
            self::assertStringNotContainsString('/taxonomies/', $html);
            self::assertStringNotContainsString('<details>', $html);
            self::assertStringNotContainsString('>Edición<', $html);
            self::assertSame($tab !== 'attributes', str_contains($html, '&lt;modelo&gt;'));
            self::assertSame($tab === 'attributes', str_contains($html, '&lt;750 kg'));
            self::assertSame($tab === 'attributes', str_contains($html, 'Selección única'));
        }
        $editable = $renderer->taxonomies('/manage/commerce', [], [], 'csrf', true, $context,
            languages: ['es', 'eu'], attributes: [$attribute], tab: 'attributes');
        self::assertStringContainsString('Nueva opción para Carga', $editable);
        self::assertStringContainsString('name="category"><option value="">Sin categoría asignada</option>', $editable);
        $categories = $renderer->taxonomies('/manage/commerce', [], [], 'csrf', true, $context);
        self::assertStringContainsString('name="parent"><option value="">Sin categor&iacute;a superior</option>', $categories);
        self::assertStringContainsString('Etiqueta Euskera', $editable);
        self::assertStringContainsString('name="labels[eu]"', $editable);
        self::assertStringContainsString('/manage/commerce/taxonomies/attributes/options/create', $editable);
    }

    public function testProductAndTaxonomyFlowsUseSharedShellAndCsrf(): void
    {
        $empty = $this->controller->index($this->get('/admin/commerce'));
        self::assertSame(200, $empty->status());
        $this->assertProductSections($empty->body(), 'Catálogo');
        self::assertStringContainsString('<h1>Productos</h1>', $empty->body());
        self::assertSame(1, substr_count($empty->body(), '<main'));

        $denied = $this->productForm();
        $denied['csrf'] = str_repeat('X', 43);
        self::assertSame(403, $this->controller->create(
            $this->post('/admin/commerce/products/create', $denied)
        )->status());
        self::assertSame(0, (int) $this->pdo->query(
            'SELECT COUNT(*) FROM ls_commerce_products'
        )->fetchColumn());

        $created = $this->controller->create($this->post(
            '/admin/commerce/products/create',
            $this->productForm()
        ));
        self::assertSame(303, $created->status());
        self::assertStringStartsWith(
            '/admin/commerce/products/edit?product=',
            $created->headers()['Location']
        );
        self::assertSame(1, (int) $this->pdo->query(
            'SELECT COUNT(*) FROM ls_commerce_products'
        )->fetchColumn());

        $list = $this->controller->index($this->get('/admin/commerce'));
        self::assertStringContainsString('Furgoneta Matrix', $list->body());
        self::assertStringContainsString('12.345,67 EUR', $list->body());

        $categoryCreated = $this->controller->createCategory($this->post(
            '/admin/commerce/taxonomies/categories/create',
            [
                'csrf' => $this->csrf,
                'name' => 'Furgonetas',
                'slug' => 'furgonetas',
                'parent' => '',
            ]
        ));
        self::assertSame(303, $categoryCreated->status());
        self::assertSame('/admin/commerce/taxonomies', $categoryCreated->headers()['Location']);
        $tagCreated = $this->controller->createTag($this->post(
            '/admin/commerce/taxonomies/tags/create',
            [
                'csrf' => $this->csrf,
                'name' => 'Ocasión',
                'slug' => 'ocasion',
            ]
        ));
        self::assertSame(303, $tagCreated->status());
        self::assertSame('/admin/commerce/taxonomies?tab=tags', $tagCreated->headers()['Location']);
        $taxonomies = $this->controller->taxonomies(
            $this->get('/admin/commerce/taxonomies')
        );
        self::assertSame(200, $taxonomies->status());
        self::assertStringContainsString('Furgonetas', $taxonomies->body());
        self::assertStringNotContainsString('Ocasión', $taxonomies->body());
        $tags = $this->controller->taxonomies($this->get('/admin/commerce/taxonomies', query: ['tab' => 'tags']));
        self::assertSame(200, $tags->status());
        self::assertStringContainsString('Ocasión', $tags->body());
        self::assertStringNotContainsString('Furgonetas', $tags->body());
        $attributes = $this->controller->taxonomies($this->get('/admin/commerce/taxonomies', query: ['tab' => 'attributes']));
        self::assertSame(200, $attributes->status());
        $category = (string) $this->pdo->query(
            'SELECT public_id FROM ls_commerce_categories LIMIT 1'
        )->fetchColumn();
        $choice = '<option value="' . $category . '">Furgonetas</option>';
        self::assertSame(1, substr_count($taxonomies->body(), $choice));
        self::assertSame(1, substr_count($attributes->body(), $choice));
        foreach ([$taxonomies, $tags] as $listing) {
            self::assertStringContainsString('>Español</td>', $listing->body());
            self::assertStringContainsString('>Euskera</td>', $listing->body());
            self::assertStringContainsString('class="webadminCommerce-key" aria-hidden="true">Idioma', $listing->body());
            self::assertSame(1, substr_count($listing->body(), '<table '));
        }
        self::assertStringContainsString('/admin/commerce/taxonomies/categories/parent/save', $taxonomies->body());
        self::assertStringContainsString('/admin/commerce/taxonomies/categories/order/save', $taxonomies->body());
        self::assertStringContainsString('/admin/commerce/taxonomies/tags/localization/save', $tags->body());
        self::assertSame(1, substr_count($taxonomies->body(), 'Guardar orden'));
    }

    public function testLocalizedCatalogAttributesAndSharedMediaAreManageable(): void
    {
        self::assertSame(303, $this->controller->create($this->post(
            '/admin/commerce/products/create',
            $this->productForm()
        ))->status());
        $product = (string) $this->pdo->query(
            'SELECT public_id FROM ls_commerce_products LIMIT 1'
        )->fetchColumn();

        self::assertSame(303, $this->controller->createCategory($this->post(
            '/admin/commerce/taxonomies/categories/create',
            [
                'csrf' => $this->csrf,
                'name' => 'Furgonetas',
                'slug' => 'furgonetas',
                'parent' => '',
            ]
        ))->status());
        self::assertSame(303, $this->controller->createTag($this->post(
            '/admin/commerce/taxonomies/tags/create',
            [
                'csrf' => $this->csrf,
                'name' => 'Ocasion',
                'slug' => 'ocasion',
            ]
        ))->status());
        $category = (string) $this->pdo->query(
            'SELECT public_id FROM ls_commerce_categories LIMIT 1'
        )->fetchColumn();
        $tag = (string) $this->pdo->query(
            'SELECT public_id FROM ls_commerce_tags LIMIT 1'
        )->fetchColumn();
        $categoryVersion = (string) $this->pdo->query(
            'SELECT lock_version FROM ls_commerce_categories LIMIT 1'
        )->fetchColumn();

        self::assertSame(303, $this->controller->saveCategoryLocalization($this->post(
            '/admin/commerce/taxonomies/categories/localization/save',
            [
                'csrf' => $this->csrf,
                'category' => $category,
                'locale' => 'eu',
                'name' => 'Furgonetak',
                'slug' => 'furgonetak',
                'lock_version' => $categoryVersion,
            ]
        ))->status());
        $categoryVersion = (string) $this->pdo->query(
            'SELECT lock_version FROM ls_commerce_categories LIMIT 1'
        )->fetchColumn();
        self::assertSame(303, $this->controller->saveCategoryOrder($this->post(
            '/admin/commerce/taxonomies/categories/order/save',
            [
                'csrf' => $this->csrf,
                'category' => $category,
                'sort_order' => '7',
                'lock_version' => $categoryVersion,
            ]
        ))->status());
        self::assertSame('7', (string) $this->pdo->query(
            'SELECT sort_order FROM ls_commerce_categories LIMIT 1'
        )->fetchColumn());
        $tagTranslated = $this->controller->saveTagLocalization($this->post(
            '/admin/commerce/taxonomies/tags/localization/save',
            [
                'csrf' => $this->csrf,
                'tag' => $tag,
                'locale' => 'eu',
                'name' => 'Aukera',
                'slug' => 'aukera',
            ]
        ));
        self::assertSame(303, $tagTranslated->status());
        self::assertSame('/admin/commerce/taxonomies?tab=tags', $tagTranslated->headers()['Location']);

        self::assertSame(303, $this->controller->saveProductTaxonomies($this->post(
            '/admin/commerce/products/taxonomies/save',
            [
                'csrf' => $this->csrf,
                'product' => $product,
                'categories' => [$category],
                'canonical' => $category,
                'tags' => [$tag],
            ]
        ))->status());
        self::assertSame($category, (string) $this->pdo->query(
            'SELECT c.public_id FROM ls_commerce_products p INNER JOIN '
            . 'ls_commerce_categories c ON c.id = p.canonical_category_id LIMIT 1'
        )->fetchColumn());

        $attributeCreated = $this->controller->createAttribute($this->post(
            '/admin/commerce/taxonomies/attributes/create',
            [
                'csrf' => $this->csrf,
                'code' => 'fuel',
                'type' => 'select',
                'category' => $category,
                'unit' => '',
                'filterable' => '1',
                'sort_order' => '0',
                'name' => 'Combustible',
            ]
        ));
        self::assertSame(303, $attributeCreated->status());
        self::assertSame('/admin/commerce/taxonomies?tab=attributes', $attributeCreated->headers()['Location']);
        $attribute = (string) $this->pdo->query(
            'SELECT public_id FROM ls_commerce_attributes LIMIT 1'
        )->fetchColumn();
        $optionCreated = $this->controller->createAttributeOption($this->post(
            '/admin/commerce/taxonomies/attributes/options/create',
            [
                'csrf' => $this->csrf,
                'attribute' => $attribute,
                'code' => 'diesel',
                'sort_order' => '0',
                'labels' => ['es' => 'Diesel', 'eu' => 'Diesela'],
            ]
        ));
        self::assertSame(303, $optionCreated->status());
        self::assertSame('/admin/commerce/taxonomies?tab=attributes', $optionCreated->headers()['Location']);
        $option = (string) $this->pdo->query(
            'SELECT public_id FROM ls_commerce_attribute_options LIMIT 1'
        )->fetchColumn();
        self::assertSame(303, $this->controller->saveAttributeValue($this->post(
            '/admin/commerce/products/attributes/save',
            [
                'csrf' => $this->csrf,
                'product' => $product,
                'attribute' => $attribute,
                'locale' => 'es',
                'value' => $option,
            ]
        ))->status());
        self::assertSame(1, (int) $this->pdo->query(
            'SELECT COUNT(*) FROM ls_commerce_product_attribute_value_options'
        )->fetchColumn());

        $media = $this->seedMedia();
        $productVersion = (string) $this->pdo->query(
            'SELECT lock_version FROM ls_commerce_products LIMIT 1'
        )->fetchColumn();
        self::assertSame(303, $this->controller->saveProductMedia($this->post(
            '/admin/commerce/products/media/save',
            [
                'csrf' => $this->csrf,
                'product' => $product,
                'lock_version' => $productVersion,
                'locale' => 'es',
                'roles' => [$media => 'cover'],
                'alts' => [$media => 'Furgoneta preparada para viajar'],
                'captions' => [$media => 'Vista exterior'],
            ]
        ))->status());
        self::assertSame(2, (int) $this->pdo->query(
            'SELECT COUNT(*) FROM ls_commerce_product_media_localizations'
        )->fetchColumn());
        self::assertSame(
            ['fallback', 'source'],
            $this->pdo->query(
                'SELECT translation_status FROM ls_commerce_product_media_localizations '
                . 'ORDER BY translation_status'
            )->fetchAll(PDO::FETCH_COLUMN)
        );

        $catalog = $this->controller->index($this->get('/admin/commerce'));
        self::assertSame(200, $catalog->status());
        self::assertStringContainsString("/admin/media/file?asset=$media&amp;width=", $catalog->body());
        self::assertStringContainsString("connect-src 'self'", $catalog->headers()['Content-Security-Policy']);
        self::assertStringContainsString('data-webadmin-dialog-url href="/admin/commerce/products/edit?', $catalog->body());
        // The current cover must stay editable even after 200 newer uploads.
        for ($i = 4; $i <= 203; ++$i) {
            $this->seedMedia($i);
        }
        $primary = $this->controller->edit($this->get(
            '/admin/commerce/products/edit',
            'GET',
            ['product' => $product, 'locale' => 'es']
        ));
        self::assertSame(200, $primary->status());
        self::assertStringContainsString('<details class="commercePhoto"><summary><img', $primary->body());
        self::assertStringContainsString('name="roles[' . $media . ']"', $primary->body());
        self::assertStringContainsString('value="cover" selected', $primary->body());
        self::assertSame(200, substr_count($primary->body(), 'name="roles['));
        self::assertStringContainsString('Añadir imágenes de la biblioteca', $primary->body());

        $euEditor = $this->controller->edit($this->get(
            '/admin/commerce/products/edit',
            'GET',
            ['product' => $product, 'locale' => 'eu']
        ));
        self::assertSame(200, $euEditor->status());
        self::assertStringContainsString('<strong aria-current="page">Euskera</strong>', $euEditor->body());
        self::assertStringContainsString('Portada &middot; Exterior', $euEditor->body());
        self::assertStringContainsString('data-webadmin-panel="Imágenes"', $euEditor->body());
        self::assertStringContainsString('data-webadmin-panel="Clasificación"', $euEditor->body());
        self::assertStringContainsString('Texto original', $euEditor->body());
        self::assertStringContainsString('/admin/media/file?asset=' . $media . '&amp;width=480', $euEditor->body());
        self::assertStringNotContainsString('<select name="locale"', $euEditor->body());
        self::assertSame(303, $this->controller->saveProductMediaLocalization($this->post(
            '/admin/commerce/products/media/localization/save',
            [
                'csrf' => $this->csrf,
                'product' => $product,
                'media' => $media,
                'locale' => 'eu',
                'alt_text' => 'Bidaiatzeko prestatutako furgoneta',
                'caption' => 'Kanpoko ikuspegia',
            ]
        ))->status());
        self::assertSame('translated', (string) $this->pdo->query(
            "SELECT translation_status FROM ls_commerce_product_media_localizations "
            . "WHERE locale = 'eu'"
        )->fetchColumn());

        $productVersion = (string) $this->pdo->query(
            'SELECT lock_version FROM ls_commerce_products LIMIT 1'
        )->fetchColumn();
        self::assertSame(303, $this->controller->save($this->post(
            '/admin/commerce/products/save',
            [
                'csrf' => $this->csrf,
                'product' => $product,
                'lock_version' => $productVersion,
                'sku' => 'MATRIX-01',
                'price' => '',
                'currency' => 'EUR',
                'locale' => 'es',
                'title' => 'Furgoneta Matrix',
                'slug' => 'furgoneta-matrix',
                'summary' => 'Lista para viajar.',
                'description' => 'Descripcion de prueba.',
                'status' => 'inactive',
                'availability' => 'reserved',
            ]
        ))->status());
        $state = $this->pdo->query(
            'SELECT editorial_status, availability_status, price_minor, currency '
            . 'FROM ls_commerce_products LIMIT 1'
        )->fetch(PDO::FETCH_ASSOC);
        self::assertSame([
            'editorial_status' => 'inactive',
            'availability_status' => 'reserved',
            'price_minor' => null,
            'currency' => null,
        ], $state);
        self::assertSame(409, $this->controller->save($this->post(
            '/admin/commerce/products/save',
            [
                'csrf' => $this->csrf,
                'product' => $product,
                'lock_version' => $productVersion,
                'sku' => 'MATRIX-01',
                'price' => '1.00',
                'currency' => 'EUR',
                'locale' => 'es',
                'title' => 'Cambio obsoleto',
                'slug' => 'cambio-obsoleto',
                'summary' => '',
                'description' => '',
                'status' => 'draft',
                'availability' => 'available',
            ]
        ))->status());
        self::assertSame('Furgoneta Matrix', (string) $this->pdo->query(
            "SELECT title FROM ls_commerce_product_localizations WHERE locale = 'es'"
        )->fetchColumn());

        $productVersion = (string) $this->pdo->query(
            'SELECT lock_version FROM ls_commerce_products LIMIT 1'
        )->fetchColumn();
        self::assertSame(303, $this->controller->save($this->post(
            '/admin/commerce/products/save',
            [
                'csrf' => $this->csrf,
                'product' => $product,
                'lock_version' => $productVersion,
                'sku' => 'MATRIX-01',
                'price' => '20000.50',
                'currency' => 'EUR',
                'locale' => 'es',
                'title' => 'Furgoneta Matrix',
                'slug' => 'furgoneta-matrix',
                'summary' => 'Lista para viajar.',
                'description' => 'Descripcion de prueba.',
                'status' => 'active',
                'availability' => 'available',
            ]
        ))->status());
        $state = $this->pdo->query(
            'SELECT editorial_status, availability_status, price_minor, currency '
            . 'FROM ls_commerce_products LIMIT 1'
        )->fetch(PDO::FETCH_ASSOC);
        self::assertSame([
            'editorial_status' => 'active',
            'availability_status' => 'available',
            'price_minor' => 2000050,
            'currency' => 'EUR',
        ], $state);

        $settings = $this->controller->settings(
            $this->get('/admin/commerce/settings')
        );
        self::assertSame(200, $settings->status());
        self::assertStringContainsString('Solicitar informaci&oacute;n:</strong> activo', $settings->body());
        self::assertStringContainsString('Venta online:</strong> no disponible', $settings->body());

        $revoke = $this->pdo->prepare('DELETE FROM ls_webadmin_user_capabilities WHERE capability_id IN '
            . '(SELECT id FROM ls_webadmin_capabilities WHERE code = :code)');
        self::assertTrue($revoke->execute(['code' => MediaService::VIEW_CAPABILITY]));
        $restricted = $this->controller->index($this->get('/admin/commerce'));
        self::assertSame(200, $restricted->status());
        self::assertStringNotContainsString($media, $restricted->body());
        self::assertStringNotContainsString('/media/file?', $restricted->body());
        self::assertStringContainsString('/products/edit?', $restricted->body());
    }

    public function testInquiriesAreReadOnlyAndHeadHasNoBody(): void
    {
        $media = $this->seedMedia();
        $inquiryId = '40000000-0000-4000-8000-000000000004';
        $inquiry = $this->pdo->prepare(
            'INSERT INTO ls_commerce_inquiries '
            . '(public_id, operation_id, payload_sha256, basket_id, locale, '
            . 'contact_name, email, phone, message, privacy_version, created_at) '
            . 'VALUES (:public, :operation, :hash, NULL, :locale, :name, :email, '
            . ':phone, :message, :privacy, :created)'
        );
        self::assertNotFalse($inquiry);
        self::assertTrue($inquiry->execute([
            'public' => $inquiryId,
            'operation' => '50000000-0000-4000-8000-000000000005',
            'hash' => str_repeat('c', 64),
            'locale' => 'es',
            'name' => 'Ada Lovelace',
            'email' => 'ada@example.test',
            'phone' => '+34 600 000 000',
            'message' => 'Quiero visitar la furgoneta.',
            'privacy' => '2026-09',
            'created' => '2030-01-01 09:45:00.000000',
        ]));
        $internalInquiryId = (int) $this->pdo->lastInsertId();
        $line = $this->pdo->prepare(
            'INSERT INTO ls_commerce_inquiry_lines '
            . '(inquiry_id, product_public_id, sku, requested_locale, resolved_locale, '
            . 'title, public_path, cover_media_public_id, quantity, unit_price_minor, '
            . 'currency, availability_status, created_at) VALUES '
            . '(:inquiry, :product, :sku, :requested, :resolved, :title, :path, '
            . ':media, 1, 1234567, :currency, :availability, :created)'
        );
        self::assertNotFalse($line);
        self::assertTrue($line->execute([
            'inquiry' => $internalInquiryId,
            'product' => '60000000-0000-4000-8000-000000000006',
            'sku' => 'MATRIX-01',
            'requested' => 'es',
            'resolved' => 'es',
            'title' => 'Furgoneta Matrix',
            'path' => '/es/furgonetas/furgoneta-matrix',
            'media' => $media,
            'currency' => 'EUR',
            'availability' => 'available',
            'created' => '2030-01-01 09:45:00.000000',
        ]));

        $response = $this->controller->inquiries(
            $this->get('/admin/commerce/inquiries')
        );
        self::assertSame(200, $response->status());
        self::assertStringContainsString('¿Cómo atiendo una solicitud?', $response->body());
        self::assertStringContainsString('Esta lista es de consulta', $response->body());
        self::assertStringContainsString('Ada Lovelace', $response->body());

        $detail = $this->controller->inquiryDetail($this->get(
            '/admin/commerce/inquiries/detail',
            'GET',
            ['inquiry' => $inquiryId]
        ));
        self::assertSame(200, $detail->status());
        self::assertStringContainsString('Quiero visitar la furgoneta.', $detail->body());
        self::assertStringContainsString('2026-09', $detail->body());
        self::assertStringContainsString('Furgoneta Matrix', $detail->body());
        self::assertStringContainsString('MATRIX-01', $detail->body());
        self::assertStringContainsString('12.345,67 EUR', $detail->body());
        self::assertStringContainsString('/admin/media/file?asset=', $detail->body());

        $head = $this->controller->inquiries(
            $this->get('/admin/commerce/inquiries', 'HEAD')
        );
        self::assertSame(200, $head->status());
        self::assertSame('', $head->body());
        self::assertSame('noindex, nofollow, noarchive', $head->headers()['X-Robots-Tag']);
    }

    /** @return array<string, string> */
    private function productForm(): array
    {
        return [
            'csrf' => $this->csrf,
            'sku' => 'MATRIX-01',
            'price' => '12345.67',
            'currency' => 'EUR',
            'locale' => 'es',
            'title' => 'Furgoneta Matrix',
            'slug' => 'furgoneta-matrix',
            'summary' => 'Lista para viajar.',
            'description' => 'Descripci&oacute;n de prueba.',
        ];
    }

    private function seedMedia(int $sequence = 3): string
    {
        $publicId = sprintf('30000000-0000-4000-8000-%012d', $sequence);
        $userId = (int) $this->pdo->query(
            'SELECT id FROM ls_webadmin_users LIMIT 1'
        )->fetchColumn();
        $asset = $this->pdo->prepare(
            'INSERT INTO ls_webadmin_media_assets '
            . '(public_id, label, source_mime, source_width, source_height, '
            . 'source_bytes, source_sha256, created_by_user_id, created_at) VALUES '
            . '(:public_id, :label, :mime, 1200, 800, 1000, :sha, :user, :created)'
        );
        self::assertNotFalse($asset);
        self::assertTrue($asset->execute([
            'public_id' => $publicId,
            'label' => 'Exterior',
            'mime' => 'image/jpeg',
            'sha' => str_repeat('a', 64),
            'user' => $userId,
            'created' => '2030-01-01 09:30:00.000000',
        ]));
        $assetId = (int) $this->pdo->lastInsertId();
        $variant = $this->pdo->prepare(
            'INSERT INTO ls_webadmin_media_variants '
            . '(asset_id, width, height, bytes, sha256, storage_key, mime, created_at) '
            . 'VALUES (:asset, 480, 320, 500, :sha, :storage, :mime, :created)'
        );
        self::assertNotFalse($variant);
        self::assertTrue($variant->execute([
            'asset' => $assetId,
            'sha' => str_repeat('b', 64),
            'storage' => 'media/test/exterior-' . $sequence . '-480.avif',
            'mime' => 'image/avif',
            'created' => '2030-01-01 09:30:00.000000',
        ]));

        return $publicId;
    }

    private function seedActor(SecureTokenGenerator $tokens): void
    {
        $this->pdo->exec("INSERT INTO ls_webadmin_users "
            . "(public_id, email_canonical, status, auth_version, activated_at) VALUES "
            . "('10000000-0000-4000-8000-000000000001', 'editor@example.test', "
            . "'active', 1, '2030-01-01 09:00:00.000000')");
        $user = (int) $this->pdo->lastInsertId();
        $credential = $this->pdo->prepare('INSERT INTO ls_webadmin_credentials '
            . '(user_id, password_hash, password_set_at) VALUES (:user, :hash, :at)');
        self::assertNotFalse($credential);
        self::assertTrue($credential->execute([
            'user' => $user,
            'hash' => PasswordHasher::productive()->hash('Correct horse battery staple 1!'),
            'at' => '2030-01-01 09:00:00.000000',
        ]));
        foreach ([
            'webadmin.access',
            MediaService::VIEW_CAPABILITY,
            ...CommerceCapabilities::all(),
        ] as $capability) {
            $statement = $this->pdo->prepare('INSERT INTO ls_webadmin_user_capabilities '
                . '(user_id, capability_id) SELECT :user, id FROM ls_webadmin_capabilities '
                . 'WHERE code = :code');
            self::assertNotFalse($statement);
            self::assertTrue($statement->execute(['user' => $user, 'code' => $capability]));
            self::assertSame(1, $statement->rowCount(), $capability);
        }
        $session = $this->pdo->prepare('INSERT INTO ls_webadmin_sessions '
            . '(public_id, user_id, session_type, token_hash, csrf_token_hash, '
            . 'auth_version, pending_action_token_id, created_at, last_seen_at, '
            . 'idle_expires_at, absolute_expires_at, revoked_at) VALUES '
            . '(:public_id, :user, :type, :token, :csrf, 1, NULL, :created, '
            . ':seen, :idle, :absolute, NULL)');
        self::assertNotFalse($session);
        self::assertTrue($session->execute([
            'public_id' => '20000000-0000-4000-8000-000000000002',
            'user' => $user,
            'type' => 'authenticated',
            'token' => $tokens->hashForStorage($this->session),
            'csrf' => $tokens->hashForStorage($this->csrf),
            'created' => '2030-01-01 09:55:00.000000',
            'seen' => '2030-01-01 09:59:00.000000',
            'idle' => '2030-01-01 10:05:00.000000',
            'absolute' => '2030-01-01 11:00:00.000000',
        ]));
    }

    private function apply(MigrationDefinition $migration, MigrationScope $scope): void
    {
        foreach ($migration->statementsFor('sqlite', $scope) as $sql) {
            self::assertNotFalse($this->pdo->exec($sql));
        }
    }

    /** @param array<string, string> $query */
    private function get(
        string $path,
        string $method = 'GET',
        array $query = []
    ): Request
    {
        return Request::fromInput([
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $path,
            'HTTPS' => 'on',
        ], query: $query, cookies: ['LS_WEBADMIN_SID' => $this->session]);
    }

    /** @param array<string, mixed> $form */
    private function post(string $path, array $form, bool $json = false): Request
    {
        return Request::fromInput([
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => $path,
            'HTTPS' => 'on',
        ], form: $form, cookies: ['LS_WEBADMIN_SID' => $this->session], headers: [
            'Content-Type' => 'application/x-www-form-urlencoded',
            ...($json ? ['Accept' => 'application/json'] : []),
        ]);
    }
}
