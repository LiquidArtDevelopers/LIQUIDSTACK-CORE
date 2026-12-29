<?php

declare(strict_types=1);

namespace Tests\Blog\Categories;

use App\Core\Blog\BlogService;
use App\Core\Blog\Categories\BlogCategoryService;
use App\Core\Blog\Categories\Persistence\PdoBlogCategoryRepository;
use App\Core\Blog\Configuration\BlogConfig;
use App\Core\Blog\Http\BlogAdminHtmlRenderer;
use App\Core\Blog\Http\BlogAdminHttpController;
use App\Core\Blog\Http\BlogCategoryAdminHttpController;
use App\Core\Blog\Http\BlogCategoryAdminHtmlRenderer;
use App\Core\Blog\Http\BlogCategoryAdminHttpRuntime;
use App\Core\Blog\Persistence\PdoBlogRepository;
use App\Core\WebAdmin\Http\WebAdminUi;
use App\Core\Http\Request;
use App\Core\Modules\Blog\BlogMigrationProvider;
use App\Core\Modules\Migrations\MigrationDefinition;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\WebAdmin\WebAdminMigrationProvider;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationRepository;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationService;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Authorization\WebAdminMutationActorGate;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalog;
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;
use App\Core\WebAdmin\Security\PasswordHasher;
use App\Core\WebAdmin\Security\SecureTokenGenerator;
use App\Core\WebAdmin\Security\SecurityKey;
use App\Core\WebAdmin\Support\ClockInterface;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;

final class CategoryControllerClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2030-01-01 10:00:00 UTC');
    }
}

final class BlogCategoryAdminHttpControllerTest extends TestCase
{
    private const ACTOR = '10000000-0000-4000-8000-000000000001';

    private PDO $pdo;
    private BlogCategoryAdminHttpController $controller;
    private string $sessionToken;
    private string $csrfToken;

    public function testRendererKeepsLegacyThreeArgumentEditContract(): void
    {
        $method = new \ReflectionMethod(
            BlogCategoryAdminHtmlRenderer::class,
            'editForm'
        );
        $parameter = $method->getParameters()[3];

        self::assertTrue($parameter->isOptional());
        self::assertTrue($parameter->getDefaultValue());
    }

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $webAdminScope = MigrationScope::forTablePrefix(
            'webadmin',
            'ls_webadmin_'
        );
        $blogScope = MigrationScope::forTablePrefix('blog', 'ls_blog_');
        $webAdminMigration = iterator_to_array(
            WebAdminMigrationProvider::migrations(),
            false
        )[0];
        $this->executeMigration($webAdminMigration, $webAdminScope);
        foreach (BlogMigrationProvider::migrations() as $migration) {
            $this->executeMigration(
                $migration,
                $migration->targetScopeModuleId() === 'webadmin'
                    ? $webAdminScope
                    : $blogScope
            );
        }

        $clock = new CategoryControllerClock();
        $config = new WebAdminConfig(
            '/admin',
            'ls_webadmin_',
            'LS_WEBADMIN_SID',
            300,
            3600,
            'test'
        );
        $securityKey = SecurityKey::fromRawBytes(str_repeat('K', 32));
        $tokens = new SecureTokenGenerator();
        $this->sessionToken = rtrim(strtr(
            base64_encode(str_repeat('S', 32)),
            '+/',
            '-_'
        ), '=');
        $this->csrfToken = $securityKey->deriveToken(
            'csrf.session',
            $this->sessionToken
        );
        $this->seedActor($tokens);

        $tables = WebAdminTableNames::fromPdo(
            $this->pdo,
            'ls_webadmin_'
        );
        $hasher = PasswordHasher::productive();
        $uuidGenerator = new RandomUuidV4Generator();
        $authentication = new WebAdminAuthenticationService(
            new WebAdminAuthenticationRepository($this->pdo, $tables),
            $config,
            $securityKey,
            $clock,
            $uuidGenerator,
            $hasher,
            $tokens
        );
        $authorization = new WebAdminAuthorizationService(
            $this->pdo,
            $tables,
            $clock,
            $tokens,
            $hasher
        );
        $blogService = new BlogService(
            new PdoBlogRepository($this->pdo, $blogScope, postTombstonesEnabled: true, reservedCategoryPolicyEnabled: true),
            $uuidGenerator,
            $clock
        );
        $categoryService = new BlogCategoryService(
            new PdoBlogCategoryRepository($this->pdo, $blogScope),
            $uuidGenerator,
            $clock
        );
        $languages = ['es', 'en', 'eu'];
        $runtime = new BlogCategoryAdminHttpRuntime(
            $languages,
            BlogConfig::defaults($languages),
            $config,
            $blogService,
            $categoryService,
            $authentication,
            $authorization,
            $this->pdo,
            new WebAdminMutationActorGate(
                $this->pdo,
                $tables,
                $config,
                $securityKey,
                $clock,
                $tokens,
                $hasher
            ),
            new WebAdminNavigationCatalog([
                new WebAdminNavigationItem(
                    'blog',
                    'Categor&iacute;as',
                    '/blog/categories',
                    BlogCategoryAdminHttpController::VIEW_CAPABILITY
                ),
            ])
        );
        $this->controller = new BlogCategoryAdminHttpController($runtime);
    }

    public function testCrudRequiresCapabilityAndCsrfWithoutPartialWrites(): void
    {
        $wrongCsrf = $this->controller->create($this->post(
            '/admin/blog/categories/create',
            [
                'csrf' => str_repeat('X', 43),
                'category' => '',
                'locale' => 'es',
                'name' => 'Noticias',
                'slug' => 'noticias',
            ]
        ));
        self::assertSame(403, $wrongCsrf->status());
        self::assertSame(0, $this->categoryCount());

        $created = $this->controller->create($this->post(
            '/admin/blog/categories/create',
            [
                'csrf' => $this->csrfToken,
                'category' => '',
                'locale' => 'es',
                'name' => 'Noticias',
                'slug' => 'noticias',
            ]
        ));
        self::assertSame(303, $created->status());
        self::assertSame(
            '/admin/blog/categories/updated',
            $created->headers()['Location']
        );
        self::assertSame(1, $this->categoryCount());

        $this->removeCapability(
            BlogCategoryAdminHttpController::EDIT_CAPABILITY
        );
        self::assertSame(403, $this->controller->newCategory(
            $this->get('/admin/blog/categories/new')
        )->status());
        self::assertSame(1, $this->categoryCount());

        $this->removeCapability(
            BlogCategoryAdminHttpController::VIEW_CAPABILITY
        );
        self::assertSame(403, $this->controller->index(
            $this->get('/admin/blog/categories')
        )->status());
    }

    public function testGetAndHeadHaveIdenticalAuthorizationAndReadiness(): void
    {
        foreach (['GET', 'HEAD'] as $method) {
            $anonymous = $this->controller->index(Request::fromInput([
                'REQUEST_METHOD' => $method,
                'REQUEST_URI' => '/admin/blog/categories',
                'HTTPS' => 'on',
            ]));
            self::assertSame(303, $anonymous->status());
            self::assertSame('', $anonymous->body());
            self::assertSame(
                '/admin/login',
                $anonymous->headers()['Location']
            );
        }

        $get = $this->controller->index(
            $this->get('/admin/blog/categories')
        );
        self::assertSame(200, $get->status());
        self::assertStringContainsString(
            'Categor&iacute;as del Blog',
            $get->body()
        );
        self::assertStringContainsString(
            'class="blogAdminPage blogAdminPage--categories"',
            $get->body()
        );
        self::assertStringContainsString('No hay categor&iacute;as.', $get->body());
        self::assertStringNotContainsString('blogAdminPage__tableViewport', $get->body());
        self::assertSame(1, substr_count($get->body(), '<main'));
        self::assertStringContainsString('data-webadmin-shell', $get->body());
        self::assertStringContainsString(
            'href="/admin/blog/categories" aria-current="page"',
            $get->body()
        );
        self::assertStringContainsString(
            'action="/admin/logout"',
            $get->body()
        );
        self::assertStringContainsString(
            '<script src="/assets/modules/blog/blog-admin-list.js?v='
                . substr(hash_file('sha256', dirname(__DIR__, 3) . '/modules/blog/published/assets/blog-admin-list.js'), 0, 12) . '" defer></script>',
            $get->body()
        );
        self::assertStringContainsString(
            "style-src 'self'",
            $get->headers()['Content-Security-Policy']
        );
        self::assertStringContainsString(
            "script-src 'self'",
            $get->headers()['Content-Security-Policy']
        );
        self::assertStringContainsString(
            "connect-src 'self'",
            $get->headers()['Content-Security-Policy']
        );
        self::assertStringContainsString(
            '<legend>Idioma y ruta pública</legend>',
            $get->body()
        );
        self::assertStringContainsString(
            'name="locale" value="es" required aria-label="Español — /blog"',
            $get->body()
        );
        self::assertStringContainsString(
            'name="locale" value="en" required aria-label="Inglés — /en/blog"',
            $get->body()
        );
        self::assertStringContainsString(
            '<details data-webadmin-dialog><summary class="webadminAction webadminAction--secondary">',
            $get->body()
        );
        self::assertStringContainsString(
            '<div data-webadmin-dialog-body class="blogAdminPage__assignment"><h2>',
            $get->body()
        );
        self::assertStringNotContainsString('Volver a categor&iacute;as', $get->body());
        self::assertStringContainsString(
            '<a data-webadmin-return class="webadminAction webadminAction--secondary" href="/admin/blog">Volver al Blog',
            $get->body()
        );
        self::assertStringContainsString(
            '<a class="webadminAction webadminAction--primary" data-webadmin-dialog-url '
                . 'href="/admin/blog/categories/new">Crear categor&iacute;a</a>',
            $get->body()
        );
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--primary" '
                . 'type="submit">Gestionar asignaci&oacute;n</button>',
            $get->body()
        );
        self::assertStringNotContainsString(
            'id="category-locale" name="locale" value="es"',
            $get->body()
        );
        $head = $this->controller->index(Request::fromInput([
            'REQUEST_METHOD' => 'HEAD',
            'REQUEST_URI' => '/admin/blog/categories',
            'HTTPS' => 'on',
        ], cookies: [
            'LS_WEBADMIN_SID' => $this->sessionToken,
        ]));
        self::assertSame(200, $head->status());
        self::assertSame('', $head->body());
        self::assertSame(
            $get->headers()['Cache-Control'],
            $head->headers()['Cache-Control']
        );
    }

    public function testCategoryRowsKeepTheirLanguageAndAccessibleList(): void
    {
        $this->insertCategory(700);
        $html = $this->controller->index($this->get('/admin/blog/categories'))->body();
        self::assertStringContainsString(
            'class="blogAdminPage__posts" role="list" aria-label="Traducciones de categor&iacute;as"',
            $html
        );
        self::assertStringContainsString(
            '<span class="blogAdminPage__locale" title="Español">',
            $html
        );
        self::assertStringNotContainsString('blogAdminPage__tableViewport', $html);
        self::assertStringContainsString('aria-label="Editar ', $html);
        self::assertStringContainsString(
            'data-webadmin-dialog-url href="/admin/blog/categories/edit?category=',
            $html
        );
    }

    public function testLocalizationFormOnlyOffersMissingActiveLanguages(): void
    {
        $newCategory = $this->controller->newCategory(
            $this->get('/admin/blog/categories/new')
        );
        self::assertSame(200, $newCategory->status());
        self::assertStringContainsString('data-webadmin-dialog-content', $newCategory->body());
        self::assertStringContainsString(
            'data-webadmin-dialog-close href="/admin/blog/categories"',
            $newCategory->body()
        );
        self::assertSame(3, substr_count($newCategory->body(), 'type="radio" name="locale"'));
        self::assertStringContainsString(
            'name="locale" value="es" checked required',
            $newCategory->body()
        );
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--primary" '
                . 'type="submit">Guardar categor&iacute;a</button>',
            $newCategory->body()
        );

        $category = $this->insertCategory(700);
        $addLanguage = $this->controller->newCategory($this->get(
            '/admin/blog/categories/new',
            ['category' => $category]
        ));
        self::assertSame(200, $addLanguage->status());
        self::assertSame(2, substr_count($addLanguage->body(), 'type="radio" name="locale"'));
        self::assertStringNotContainsString(
            'name="locale" value="es"',
            $addLanguage->body()
        );
        self::assertStringContainsString(
            'name="locale" value="en" checked required',
            $addLanguage->body()
        );
        self::assertStringContainsString(
            'name="locale" value="eu" required',
            $addLanguage->body()
        );

        $editWithMissingLanguages = $this->controller->edit($this->get(
            '/admin/blog/categories/edit',
            ['category' => $category, 'locale' => 'es']
        ));
        self::assertSame(200, $editWithMissingLanguages->status());
        self::assertStringContainsString('data-webadmin-dialog-content', $editWithMissingLanguages->body());
        self::assertStringContainsString(
            'data-webadmin-dialog-close href="/admin/blog/categories"',
            $editWithMissingLanguages->body()
        );
        self::assertStringContainsString(
            'A&ntilde;adir otro idioma',
            $editWithMissingLanguages->body()
        );
        self::assertStringContainsString(
            '<a class="webadminAction webadminAction--secondary" ',
            $editWithMissingLanguages->body()
        );
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--primary" '
                . 'type="submit">Guardar cambios</button>',
            $editWithMissingLanguages->body()
        );
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--danger" '
                . 'type="submit">Eliminar categor&iacute;a en este idioma',
            $editWithMissingLanguages->body()
        );
        self::assertStringContainsString(
            'action="/admin/blog/categories/delete" '
                . 'data-blog-confirm-form '
                . 'data-blog-confirm-action="category-delete" '
                . 'data-blog-title="Categoria 700"',
            $editWithMissingLanguages->body()
        );

        foreach ([
            'en' => ['Financial news', 'financial-news'],
            'eu' => ['Finantza albisteak', 'finantza-albisteak'],
        ] as $locale => [$name, $slug]) {
            $created = $this->controller->create($this->post(
                '/admin/blog/categories/create',
                [
                    'csrf' => $this->csrfToken,
                    'category' => $category,
                    'locale' => $locale,
                    'name' => $name,
                    'slug' => $slug,
                ]
            ));
            self::assertSame(303, $created->status());

            $remaining = $this->controller->newCategory($this->get(
                '/admin/blog/categories/new',
                ['category' => $category]
            ));
            self::assertSame(200, $remaining->status());
            if ($locale === 'en') {
                self::assertSame(1, substr_count(
                    $remaining->body(),
                    'type="radio" name="locale"'
                ));
                self::assertStringContainsString(
                    'name="locale" value="eu" checked required',
                    $remaining->body()
                );
            } else {
                self::assertStringNotContainsString(
                    'action="/admin/blog/categories/create"',
                    $remaining->body()
                );
                self::assertStringNotContainsString(
                    'name="locale"',
                    $remaining->body()
                );
                self::assertStringContainsString(
                    'todos los idiomas activos',
                    $remaining->body()
                );
            }
        }

        $completeEdit = $this->controller->edit($this->get(
            '/admin/blog/categories/edit',
            ['category' => $category, 'locale' => 'es']
        ));
        self::assertSame(200, $completeEdit->status());
        self::assertStringNotContainsString(
            'A&ntilde;adir otro idioma',
            $completeEdit->body()
        );
        self::assertStringContainsString(
            'todos los idiomas activos',
            $completeEdit->body()
        );

        $unknown = $this->controller->newCategory($this->get(
            '/admin/blog/categories/new',
            ['category' => '89999999-9999-4999-8999-999999999999']
        ));
        self::assertSame(404, $unknown->status());
    }

    public function testPickerRequiresArticleVisibilityAndDoesNotExposeTitlesThroughManualAssignment(): void
    {
        $post = $this->insertPost();
        $path = '/admin/blog/categories/assign';
        $index = $this->controller->index($this->get('/admin/blog/categories'))->body();
        self::assertStringContainsString('ID p&uacute;blico del art&iacute;culo', $index);
        self::assertStringNotContainsString('name="pick"', $index);
        self::assertSame(403, $this->controller->assignment($this->get($path, ['pick' => '1', 'locale' => 'es']))->status());
        $known = $this->controller->assignment($this->get($path, ['locale' => 'es', 'post' => $post]));
        self::assertSame(200, $known->status());
        self::assertStringNotContainsString('Matrix', $known->body());
        self::assertStringContainsString('name="post" value="' . $post . '"', $known->body());
        $this->grantArticleVisibility();
        $this->removeCapability(BlogCategoryAdminHttpController::EDIT_CAPABILITY);
        self::assertSame(403, $this->controller->assignment($this->get($path, ['pick' => '1', 'locale' => 'es']))->status());
        self::assertStringNotContainsString('name="pick"', $this->controller->index($this->get('/admin/blog/categories'))->body());
    }

    public function testPickerSearchRetainsLanguageAndPublicIdsAcrossPages(): void
    {
        $this->grantArticleVisibility();
        $posts = [];
        for ($i = 1; $i <= 21; ++$i) {
            $posts[] = $this->insertPost($i);
        }
        $this->insertPost(22, 'en');
        $path = '/admin/blog/categories/assign';
        $search = ['pick' => '1', 'locale' => 'es', 'q' => 'Matrix'];
        $index = $this->controller->index($this->get('/admin/blog/categories'))->body();
        self::assertStringContainsString('type="search"', $index);
        self::assertStringNotContainsString('id="category-post"', $index);
        $first = $this->controller->assignment($this->get($path, $search));
        self::assertSame(200, $first->status());
        self::assertStringContainsString('rel="next" href="' . $path . '?pick=1&amp;q=Matrix&amp;locale=es&amp;page=2"', $first->body());
        $last = $this->controller->assignment($this->get($path, $search + ['page' => '2']));
        self::assertSame(200, $last->status());
        self::assertStringContainsString('rel="prev"', $last->body());
        self::assertStringNotContainsString('rel="next"', $last->body());
        $combined = $first->body() . $last->body();
        self::assertSame(21, preg_match_all('#/admin/blog/categories/assign\?post=([a-f0-9-]+)&amp;locale=es#', $combined, $links));
        self::assertEqualsCanonicalizing($posts, $links[1]);
        $assignment = $this->controller->assignment($this->get($path, ['post' => $posts[0], 'locale' => 'es']));
        self::assertStringContainsString('<h2>Matrix</h2>', $assignment->body());
        self::assertStringContainsString('name="post" value="' . $posts[0] . '"', $assignment->body());
        self::assertStringContainsString('Guardar asignaci&oacute;n</button><a', $assignment->body());
        self::assertStringContainsString('class="webadminHelp"', $assignment->body());
        $empty = $this->controller->assignment($this->get($path, ['q' => 'zzz'] + $search));
        self::assertStringContainsString('No hay artículos', $empty->body());
        foreach ([['post' => $posts[0]], ['page' => '0'], ['page' => '50002'], ['q' => ['x']], ['extra' => '1']] as $invalid) {
            self::assertSame(400, $this->controller->assignment($this->get($path, $invalid + $search))->status());
        }
        self::assertSame(422, $this->controller->assignment($this->get($path, ['locale' => 'fr'] + $search))->status());
    }

    public function testCategoryAndArticleHelpUsePanelLanguageIndependentlyOfArticleLanguage(): void
    {
        $this->grantArticleVisibility();
        $this->insertPost();
        $dir = sys_get_temp_dir() . '/blog-panel-' . bin2hex(random_bytes(6));
        $file = $dir . '/App/config/webadmin-brand.php';
        self::assertTrue(mkdir(dirname($file), 0700, true));
        try {
            file_put_contents($file, "<?php return ['panel_languages' => ['eu', 'es']];");
            $middleware = WebAdminUi::forProject($dir, '/admin', []);
        } finally {
            unlink($file);
            rmdir(dirname($file));
            rmdir($dir . '/App');
            rmdir($dir);
        }
        self::assertNotNull($middleware);
        $root = '/admin/blog/categories';
        $index = $middleware($this->get($root), $this->controller->index(...))->body();
        self::assertStringContainsString('Blogeko kategoriak', $index);
        self::assertStringContainsString('Kategoriak nola erabili', $index);
        self::assertStringContainsString('Gaztelania — /blog', $index);
        $create = $middleware($this->get($root . '/new'), $this->controller->newCategory(...))->body();
        self::assertStringContainsString('eskola-irteerak', $create);
        self::assertStringContainsString('Kategoria gorde</button><a', $create);
        self::assertStringContainsString('Kategorietara itzuli', $create);
        $pick = $middleware($this->get($root . '/assign', ['pick' => '1', 'locale' => 'es']),
            $this->controller->assignment(...))->body();
        self::assertStringContainsString('Artikulua aukeratu', $pick);
        self::assertStringContainsString('ID publikoak', $pick);
        self::assertStringContainsString('>Matrix</a>', $pick);
        $middleware($this->get($root), function ($request) {
            $new = (new BlogAdminHtmlRenderer())->createForm('/admin/blog', 'csrf-token', ['es' => '/blog']);
            self::assertStringContainsString('Artikulua nola sortu', $new);
            self::assertStringContainsString('Zirriborroa sortu eta editorea ireki</button><a', $new);
            self::assertStringContainsString('Blogera itzuli', $new);
            return $this->controller->index($request);
        });
        self::assertSame('es', WebAdminUi::language());
    }

    public function testAssignmentFormAndMutationPreserveMoreThanFiftyItems(): void
    {
        $postPublicId = $this->insertPost();
        $categories = [];
        for ($sequence = 1; $sequence <= 51; ++$sequence) {
            $categories[] = $this->insertCategory($sequence);
        }

        $form = $this->controller->assignment($this->get(
            '/admin/blog/categories/assign',
            ['post' => $postPublicId, 'locale' => 'es']
        ));
        self::assertSame(200, $form->status());
        self::assertStringContainsString('Categoria 51', $form->body());
        self::assertSame(51, substr_count(
            $form->body(),
            'name="categories[]"'
        ));
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--primary" '
                . 'type="submit">Guardar asignaci&oacute;n</button>',
            $form->body()
        );

        $saved = $this->controller->saveAssignment($this->post(
            '/admin/blog/categories/assign',
            [
                'csrf' => $this->csrfToken,
                'post' => $postPublicId,
                'categories' => $categories,
            ]
        ));
        self::assertSame(303, $saved->status());
        self::assertSame(51, (int) $this->pdo->query(
            'SELECT COUNT(*) FROM ls_blog_post_categories'
        )->fetchColumn());
    }

    public function testAsyncVariantAssignmentReturnsAuthoritativeLock(): void
    {
        $postPublicId = $this->insertPost();
        $category = $this->insertCategory(1);

        $response = $this->controller->saveAssignment($this->post(
            '/admin/blog/categories/assign',
            [
                'csrf' => $this->csrfToken,
                'post' => $postPublicId,
                'locale' => 'es',
                'lock_version' => '1',
                'category_workspace_version' => '0',
                'categories' => [$category],
            ],
            [
                'Accept' => 'application/json',
                'X-LiquidStack-Editor' => 'async',
            ]
        ));

        self::assertSame(200, $response->status());
        self::assertSame(
            'application/json; charset=utf-8',
            $response->headers()['Content-Type'] ?? null
        );
        self::assertSame([
            'ok' => true,
            'lock_version' => 1,
            'category_workspace_version' => 0,
        ], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(1, (int) $this->pdo->query(
            'SELECT COUNT(*) FROM ls_blog_post_categories'
        )->fetchColumn());
    }

    public function testLocalizedJsonManagerKeepsSsrFallbackAndSafeConflicts(): void
    {
        $headers = [
            'Accept' => 'application/json',
            'X-LiquidStack-Category-Manager' => 'async',
        ];
        $created = $this->controller->create($this->post(
            '/admin/blog/categories/create',
            [
                'csrf' => $this->csrfToken,
                'category' => '',
                'locale' => 'es',
                'name' => 'Gestión y ahorro',
            ],
            $headers
        ));
        self::assertSame(200, $created->status());
        $createdPayload = json_decode(
            $created->body(),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        self::assertTrue($createdPayload['ok']);
        self::assertSame('es', $createdPayload['category']['locale']);
        self::assertSame(
            'gestion-y-ahorro',
            $createdPayload['category']['slug']
        );
        self::assertArrayNotHasKey('id', $createdPayload['category']);
        self::assertArrayNotHasKey(
            'localization_public_id',
            $createdPayload['category']
        );
        $category = $createdPayload['category']['category_public_id'];

        $catalog = $this->controller->index($this->get(
            '/admin/blog/categories',
            ['locale' => 'es'],
            $headers
        ));
        self::assertSame(200, $catalog->status());
        $catalogPayload = json_decode(
            $catalog->body(),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        self::assertSame('es', $catalogPayload['locale']);
        self::assertCount(1, $catalogPayload['categories']);
        self::assertSame(['es', 'en', 'eu'], array_column(
            $catalogPayload['locales'],
            'locale'
        ));

        $saved = $this->controller->save($this->post(
            '/admin/blog/categories/save',
            [
                'csrf' => $this->csrfToken,
                'category' => $category,
                'locale' => 'es',
                'lock_version' => '1',
                'name' => 'Ahorro consciente',
                'slug' => 'ahorro-consciente',
            ],
            $headers
        ));
        self::assertSame(200, $saved->status());
        self::assertSame(2, json_decode(
            $saved->body(),
            true,
            flags: JSON_THROW_ON_ERROR
        )['category']['lock_version']);

        $stale = $this->controller->delete($this->post(
            '/admin/blog/categories/delete',
            [
                'csrf' => $this->csrfToken,
                'category' => $category,
                'locale' => 'es',
                'lock_version' => '1',
            ],
            $headers
        ));
        self::assertSame(409, $stale->status());
        self::assertSame('conflict', json_decode(
            $stale->body(),
            true,
            flags: JSON_THROW_ON_ERROR
        )['error']);

        $fallback = $this->controller->edit($this->get(
            '/admin/blog/categories/edit',
            ['category' => $category, 'locale' => 'es']
        ));
        self::assertSame(200, $fallback->status());
        self::assertStringContainsString(
            'action="/admin/blog/categories/delete"',
            $fallback->body()
        );

        $deleted = $this->controller->delete($this->post(
            '/admin/blog/categories/delete',
            [
                'csrf' => $this->csrfToken,
                'category' => $category,
                'locale' => 'es',
                'lock_version' => '2',
            ],
            $headers
        ));
        self::assertSame(200, $deleted->status());
        self::assertTrue(json_decode(
            $deleted->body(),
            true,
            flags: JSON_THROW_ON_ERROR
        )['aggregate_deleted']);
        self::assertSame(0, $this->categoryCount());
    }

    private function seedActor(SecureTokenGenerator $tokens): void
    {
        $this->pdo->exec(
            "INSERT INTO ls_webadmin_users "
            . "(public_id, email_canonical, status, auth_version, activated_at) "
            . "VALUES ('" . self::ACTOR . "', 'editor@example.test', "
            . "'active', 1, '2030-01-01 09:00:00.000000')"
        );
        $userId = (int) $this->pdo->lastInsertId();
        $credential = $this->pdo->prepare(
            'INSERT INTO ls_webadmin_credentials '
            . '(user_id, password_hash, password_set_at) VALUES (?, ?, ?)'
        );
        self::assertTrue($credential->execute([
            $userId,
            PasswordHasher::productive()->hash(
                'Correct horse battery staple 1!'
            ),
            '2030-01-01 09:00:00.000000',
        ]));
        foreach ([
            'webadmin.access',
            BlogCategoryAdminHttpController::VIEW_CAPABILITY,
            BlogCategoryAdminHttpController::EDIT_CAPABILITY,
        ] as $capability) {
            $statement = $this->pdo->prepare(
                'INSERT INTO ls_webadmin_user_capabilities '
                . '(user_id, capability_id) SELECT :user, id FROM '
                . 'ls_webadmin_capabilities WHERE code = :code'
            );
            self::assertTrue($statement->execute([
                'user' => $userId,
                'code' => $capability,
            ]));
            self::assertSame(1, $statement->rowCount(), $capability);
        }
        $session = $this->pdo->prepare(
            'INSERT INTO ls_webadmin_sessions '
            . '(public_id, user_id, session_type, token_hash, '
            . 'csrf_token_hash, auth_version, created_at, last_seen_at, '
            . 'idle_expires_at, absolute_expires_at) VALUES '
            . '(:public_id, :user, :type, :token, :csrf, 1, :created, '
            . ':seen, :idle, :absolute)'
        );
        self::assertTrue($session->execute([
            'public_id' => '20000000-0000-4000-8000-000000000002',
            'user' => $userId,
            'type' => 'authenticated',
            'token' => $tokens->hashForStorage($this->sessionToken),
            'csrf' => $tokens->hashForStorage($this->csrfToken),
            'created' => '2030-01-01 09:55:00.000000',
            'seen' => '2030-01-01 09:59:00.000000',
            'idle' => '2030-01-01 10:05:00.000000',
            'absolute' => '2030-01-01 11:00:00.000000',
        ]));
    }

    private function removeCapability(string $capability): void
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM ls_webadmin_user_capabilities WHERE capability_id = '
            . '(SELECT id FROM ls_webadmin_capabilities WHERE code = ?)'
        );
        self::assertTrue($statement->execute([$capability]));
    }

    private function grantArticleVisibility(): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO ls_webadmin_user_capabilities (user_id, capability_id) '
            . 'SELECT u.id, c.id FROM ls_webadmin_users u CROSS JOIN ls_webadmin_capabilities c '
            . 'WHERE u.public_id = ? AND c.code = ?'
        );
        $statement->execute([self::ACTOR, BlogAdminHttpController::VIEW_CAPABILITY]);
        self::assertSame(1, $statement->rowCount());
    }

    private function insertPost(int $sequence = 1, string $locale = 'es'): string
    {
        $publicId = sprintf('90000000-0000-4000-8000-%012x', $sequence);
        $statement = $this->pdo->prepare(
            'INSERT INTO ls_blog_posts '
            . '(public_id, created_by_user_public_id) VALUES (?, ?)'
        );
        self::assertTrue($statement->execute([$publicId, self::ACTOR]));
        $postId = (int) $this->pdo->lastInsertId();
        $statement = $this->pdo->prepare(
            'INSERT INTO ls_blog_post_localizations '
            . '(public_id, post_id, locale, slug, h1, body_text, '
            . 'created_by_user_public_id, updated_by_user_public_id) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        self::assertTrue($statement->execute([
            sprintf('91000000-0000-4000-8000-%012x', $sequence),
            $postId,
            $locale,
            $sequence === 1 ? 'matrix' : 'matrix-' . $sequence,
            $sequence === 1 ? 'Matrix' : 'Matrix ' . $sequence,
            'Contenido Matrix',
            self::ACTOR,
            self::ACTOR,
        ]));

        return $publicId;
    }

    private function insertCategory(int $sequence): string
    {
        $category = sprintf(
            '80000000-0000-4000-8000-%012x',
            $sequence
        );
        $localization = sprintf(
            '81000000-0000-4000-8000-%012x',
            $sequence
        );
        $statement = $this->pdo->prepare(
            'INSERT INTO ls_blog_categories '
            . '(public_id, created_by_user_public_id) VALUES (?, ?)'
        );
        self::assertTrue($statement->execute([$category, self::ACTOR]));
        $categoryId = (int) $this->pdo->lastInsertId();
        $statement = $this->pdo->prepare(
            'INSERT INTO ls_blog_category_locales '
            . '(public_id, category_id, locale, slug, name, '
            . 'created_by_user_public_id, updated_by_user_public_id) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        self::assertTrue($statement->execute([
            $localization,
            $categoryId,
            'es',
            'categoria-' . $sequence,
            'Categoria ' . $sequence,
            self::ACTOR,
            self::ACTOR,
        ]));

        return $category;
    }

    private function categoryCount(): int
    {
        return (int) $this->pdo->query(
            'SELECT COUNT(*) FROM ls_blog_categories c WHERE NOT EXISTS ('
                . 'SELECT 1 FROM ls_blog_category_locales cl '
                . "WHERE cl.category_id = c.id AND cl.slug = 'dummy')"
        )->fetchColumn();
    }

    /** @param array<string, string> $query */
    private function get(
        string $path,
        array $query = [],
        array $headers = []
    ): Request
    {
        return Request::fromInput([
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => $path,
            'HTTPS' => 'on',
            'REMOTE_ADDR' => '192.0.2.50',
        ], query: $query, cookies: [
            'LS_WEBADMIN_SID' => $this->sessionToken,
        ], headers: $headers);
    }

    /** @param array<string, mixed> $form */
    private function post(
        string $path,
        array $form,
        array $headers = []
    ): Request
    {
        return Request::fromInput([
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => $path,
            'HTTPS' => 'on',
            'REMOTE_ADDR' => '192.0.2.50',
        ], form: $form, cookies: [
            'LS_WEBADMIN_SID' => $this->sessionToken,
        ], headers: $headers + [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'User-Agent' => 'Category admin test browser',
        ]);
    }

    private function executeMigration(
        MigrationDefinition $migration,
        MigrationScope $scope
    ): void {
        foreach ($migration->statementsFor('sqlite', $scope) as $sql) {
            self::assertNotFalse($this->pdo->exec($sql));
        }
    }
}
