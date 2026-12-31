<?php

declare(strict_types=1);

use App\Core\Blog\BlogDraft;
use App\Core\Blog\BlogPostVariant;
use App\Core\Blog\Http\BlogPublicHtmlRenderer;
use App\Core\Blog\Preview\BlogPreviewAssetContext;
use App\Core\Blog\Preview\BlogPreviewAssetSet;
use App\Core\Blog\StructuredContent\Document\BlogDocument;
use App\Core\Blog\StructuredContent\Document\BlogDocumentCodec;
use App\Core\Blog\StructuredContent\Document\BlogDocumentException;
use App\Core\Blog\StructuredContent\Document\BlogDocumentTemplateRegistry;
use App\Core\Blog\StructuredContent\Presentation\BlogHeaderSelection;
use App\Core\Blog\StructuredContent\Rendering\BlogArticleReadingLayout;
use App\Core\Blog\StructuredContent\Rendering\BlogDocumentHtmlRenderer;
use App\Core\Blog\StructuredContent\Rendering\BlogImageResolverInterface;
use App\Core\Blog\StructuredContent\Rendering\BlogResolvedImage;
use App\Core\Blog\StructuredContent\Rendering\BlogResolvedImageCandidate;
use App\Core\Blog\StructuredContent\Rendering\BlogStructuredPrivateHtmlRenderer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class BlogArticleReadingLayoutTest extends TestCase
{
    public function testIndexPreferenceRoundTripsWithoutChangingTheReadingColumnOrExistingDocuments(): void
    {
        $data = [
            'schema' => BlogDocument::SCHEMA,
            'version' => BlogDocument::LAYOUT_VERSION,
            'template' => BlogDocumentTemplateRegistry::ARTICLE_BASIC,
            'blocks' => [[
                'id' => $this->id(1),
                'type' => 'section',
                'children' => [[
                    'id' => $this->id(2),
                    'type' => 'paragraph',
                    'content' => [['type' => 'heading', 'level' => 2, 'content' => [['type' => 'text', 'text' => 'Kaixo', 'marks' => []]]]],
                    'presentation' => ['width' => 'full', 'align' => 'start', 'text_align' => 'start'],
                ]],
            ]],
        ];
        $codec = new BlogDocumentCodec();
        $default = BlogDocument::fromArray($data);
        self::assertTrue($default->showIndex());
        self::assertSame($codec->encode($default), $codec->encode(BlogDocument::fromArray($data + ['show_index' => true])));
        $saved = $codec->encode(BlogDocument::fromArray($data + ['show_index' => false]));
        self::assertFalse($codec->decodeDraft($saved)->showIndex());
        $document = $codec->decode($saved);
        self::assertFalse($document->showIndex());
        $main = '<div class="blogDocument blogDocument--layout"><h2 id="one">Bat</h2><h2 id="two">Bi</h2><p>Kaixo</p></div>';
        self::assertStringContainsString('<aside', (new BlogArticleReadingLayout($main, 'eu'))->html());
        $html = (new BlogArticleReadingLayout($main, 'eu', showIndex: $document->showIndex()))->html();
        self::assertStringNotContainsString('<aside', $html);
        self::assertStringContainsString('artBlogArticle01-reading', $html);
        self::assertStringContainsString($main, $html);
        $this->expectException(BlogDocumentException::class);
        BlogDocument::fromArray($data + ['show_index' => 'false']);
    }

    public function testMagazineIsIdenticalInPublicMainAndPreviewWithoutRewritingTheDocument(): void
    {
        $blocks = [[
            'id' => $this->id(1),
            'type' => 'image',
            'media_asset_public_id' => $this->id(21),
            'alt' => 'Portada',
            'title' => null,
            'caption' => null,
            'decorative' => false,
            'display' => 'cover',
        ]];
        foreach (['Salida & meta', 'Final <A>', 'Resultados'] as $i => $heading) {
            $blocks[] = [
                'id' => $this->id(2 * $i + 2),
                'type' => 'heading',
                'level' => 2,
                'content' => [['type' => 'text', 'text' => $heading, 'marks' => []]],
            ];
            $blocks[] = [
                'id' => $this->id(2 * $i + 3),
                'type' => 'paragraph',
                'content' => [['type' => 'text', 'text' => 'Resumen ' . $i, 'marks' => []]],
            ];
        }
        $document = BlogDocument::fromArray([
            'schema' => BlogDocument::SCHEMA,
            'version' => BlogDocument::VERSION,
            'template' => BlogDocumentTemplateRegistry::ARTICLE_COVER,
            'blocks' => $blocks,
        ]);
        $resolver = new class implements BlogImageResolverInterface {
            public function resolve(string $mediaAssetPublicId): BlogResolvedImage
            {
                return new BlogResolvedImage(
                    $mediaAssetPublicId,
                    [new BlogResolvedImageCandidate('/media/960.avif', 960)],
                    960,
                    640
                );
            }
        };
        $date = new DateTimeImmutable('2026-01-01T10:00:00Z');
        $variant = new BlogPostVariant(
            $this->id(31),
            $this->id(32),
            'eu',
            new BlogDraft('Albistea', 'Gorputza', 'albistea', 'SEO', 'Deskribapena', 'Resumen 0'),
            BlogPostVariant::PUBLISHED,
            $date,
            1,
            $this->id(34),
            $this->id(34),
            $date,
            $date
        );
        $renderer = new BlogDocumentHtmlRenderer($resolver);
        $main = $renderer->renderMain($document);
        $reading = new BlogArticleReadingLayout($main, 'eu');
        self::assertStringContainsString($main, $reading->html());
        self::assertStringNotContainsString('artBlogArticle01-reading', $renderer->render($document));

        $public = (new BlogPublicHtmlRenderer())->renderStructured(
            $variant,
            'https://example.test/eu/albistea/',
            $document,
            $resolver
        );
        $preview = (new BlogStructuredPrivateHtmlRenderer($renderer))->preview(
            '/admin/blog',
            $variant,
            $document,
            null,
            BlogPreviewAssetSet::standalone(new BlogPreviewAssetContext(dirname(__DIR__, 2), false))
        );
        foreach ([$public, $preview] as $html) {
            self::assertStringContainsString($reading->html(), $html);
            self::assertStringContainsString('Artikulu honetan', $html);
            self::assertStringContainsString('min irakurtzeko', $html);
            self::assertStringContainsString('Final &lt;A&gt;', $html);
            self::assertStringNotContainsString('Final <A>', $html);
            self::assertSame(1, substr_count($html, '<h1 '));
            self::assertSame(1, substr_count($html, 'Resumen 0'));
            self::assertSame(1, substr_count($html, 'alt="Portada"'));
            foreach ([2, 4, 6] as $id) {
                $anchor = 'blog-block-' . $this->id($id);
                self::assertSame(1, substr_count($html, 'href="#' . $anchor . '"'));
                self::assertSame(1, substr_count($html, 'id="' . $anchor . '"'));
            }
        }
        self::assertStringContainsString('noindex,nofollow,noarchive', $preview);
        self::assertStringContainsString('rel="canonical" href="https://example.test/eu/albistea/"', $public);
    }

    public function testSingleHeadingAndDistinctExcerptStayVisibleWithoutAnEmptyIndex(): void
    {
        $main = '<div class="blogDocument blogDocument--layout">'
            . '<section><h2 id="blog-flow-heading-a">Texto</h2>'
            . '<p>La noticia tiene una primera línea.</p></section></div>';
        $reading = new BlogArticleReadingLayout($main, 'es-ES');
        $selection = BlogHeaderSelection::forTemplate(BlogDocumentTemplateRegistry::ARTICLE_COVER);
        self::assertStringNotContainsString('<aside', $reading->html());
        self::assertStringContainsString($main, $reading->html());
        self::assertNull($reading->intro($selection, 'La noticia tiene…'));
        self::assertSame('Presentación', $reading->intro($selection, 'Presentación'));
        self::assertSame('1 min de lectura', $reading->eyebrow($selection, null));
    }

    public function testExplicitPresentationsAndLegacyBodiesKeepTheirOwnLayout(): void
    {
        foreach ([
            'blogDocument__layout--4',
            'blogDocument__container--background',
            'blogDocument__image--wide',
            'blogDocument__image--cover',
            'blogDocument__module--width-60',
            'blogDocument__module--align-end',
        ] as $class) {
            $html = '<div class="blogDocument blogDocument--layout">'
                . '<section class="' . $class . '">Test</section></div>';
            self::assertSame($html, (new BlogArticleReadingLayout($html, 'es'))->html());
        }
        self::assertSame('<p>Old</p>', (new BlogArticleReadingLayout('<p>Old</p>', 'en'))->html());
        $flow = '<div class="blogDocument blogDocument--layout"><section class="blogDocument__section">'
            . '<div class="blogDocument__module blogDocument__module--width-full blogDocument__module--size-m '
            . 'blogDocument__module--spacing-none-before blogDocument__module--spacing-none-after '
            . 'blogDocument__module--text-color-default blogDocument__text--custom">'
            . '<h2 id="deep-1">Uno</h2><h3 id="deep-2">Dos</h3></div></section></div>';
        $custom = '[data-ls-blog-custom="sample"]{color:red}';
        self::assertSame($flow, (new BlogArticleReadingLayout($flow, 'es', $custom))->html());
        $result = (new BlogArticleReadingLayout($flow, 'es'))->html();
        self::assertStringContainsString($flow, $result);
        self::assertStringContainsString('En este artículo', $result);
        self::assertStringContainsString('href="#deep-2"', $result);
    }

    public function testReadingColumnSurvivesLegacyMediaWidthsAndSingleTrackArticles(): void
    {
        foreach ([
            'figure' => 'blogDocument__image blogDocument__image--content blogDocument__module--width-40',
            'div' => 'blogDocument__video blogDocument__module--width-60 blogDocument__module--align-center',
            'article' => 'blogDocument__article blogDocument__layout--1 blogDocument__container--width-60 blogDocument__container--align-center',
        ] as $tag => $classes) {
            $main = '<div class="blogDocument blogDocument--layout"><section class="blogDocument__section">'
                . '<h2 id="start">Start</h2><' . $tag . ' class="' . $classes . '"></' . $tag . '>'
                . '<h3 id="end">End</h3></section></div>';
            $html = (new BlogArticleReadingLayout($main, 'en'))->html();
            self::assertStringContainsString('artBlogArticle01-reading', $html);
            self::assertStringContainsString('href="#end"', $html);
            self::assertStringContainsString($main, $html);
        }
    }

    public function testScopedListsStayInReadingModeWithoutAdmittingUnknownScopesOrEmbeds(): void
    {
        $css = '[data-ls-blog-custom="list-1"]{& ul{row-gap:1rem}}';
        $main = '<div class="blogDocument blogDocument--layout"><section class="blogDocument__section">'
            . '<div data-ls-blog-custom="list-1" class="blogDocument__text blogDocument__text--custom">'
            . '<ul><li>Apple</li></ul></div></section></div>';
        self::assertStringContainsString('artBlogArticle01-reading', (new BlogArticleReadingLayout($main, 'en', $css))->html());
        $embed = str_replace('blogDocument__text ', 'blogDocument__embed ', $main);
        self::assertSame($embed, (new BlogArticleReadingLayout($embed, 'en', $css))->html());
        self::assertSame($main, (new BlogArticleReadingLayout($main, 'en', $css . '[data-ls-blog-custom="other"]{}'))->html());
    }

    public function testAuthorNumberingReplacesOnlyTheGeneratedIndexCounters(): void
    {
        foreach (['.', ')'] as $mark) {
            $main = '<div class="blogDocument blogDocument--layout"><h2 id="intro">Introducción</h2>'
                . '<h3 id="one">1' . $mark . ' Primer <strong>paso</strong></h3>'
                . '<h3 id="two">2' . $mark . ' Segundo &amp; final</h3><h2 id="end">Resumen</h2></div>';
            $html = (new BlogArticleReadingLayout($main, 'es'))->html();
            self::assertStringContainsString($main, $html);
            self::assertSame(4, substr_count($html, '<a href="#'));
            self::assertStringContainsString('href="#one">1' . $mark . ' Primer paso</a>', $html);
            self::assertStringContainsString('href="#two">2' . $mark . ' Segundo &amp; final</a>', $html);
            self::assertStringNotContainsString('data-step=', $html);
        }
    }

    public function testDatesAndIsolatedNumbersKeepTheGeneratedIndexCounters(): void
    {
        foreach ([
            ['2025. Datos', '2026. Datos'],
            ['1.2.2026', '2.2.2026'],
            ['1. Inicio', '3. Fin'],
            ['1. Inicio', 'Cierre'],
            ['1. Inicio', '2) Otra lista'],
        ] as [$first, $second]) {
            $main = '<div class="blogDocument blogDocument--layout"><h2 id="one">' . $first
                . '</h2><h2 id="two">' . $second . '</h2></div>';
            $html = (new BlogArticleReadingLayout($main, 'es'))->html();
            self::assertStringContainsString('data-step="01">' . $first . '</a>', $html);
            self::assertStringContainsString('data-step="02">' . $second . '</a>', $html);
        }

        $main = '<div class="blogDocument blogDocument--layout"><h2 id="one">1. Tema</h2>'
            . '<h3 id="two">2. Subtema</h3></div>';
        self::assertSame(2, substr_count((new BlogArticleReadingLayout($main, 'es'))->html(), 'data-step="'));
    }

    public function testNarrowCenteredTextPreservesReadingColumnForWholeArticle(): void
    {
        foreach (['40', '60', '80', 'full'] as $width) {
            $main = '<div class="blogDocument blogDocument--layout"><section class="blogDocument__section">'
                . '<div class="blogDocument__module blogDocument__module--width-' . $width
                . ' blogDocument__module--align-center blogDocument__text"><h2 id="one">Bat</h2></div>'
                . '<div class="blogDocument__module blogDocument__module--width-full blogDocument__text">'
                . '<p>Testua</p><h2 id="two">Bi</h2></div></section></div>';
            $html = (new BlogArticleReadingLayout($main, 'eu'))->html();
            self::assertStringContainsString('class="artBlogArticle01-reading"', $html);
            self::assertStringContainsString('class="artBlogArticle01-contents" open', $html);
            self::assertStringContainsString('Artikulu honetan', $html);
            self::assertStringContainsString($main, $html);
        }
    }

    public function testOnlyUniformTopLevelTextGetsTheLegacyColumnAdjustment(): void
    {
        $start = '<div class="blogDocument blogDocument--layout"><section class="blogDocument__section">';
        $end = '</section></div>';
        $text = '<div class="blogDocument__text blogDocument__module--align-center blogDocument__module--width-60"></div>';
        $photo = '<figure class="blogDocument__image blogDocument__module--width-40"></figure>';
        $track = '<div class="blogDocument__layout--1 blogDocument__container--align-center blogDocument__container--width-60">'
            . '<div class="blogDocument__text blogDocument__module--width-full"></div></div>';
        $flow = $start . $text . $photo . $track;
        self::assertStringContainsString('data-blog-legacy-column', (new BlogArticleReadingLayout($flow . $end, 'es'))->html());
        foreach (['40', '80', 'full'] as $width) {
            $mixed = $flow . str_replace('width-60', 'width-' . $width, $text) . $end;
            self::assertStringNotContainsString('data-blog-legacy-column', (new BlogArticleReadingLayout($mixed, 'es'))->html());
        }
    }

    public function testFormattingAndColumnPairsDoNotMakeTheReadingLayoutDisappear(): void
    {
        foreach ([
            'blogDocument__layout blogDocument__layout--1',
            'blogDocument__layout blogDocument__layout--2-60-40 blogDocument__container--width-full',
            'blogDocument__module--text-align-justify',
            'blogDocument__module--text-color03',
            'blogDocument__module--text-rgba',
            'blogDocument__module--font-weight-semibold',
            'blogDocument__module--size-xl',
            'blogDocument__module--spacing-s-before',
            'blogDocument__module--spacing-xl-after',
        ] as $class) {
            $main = '<div class="blogDocument blogDocument--layout"><section class="blogDocument__section">'
                . '<h2 id="one">Uno</h2><div class="' . $class . '"><h3 id="two">Dos</h3></div>'
                . '</section></div>';
            $reading = new BlogArticleReadingLayout($main, 'es', '#blog-block-a img{height:50dvh}');
            self::assertStringContainsString($main, $reading->html());
            self::assertStringContainsString('href="#two"', $reading->html(), $class);
        }
    }

    public function testEditorialSwatchesMatchInWebAdminStandaloneAndCompiledResource(): void
    {
        $root = dirname(__DIR__, 2) . '/modules/blog/';
        $admin = (string) file_get_contents($root . 'published/assets/blog-admin.css');
        $public = (string) file_get_contents($root . 'published/assets/blog-public.css');
        $palette = (string) file_get_contents($root . 'resources/project/src/scss/_blogEditorialPalette.scss');
        preg_match_all('/--ls-blog-editor-(basic-[a-z-]+): (#[a-f0-9]+);/', $admin, $tokens, PREG_SET_ORDER);
        self::assertCount(16, $tokens);
        foreach ($tokens as [, $key, $value]) {
            $declaration = '--ls-blog-' . $key . ': ' . $value . ';';
            self::assertStringContainsString($declaration, $public);
            self::assertStringContainsString($declaration, $palette);
        }
    }

    public function testStandaloneCssMatchesTheResource(): void
    {
        $check = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/tools/sync-blog-reading-css.php', '--check']);
        $check->mustRun();
        self::assertSame(0, $check->getExitCode());
    }

    private function id(int $id): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $id);
    }
}
