<?php

declare(strict_types=1);

use App\Core\Blog\Admin\BlogAdminCatalogQuery;
use App\Core\Blog\Analytics\BlogArticleAnalyticsSummary;
use App\Core\Blog\BlogDraft;
use App\Core\Blog\BlogPostSummary;
use App\Core\Blog\BlogPostVariant;
use App\Core\Blog\BlogService;
use App\Core\Blog\Http\BlogAdminHtmlRenderer;
use App\Core\Blog\Http\BlogLocalePresentation;
use App\Core\Blog\Seo\BlogRobotsPreferences;
use App\Core\Blog\Seo\BlogSeoScore;
use App\Core\Blog\Seo\BlogUrlResolution;
use App\Core\WebAdmin\Profile\WebAdminPublicProfile;
use App\Core\WebAdmin\Profile\WebAdminTimeZone;
use PHPUnit\Framework\TestCase;

final class BlogAdminHtmlRendererTest extends TestCase
{
    public function testPublicLinkInTheCatalogUsesTheConfiguredArticlePath(): void
    {
        $now = new DateTimeImmutable('2026-08-01T10:00:00Z');
        $summary = new BlogPostSummary(
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
            'es', 'matrix', 'Matrix', BlogPostVariant::PUBLISHED, $now, 2, $now
        );
        $config = new \App\Core\Blog\Configuration\BlogConfig(
            ['es'=>'/es/noticias'], '/sitemap.xml', 'bl_', 'fixture',
            externalArticlePaths: new \App\Core\Blog\Configuration\BlogExternalArticlePaths(
                ['es'=>['matrix'=>'/ruta-historica/']], ['es']
            )
        );
        $html = (new BlogAdminHtmlRenderer())->index(
            '/admin/blog', [$summary], false, publicPaths: $config->publicPaths(), urlConfig: $config
        );
        self::assertStringContainsString('href="/ruta-historica/"', $html);
        self::assertStringNotContainsString('href="/es/noticias/matrix"', $html);
    }

    public function testBulkToolbarExposesSelectionAndIndependentRobotsControls(): void
    {
        $now = new DateTimeImmutable('2026-08-01T10:00:00Z');
        $summary = new BlogPostSummary(
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
            'es',
            'matrix',
            'Matrix',
            BlogPostVariant::DRAFT,
            null,
            2,
            $now
        );

        $html = (new BlogAdminHtmlRenderer())->index(
            '/admin/blog',
            [$summary],
            true,
            canPublish: true,
            canViewMedia: true,
            publicPaths: ['es' => '/es/noticias', 'eu' => '/eu/albisteak'],
            csrf: 'csrf-safe',
            canDelete: true,
            canDuplicate: true,
            canAddLocalization: true,
            canBulkPublish: true,
            canManageRobots: true
        );

        self::assertStringContainsString(
            'action="/admin/blog/posts/bulk"',
            $html
        );
        self::assertStringContainsString('data-blog-bulk-select-all', $html);
        self::assertStringContainsString('name="items[]"', $html);
        self::assertStringContainsString('value="add_locale"', $html);
        self::assertStringContainsString('name="robots_index"', $html);
        self::assertStringContainsString('name="robots_follow"', $html);
        self::assertStringContainsString(
            'data-blog-bulk-submit>Aplicar acci&oacute;n</button>',
            $html
        );
        self::assertStringNotContainsString(
            'data-blog-bulk-submit disabled',
            $html
        );
        self::assertStringContainsString('<option value="1">Index</option>', $html);
        self::assertStringContainsString('<option value="0">Noindex</option>', $html);
        self::assertStringContainsString('<option value="1">Follow</option>', $html);
        self::assertStringContainsString('<option value="0">Nofollow</option>', $html);
    }

    public function testListIsAccessibleEscapedAndUsesPublicIdentifiers(): void
    {
        $now = new DateTimeImmutable('2026-08-01T10:00:00Z');
        $summary = new BlogPostSummary(
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
            'es',
            'matrix',
            'Matrix & "agents"',
            BlogPostVariant::DRAFT,
            null,
            2,
            $now
        );
        $html = (new BlogAdminHtmlRenderer())->index(
            '/admin/blog',
            [$summary],
            true,
            canPublish: true,
            canViewMedia: true
        );

        self::assertStringContainsString('<ul class="blogAdminPage__posts" role="list">', $html);
        self::assertStringNotContainsString('blogAdminPage__tableViewport', $html);
        self::assertStringNotContainsString('data-blog-admin-pagination', $html);
        self::assertStringNotContainsString('P&aacute;gina 1', $html);
        self::assertSame(2, substr_count($html, 'href="/admin/blog/editor?'));
        self::assertMatchesRegularExpression(
            '~<h2><a class="blogAdminPage__editTitle [^"]+" href="([^"]+)"[^>]*><span[^>]*>[^<]*</span></a></h2>'
            . '.*?blogAdminPage__action--view[^>]*>.*?</a><a class="blogAdminPage__action blogAdminPage__action--edit '
            . '[^"]+" href="\1" title="Editar" aria-label="Editar" aria-describedby="blog-row-title-[^"]+">~s',
            $html
        );
        self::assertStringContainsString(
            '<h2><a class="blogAdminPage__editTitle webadminAction webadminAction--secondary"',
            $html
        );
        self::assertSame(6, substr_count($html, 'data-blog-admin-sort'));
        self::assertDoesNotMatchRegularExpression(
            '/<a (?![^>]*\bwebadminAction\b)[^>]*href="\/admin\/blog[?\/]/',
            $html
        );
        self::assertStringContainsString('<details class="blogAdminPage__postDetails">', $html);
        self::assertStringNotContainsString('Detalles y m&eacute;tricas', $html);
        self::assertStringContainsString(
            'Matrix &amp; &quot;agents&quot;',
            $html
        );
        self::assertStringContainsString(
            'post=11111111-1111-4111-8111-111111111111&amp;locale=es',
            $html
        );
        self::assertStringContainsString('/admin/blog/editor/preview', $html);
        self::assertStringContainsString(
            'data-blog-private-preview data-blog-preview-title="Matrix '
                . '&amp; &quot;agents&quot;"',
            $html
        );
        self::assertStringNotContainsString('target="_blank"', $html);
        self::assertStringContainsString('/admin/blog/editor?', $html);
        self::assertStringContainsString('Vista previa', $html);
        self::assertStringContainsString('title="Editar"', $html);
        self::assertStringContainsString(
            '<span class="webadmin-srOnly">Editar</span>',
            $html
        );
        self::assertStringContainsString('T&iacute;tulo', $html);
        self::assertStringNotContainsString('scope="col">H1', $html);
        self::assertStringContainsString(
            '/assets/modules/blog/flags/es.svg',
            $html
        );
        self::assertStringContainsString(
            BlogLocalePresentation::label('es'),
            $html
        );
        self::assertStringContainsString(
            'blogAdminPage blogAdminPage--index',
            $html
        );
        self::assertStringContainsString(
            'role="region" aria-label="Variantes editoriales" tabindex="-1"',
            $html
        );
        self::assertStringContainsString('/admin/blog/posts/new', $html);
        self::assertStringContainsString(
            '<p class="blogAdminPage__primaryAction"><a class="'
                . 'webadminAction webadminAction--primary" '
                . 'href="/admin/blog/posts/new">Crear art&iacute;culo</a></p>',
            $html
        );
        self::assertStringNotContainsString(
            'Volver a la gesti&oacute;n web',
            $html
        );
    }

    public function testListShowsOnlyAccessibleColoredSeoPercentagesAndUnavailableState(): void
    {
        $now = new DateTimeImmutable('2026-08-01T10:00:00Z');
        $summaries = [
            new BlogPostSummary(
                '11111111-1111-4111-8111-111111111111',
                '22222222-2222-4222-8222-222222222222',
                'es',
                'green',
                'Green score',
                BlogPostVariant::DRAFT,
                null,
                1,
                $now
            ),
            new BlogPostSummary(
                '33333333-3333-4333-8333-333333333333',
                '44444444-4444-4444-8444-444444444444',
                'es',
                'orange',
                'Orange score',
                BlogPostVariant::DRAFT,
                null,
                1,
                $now
            ),
            new BlogPostSummary(
                '55555555-5555-4555-8555-555555555555',
                '66666666-6666-4666-8666-666666666666',
                'es',
                'red',
                'Red score',
                BlogPostVariant::DRAFT,
                null,
                1,
                $now
            ),
            new BlogPostSummary(
                '77777777-7777-4777-8777-777777777777',
                '88888888-8888-4888-8888-888888888888',
                'es',
                'unavailable',
                'Unavailable score',
                BlogPostVariant::DRAFT,
                null,
                1,
                $now
            ),
        ];
        $scores = [
            $summaries[0]->localizationPublicId()
                => BlogSeoScore::fromCounts(9),
            $summaries[1]->localizationPublicId()
                => BlogSeoScore::fromCounts(6),
            $summaries[2]->localizationPublicId()
                => BlogSeoScore::fromCounts(5),
        ];

        $html = (new BlogAdminHtmlRenderer())->index(
            '/admin/blog',
            $summaries,
            false,
            seoScoresByLocalization: $scores
        );

        self::assertStringContainsString(
            '<dt>SEO</dt>',
            $html
        );
        self::assertStringNotContainsString('<dt>Index / Follow</dt>', $html);
        self::assertSame(count($summaries), substr_count($html, 'class="blogAdminPage__robots"'));
        self::assertStringContainsString('class="blogAdminPage__authorName">Sin nombre</span>', $html);
        foreach ([
            ['green', 82, 9, 'Bien'],
            ['orange', 55, 6, 'Mejorable'],
            ['red', 45, 5, 'Bajo'],
        ] as [$band, $percentage, $goodChecks, $label]) {
            self::assertStringContainsString(
                'blogAdminPage__seoScore--' . $band . '" role="meter"',
                $html
            );
            self::assertStringContainsString(
                'aria-valuemin="0" aria-valuemax="100" aria-valuenow="'
                    . $percentage . '" aria-valuetext="SEO editorial: '
                    . $percentage . '%, ' . $goodChecks
                    . ' de 11 comprobaciones correctas, ' . $label . '"',
                $html
            );
            self::assertStringContainsString(
                'aria-valuenow="' . $percentage . '" aria-valuetext="'
                    . 'SEO editorial: ' . $percentage . '%, ' . $goodChecks
                    . ' de 11 comprobaciones correctas, ' . $label . '">'
                    . $percentage . '%</span>',
                $html
            );
        }
        self::assertStringNotContainsString(
            'blogAdminPage__seoScoreLabel',
            $html
        );
        self::assertStringNotContainsString('>Bien<', $html);
        self::assertStringNotContainsString('>Mejorable<', $html);
        self::assertStringNotContainsString('>Bajo<', $html);
        self::assertStringContainsString(
            '<span class="blogAdminPage__seoUnavailable" '
                . 'aria-label="Puntuaci&oacute;n SEO no disponible">'
                . '&mdash;</span>',
            $html
        );
    }

    public function testReadOnlyRowShowsEscapedAuthorAndIndependentRobotsIndicatorsBeforeDetails(): void
    {
        $summary = new BlogPostSummary(
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
            'es',
            'matrix',
            'Matrix',
            BlogPostVariant::DRAFT,
            null,
            1,
            new DateTimeImmutable('2026-08-01T10:00:00Z'),
            'Trinity & "Neo" <Zion>',
            [],
            new BlogRobotsPreferences(false, true)
        );
        $html = (new BlogAdminHtmlRenderer())->index('/admin/blog', [$summary], false);
        $sections = explode('<details class="blogAdminPage__postDetails">', $html);
        self::assertCount(2, $sections);
        [$main, $details] = $sections;
        $escaped = 'Trinity &amp; &quot;Neo&quot; &lt;Zion&gt;';
        self::assertStringNotContainsString('Trinity & "Neo" <Zion>', $html);
        self::assertStringContainsString(
            '</h2><span class="blogAdminPage__postAuthor" title="Autor: ' . $escaped . '">',
            $main
        );
        self::assertStringContainsString('<span class="webadmin-srOnly">Autor </span>', $main);
        self::assertStringContainsString(
            '<span class="blogAdminPage__authorName">' . $escaped . '</span>',
            $main
        );
        self::assertStringContainsString('<dt>Autor</dt><dd>' . $escaped . '</dd>', $details);
        self::assertStringContainsString(
            '<ul class="blogAdminPage__robots" aria-label="Directivas para robots">',
            $main
        );
        self::assertStringNotContainsString('class="blogAdminPage__robots"', $details);
        foreach ([
            ['Index', 'disabled', 'desactivado'],
            ['Follow', 'enabled', 'activado'],
        ] as [$name, $modifier, $state]) {
            $label = $name . ' ' . $state;
            self::assertStringContainsString(
                '<li><span aria-hidden="true">' . $name . '</span>'
                . '<span class="blogAdminPage__statusIcon blogAdminPage__statusIcon--' . $modifier
                . '" title="' . $label . '" aria-label="' . $label . '">',
                $main
            );
        }
    }

    public function testEmptyListsShowUsefulGuidanceWithoutAScrollableTable(): void
    {
        $renderer = new BlogAdminHtmlRenderer();
        foreach ([true, false] as $analytics) {
            $html = $renderer->index(
                '/admin/blog',
                [],
                false,
                showAnalytics: $analytics
            );
            self::assertStringContainsString('No hay art&iacute;culos.', $html);
            self::assertStringNotContainsString('blogAdminPage__tableViewport', $html);
            self::assertStringNotContainsString('/posts/new', $html);
            self::assertSame($analytics, str_contains($html, 'C&oacute;mo se miden las visitas'));
            self::assertSame($analytics, str_contains($html, 'blog-analytics-bounce-help'));
        }

        $html = $renderer->index('/admin/blog', [], true, canViewMedia: true);
        self::assertStringContainsString('para empezar un borrador.', $html);
        self::assertStringContainsString('href="/admin/blog/posts/new"', $html);
    }

    public function testListRejectsAnInvalidSeoScoreProjection(): void
    {
        $summary = new BlogPostSummary(
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
            'es',
            'matrix',
            'Matrix',
            BlogPostVariant::DRAFT,
            null,
            1,
            new DateTimeImmutable('2026-08-01T10:00:00Z')
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Invalid Blog SEO score presentation.'
        );

        (new BlogAdminHtmlRenderer())->index(
            '/admin/blog',
            [$summary],
            false,
            seoScoresByLocalization: [
                $summary->localizationPublicId() => new stdClass(),
            ]
        );
    }

    public function testEditFormCarriesCsrfVersionAndPlainTextEscaped(): void
    {
        $now = new DateTimeImmutable('2026-08-01T10:00:00Z');
        $variant = new BlogPostVariant(
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
            'es',
            new BlogDraft(
                'Matrix',
                'Safe & plain',
                'matrix',
                'SEO title',
                'Description',
                'Excerpt'
            ),
            BlogPostVariant::DRAFT,
            null,
            7,
            '33333333-3333-4333-8333-333333333333',
            '33333333-3333-4333-8333-333333333333',
            $now,
            $now
        );
        $html = (new BlogAdminHtmlRenderer())->editForm(
            '/admin/blog',
            'csrf-token-safe',
            $variant,
            true
        );

        self::assertStringContainsString('name="csrf" value="csrf-token-safe"', $html);
        self::assertStringContainsString('name="lock_version" value="7"', $html);
        self::assertStringContainsString('name="locale" value="es"', $html);
        self::assertStringNotContainsString('name="locale" required', $html);
        self::assertStringContainsString('Safe &amp; plain', $html);
        self::assertStringContainsString('/admin/blog/posts/preview', $html);
        self::assertStringContainsString(
            'lectura privada del contenido guardado',
            $html
        );
        self::assertStringContainsString(
            'sin medios ni estilos p&uacute;blicos',
            $html
        );
        self::assertStringContainsString('/admin/blog/posts/publish', $html);
        self::assertStringNotContainsString('33333333-', $html);
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--primary" '
                . 'type="submit">Guardar cambios</button>',
            $html
        );
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--primary" '
                . 'type="submit">Publicar</button>',
            $html
        );
        self::assertStringContainsString(
            '<a class="webadminAction webadminAction--secondary" '
                . 'href="/admin/blog/posts/preview?',
            $html
        );

        $privateWorkflowHtml = (new BlogAdminHtmlRenderer())->editForm(
            '/admin/blog',
            'csrf-token-safe',
            $variant,
            true,
            privateDraftPublicationReady: true
        );
        self::assertStringNotContainsString(
            '/admin/blog/posts/publish',
            $privateWorkflowHtml
        );
        self::assertStringContainsString(
            '/admin/blog/editor?post=11111111-1111-4111-8111-111111111111'
                . '&amp;locale=es',
            $privateWorkflowHtml
        );
        self::assertStringContainsString(
            'Editar y publicar desde el editor visual',
            $privateWorkflowHtml
        );
        self::assertStringContainsString(
            '<a class="webadminAction webadminAction--primary" ',
            $privateWorkflowHtml
        );
    }

    public function testPrivatePreviewEscapesStoredContentWithoutPublicSeo(): void
    {
        $now = new DateTimeImmutable('2026-08-01T10:00:00Z');
        $variant = new BlogPostVariant(
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
            'es',
            new BlogDraft(
                'Matrix & "agents"',
                "Primer & principal.\n\nSegundo \"final\".",
                'private-matrix',
                'SEO title must stay private',
                'SEO description must stay private',
                'Extracto & "safe"'
            ),
            BlogPostVariant::DRAFT,
            null,
            7,
            '33333333-3333-4333-8333-333333333333',
            '33333333-3333-4333-8333-333333333333',
            $now,
            $now
        );

        $html = (new BlogAdminHtmlRenderer())->preview(
            '/admin/blog',
            $variant,
            true
        );

        self::assertStringContainsString(
            '<article lang="es" aria-labelledby="blog-preview-title">',
            $html
        );
        self::assertStringContainsString(
            'Matrix &amp; &quot;agents&quot;',
            $html
        );
        self::assertStringContainsString(
            '<p>Primer &amp; principal.</p>',
            $html
        );
        self::assertStringContainsString(
            '<p>Segundo &quot;final&quot;.</p>',
            $html
        );
        self::assertStringContainsString('/admin/blog/editor?', $html);
        self::assertStringNotContainsString('private-matrix', $html);
        self::assertStringNotContainsString('SEO title must stay private', $html);
        self::assertStringNotContainsString(
            'SEO description must stay private',
            $html
        );
        self::assertStringContainsString(
            'Lectura privada del contenido guardado',
            $html
        );
        self::assertStringContainsString(
            'representaci&oacute;n textual sin medios ni estilos '
                . 'p&uacute;blicos',
            $html
        );
        self::assertStringNotContainsString('Vista previa privada', $html);
        self::assertStringNotContainsString('rel="canonical"', $html);
        self::assertStringNotContainsString(
            '<meta name="description"',
            $html
        );
    }

    public function testReadOnlyIncompleteDraftPreviewHasSafeEmptyState(): void
    {
        $now = new DateTimeImmutable('2026-08-01T10:00:00Z');
        $variant = new BlogPostVariant(
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
            'en',
            new BlogDraft('The Matrix', ''),
            BlogPostVariant::DRAFT,
            null,
            1,
            '33333333-3333-4333-8333-333333333333',
            '33333333-3333-4333-8333-333333333333',
            $now,
            $now
        );

        $html = (new BlogAdminHtmlRenderer())->preview(
            '/admin/blog',
            $variant,
            false
        );

        self::assertStringContainsString('article lang="en"', $html);
        self::assertStringContainsString('todav&iacute;a no tiene', $html);
        self::assertStringContainsString('Estado: Borrador', $html);
        self::assertStringNotContainsString('/posts/edit', $html);
        self::assertStringContainsString('Volver al Blog', $html);
    }

    public function testCreateFormSupportsNewAggregateAndExistingPost(): void
    {
        $renderer = new BlogAdminHtmlRenderer();
        $new = $renderer->createForm(
            '/admin/blog',
            'csrf-token',
            [
                'es' => '/es/noticias',
                'en' => '/international/insights',
            ]
        );
        self::assertStringContainsString('name="post" value=""', $new);
        self::assertSame(2, substr_count($new, 'type="radio" name="locale"'));
        self::assertStringNotContainsString(' checked', $new);
        self::assertStringContainsString(
            '<legend>Idioma y ruta pública</legend>',
            $new
        );
        self::assertStringContainsString(
            'name="locale" value="es" required aria-label="Español — /es/noticias"',
            $new
        );
        self::assertStringContainsString(
            'name="locale" value="en" required aria-label="Inglés — /international/insights"',
            $new
        );
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--primary" '
                . 'type="submit">Crear borrador y abrir editor</button>',
            $new
        );

        $existing = $renderer->createForm(
            '/admin/blog',
            'csrf-token',
            ['eu' => '/eu/albisteak'],
            '11111111-1111-4111-8111-111111111111'
        );
        self::assertStringContainsString(
            'name="post" value="11111111-1111-4111-8111-111111111111"',
            $existing
        );
        self::assertStringNotContainsString('value="es"', $existing);
        self::assertStringContainsString(
            'name="locale" value="eu" required aria-label="Euskera — /eu/albisteak"',
            $existing
        );
    }

    public function testReadOnlyListDoesNotExposeMutationLinks(): void
    {
        $now = new DateTimeImmutable('2026-08-01T10:00:00Z');
        $summary = new BlogPostSummary(
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
            'es',
            'matrix',
            'Matrix',
            BlogPostVariant::DRAFT,
            null,
            1,
            $now
        );

        $html = (new BlogAdminHtmlRenderer())->index(
            '/admin/blog',
            [$summary],
            false,
            canViewMedia: true
        );

        self::assertStringContainsString('Solo lectura', $html);
        self::assertStringNotContainsString('blogAdminPage__editTitle', $html);
        self::assertStringContainsString('/editor/preview', $html);
        self::assertStringNotContainsString('/editor?', $html);
        self::assertStringNotContainsString('/posts/new', $html);
    }

    public function testListActionsMatchStateAndEffectiveCapabilities(): void
    {
        $now = new DateTimeImmutable('2026-08-01T10:00:00Z');
        $draft = new BlogPostSummary(
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
            'es',
            'matrix-draft',
            'Matrix borrador',
            BlogPostVariant::DRAFT,
            null,
            2,
            $now
        );
        $published = new BlogPostSummary(
            '33333333-3333-4333-8333-333333333333',
            '44444444-4444-4444-8444-444444444444',
            'es',
            'matrix-published',
            'Matrix publicada',
            BlogPostVariant::PUBLISHED,
            $now,
            3,
            $now
        );
        $renderer = new BlogAdminHtmlRenderer();

        $editor = $renderer->index(
            '/admin/blog',
            [$draft, $published],
            true,
            canPublish: false,
            canViewMedia: true
        );
        self::assertStringContainsString(
            '/admin/blog/editor?post=11111111-1111-4111-8111-111111111111'
                . '&amp;locale=es',
            $editor
        );
        self::assertStringContainsString(
            '/admin/blog/editor?post=33333333-3333-4333-8333-333333333333'
                . '&amp;locale=es',
            $editor
        );
        self::assertSame(2, substr_count(
            $editor,
            '/admin/blog/editor/preview?'
        ));

        $publisher = $renderer->index(
            '/admin/blog',
            [$draft, $published],
            true,
            canPublish: true,
            canViewMedia: true
        );
        self::assertStringContainsString(
            '/admin/blog/editor?post=33333333-3333-4333-8333-333333333333'
                . '&amp;locale=es',
            $publisher
        );

        $withoutMedia = $renderer->index(
            '/admin/blog',
            [$draft, $published],
            true,
            canPublish: true,
            canViewMedia: false
        );
        self::assertSame(2, substr_count(
            $withoutMedia,
            '/admin/blog/posts/preview?'
        ));
        self::assertStringNotContainsString('/admin/blog/editor?', $withoutMedia);
        self::assertStringNotContainsString(
            '/admin/blog/editor/preview?',
            $withoutMedia
        );
        self::assertStringNotContainsString(
            'data-blog-private-preview',
            $withoutMedia
        );
        self::assertSame(2, substr_count(
            $withoutMedia,
            'aria-label="Lectura textual del contenido guardado"'
        ));
        self::assertStringNotContainsString(
            'aria-label="Vista previa"',
            $withoutMedia
        );
        self::assertStringNotContainsString('target="_blank"', $withoutMedia);
        self::assertStringNotContainsString(
            '/admin/blog/posts/new',
            $withoutMedia
        );
    }

    public function testListDistinguishesPublicViewAndDraftPreviewAndOffersActions(): void
    {
        $now = new DateTimeImmutable('2026-08-01T10:00:00Z');
        $draft = new BlogPostSummary(
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
            'eu',
            'matrix-zirriborroa',
            'Matrix zirriborroa',
            BlogPostVariant::DRAFT,
            null,
            2,
            $now
        );
        $published = new BlogPostSummary(
            '33333333-3333-4333-8333-333333333333',
            '44444444-4444-4444-8444-444444444444',
            'en',
            'neo-awakens',
            'Neo awakens',
            BlogPostVariant::PUBLISHED,
            $now,
            4,
            $now
        );

        $html = (new BlogAdminHtmlRenderer())->index(
            '/admin/blog',
            [$draft, $published],
            true,
            canPublish: true,
            canViewMedia: true,
            publicPaths: [
                'eu' => '/eu/albisteak',
                'en' => '/en/news',
            ],
            csrf: 'csrf-safe',
            canDelete: true,
            canDuplicate: true,
            localesByPost: [
                '11111111-1111-4111-8111-111111111111' => ['eu', 'en'],
                '33333333-3333-4333-8333-333333333333' => ['en'],
            ],
            canAddLocalization: true
        );

        self::assertStringContainsString('aria-label="Vista previa"', $html);
        self::assertStringContainsString(
            'data-blog-private-preview data-blog-preview-title="Matrix '
                . 'zirriborroa"',
            $html
        );
        self::assertStringContainsString(
            'href="/en/news/neo-awakens" target="_blank" rel="noopener"',
            $html
        );
        self::assertStringContainsString('aria-label="Vista web"', $html);
        self::assertSame(2, substr_count(
            $html,
            'action="/admin/blog/posts/duplicate"'
        ));
        self::assertSame(2, preg_match_all(
            '/name="operation_id" value="[0-9a-f]{8}-[0-9a-f]{4}-4'
                . '[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}" '
                . 'data-blog-language-operation>/',
            $html
        ));
        self::assertSame(2, preg_match_all(
            '/<form[^>]+action="\/admin\/blog\/posts\/duplicate"[^>]*>'
                . '.*?name="operation_id"/s',
            $html
        ));
        self::assertSame(2, preg_match_all(
            '/<form class="blogAdminPage__inlineAction".*?<\/form>/s',
            $html,
            $inlineForms
        ));
        foreach ($inlineForms[0] as $inlineForm) {
            self::assertStringNotContainsString('name="operation_id"',
                $inlineForm);
        }
        self::assertSame(1, substr_count(
            $html,
            'action="/admin/blog/posts/trash"'
        ));
        self::assertSame(1, substr_count(
            $html,
            'action="/admin/blog/posts/unpublish"'
        ));
        // Two bulk choices and two destinations in each of the two copy dialogs.
        self::assertSame(6, substr_count(
            $html,
            'name="destination_locale"'
        ));
        self::assertStringContainsString('data-translation="source"', $html);
        self::assertStringContainsString('data-translation="existing"', $html);
        self::assertStringContainsString('data-translation="missing"', $html);
        self::assertSame(4, preg_match_all(
            '/data-blog-language-operation-id="([0-9a-f]{8}-[0-9a-f]{4}-4'
                . '[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12})"/',
            $html,
            $optionOperationIds
        ));
        self::assertCount(4, array_unique($optionOperationIds[1]));
        self::assertStringContainsString(
            'aria-label="Duplicar o a&ntilde;adir idioma"',
            $html
        );
        $draftRowStart = strpos(
            $html,
            '<span id="blog-row-title-22222222-2222-4222-8222-222222222222"'
        );
        $publishedRowStart = strpos(
            $html,
            '<span id="blog-row-title-44444444-4444-4444-8444-444444444444"'
        );
        self::assertIsInt($draftRowStart);
        self::assertIsInt($publishedRowStart);
        self::assertGreaterThan($draftRowStart, $publishedRowStart);
        $draftRow = substr(
            $html,
            $draftRowStart,
            $publishedRowStart - $draftRowStart
        );
        $publishedRow = substr($html, $publishedRowStart);
        self::assertSame(
            7,
            substr_count($draftRow, 'class="blogAdminPage__action ')
        );
        self::assertSame(
            6,
            substr_count($publishedRow, 'class="blogAdminPage__action ')
        );
        preg_match_all('/class="blogAdminPage__action blogAdminPage__action--([a-z]+)/', $draftRow, $draftActions);
        preg_match_all('/class="blogAdminPage__action blogAdminPage__action--([a-z]+)/', $publishedRow, $publishedActions);
        self::assertSame(['url', 'view', 'edit', 'quick', 'duplicate', 'delete', 'metrics'], $draftActions[1]);
        self::assertSame(['view', 'edit', 'quick', 'duplicate', 'retire', 'metrics'], $publishedActions[1]);
        self::assertMatchesRegularExpression(
            '/name="destination_locale" value="en"[^>]* disabled/',
            $html
        );
        self::assertStringContainsString(
            'Ya existe una variante activa o en la Papelera; '
                . 'rest&aacute;urala si procede.',
            $html
        );
        self::assertStringContainsString(
            'data-blog-language-outcome-status',
            $html
        );
        self::assertMatchesRegularExpression(
            '/<input type="radio"[^>]+aria-labelledby="([^"]+)" '
                . 'aria-describedby="([^"]+)"[^>]*>.*?'
                . '<span class="blogAdminPage__locale" id="\\1" title="[^"]+">.*?'
                . '<small id="\\2">/s',
            $html
        );
        self::assertStringContainsString(
            'class="blogAdminPage__languageActions webadminActionGroup"',
            $html
        );
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--primary" '
                . 'type="submit" data-blog-language-submit>',
            $html
        );
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--secondary" '
                . 'type="button" hidden data-blog-language-close>',
            $html
        );
        self::assertStringContainsString('aria-label="Borrar"', $html);
        self::assertStringContainsString('aria-label="Retirar"', $html);
        self::assertStringNotContainsString('a&amp;ntilde;adir', $html);
        self::assertStringContainsString(
            '<strong>Retirar</strong> despublica y conserva contenido',
            $html
        );
        self::assertStringContainsString(
            'data-blog-confirm-action="trash"',
            $html
        );
        self::assertStringContainsString(
            'data-blog-confirm-action="unpublish"',
            $html
        );
        self::assertStringNotContainsString('Retira primero</small>', $html);
        self::assertStringContainsString(
            '/assets/modules/blog/flags/es-pv.svg',
            $html
        );
        self::assertStringContainsString('Euskera', $html);
        self::assertStringContainsString(
            '/assets/modules/blog/flags/gb.svg',
            $html
        );
        self::assertStringContainsString(
            BlogLocalePresentation::label('en'),
            $html
        );
    }

    public function testCatalogShowsAccessibleEditorialStatusIndicators(): void
    {
        $now = new DateTimeImmutable('2026-08-01T10:00:00Z');
        $draft = new BlogPostSummary(
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
            'es',
            'matrix-draft',
            'Matrix borrador',
            BlogPostVariant::DRAFT,
            null,
            1,
            $now
        );
        $published = new BlogPostSummary(
            '33333333-3333-4333-8333-333333333333',
            '44444444-4444-4444-8444-444444444444',
            'es',
            'matrix-published',
            'Matrix publicado',
            BlogPostVariant::PUBLISHED,
            $now,
            2,
            $now
        );

        $html = (new BlogAdminHtmlRenderer())->index(
            '/admin/blog',
            [$draft, $published],
            false
        );

        self::assertStringContainsString(
            '<span class="blogAdminPage__postStatus '
                . 'blogAdminPage__postStatus--draft"><span class="'
                . 'blogAdminPage__postStatusLed" aria-hidden="true"></span>'
                . '<span>Borrador</span></span>',
            $html
        );
        self::assertStringContainsString(
            '<span class="blogAdminPage__postStatus '
                . 'blogAdminPage__postStatus--published"><span class="'
                . 'blogAdminPage__postStatusLed" aria-hidden="true"></span>'
                . '<span>Publicado</span></span>',
            $html
        );
        self::assertSame(2, substr_count(
            $html,
            'class="blogAdminPage__postStatusLed" aria-hidden="true"'
        ));
        self::assertStringContainsString('sort=status', $html);
    }

    public function testTrashListsRecoverableDraftsWithCsrfProtectedRestore(): void
    {
        $now = new DateTimeImmutable('2026-08-01T10:00:00Z');
        $summary = new BlogPostSummary(
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
            'es',
            'matrix',
            'Matrix recuperable',
            BlogPostVariant::DRAFT,
            null,
            7,
            $now
        );
        $profile = new WebAdminPublicProfile(
            '33333333-3333-4333-8333-333333333333',
            'Editora de ejemplo',
            'editor',
            'Editor',
            WebAdminTimeZone::fromIana('Europe/Madrid'),
            true,
            3
        );

        $html = (new BlogAdminHtmlRenderer())->trash(
            '/admin/blog',
            [$summary],
            0,
            false,
            'csrf-trash',
            viewerProfile: $profile
        );

        self::assertStringContainsString('Papelera del Blog', $html);
        self::assertStringContainsString('Matrix recuperable', $html);
        self::assertStringContainsString(
            'action="/admin/blog/posts/restore"',
            $html
        );
        self::assertStringContainsString(
            'name="csrf" value="csrf-trash"',
            $html
        );
        self::assertStringContainsString(
            'name="lock_version" value="7"',
            $html
        );
        self::assertStringContainsString('aria-label="Restaurar"', $html);
        self::assertStringContainsString(
            'aria-label="Borradores eliminados"',
            $html
        );
        self::assertStringContainsString(
            '<span class="blogAdminPage__postStatus '
                . 'blogAdminPage__postStatus--deleted"><span class="'
                . 'blogAdminPage__postStatusLed" aria-hidden="true"></span>'
                . '<span>Eliminado</span></span>',
            $html
        );
        self::assertStringContainsString(
            '<span class="webadmin-srOnly">Restaurar</span>',
            $html
        );
        self::assertStringContainsString('12:00 · 01/08/2026', $html);
    }

    public function testEmptyTrashOmitsTheScrollableTable(): void
    {
        $html = (new BlogAdminHtmlRenderer())->trash(
            '/admin/blog',
            [],
            0,
            false,
            'csrf-trash'
        );

        self::assertStringNotContainsString('blogAdminPage__tableViewport', $html);
        self::assertStringContainsString(
            '<p class="blogAdminPage__empty">La papelera est&aacute; vac&iacute;a.</p>',
            $html
        );
    }

    public function testAdminDatesUseTheLiveViewerProfileTimeZone(): void
    {
        $summary = new BlogPostSummary(
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
            'es',
            'matrix',
            'Matrix localizada',
            BlogPostVariant::DRAFT,
            null,
            2,
            new DateTimeImmutable('2026-08-07T09:35:00Z')
        );
        $profile = new WebAdminPublicProfile(
            '33333333-3333-4333-8333-333333333333',
            'Editora de ejemplo',
            'editor',
            'Editor',
            WebAdminTimeZone::fromIana('Europe/Madrid'),
            true,
            3
        );

        $html = (new BlogAdminHtmlRenderer())->index(
            '/admin/blog',
            [$summary],
            false,
            viewerProfile: $profile
        );

        self::assertStringContainsString('11:35 · 07/08/2026', $html);
        self::assertStringNotContainsString('7 de agosto de 2026', $html);
        self::assertStringNotContainsString('2026-08-07 09:35', $html);
    }

    public function testListShowsConsentedAnalyticsWithExplicitBlogDefinitions(): void
    {
        $now = new DateTimeImmutable('2026-08-01T10:00:00Z');
        $summary = new BlogPostSummary(
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
            'es',
            'matrix',
            'Matrix',
            BlogPostVariant::PUBLISHED,
            $now,
            2,
            $now,
            'Trinity & Neo',
            ['Noticias', 'Matrix & Zion'],
            BlogRobotsPreferences::noIndexNoFollow()
        );
        $metric = new BlogArticleAnalyticsSummary(
            $summary->localizationPublicId(),
            125,
            80,
            21,
            65_000,
            50,
            38
        );

        $html = (new BlogAdminHtmlRenderer())->index(
            '/admin/blog',
            [$summary],
            true,
            canPublish: true,
            canViewMedia: true,
            analyticsByLocalization: [
                $summary->localizationPublicId() => $metric,
            ],
            showAnalytics: true,
            analyticsPeriodDays: 90,
            hasNext: true
        );

        foreach ([
            'Autor',
            'Categor&iacute;as',
            'aria-label="Directivas para robots"',
            'Trinity &amp; Neo',
            '<ul class="blogAdminPage__categoryStack"><li>Noticias</li>'
                . '<li>Matrix &amp; Zion</li></ul>',
            'aria-label="Index desactivado"',
            'aria-label="Follow desactivado"',
            'blogAdminPage__statusIcon--disabled',
            'Detalles y m&eacute;tricas',
            '<dt>Vistas</dt>',
            '<dt>Visitantes únicos</dt>',
            '<dt>Habituales</dt>',
            'Interacci&oacute;n media',
            'Rebote del Blog',
            '>125</dd>',
            '>80</dd>',
            '>21</dd>',
            '>1 min 05 s</dd>',
            '>24,0%</dd>',
            'visitantes que han aceptado',
            'no se guarda la IP',
            'id="blog-analytics-bounce-help"',
            '?period=90&amp;offset=20',
        ] as $expected) {
            self::assertStringContainsString($expected, $html);
        }
    }

    public function testAnalyticsWithoutLandingSessionsDoesNotClaimZeroBounce(): void
    {
        $now = new DateTimeImmutable('2026-08-01T10:00:00Z');
        $summary = new BlogPostSummary(
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
            'es',
            'matrix',
            'Matrix',
            BlogPostVariant::DRAFT,
            null,
            1,
            $now
        );
        $metric = new BlogArticleAnalyticsSummary(
            $summary->localizationPublicId(),
            1,
            1,
            0,
            0,
            0,
            0
        );

        $html = (new BlogAdminHtmlRenderer())->index(
            '/admin/blog',
            [$summary],
            false,
            analyticsByLocalization: [
                $summary->localizationPublicId() => $metric,
            ],
            showAnalytics: true
        );

        self::assertStringContainsString(
            'aria-label="Sin sesiones de entrada">&mdash;',
            $html
        );
        self::assertStringNotContainsString('>0,0%</dd>', $html);
    }

    public function testPublishedVariantMustBeWithdrawnBeforeEditing(): void
    {
        $now = new DateTimeImmutable('2026-08-01T10:00:00Z');
        $variant = new BlogPostVariant(
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
            'es',
            new BlogDraft(
                'Matrix',
                'Published body',
                'matrix',
                'Matrix title',
                'Matrix description',
                'Matrix excerpt'
            ),
            BlogPostVariant::PUBLISHED,
            $now,
            3,
            '33333333-3333-4333-8333-333333333333',
            '33333333-3333-4333-8333-333333333333',
            $now,
            $now
        );

        $html = (new BlogAdminHtmlRenderer())->editForm(
            '/admin/blog',
            'csrf-token',
            $variant,
            true
        );

        self::assertStringContainsString('Retira la variante', $html);
        self::assertStringContainsString(' readonly', $html);
        self::assertStringContainsString('/posts/unpublish', $html);
        self::assertStringContainsString(
            'action="/admin/blog/posts/unpublish" data-blog-confirm-form '
                . 'data-blog-confirm-action="unpublish" '
                . 'data-blog-title="Matrix"',
            $html
        );
        self::assertStringNotContainsString('/posts/save', $html);
        self::assertStringNotContainsString('Guardar cambios', $html);
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--danger" '
                . 'type="submit">Retirar</button>',
            $html
        );
    }

    public function testCatalogFiltersAreNativeGetAndPaginationPreservesThem(): void
    {
        $query = new BlogAdminCatalogQuery(
            search: 'Matrix & agents',
            status: BlogPostVariant::DRAFT,
            locale: 'eu',
            offset: 40,
            sort: BlogAdminCatalogQuery::SORT_TITLE,
            direction: BlogAdminCatalogQuery::DIRECTION_ASC
        );
        $html = (new BlogAdminHtmlRenderer())->index(
            basePath: '/admin/blog',
            summaries: [],
            canEdit: true,
            offset: 40,
            hasNext: true,
            publicPaths: [
                'es' => '/es/noticias',
                'eu' => '/eu/albisteak',
            ],
            showAnalytics: true,
            analyticsPeriodDays: 90,
            catalogQuery: $query
        );

        self::assertStringContainsString(
            'method="get" action="/admin/blog" data-blog-admin-filter-form',
            $html
        );
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--primary" '
                . 'type="submit">Aplicar filtros</button>',
            $html
        );
        self::assertStringContainsString(
            '<a class="webadminAction webadminAction--secondary" '
                . 'href="/admin/blog" data-blog-admin-filter-reset>'
                . 'Limpiar filtros</a>',
            $html
        );
        self::assertStringContainsString(
            'name="q" value="Matrix &amp; agents"',
            $html
        );
        self::assertStringContainsString(
            '<option value="draft" selected>Borrador</option>',
            $html
        );
        self::assertStringContainsString(
            'name="locale" value="eu" checked data-blog-locale-filter',
            $html
        );
        self::assertStringContainsString(
            'name="per_page" aria-controls="blog-admin-results"'
                . '><option value="10">10</option><option value="20" selected>',
            $html
        );
        self::assertStringContainsString(
            '<input type="hidden" name="sort" value="title">',
            $html
        );
        self::assertStringContainsString(
            '<input type="hidden" name="dir" value="asc">',
            $html
        );
        self::assertStringNotContainsString('blogAdminPage__tableViewport', $html);
        $withArticle = (new BlogAdminHtmlRenderer())->index(
            '/admin/blog',
            [new BlogPostSummary(
                '11111111-1111-4111-8111-111111111111',
                '22222222-2222-4222-8222-222222222222',
                'eu',
                'matrix',
                'Matrix',
                BlogPostVariant::DRAFT,
                null,
                2,
                new DateTimeImmutable('2026-08-01T10:00:00Z')
            )],
            false,
            offset: 40,
            publicPaths: ['eu' => '/eu/albisteak'],
            catalogQuery: $query
        );
        self::assertStringContainsString('Ordenar por T&iacute;tulo', $withArticle);
        self::assertStringContainsString(' ascendente</span></summary>', $withArticle);
        self::assertStringContainsString(
            'aria-label="Ordenar por Título descendente" aria-current="true"',
            $withArticle
        );
        self::assertStringContainsString('sort=title&amp;dir=desc', $withArticle);
        self::assertStringContainsString('<dt>Categor&iacute;as</dt>', $withArticle);
        self::assertStringNotContainsString('sort=categories', $withArticle);
        self::assertStringContainsString(
            'data-blog-admin-results data-blog-admin-result-count="0"',
            $html
        );
        self::assertStringContainsString(
            'No hay art&iacute;culos que coincidan con los filtros.',
            $html
        );
        self::assertStringContainsString(
            'data-blog-admin-pagination',
            $html
        );
        self::assertStringContainsString(
            'rel="prev" href="/admin/blog?q=Matrix%20%26%20agents'
                . '&amp;status=draft&amp;locale=eu&amp;sort=title&amp;dir=asc'
                . '&amp;period=90&amp;offset=20"',
            $html
        );
        self::assertStringContainsString(
            'rel="next" href="/admin/blog?q=Matrix%20%26%20agents'
                . '&amp;status=draft&amp;locale=eu&amp;sort=title&amp;dir=asc'
                . '&amp;period=90&amp;offset=60"',
            $html
        );
    }

    public function testRetiredUrlManagerExplainsAndProtectsSeoDecisions(): void
    {
        $now = new DateTimeImmutable('2026-08-01T10:00:00Z');
        $variant = new BlogPostVariant(
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
            'es',
            new BlogDraft('Matrix retirada', '', 'matrix-retirada'),
            BlogPostVariant::DRAFT,
            null,
            7,
            '33333333-3333-4333-8333-333333333333',
            '33333333-3333-4333-8333-333333333333',
            $now,
            $now
        );
        $replacement = new BlogPostSummary(
            '44444444-4444-4444-8444-444444444444',
            '55555555-5555-4555-8555-555555555555',
            'es',
            'matrix-equivalente',
            'Matrix equivalente',
            BlogPostVariant::PUBLISHED,
            $now,
            2,
            $now
        );
        $html = (new BlogAdminHtmlRenderer())->urlManager(
            '/admin/blog',
            'csrf-safe',
            $variant,
            new BlogUrlResolution(BlogUrlResolution::TEMPORARY_NOT_FOUND),
            [$replacement]
        );

        self::assertStringContainsString('responde 404', $html);
        self::assertStringContainsString('Mant&eacute;n el 404 temporal', $html);
        self::assertStringContainsString(
            'data-blog-confirm-action="gone"',
            $html
        );
        self::assertStringContainsString(
            'data-blog-confirm-action="redirect"',
            $html
        );
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--danger" '
                . 'type="submit">Marcar como 410</button>',
            $html
        );
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--primary" '
                . 'type="submit">Crear redirecci&oacute;n 301</button>',
            $html
        );
        self::assertStringContainsString('value="matrix-retirada"', $html);
        self::assertStringContainsString(
            'value="44444444-4444-4444-8444-444444444444"',
            $html
        );
        self::assertStringNotContainsString(
            'value="11111111-1111-4111-8111-111111111111">Matrix retirada',
            $html
        );
    }

    public function testPaginationIsAccessibleBoundedAndOmitsZeroOffset(): void
    {
        $renderer = new BlogAdminHtmlRenderer();
        $first = $renderer->index(
            '/admin/blog',
            [],
            true,
            0,
            true
        );
        self::assertStringContainsString(
            'aria-label="Paginaci&oacute;n de art&iacute;culos"',
            $first
        );
        self::assertStringContainsString(
            'rel="next" href="/admin/blog?offset=20"',
            $first
        );
        self::assertStringContainsString(
            '<a class="webadminAction webadminAction--secondary webadminAction--compact" rel="next"',
            $first
        );
        self::assertStringNotContainsString('rel="prev"', $first);

        $last = $renderer->index(
            '/admin/blog',
            [],
            true,
            20,
            false
        );
        self::assertStringContainsString(
            'rel="prev" href="/admin/blog"',
            $last
        );
        self::assertStringNotContainsString('offset=0', $last);
        self::assertStringNotContainsString('rel="next"', $last);

        $bounded = $renderer->index(
            '/admin/blog',
            [],
            true,
            BlogService::MAX_LIST_OFFSET,
            true
        );
        self::assertStringNotContainsString('rel="next"', $bounded);
    }
}
