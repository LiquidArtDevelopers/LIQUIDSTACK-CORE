<?php

declare(strict_types=1);

namespace Tests\Blog;

use App\Core\Blog\Audit\WebAdminBlogMutationAuditAdapter;
use App\Core\Blog\BlogDraft;
use App\Core\Blog\BlogService;
use App\Core\Blog\Categories\BlogCategoryService;
use App\Core\Blog\Categories\Persistence\PdoBlogCategoryRepository;
use App\Core\Blog\Configuration\BlogConfig;
use App\Core\Blog\EditorialWorkflow\Persistence\PdoBlogEditorialWorkspaceRepository;
use App\Core\Blog\Http\BlogAdminHttpController;
use App\Core\Blog\Http\BlogAdminHttpRuntime;
use App\Core\Blog\Http\BlogCategoryAdminHttpController;
use App\Core\Blog\Http\BlogStructuredEditorHttpController;
use App\Core\Blog\Http\BlogStructuredEditorHttpRuntimeInterface;
use App\Core\Blog\Persistence\PdoBlogRepository;
use App\Core\Blog\PublicFeed\BlogPublicFeed;
use App\Core\Blog\PublicFeed\PdoBlogPublicCatalogRepository;
use App\Core\Blog\StructuredContent\Document\BlogDocument;
use App\Core\Blog\StructuredContent\Document\BlogDocumentCodec;
use App\Core\Blog\StructuredContent\Document\BlogDocumentTemplateRegistry;
use App\Core\Blog\StructuredContent\Categories\BlogCategoryEditorCatalogAdapter;
use App\Core\Blog\StructuredContent\Editing\BlogStructuredEditorService;
use App\Core\Blog\StructuredContent\Media\BlogEditorMediaAsset;
use App\Core\Blog\StructuredContent\Media\BlogEditorMediaCatalogInterface;
use App\Core\Blog\StructuredContent\Media\PdoBlogEditorImageResolver;
use App\Core\Blog\StructuredContent\Media\PdoWebAdminMediaAvailabilityAdapter;
use App\Core\Blog\StructuredContent\Media\WebAdminMediaCatalogAdapter;
use App\Core\Blog\StructuredContent\Persistence\BlogStructuredPlainDraftWriteGuard;
use App\Core\Blog\StructuredContent\Persistence\PdoBlogStructuredContentRepository;
use App\Core\Blog\StructuredContent\Rendering\BlogImageResolverInterface;
use App\Core\Blog\Tags\BlogTagCapabilities;
use App\Core\Blog\Tags\BlogTagService;
use App\Core\Blog\Tags\Persistence\PdoBlogTagRepository;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\Blog\BlogMigrationProvider;
use App\Core\Modules\Migrations\MigrationDefinition;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\WebAdmin\WebAdminMigrationProvider;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationRepository;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationService;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Authorization\WebAdminMutationActorGate;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Media\MediaService;
use App\Core\WebAdmin\Media\PdoMediaRepository;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Profile\PdoWebAdminProfileRepository;
use App\Core\WebAdmin\Security\PasswordHasher;
use App\Core\WebAdmin\Security\SecureTokenGenerator;
use App\Core\WebAdmin\Security\SecurityKey;
use App\Core\WebAdmin\Support\ClockInterface;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;
use Closure;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;

final class StructuredEditorHttpClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2030-01-01 10:00:00 UTC');
    }
}

/** Test-only race injector wrapped around the real HTTP runtime. */
final class CapabilityRaceBlogStructuredRuntime implements
    BlogStructuredEditorHttpRuntimeInterface
{
    private bool $injected = false;

    public function __construct(
        private readonly BlogAdminHttpRuntime $inner,
        private readonly Closure $beforeMutationGate,
        private readonly ?BlogEditorMediaCatalogInterface $mediaCatalog = null
    ) {
    }

    public function projectRoot(): string
    {
        return $this->inner->projectRoot();
    }

    public function languages(): array
    {
        return $this->inner->languages();
    }

    public function blogConfig(): BlogConfig
    {
        return $this->inner->blogConfig();
    }

    public function webAdminConfig(): WebAdminConfig
    {
        return $this->inner->webAdminConfig();
    }

    public function service(): BlogService
    {
        return $this->inner->service();
    }

    public function authentication(): WebAdminAuthenticationService
    {
        return $this->inner->authentication();
    }

    public function authorization(): WebAdminAuthorizationService
    {
        return $this->inner->authorization();
    }

    public function structuredEditor(): BlogStructuredEditorService
    {
        return $this->inner->structuredEditor();
    }

    public function editorMediaCatalog(): BlogEditorMediaCatalogInterface
    {
        return $this->mediaCatalog ?? $this->inner->editorMediaCatalog();
    }

    public function editorImageResolver(): BlogImageResolverInterface
    {
        return $this->inner->editorImageResolver();
    }

    public function mutationGate(
        string $sessionToken,
        string $csrfToken,
        string $capability
    ): Closure {
        return $this->inner->mutationGate(
            $sessionToken,
            $csrfToken,
            $capability
        );
    }

    public function mutationGateAll(
        string $sessionToken,
        string $csrfToken,
        array $capabilities
    ): Closure {
        $gate = $this->inner->mutationGateAll(
            $sessionToken,
            $csrfToken,
            $capabilities
        );
        if (!$this->injected) {
            $this->injected = true;
            ($this->beforeMutationGate)();
        }

        return $gate;
    }
}

final class BlogStructuredEditorHttpControllerTest extends TestCase
{
    private const ACTOR = '10000000-0000-4000-8000-000000000001';
    private const POST = '20000000-0000-4000-8000-000000000001';
    private const LOCALIZATION = '21000000-0000-4000-8000-000000000001';
    private const MEDIA = '30000000-0000-4000-8000-000000000001';
    private const ASSIGNED_CATEGORY =
        '70000000-0000-4000-8000-000000000001';
    private const AVAILABLE_CATEGORY =
        '70000000-0000-4000-8000-000000000002';
    private const MISSING_MEDIA =
        '30000000-0000-4000-8000-000000000099';

    private PDO $pdo;
    private BlogAdminHttpRuntime $runtime;
    private Closure $runtimeForConfig;
    private BlogStructuredEditorHttpController $controller;
    private BlogTagService $tagService;
    private BlogCategoryService $categoryService;
    private string $sessionToken;
    private string $csrfToken;
    private int $actorId;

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
        foreach (WebAdminMigrationProvider::migrations() as $migration) {
            $this->executeMigration($migration, $webAdminScope);
        }
        foreach (BlogMigrationProvider::migrations() as $migration) {
            $this->executeMigration(
                $migration,
                $migration->targetScopeModuleId() === 'webadmin'
                    ? $webAdminScope
                    : $blogScope
            );
        }

        $clock = new StructuredEditorHttpClock();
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
        $this->seedLegacyVariant();
        $this->seedMedia();
        $this->seedCategories();

        $tables = WebAdminTableNames::fromPdo(
            $this->pdo,
            'ls_webadmin_'
        );
        $hasher = PasswordHasher::productive();
        $authentication = new WebAdminAuthenticationService(
            new WebAdminAuthenticationRepository($this->pdo, $tables),
            $config,
            $securityKey,
            $clock,
            new RandomUuidV4Generator(),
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
        $blogRepository = new PdoBlogRepository($this->pdo, $blogScope);
        $structuredRepository = new PdoBlogStructuredContentRepository(
            $this->pdo,
            $blogScope,
            layoutReady: true
        );
        $audit = new WebAdminBlogMutationAuditAdapter(
            $this->pdo,
            $tables
        );
        $blogService = new BlogService(
            $blogRepository,
            new RandomUuidV4Generator(),
            $clock,
            $audit,
            new BlogStructuredPlainDraftWriteGuard(
                $this->pdo,
                $structuredRepository
            )
        );
        $structuredEditor = new BlogStructuredEditorService(
            $blogRepository,
            $structuredRepository,
            new PdoWebAdminMediaAvailabilityAdapter(
                $this->pdo,
                $webAdminScope
            ),
            new RandomUuidV4Generator(),
            $clock,
            $audit,
            layoutReady: true
        );
        $this->tagService = new BlogTagService(
            new PdoBlogTagRepository($this->pdo, $blogScope),
            new RandomUuidV4Generator(),
            $clock,
            $audit
        );
        $this->categoryService = new BlogCategoryService(
            new PdoBlogCategoryRepository($this->pdo, $blogScope),
            workflowRepository: new PdoBlogEditorialWorkspaceRepository($this->pdo, $blogScope)
        );
        $catalog = new PdoBlogPublicCatalogRepository($this->pdo, $blogScope, true);
        $this->runtimeForConfig = fn (BlogConfig $blogConfig) => new BlogAdminHttpRuntime(
            __DIR__,
            array_keys($blogConfig->publicPaths()),
            $blogConfig,
            $config,
            $blogService,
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
            $structuredEditor,
            new WebAdminMediaCatalogAdapter(
                new PdoMediaRepository($this->pdo, $tables)
            ),
            new PdoBlogEditorImageResolver(
                $this->pdo,
                $webAdminScope,
                '/admin'
            ),
            editorCategoryCatalog: new BlogCategoryEditorCatalogAdapter($this->categoryService),
            layoutEditorReady: true,
            profiles: new PdoWebAdminProfileRepository($this->pdo, $tables),
            optionalTagService: $this->tagService,
            previewFeed: static fn () => new BlogPublicFeed(
                $blogConfig,
                $blogService,
                catalogRepository: $catalog,
                discoveryRepository: $catalog
            )
        );
        $this->runtime = ($this->runtimeForConfig)(BlogConfig::defaults(['es']));
        $this->controller = new BlogStructuredEditorHttpController(
            $this->runtime
        );
    }

    public function testLegacyGetAndHeadSurfacesAreReadOnlyAndPrivate(): void
    {
        $query = ['post' => self::POST, 'locale' => 'es'];
        $editor = $this->controller->edit($this->get(
            '/admin/blog/editor',
            $query
        ));
        self::assertSame(200, $editor->status());
        self::assertStringContainsString(
            '<h1 id="blog-editor-title">Editor de art&iacute;culos</h1>',
            $editor->body()
        );
        self::assertStringContainsString('Legacy first paragraph.', $editor->body());
        self::assertStringContainsString('Matrix poster', $editor->body());
        self::assertStringNotContainsString('>Otro idioma</a>', $editor->body());
        self::assertStringNotContainsString(
            '/admin/blog/categories/assign?post=' . self::POST
                . '&amp;locale=es',
            $editor->body()
        );
        self::assertStringContainsString(
            'data-blog-category-assignment-form '
                . 'data-blog-category-locale="es"',
            $editor->body()
        );
        self::assertStringContainsString(
            'name="categories[]" value="' . self::ASSIGNED_CATEGORY
                . '" checked',
            $editor->body()
        );
        self::assertStringContainsString(
            'name="categories[]" value="' . self::AVAILABLE_CATEGORY . '"',
            $editor->body()
        );
        self::assertStringContainsString(
            'action="/admin/blog/posts/publish"',
            $editor->body()
        );
        self::assertStringContainsString(
            'data-blog-seo-endpoint="/admin/blog/editor/seo-analysis"',
            $editor->body()
        );
        self::assertStringContainsString(
            'Revisi&oacute;n SEO editorial',
            $editor->body()
        );
        self::assertStringContainsString(
            'Los avisos son orientativos: nunca bloquean',
            $editor->body()
        );
        self::assertStringContainsString('>Publicar</button>', $editor->body());
        self::assertStringContainsString(
            'name="lock_version" value="1"',
            $editor->body()
        );
        $this->assertPrivateHtml($editor);
        self::assertStringContainsString(
            "connect-src 'self'",
            $editor->headers()['Content-Security-Policy']
        );
        self::assertStringContainsString(
            "frame-src 'self'",
            $editor->headers()['Content-Security-Policy']
        );
        self::assertStringContainsString(
            "font-src 'self'",
            $editor->headers()['Content-Security-Policy']
        );
        self::assertMatchesRegularExpression(
            '/data-blog-advanced-preview-style-nonce="([A-Za-z0-9+\/_-]{16,128}={0,2})"/',
            $editor->body()
        );
        preg_match(
            '/data-blog-advanced-preview-style-nonce="([A-Za-z0-9+\/_-]{16,128}={0,2})"/',
            $editor->body(),
            $editorNonceMatch
        );
        $editorNonce = $editorNonceMatch[1];
        self::assertStringContainsString(
            "'nonce-" . $editorNonce . "'",
            $editor->headers()['Content-Security-Policy']
        );
        preg_match(
            '/data-blog-advanced-preview-csp="([^"]+)"/',
            $editor->body(),
            $sandboxPolicyMatch
        );
        $sandboxPolicy = html_entity_decode(
            $sandboxPolicyMatch[1],
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );
        self::assertSame(
            2,
            substr_count($sandboxPolicy, "'nonce-" . $editorNonce . "'")
        );
        self::assertStringNotContainsString("'unsafe-inline'", $sandboxPolicy);

        $editorHead = $this->controller->edit($this->head(
            '/admin/blog/editor',
            $query
        ));
        self::assertSame(200, $editorHead->status());
        self::assertSame('', $editorHead->body());
        self::assertNotSame(
            $editor->headers()['Content-Security-Policy'],
            $editorHead->headers()['Content-Security-Policy'],
            'Every editor response must receive a fresh preview nonce.'
        );
        self::assertMatchesRegularExpression(
            "/style-src 'self' 'nonce-[A-Za-z0-9+\/_-]{16,128}={0,2}'/",
            $editorHead->headers()['Content-Security-Policy']
        );

        $preview = $this->controller->preview($this->get(
            '/admin/blog/editor/preview',
            $query
        ));
        self::assertSame(200, $preview->status());
        self::assertStringContainsString(
            '>Legacy first paragraph.</p>',
            $preview->body()
        );
        self::assertStringContainsString(
            '>Legacy second paragraph.</p>',
            $preview->body()
        );
        self::assertStringStartsWith(
            '<!doctype html><html lang="es" '
                . 'data-blog-preview-ready="true">',
            $preview->body()
        );
        self::assertSame('es', $preview->headers()['Content-Language']);
        self::assertSame(1, substr_count(
            $preview->body(),
            '<div id="smooth-wrapper">'
        ));
        self::assertSame(1, substr_count(
            $preview->body(),
            '<div id="smooth-content">'
        ));
        self::assertStringNotContainsString(
            'blogPreviewNotice',
            $preview->body()
        );
        self::assertStringNotContainsString(
            'Volver al editor',
            $preview->body()
        );
        self::assertStringNotContainsString('rel="canonical"', $preview->body());
        $this->assertPrivateHtml($preview, true);
        self::assertStringContainsString(
            'frame-src https://www.youtube-nocookie.com',
            $preview->headers()['Content-Security-Policy']
        );

        $previewHead = $this->controller->preview($this->head(
            '/admin/blog/editor/preview',
            $query
        ));
        self::assertSame(200, $previewHead->status());
        self::assertSame('', $previewHead->body());

        $revisions = $this->controller->revisions($this->get(
            '/admin/blog/editor/revisions',
            $query
        ));
        self::assertSame(200, $revisions->status());
        self::assertStringContainsString(
            'No hay revisiones guardadas.',
            $revisions->body()
        );
        self::assertStringContainsString(
            'data-webadmin-shell',
            $revisions->body()
        );
        self::assertSame(1, substr_count($revisions->body(), '<main'));
        $this->assertPrivateHtml($revisions);
        $revisionsHead = $this->controller->revisions($this->head(
            '/admin/blog/editor/revisions',
            $query
        ));
        self::assertSame(200, $revisionsHead->status());
        self::assertSame('', $revisionsHead->body());

        self::assertSame(0, $this->rowCount('ls_blog_content_docs'));
        self::assertSame(0, $this->rowCount('ls_blog_content_revisions'));
        self::assertSame(0, $this->rowCount('ls_webadmin_audit_log'));

        $anonymous = $this->controller->edit(Request::fromInput([
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/admin/blog/editor',
            'HTTPS' => 'on',
        ], query: $query));
        self::assertSame(303, $anonymous->status());
        self::assertSame('/admin/login', $anonymous->headers()['Location']);
        self::assertSame('', $anonymous->body());
        self::assertSame(
            'noindex, nofollow, noarchive',
            $anonymous->headers()['X-Robots-Tag']
        );
        self::assertStringContainsString(
            "default-src 'none'",
            $anonymous->headers()['Content-Security-Policy']
        );
    }

    public function testPreviewContextProjectsOnlyPermittedWorkspaceTaxonomies(): void
    {
        $this->categoryService->assignToVariant(
            $this->runtime->mutationGate(
                $this->sessionToken,
                $this->csrfToken,
                BlogCategoryAdminHttpController::EDIT_CAPABILITY
            ),
            self::POST, 'es', 1, 0, [self::AVAILABLE_CATEGORY]
        );
        self::assertSame([self::ASSIGNED_CATEGORY], $this->categoryService->assignedToPost(self::POST));
        $this->addCapability(BlogTagCapabilities::VIEW);
        $this->addCapability(BlogTagCapabilities::EDIT);
        $this->tagService->assignToVariant(
            $this->runtime->mutationGateAll(
                $this->sessionToken,
                $this->csrfToken,
                [BlogTagCapabilities::VIEW, BlogTagCapabilities::EDIT]
            ),
            self::POST, 'es', 1, 0, 'Ahorro'
        );
        $this->removeCapability(BlogTagCapabilities::EDIT);
        $this->removeCapability(BlogCategoryAdminHttpController::EDIT_CAPABILITY);
        $this->pdo->exec("UPDATE ls_webadmin_users SET display_name = 'Redacción'");
        $variant = $this->runtime->structuredEditor()->loadEditor(self::POST, 'es')->variant();
        $preview = fn () => $this->runtime->previewContext($variant, $this->sessionToken);
        $context = $preview();
        self::assertSame([], $context['taxonomies']['categories']);
        self::assertSame([
            ['locale' => 'es', 'slug' => 'ahorro', 'name' => 'Ahorro'],
        ], $context['taxonomies']['tags']);
        self::assertSame('Redacción', $context['author']?->displayName());
        self::assertFalse($context['latest']);
        self::assertSame([], $context['related']);
        $this->removeCapability(BlogTagCapabilities::VIEW);
        $this->addCapability(BlogCategoryAdminHttpController::VIEW_CAPABILITY);
        $context = $preview();
        self::assertSame([], $context['taxonomies']['tags']);
        self::assertSame([
            ['locale' => 'es', 'slug' => 'fiscalidad', 'name' => 'Fiscalidad'],
        ], $context['taxonomies']['categories']);
        $response = $this->controller->preview($this->get(
            '/admin/blog/editor/preview',
            ['post' => self::POST, 'locale' => 'es']
        ));
        self::assertSame(200, $response->status());
        self::assertStringContainsString('Fiscalidad', $response->body());
        self::assertStringNotContainsString('Ahorro', $response->body());
    }

    public function testPreviewContextUsesOnlyRecentOtherPublicationsInTheSameLanguage(): void
    {
        $runtime = ($this->runtimeForConfig)(new BlogConfig(
            ['es' => '/noticias', 'eu' => '/albisteak'],
            '/sitemap-blog.xml',
            'ls_blog_',
            'test',
            latestArticles: true
        ));
        $service = $runtime->service();
        $gate = static fn (PDO $pdo): string => self::ACTOR;
        foreach (['es', 'es', 'es', 'es', 'eu', 'es'] as $i => $locale) {
            $draft = $service->createPost($gate, $locale, new BlogDraft(
                "Titular $i", "Texto $i", "pieza-$i", "Título $i", "Descripción $i", "Entradilla $i"
            ));
            if ($i === 5) {
                continue;
            }
            $service->publish($gate, $draft->postPublicId(), $locale, $draft->lockVersion());
            $this->pdo->prepare(
                'UPDATE ls_blog_post_localizations SET published_at = ? WHERE public_id = ?'
            )->execute(["2030-01-01 09:0$i:00.000000", $draft->localizationPublicId()]);
        }
        $draft = $runtime->structuredEditor()->loadEditor(self::POST, 'es')->variant();
        $context = $runtime->previewContext($draft, $this->sessionToken);
        self::assertTrue($context['latest']);
        self::assertSame('/noticias', $context['index']);
        self::assertSame(['pieza-3', 'pieza-2', 'pieza-1'], array_column($context['related'], 'slug'));
        $live = $service->publish($gate, self::POST, 'es', $draft->lockVersion());
        $before = $this->pdo->query('SELECT total_changes()')->fetchColumn();
        $context = $runtime->previewContext($live, $this->sessionToken);
        self::assertSame(['pieza-3', 'pieza-2', 'pieza-1'], array_column($context['related'], 'slug'));
        self::assertSame('/noticias/pieza-3', $context['related'][0]['url']);
        self::assertSame($before, $this->pdo->query('SELECT total_changes()')->fetchColumn());
        // HTTP refreshes the private WebAdmin session, never public analytics.
        $response = (new BlogStructuredEditorHttpController($runtime))->preview($this->get(
            '/admin/blog/editor/preview',
            ['post' => self::POST, 'locale' => 'es']
        ));
        self::assertSame(200, $response->status());
        $this->assertPrivateHtml($response, true);
        $html = $response->body();
        self::assertStringContainsString('Últimas noticias', $html);
        self::assertStringContainsString('href="/noticias" rel="up"', $html);
        self::assertSame(3, substr_count($html, 'href="/noticias/pieza-'));
        self::assertStringContainsString('href="/noticias/pieza-3">Titular 3', $html);
        self::assertStringNotContainsString('Titular 4', $html);
        self::assertStringNotContainsString('Titular 5', $html);
        self::assertStringNotContainsString('editor@example.test', $html);
        self::assertStringNotContainsString('data-blog-analytics', $html);
        self::assertSame(0, $this->rowCount('ls_blog_analytics_sessions'));
        self::assertSame(0, $this->rowCount('ls_blog_analytics_views'));
        self::assertSame(0, $this->rowCount('ls_blog_content_revisions'));
    }

    public function testTagPanelFollowsViewAndEditCapabilityMatrix(): void
    {
        $this->addCapability(BlogTagCapabilities::VIEW);
        $this->addCapability(BlogTagCapabilities::EDIT);
        $assigned = $this->tagService->assignToVariant(
            $this->runtime->mutationGateAll(
                $this->sessionToken,
                $this->csrfToken,
                [BlogTagCapabilities::VIEW, BlogTagCapabilities::EDIT]
            ),
            self::POST,
            'es',
            1,
            0,
            'Ahorro'
        );
        self::assertSame(1, $assigned->workspaceVersion());
        $query = ['post' => self::POST, 'locale' => 'es'];

        $editable = $this->controller->edit($this->get(
            '/admin/blog/editor',
            $query
        ));
        self::assertSame(200, $editable->status());
        self::assertStringContainsString(
            'data-blog-tag-assignment-form',
            $editable->body()
        );
        self::assertStringContainsString('>Ahorro</span>', $editable->body());

        $this->removeCapability(BlogTagCapabilities::EDIT);
        $viewOnly = $this->controller->edit($this->get(
            '/admin/blog/editor',
            $query
        ));
        self::assertStringContainsString(
            'data-blog-tag-readonly',
            $viewOnly->body()
        );
        self::assertStringContainsString('>Ahorro</span>', $viewOnly->body());
        self::assertStringNotContainsString(
            'data-blog-tag-assignment-form',
            $viewOnly->body()
        );

        $this->removeCapability(BlogTagCapabilities::VIEW);
        $this->addCapability(BlogTagCapabilities::EDIT);
        $editOnly = $this->controller->edit($this->get(
            '/admin/blog/editor',
            $query
        ));
        self::assertStringNotContainsString(
            'class="blogEditor__tags"',
            $editOnly->body()
        );

        $this->removeCapability(BlogTagCapabilities::EDIT);
        $neither = $this->controller->edit($this->get(
            '/admin/blog/editor',
            $query
        ));
        self::assertStringNotContainsString(
            'class="blogEditor__tags"',
            $neither->body()
        );
    }

    public function testProtectedAdminRolesReceiveEditableTagPanel(): void
    {
        $query = ['post' => self::POST, 'locale' => 'es'];
        foreach (['site_admin', 'system_superadmin'] as $role) {
            self::assertNotFalse($this->pdo->exec(
                'DELETE FROM ls_webadmin_user_roles WHERE user_id = '
                    . $this->actorId
            ));
            $this->assignRole($role);
            $response = $this->controller->edit($this->get(
                '/admin/blog/editor',
                $query
            ));

            self::assertSame(200, $response->status(), $role);
            self::assertStringContainsString(
                'data-blog-tag-assignment-form',
                $response->body(),
                $role
            );
        }
    }

    public function testDraftEditorRemainsAvailableWithoutPublishCapability(): void
    {
        $this->removeCapability(
            BlogAdminHttpController::PUBLISH_CAPABILITY
        );
        $query = ['post' => self::POST, 'locale' => 'es'];

        $editor = $this->controller->edit($this->get(
            '/admin/blog/editor',
            $query
        ));
        self::assertSame(200, $editor->status());
        self::assertStringContainsString(
            'action="/admin/blog/editor/save"',
            $editor->body()
        );
        self::assertStringContainsString(
            '>Guardar documento</button>',
            $editor->body()
        );
        self::assertStringNotContainsString(
            'action="/admin/blog/posts/publish"',
            $editor->body()
        );
        self::assertStringNotContainsString(
            'action="/admin/blog/posts/unpublish"',
            $editor->body()
        );
        self::assertSame(200, $this->controller->preview($this->get(
            '/admin/blog/editor/preview',
            $query
        ))->status());
    }

    public function testDraftEditorOmitsCategoriesWithoutEditCapability(): void
    {
        $this->removeCapability(
            BlogCategoryAdminHttpController::EDIT_CAPABILITY
        );

        $editor = $this->controller->edit($this->get(
            '/admin/blog/editor',
            ['post' => self::POST, 'locale' => 'es']
        ));

        self::assertSame(200, $editor->status());
        self::assertStringContainsString(
            'action="/admin/blog/editor/save"',
            $editor->body()
        );
        self::assertStringNotContainsString(
            'data-blog-category-assignment-form',
            $editor->body()
        );
        self::assertStringNotContainsString(
            '/admin/blog/categories/assign',
            $editor->body()
        );
    }

    public function testEditorKeepsReferencedMediaOutsideRecentCatalog(): void
    {
        $saved = $this->controller->save($this->post(
            '/admin/blog/editor/save',
            $this->saveForm(
                $this->documentJson(
                    'The referenced poster remains selectable.',
                    self::MEDIA
                ),
                1,
                'Referenced Matrix poster'
            )
        ));
        $this->assertEditorRedirect($saved);

        $this->seedNewerMedia(48);
        $tables = WebAdminTableNames::fromPdo(
            $this->pdo,
            'ls_webadmin_'
        );
        $recent = (new PdoMediaRepository($this->pdo, $tables))
            ->listPage(1, 48)
            ->items();
        self::assertNotContains(
            self::MEDIA,
            array_column($recent, 'public_id'),
            'The fixture must prove the referenced asset is older than page 1.'
        );

        $editor = $this->controller->edit($this->get(
            '/admin/blog/editor',
            ['post' => self::POST, 'locale' => 'es']
        ));

        self::assertSame(200, $editor->status());
        self::assertStringContainsString(
            'value="' . self::MEDIA . '" data-thumbnail-url="'
                . '/admin/media/file?asset=' . self::MEDIA
                . '&amp;width=480"',
            $editor->body()
        );
        self::assertStringNotContainsString('storage_key', $editor->body());
        $this->assertPrivateHtml($editor);
    }

    public function testLegacyMediaCatalogRuntimeUsesCompatibleFallback(): void
    {
        $saved = $this->controller->save($this->post(
            '/admin/blog/editor/save',
            $this->saveForm(
                $this->documentJson('Legacy catalog compatibility.', self::MEDIA),
                1,
                'Legacy catalog compatibility'
            )
        ));
        $this->assertEditorRedirect($saved);

        $legacyCatalog = new class implements BlogEditorMediaCatalogInterface {
            public function recent(int $limit): array
            {
                return [new BlogEditorMediaAsset(
                    '30000000-0000-4000-8000-000000000002',
                    'Legacy runtime recent media'
                )];
            }
        };
        $legacyRuntime = new CapabilityRaceBlogStructuredRuntime(
            $this->runtime,
            static function (): void {
            },
            $legacyCatalog
        );
        $editor = (new BlogStructuredEditorHttpController($legacyRuntime))
            ->edit($this->get(
                '/admin/blog/editor',
                ['post' => self::POST, 'locale' => 'es']
            ));

        self::assertSame(200, $editor->status());
        self::assertStringContainsString(
            'Legacy runtime recent media',
            $editor->body()
        );
        self::assertStringNotContainsString(
            'data-blog-category-assignment-form',
            $editor->body()
        );
        $this->assertPrivateHtml($editor);
    }

    public function testSeoAnalysisIsAuthenticatedAdvisoryJsonAndReadOnly(): void
    {
        $response = $this->controller->seoAnalysis($this->post(
            '/admin/blog/editor/seo-analysis',
            $this->saveForm(
                $this->documentJson('Matrix context and a clear choice.'),
                1,
                'A clear guide to choosing inside Matrix'
            )
        ));

        self::assertSame(200, $response->status());
        self::assertSame(
            'application/json; charset=utf-8',
            $response->headers()['Content-Type']
        );
        self::assertSame(
            'no-store, no-cache, must-revalidate, max-age=0',
            $response->headers()['Cache-Control']
        );
        $payload = json_decode(
            $response->body(),
            true,
            32,
            JSON_THROW_ON_ERROR
        );
        self::assertSame('liquidstack.blog.seo-analysis', $payload['schema']);
        self::assertSame(1, $payload['version']);
        self::assertTrue($payload['advisory']);
        self::assertArrayNotHasKey('score', $payload);
        self::assertCount(12, $payload['checks']);
        self::assertSame('es', $payload['serp_preview']['locale']);
        self::assertSame(0, $this->rowCount('ls_blog_content_docs'));
        self::assertSame(0, $this->rowCount('ls_blog_content_revisions'));
        self::assertSame(0, $this->rowCount('ls_webadmin_audit_log'));

        $invalidCsrf = $this->saveForm(
            $this->documentJson('Valid body.'),
            1,
            'Valid H1'
        );
        $invalidCsrf['csrf'] = 'wrong';
        self::assertSame(403, $this->controller->seoAnalysis($this->post(
            '/admin/blog/editor/seo-analysis',
            $invalidCsrf
        ))->status());

        $this->removeCapability(BlogAdminHttpController::EDIT_CAPABILITY);
        self::assertSame(403, $this->controller->seoAnalysis($this->post(
            '/admin/blog/editor/seo-analysis',
            $this->saveForm(
                $this->documentJson('Valid body.'),
                1,
                'Valid H1'
            )
        ))->status());
    }

    public function testSeoAnalysisRejectsInvalidPayloadWithoutLeakingContent(): void
    {
        $form = $this->saveForm('{"tampered":true}', 1, 'Sensitive H1');
        $response = $this->controller->seoAnalysis($this->post(
            '/admin/blog/editor/seo-analysis',
            $form
        ));

        self::assertSame(422, $response->status());
        self::assertSame(
            'application/json; charset=utf-8',
            $response->headers()['Content-Type']
        );
        self::assertStringNotContainsString('Sensitive H1', $response->body());
        self::assertStringNotContainsString('tampered', $response->body());
        self::assertStringContainsString(
            'unprocessable_content',
            $response->body()
        );
    }

    public function testSaveAdoptsLegacyAndRestoreAppendsImmutableRevision(): void
    {
        $firstJson = $this->documentJson('First structured body.');
        $saved = $this->controller->save($this->post(
            '/admin/blog/editor/save',
            $this->saveForm($firstJson, 1, 'First structured H1')
        ));
        $this->assertEditorRedirect($saved);
        self::assertSame(1, $this->rowCount('ls_blog_content_docs'));
        self::assertSame(1, $this->rowCount('ls_blog_content_revisions'));
        self::assertSame(2, $this->lockVersion());
        self::assertSame('First structured body.', $this->bodyText());
        self::assertSame(1, $this->auditCount('blog.article.saved'));

        $firstRevision = (string) $this->pdo->query(
            'SELECT public_id FROM ls_blog_content_revisions '
                . 'WHERE revision_number = 1'
        )->fetchColumn();
        $list = $this->controller->revisions($this->get(
            '/admin/blog/editor/revisions',
            ['post' => self::POST, 'locale' => 'es']
        ));
        self::assertSame(200, $list->status());
        self::assertStringContainsString('Revisi&oacute;n 1', $list->body());
        $detail = $this->controller->revisions($this->get(
            '/admin/blog/editor/revisions',
            [
                'post' => self::POST,
                'locale' => 'es',
                'revision' => $firstRevision,
            ]
        ));
        self::assertSame(200, $detail->status());
        self::assertStringContainsString('First structured body.', $detail->body());
        self::assertStringContainsString('data-webadmin-shell', $detail->body());
        self::assertStringContainsString(
            'Restaurar esta revisi&oacute;n',
            $detail->body()
        );
        self::assertStringContainsString(
            'action="/admin/blog/editor/restore"',
            $detail->body()
        );
        self::assertStringContainsString(
            'name="lock_version" value="2"',
            $detail->body()
        );
        self::assertStringContainsString(
            'name="revision" value="' . $firstRevision . '"',
            $detail->body()
        );
        self::assertSame(1, substr_count($detail->body(), '<main'));
        $this->assertPrivateHtml($detail);

        $this->removeCapability(BlogAdminHttpController::EDIT_CAPABILITY);
        $readOnlyDetail = $this->controller->revisions($this->get(
            '/admin/blog/editor/revisions',
            [
                'post' => self::POST,
                'locale' => 'es',
                'revision' => $firstRevision,
            ]
        ));
        self::assertSame(200, $readOnlyDetail->status());
        self::assertStringNotContainsString(
            'Restaurar esta revisi&oacute;n',
            $readOnlyDetail->body()
        );
        self::assertStringNotContainsString(
            'action="/admin/blog/editor/restore"',
            $readOnlyDetail->body()
        );
        $this->addCapability(BlogAdminHttpController::EDIT_CAPABILITY);

        $detailHead = $this->controller->revisions($this->head(
            '/admin/blog/editor/revisions',
            [
                'post' => self::POST,
                'locale' => 'es',
                'revision' => $firstRevision,
            ]
        ));
        self::assertSame(200, $detailHead->status());
        self::assertSame('', $detailHead->body());

        $unknownRevision =
            '80000000-0000-4000-8000-000000000099';
        $unknown = $this->controller->revisions($this->get(
            '/admin/blog/editor/revisions',
            [
                'post' => self::POST,
                'locale' => 'es',
                'revision' => $unknownRevision,
            ]
        ));
        self::assertSame(404, $unknown->status());
        self::assertSame('Not found', $unknown->body());
        $this->assertDoesNotLeak($unknown, $unknownRevision);

        $second = $this->controller->save($this->post(
            '/admin/blog/editor/save',
            $this->saveForm(
                $this->documentJson('Second structured body.', self::MEDIA),
                2,
                'Second structured H1'
            )
        ));
        $this->assertEditorRedirect($second);
        self::assertSame(2, $this->rowCount('ls_blog_content_revisions'));
        self::assertSame(3, $this->lockVersion());

        $preview = $this->controller->preview($this->get(
            '/admin/blog/editor/preview',
            ['post' => self::POST, 'locale' => 'es']
        ));
        self::assertSame(200, $preview->status());
        self::assertStringContainsString(
            '/admin/media/file?asset=' . self::MEDIA . '&amp;width=900',
            $preview->body()
        );
        self::assertStringNotContainsString('storage_key', $preview->body());

        $restoreForm = [
            'csrf' => $this->csrfToken,
            'post' => self::POST,
            'locale' => 'es',
            'lock_version' => '3',
            'revision' => $firstRevision,
        ];
        $wrongRestoreCsrf = $restoreForm;
        $wrongRestoreCsrf['csrf'] = str_repeat('X', 43);
        $forbiddenRestore = $this->controller->restore($this->post(
            '/admin/blog/editor/restore',
            $wrongRestoreCsrf
        ));
        self::assertSame(403, $forbiddenRestore->status());
        self::assertSame(2, $this->rowCount('ls_blog_content_revisions'));
        self::assertSame(3, $this->lockVersion());

        $staleRestore = $restoreForm;
        $staleRestore['lock_version'] = '2';
        $conflict = $this->controller->restore($this->post(
            '/admin/blog/editor/restore',
            $staleRestore
        ));
        self::assertSame(409, $conflict->status());
        self::assertStringContainsString(
            'No se pudo restaurar la revisi&oacute;n',
            $conflict->body()
        );
        self::assertStringContainsString(
            'No se ha restaurado contenido',
            $conflict->body()
        );
        self::assertStringContainsString(
            'Volver al historial',
            $conflict->body()
        );
        self::assertStringContainsString(
            'data-webadmin-shell',
            $conflict->body()
        );
        self::assertSame(2, $this->rowCount('ls_blog_content_revisions'));
        self::assertSame(3, $this->lockVersion());

        $restored = $this->controller->restore($this->post(
            '/admin/blog/editor/restore',
            $restoreForm
        ));
        $this->assertEditorRedirect($restored);
        self::assertSame(3, $this->rowCount('ls_blog_content_revisions'));
        self::assertSame(4, $this->lockVersion());
        self::assertSame('First structured H1', $this->h1());
        self::assertSame('First structured body.', $this->bodyText());
        self::assertSame(1, $this->auditCount('blog.article.restored'));
    }

    public function testCsrfAndBothCapabilitiesAreRevalidatedWithoutWrites(): void
    {
        $form = $this->saveForm(
            $this->documentJson('Protected structured body.'),
            1,
            'Protected H1'
        );
        $wrongCsrf = $form;
        $wrongCsrf['csrf'] = str_repeat('X', 43);
        $response = $this->controller->save($this->post(
            '/admin/blog/editor/save',
            $wrongCsrf
        ));
        self::assertSame(403, $response->status());

        foreach ([
            BlogAdminHttpController::EDIT_CAPABILITY,
            MediaService::VIEW_CAPABILITY,
        ] as $capability) {
            $this->removeCapability($capability);
            $response = $this->controller->save($this->post(
                '/admin/blog/editor/save',
                $form
            ));
            self::assertSame(403, $response->status(), $capability);
            $this->addCapability($capability);
        }

        $raceRuntime = new CapabilityRaceBlogStructuredRuntime(
            $this->runtime,
            function (): void {
                $this->removeCapability(MediaService::VIEW_CAPABILITY);
            }
        );
        $race = (new BlogStructuredEditorHttpController($raceRuntime))->save(
            $this->post('/admin/blog/editor/save', $form)
        );
        self::assertSame(403, $race->status());
        self::assertSame('Forbidden', $race->body());
        self::assertSame(0, $this->rowCount('ls_blog_content_docs'));
        self::assertSame(0, $this->rowCount('ls_blog_content_revisions'));
        self::assertSame(0, $this->rowCount('ls_webadmin_audit_log'));
        self::assertSame(1, $this->lockVersion());
        self::assertSame(
            "Legacy first paragraph.\n\nLegacy second paragraph.",
            $this->bodyText()
        );
    }

    public function testAsyncSaveReturnsTypedFailuresAndCanRefreshCsrf(): void
    {
        $secret = 'Never echo this asynchronous Matrix draft';
        $form = $this->saveForm(
            $this->documentJson($secret),
            1,
            $secret
        );

        $expired = $this->controller->save($this->asyncPost(
            '/admin/blog/editor/save',
            $form,
            []
        ));
        $this->assertAsyncFailure($expired, 401, 'session_expired');

        $staleCsrfForm = $form;
        $staleCsrfForm['csrf'] = str_repeat('X', 43);
        $staleCsrf = $this->controller->save($this->asyncPost(
            '/admin/blog/editor/save',
            $staleCsrfForm
        ));
        $this->assertAsyncFailure($staleCsrf, 409, 'csrf_stale');
        $staleCsrfPayload = json_decode(
            $staleCsrf->body(),
            true,
            8,
            JSON_THROW_ON_ERROR
        );
        self::assertSame($this->csrfToken, $staleCsrfPayload['csrf']);

        $this->removeCapability(BlogAdminHttpController::EDIT_CAPABILITY);
        $forbidden = $this->controller->save($this->asyncPost(
            '/admin/blog/editor/save',
            $form
        ));
        $this->assertAsyncFailure($forbidden, 403, 'forbidden');
        self::assertArrayNotHasKey(
            'csrf',
            json_decode($forbidden->body(), true, 8, JSON_THROW_ON_ERROR)
        );
        $this->addCapability(BlogAdminHttpController::EDIT_CAPABILITY);

        $staleLockForm = $form;
        $staleLockForm['lock_version'] = '2';
        $staleLock = $this->controller->save($this->asyncPost(
            '/admin/blog/editor/save',
            $staleLockForm
        ));
        $this->assertAsyncFailure($staleLock, 409, 'lock_conflict');

        $invalidForm = $form;
        $invalidForm['document_json'] = '{"secret":"' . $secret . '"}';
        $invalid = $this->controller->save($this->asyncPost(
            '/admin/blog/editor/save',
            $invalidForm
        ));
        $this->assertAsyncFailure($invalid, 422, 'invalid_draft');
        $invalidPayload = json_decode(
            $invalid->body(),
            true,
            8,
            JSON_THROW_ON_ERROR
        );
        self::assertSame([
            'scope' => 'document',
            'field' => 'document_json',
            'block_id' => null,
            'code' => 'invalid_structure',
            'limit' => null,
        ], $invalidPayload['issue']);

        $oversizedForm = $form;
        $oversizedForm['h1'] = str_repeat('€', 86);
        $oversized = $this->controller->save($this->asyncPost(
            '/admin/blog/editor/save',
            $oversizedForm
        ));
        $this->assertAsyncFailure($oversized, 422, 'invalid_draft');
        $oversizedPayload = json_decode(
            $oversized->body(),
            true,
            8,
            JSON_THROW_ON_ERROR
        );
        self::assertSame('entry', $oversizedPayload['issue']['scope']);
        self::assertSame('h1', $oversizedPayload['issue']['field']);
        self::assertSame('bytes_exceeded', $oversizedPayload['issue']['code']);
        self::assertSame(255, $oversizedPayload['issue']['limit']);

        foreach ([$expired, $staleCsrf, $forbidden, $staleLock, $invalid]
            as $response) {
            $this->assertDoesNotLeak($response, $secret);
        }

        $form['meta_description'] = str_repeat('a', 200);
        $saved = $this->controller->save($this->asyncPost(
            '/admin/blog/editor/save',
            $form
        ));
        self::assertSame(200, $saved->status());
        $savedPayload = json_decode(
            $saved->body(),
            true,
            64,
            JSON_THROW_ON_ERROR
        );
        self::assertTrue($savedPayload['ok']);
        self::assertSame(2, $savedPayload['lock_version']);
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{64}$/',
            $savedPayload['document_sha256']
        );
        self::assertIsArray($savedPayload['document']);
    }

    public function testUnexpectedAsyncSaveFailureUsesClientAllowlistedCode(): void
    {
        $secret = 'Never echo this unavailable asynchronous draft';
        $runtime = new CapabilityRaceBlogStructuredRuntime(
            $this->runtime,
            static function (): void {
                throw new \RuntimeException(
                    'Forced persistence failure containing a private draft'
                );
            }
        );
        $response = (new BlogStructuredEditorHttpController($runtime))->save(
            $this->asyncPost(
                '/admin/blog/editor/save',
                $this->saveForm($this->documentJson($secret), 1, $secret)
            )
        );

        $this->assertAsyncFailure($response, 503, 'unavailable');
        $this->assertDoesNotLeak($response, $secret);
        self::assertSame(0, $this->rowCount('ls_blog_content_docs'));
        self::assertSame(0, $this->rowCount('ls_blog_content_revisions'));
        self::assertSame(1, $this->lockVersion());
    }

    public function testAsyncSaveAcceptsAdvancedParagraphHtmlAndCss(): void
    {
        $response = $this->controller->save($this->asyncPost(
            '/admin/blog/editor/save',
            $this->saveForm(
                $this->advancedDocumentJson(),
                1,
                'Advanced structured H1'
            )
        ));

        self::assertSame(200, $response->status(), $response->body());
        self::assertSame(
            'application/json; charset=utf-8',
            $response->headers()['Content-Type']
        );
        $payload = json_decode(
            $response->body(),
            true,
            64,
            JSON_THROW_ON_ERROR
        );
        self::assertTrue($payload['ok']);
        self::assertSame(2, $payload['lock_version']);
        self::assertSame(
            BlogDocument::LAYOUT_VERSION,
            $payload['document']['version']
        );
        $paragraph = $payload['document']['blocks'][0]['children'][1];
        self::assertSame(
            '<p>uno</p><p class="miClase">dos</p>',
            $paragraph['html']
        );
        self::assertSame('& .miClase{color:red;}', $paragraph['css']);
        self::assertSame("Advanced section\n\nuno\ndos", $this->bodyText());
        self::assertSame(1, $this->rowCount('ls_blog_content_docs'));
        self::assertSame(1, $this->rowCount('ls_blog_content_revisions'));
    }

    public function testAsyncSaveAcceptsRootAndInlineSemanticBreaks(): void
    {
        $documentJson = $this->semanticBreakDocumentJson();
        $canonicalDocument = json_decode(
            $documentJson,
            true,
            64,
            JSON_THROW_ON_ERROR
        );
        $response = $this->controller->save($this->asyncPost(
            '/admin/blog/editor/save',
            $this->saveForm($documentJson, 1, 'Semantic breaks H1')
        ));

        self::assertSame(200, $response->status(), $response->body());
        $payload = json_decode(
            $response->body(),
            true,
            64,
            JSON_THROW_ON_ERROR
        );
        self::assertTrue($payload['ok']);
        self::assertSame(2, $payload['lock_version']);
        self::assertSame($canonicalDocument, $payload['document']);
        $flow = $payload['document']['blocks'][0]['children'][0]['content'];
        self::assertSame(['type' => 'break'], $flow[1]);
        self::assertSame(['type' => 'break'], $flow[2]['content'][1]);
        self::assertSame(1, $this->rowCount('ls_blog_content_docs'));
        self::assertSame(1, $this->rowCount('ls_blog_content_revisions'));
        self::assertSame(2, $this->lockVersion());
    }

    public function testStaleLockAndUnavailableMediaFailClosedWithoutLeakage(): void
    {
        $secret = 'Never leak this submitted Matrix draft';
        $stale = $this->controller->save($this->post(
            '/admin/blog/editor/save',
            $this->saveForm($this->documentJson($secret), 2, $secret)
        ));
        self::assertSame(409, $stale->status());
        self::assertSame('Conflict', $stale->body());
        $this->assertDoesNotLeak($stale, $secret);

        $missing = $this->controller->save($this->post(
            '/admin/blog/editor/save',
            $this->saveForm(
                $this->documentJson($secret, self::MISSING_MEDIA),
                1,
                $secret
            )
        ));
        self::assertSame(422, $missing->status());
        self::assertSame('Unprocessable content', $missing->body());
        $this->assertDoesNotLeak($missing, $secret);
        $this->assertDoesNotLeak($missing, self::MISSING_MEDIA);

        $malformed = $this->controller->save($this->post(
            '/admin/blog/editor/save',
            $this->saveForm('{"secret":"' . $secret . '"}', 1, $secret)
        ));
        self::assertSame(422, $malformed->status());
        $this->assertDoesNotLeak($malformed, $secret);

        self::assertSame(0, $this->rowCount('ls_blog_content_docs'));
        self::assertSame(0, $this->rowCount('ls_blog_content_revisions'));
        self::assertSame(0, $this->rowCount('ls_webadmin_audit_log'));
        self::assertSame(1, $this->lockVersion());
    }

    public function testLatePersistenceFailureRollsBackEveryStructuredWrite(): void
    {
        self::assertNotFalse($this->pdo->exec(
            "CREATE TRIGGER fail_structured_revision BEFORE INSERT ON "
                . "ls_blog_content_revisions BEGIN SELECT RAISE(ABORT, "
                . "'Never expose this storage detail'); END"
        ));
        $secret = 'Never expose this submitted content';
        $response = $this->controller->save($this->post(
            '/admin/blog/editor/save',
            $this->saveForm($this->documentJson($secret), 1, $secret)
        ));

        self::assertSame(503, $response->status());
        self::assertSame('Service unavailable', $response->body());
        $this->assertDoesNotLeak($response, $secret);
        $this->assertDoesNotLeak($response, 'storage detail');

        $asyncResponse = $this->controller->save($this->asyncPost(
            '/admin/blog/editor/save',
            $this->saveForm($this->documentJson($secret), 1, $secret)
        ));
        $this->assertAsyncFailure(
            $asyncResponse,
            503,
            'unavailable'
        );
        $this->assertDoesNotLeak($asyncResponse, $secret);
        $this->assertDoesNotLeak($asyncResponse, 'storage detail');

        self::assertSame(0, $this->rowCount('ls_blog_content_docs'));
        self::assertSame(0, $this->rowCount('ls_blog_content_media'));
        self::assertSame(0, $this->rowCount('ls_blog_content_revisions'));
        self::assertSame(0, $this->rowCount('ls_blog_revision_media'));
        self::assertSame(0, $this->rowCount('ls_webadmin_audit_log'));
        self::assertSame(1, $this->lockVersion());
        self::assertSame('Legacy H1', $this->h1());
        self::assertSame(
            "Legacy first paragraph.\n\nLegacy second paragraph.",
            $this->bodyText()
        );
        self::assertFalse($this->pdo->inTransaction());
    }

    private function seedActor(SecureTokenGenerator $tokens): void
    {
        self::assertNotFalse($this->pdo->exec(
            "INSERT INTO ls_webadmin_users "
                . "(public_id, email_canonical, status, auth_version, activated_at) "
                . "VALUES ('" . self::ACTOR . "', 'editor@example.test', "
                . "'active', 1, '2030-01-01 09:00:00.000000')"
        ));
        $this->actorId = (int) $this->pdo->lastInsertId();
        $credential = $this->pdo->prepare(
            'INSERT INTO ls_webadmin_credentials '
                . '(user_id, password_hash, password_set_at) VALUES (?, ?, ?)'
        );
        self::assertTrue($credential->execute([
            $this->actorId,
            PasswordHasher::productive()->hash(
                'Correct horse battery staple 1!'
            ),
            '2030-01-01 09:00:00.000000',
        ]));
        foreach ([
            'webadmin.access',
            BlogAdminHttpController::VIEW_CAPABILITY,
            BlogAdminHttpController::EDIT_CAPABILITY,
            BlogAdminHttpController::PUBLISH_CAPABILITY,
            BlogCategoryAdminHttpController::EDIT_CAPABILITY,
            MediaService::VIEW_CAPABILITY,
        ] as $capability) {
            $this->addCapability($capability);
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
            'public_id' => '11000000-0000-4000-8000-000000000001',
            'user' => $this->actorId,
            'type' => 'authenticated',
            'token' => $tokens->hashForStorage($this->sessionToken),
            'csrf' => $tokens->hashForStorage($this->csrfToken),
            'created' => '2030-01-01 09:55:00.000000',
            'seen' => '2030-01-01 09:59:00.000000',
            'idle' => '2030-01-01 10:05:00.000000',
            'absolute' => '2030-01-01 11:00:00.000000',
        ]));
    }

    private function seedLegacyVariant(): void
    {
        $post = $this->pdo->prepare(
            'INSERT INTO ls_blog_posts '
                . '(public_id, created_by_user_public_id, created_at, updated_at) '
                . 'VALUES (?, ?, ?, ?)'
        );
        self::assertTrue($post->execute([
            self::POST,
            self::ACTOR,
            '2030-01-01 09:00:00.000000',
            '2030-01-01 09:00:00.000000',
        ]));
        $postId = (int) $this->pdo->lastInsertId();
        $variant = $this->pdo->prepare(
            'INSERT INTO ls_blog_post_localizations '
                . '(public_id, post_id, locale, slug, h1, seo_title, '
                . 'meta_description, excerpt, body_text, status, lock_version, '
                . 'created_by_user_public_id, updated_by_user_public_id, '
                . 'created_at, updated_at) VALUES '
                . '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        self::assertTrue($variant->execute([
            self::LOCALIZATION,
            $postId,
            'es',
            'legacy-matrix',
            'Legacy H1',
            'Legacy SEO title',
            'Legacy meta description.',
            'Legacy excerpt.',
            "Legacy first paragraph.\n\nLegacy second paragraph.",
            'draft',
            1,
            self::ACTOR,
            self::ACTOR,
            '2030-01-01 09:00:00.000000',
            '2030-01-01 09:00:00.000000',
        ]));
    }

    private function seedMedia(): void
    {
        $asset = $this->pdo->prepare(
            'INSERT INTO ls_webadmin_media_assets '
                . '(public_id, label, source_mime, source_width, '
                . 'source_height, source_bytes, source_sha256, '
                . 'created_by_user_id, created_at) VALUES '
                . '(?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        self::assertTrue($asset->execute([
            self::MEDIA,
            'Matrix poster',
            'image/jpeg',
            900,
            506,
            500,
            str_repeat('a', 64),
            $this->actorId,
            '2030-01-01 09:30:00.000000',
        ]));
        $assetId = (int) $this->pdo->lastInsertId();
        $variant = $this->pdo->prepare(
            'INSERT INTO ls_webadmin_media_variants '
                . '(asset_id, width, height, bytes, sha256, storage_key, '
                . 'mime, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ([[480, 270], [900, 506]] as [$width, $height]) {
            self::assertTrue($variant->execute([
                $assetId,
                $width,
                $height,
                200,
                str_repeat((string) ($width === 480 ? 'b' : 'c'), 64),
                'blog/matrix-' . $width . '.avif',
                'image/avif',
                '2030-01-01 09:30:00.000000',
            ]));
        }
    }

    private function seedCategories(): void
    {
        $postId = (int) $this->pdo->query(
            "SELECT id FROM ls_blog_posts WHERE public_id = '" . self::POST . "'"
        )->fetchColumn();
        $insertCategory = $this->pdo->prepare(
            'INSERT INTO ls_blog_categories '
                . '(public_id, created_by_user_public_id) VALUES (?, ?)'
        );
        $insertLocale = $this->pdo->prepare(
            'INSERT INTO ls_blog_category_locales '
                . '(public_id, category_id, locale, slug, name, '
                . 'created_by_user_public_id, updated_by_user_public_id) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?)'
        );

        foreach ([
            [self::ASSIGNED_CATEGORY, 1, 'noticias', 'Noticias'],
            [self::AVAILABLE_CATEGORY, 2, 'fiscalidad', 'Fiscalidad'],
        ] as [$categoryId, $seed, $slug, $name]) {
            self::assertTrue($insertCategory->execute([
                $categoryId,
                self::ACTOR,
            ]));
            $internalId = (int) $this->pdo->lastInsertId();
            self::assertTrue($insertLocale->execute([
                sprintf('71000000-0000-4000-8000-%012d', $seed),
                $internalId,
                'es',
                $slug,
                $name,
                self::ACTOR,
                self::ACTOR,
            ]));

            if ($categoryId === self::ASSIGNED_CATEGORY) {
                $assignment = $this->pdo->prepare(
                    'INSERT INTO ls_blog_post_categories '
                        . '(public_id, post_id, category_id, '
                        . 'assigned_by_user_public_id) VALUES (?, ?, ?, ?)'
                );
                self::assertTrue($assignment->execute([
                    '72000000-0000-4000-8000-000000000001',
                    $postId,
                    $internalId,
                    self::ACTOR,
                ]));
            }
        }
    }

    private function seedNewerMedia(int $count): void
    {
        $asset = $this->pdo->prepare(
            'INSERT INTO ls_webadmin_media_assets '
                . '(public_id, label, source_mime, source_width, '
                . 'source_height, source_bytes, source_sha256, '
                . 'created_by_user_id, created_at) VALUES '
                . '(?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $variant = $this->pdo->prepare(
            'INSERT INTO ls_webadmin_media_variants '
                . '(asset_id, width, height, bytes, sha256, storage_key, '
                . 'mime, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        for ($index = 1; $index <= $count; ++$index) {
            $publicId = sprintf(
                '31000000-0000-4000-8000-%012d',
                $index
            );
            $createdAt = sprintf(
                '2030-01-02 09:30:%02d.000000',
                $index % 60
            );
            self::assertTrue($asset->execute([
                $publicId,
                'Recent Matrix media ' . $index,
                'image/jpeg',
                900,
                506,
                500,
                hash('sha256', 'source-' . $index),
                $this->actorId,
                $createdAt,
            ]));
            $assetId = (int) $this->pdo->lastInsertId();
            self::assertTrue($variant->execute([
                $assetId,
                480,
                270,
                200,
                hash('sha256', 'variant-' . $index),
                'blog/recent-' . $index . '-480.avif',
                'image/avif',
                $createdAt,
            ]));
        }
    }

    private function executeMigration(
        MigrationDefinition $migration,
        MigrationScope $scope
    ): void {
        foreach ($migration->statementsFor('sqlite', $scope) as $sql) {
            self::assertNotFalse($this->pdo->exec($sql));
        }
    }

    /** @param array<string, string> $query */
    private function get(string $path, array $query): Request
    {
        return $this->navigation('GET', $path, $query);
    }

    /** @param array<string, string> $query */
    private function head(string $path, array $query): Request
    {
        return $this->navigation('HEAD', $path, $query);
    }

    /** @param array<string, string> $query */
    private function navigation(
        string $method,
        string $path,
        array $query
    ): Request {
        return Request::fromInput([
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $path,
            'HTTPS' => 'on',
            'REMOTE_ADDR' => '192.0.2.80',
        ], query: $query, cookies: [
            'LS_WEBADMIN_SID' => $this->sessionToken,
        ]);
    }

    /** @param array<string, string> $form */
    private function post(string $path, array $form): Request
    {
        return Request::fromInput([
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => $path,
            'HTTPS' => 'on',
            'REMOTE_ADDR' => '192.0.2.80',
        ], form: $form, cookies: [
            'LS_WEBADMIN_SID' => $this->sessionToken,
        ], headers: [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'User-Agent' => 'Structured editor integration test',
        ]);
    }

    /**
     * @param array<string, string> $form
     * @param null|array<string, string> $cookies
     */
    private function asyncPost(
        string $path,
        array $form,
        ?array $cookies = null
    ): Request {
        return Request::fromInput([
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => $path,
            'HTTPS' => 'on',
            'REMOTE_ADDR' => '192.0.2.80',
        ], form: $form, cookies: $cookies ?? [
            'LS_WEBADMIN_SID' => $this->sessionToken,
        ], headers: [
            'Accept' => 'application/json',
            'Content-Type' => 'application/x-www-form-urlencoded',
            'User-Agent' => 'Structured editor asynchronous test',
            'X-LiquidStack-Editor' => 'async',
        ]);
    }

    private function assertAsyncFailure(
        Response $response,
        int $status,
        string $error
    ): void {
        self::assertSame($status, $response->status());
        self::assertSame(
            'application/json; charset=utf-8',
            $response->headers()['Content-Type']
        );
        self::assertSame(
            'no-store, no-cache, must-revalidate, max-age=0',
            $response->headers()['Cache-Control']
        );
        $payload = json_decode(
            $response->body(),
            true,
            8,
            JSON_THROW_ON_ERROR
        );
        self::assertFalse($payload['ok']);
        self::assertSame($error, $payload['error']);
    }

    /** @return array<string, string> */
    private function saveForm(
        string $documentJson,
        int $lockVersion,
        string $h1
    ): array {
        return [
            'csrf' => $this->csrfToken,
            'post' => self::POST,
            'locale' => 'es',
            'lock_version' => (string) $lockVersion,
            'document_json' => $documentJson,
            'h1' => $h1,
            'slug' => 'structured-matrix',
            'seo_title' => 'Structured Matrix SEO title',
            'meta_description' => 'Structured Matrix meta description.',
            'excerpt' => 'Structured Matrix excerpt.',
        ];
    }

    private function documentJson(
        string $text,
        ?string $mediaAssetPublicId = null
    ): string {
        $blocks = [[
            'id' => '40000000-0000-4000-8000-000000000001',
            'type' => 'paragraph',
            'content' => [[
                'type' => 'text',
                'text' => $text,
                'marks' => [],
            ]],
        ]];
        if ($mediaAssetPublicId !== null) {
            $blocks[] = [
                'id' => '40000000-0000-4000-8000-000000000002',
                'type' => 'image',
                'media_asset_public_id' => $mediaAssetPublicId,
                'alt' => 'Matrix poster alternative',
                'title' => 'Matrix poster title',
                'caption' => 'Matrix poster caption.',
                'decorative' => false,
                'display' => 'content',
            ];
        }

        return (new BlogDocumentCodec())->encode(BlogDocument::fromArray([
            'schema' => BlogDocument::SCHEMA,
            'version' => BlogDocument::VERSION,
            'template' => BlogDocumentTemplateRegistry::ARTICLE_BASIC,
            'blocks' => $blocks,
        ]));
    }

    private function advancedDocumentJson(): string
    {
        $presentation = [
            'width' => 'full',
            'align' => 'start',
            'text_align' => 'start',
        ];

        return (new BlogDocumentCodec())->encode(BlogDocument::fromArray([
            'schema' => BlogDocument::SCHEMA,
            'version' => BlogDocument::LAYOUT_VERSION,
            'template' => BlogDocumentTemplateRegistry::ARTICLE_BASIC,
            'blocks' => [[
                'id' => '40000000-0000-4000-8000-000000000010',
                'type' => 'section',
                'children' => [[
                    'id' => '40000000-0000-4000-8000-000000000011',
                    'type' => 'heading',
                    'level' => 2,
                    'content' => [[
                        'type' => 'text',
                        'text' => 'Advanced section',
                        'marks' => [],
                    ]],
                    'presentation' => $presentation,
                ], [
                    'id' => '40000000-0000-4000-8000-000000000012',
                    'type' => 'paragraph',
                    'html' => '<p>uno</p><p class="miClase">dos</p>',
                    'css' => '.miClase { color: red; }',
                    'presentation' => $presentation,
                ]],
            ]],
        ]));
    }

    private function semanticBreakDocumentJson(): string
    {
        return (new BlogDocumentCodec())->encode(BlogDocument::fromArray([
            'schema' => BlogDocument::SCHEMA,
            'version' => BlogDocument::LAYOUT_VERSION,
            'template' => BlogDocumentTemplateRegistry::ARTICLE_BASIC,
            'blocks' => [[
                'id' => '40000000-0000-4000-8000-000000000020',
                'type' => 'section',
                'children' => [[
                    'id' => '40000000-0000-4000-8000-000000000021',
                    'type' => 'paragraph',
                    'content' => [[
                        'type' => 'heading',
                        'level' => 2,
                        'content' => [[
                            'type' => 'text',
                            'text' => 'Semantic break section',
                            'marks' => [],
                        ]],
                    ], [
                        'type' => 'break',
                    ], [
                        'type' => 'paragraph',
                        'content' => [[
                            'type' => 'text',
                            'text' => 'First line',
                            'marks' => [],
                        ], [
                            'type' => 'break',
                        ], [
                            'type' => 'text',
                            'text' => 'Second line',
                            'marks' => [],
                        ]],
                    ]],
                    'presentation' => [
                        'width' => 'full',
                        'align' => 'start',
                        'text_align' => 'start',
                    ],
                ]],
            ]],
        ]));
    }

    private function assignRole(string $role): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO ls_webadmin_user_roles '
                . '(user_id, role_id, source) SELECT :user, id, :source '
                . 'FROM ls_webadmin_roles WHERE code = :role'
        );
        self::assertTrue($statement->execute([
            'user' => $this->actorId,
            'source' => 'system',
            'role' => $role,
        ]));
        self::assertSame(1, $statement->rowCount(), $role);
    }

    private function addCapability(string $capability): void
    {
        $statement = $this->pdo->prepare(
            'INSERT OR IGNORE INTO ls_webadmin_user_capabilities '
                . '(user_id, capability_id) SELECT :user, id FROM '
                . 'ls_webadmin_capabilities WHERE code = :code'
        );
        self::assertTrue($statement->execute([
            'user' => $this->actorId,
            'code' => $capability,
        ]));
    }

    private function removeCapability(string $capability): void
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM ls_webadmin_user_capabilities WHERE user_id = :user '
                . 'AND capability_id = (SELECT id FROM '
                . 'ls_webadmin_capabilities WHERE code = :code)'
        );
        self::assertTrue($statement->execute([
            'user' => $this->actorId,
            'code' => $capability,
        ]));
    }

    private function rowCount(string $table): int
    {
        return (int) $this->pdo->query(
            'SELECT COUNT(*) FROM ' . $table
        )->fetchColumn();
    }

    private function auditCount(string $event): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM ls_webadmin_audit_log WHERE event_code = ?'
        );
        self::assertTrue($statement->execute([$event]));

        return (int) $statement->fetchColumn();
    }

    private function lockVersion(): int
    {
        return (int) $this->pdo->query(
            "SELECT lock_version FROM ls_blog_post_localizations "
                . "WHERE public_id = '" . self::LOCALIZATION . "'"
        )->fetchColumn();
    }

    private function h1(): string
    {
        return (string) $this->pdo->query(
            "SELECT h1 FROM ls_blog_post_localizations WHERE public_id = '"
                . self::LOCALIZATION . "'"
        )->fetchColumn();
    }

    private function bodyText(): string
    {
        return (string) $this->pdo->query(
            "SELECT body_text FROM ls_blog_post_localizations "
                . "WHERE public_id = '" . self::LOCALIZATION . "'"
        )->fetchColumn();
    }

    private function assertEditorRedirect(Response $response): void
    {
        self::assertSame(303, $response->status());
        self::assertSame(
            '/admin/blog/editor?post=' . self::POST . '&locale=es',
            $response->headers()['Location']
        );
        self::assertSame('', $response->body());
        self::assertSame(
            'noindex, nofollow, noarchive',
            $response->headers()['X-Robots-Tag']
        );
        self::assertStringContainsString(
            "default-src 'none'",
            $response->headers()['Content-Security-Policy']
        );
    }

    private function assertPrivateHtml(
        Response $response,
        bool $sameOriginFrame = false
    ): void
    {
        self::assertSame(
            'no-store, no-cache, must-revalidate, max-age=0',
            $response->headers()['Cache-Control']
        );
        self::assertSame(
            'noindex, nofollow, noarchive',
            $response->headers()['X-Robots-Tag']
        );
        $csp = $response->headers()['Content-Security-Policy'];
        self::assertStringContainsString("default-src 'none'", $csp);
        self::assertStringContainsString("img-src 'self' data:", $csp);
        self::assertStringContainsString("style-src 'self'", $csp);
        self::assertStringContainsString("script-src 'self'", $csp);
        self::assertStringContainsString("form-action 'self'", $csp);
        self::assertStringNotContainsString("'unsafe-inline'", $csp);
        self::assertStringNotContainsString("'unsafe-eval'", $csp);
        if ($sameOriginFrame) {
            self::assertStringContainsString(
                'frame-src https://www.youtube-nocookie.com',
                $csp
            );
        } else {
            self::assertStringNotContainsString('https:', $csp);
        }
        self::assertSame('no-referrer', $response->headers()['Referrer-Policy']);
        self::assertSame(
            $sameOriginFrame ? 'SAMEORIGIN' : 'DENY',
            $response->headers()['X-Frame-Options']
        );
        self::assertStringContainsString(
            $sameOriginFrame
                ? "frame-ancestors 'self'"
                : "frame-ancestors 'none'",
            $csp
        );
    }

    private function assertDoesNotLeak(Response $response, string $secret): void
    {
        self::assertStringNotContainsString($secret, $response->body());
        self::assertStringNotContainsString(
            $secret,
            implode("\n", $response->headers())
        );
    }
}
