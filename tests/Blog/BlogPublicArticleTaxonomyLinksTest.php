<?php

declare(strict_types=1);

use App\Core\Blog\Configuration\BlogCategoryArchiveRoutes;
use App\Core\Blog\Configuration\BlogConfig;
use App\Core\Blog\Configuration\BlogExternalArticlePaths;
use App\Core\Blog\Configuration\BlogPublicIndexConfig;
use App\Core\Blog\Configuration\BlogTagArchiveRoutes;
use App\Core\Blog\Http\BlogPublicArticleTaxonomyLinksResolver;
use App\Core\Blog\Http\BlogPublicArticleTaxonomyRenderer;
use App\Core\Blog\Http\BlogPublicArticleViewModel;
use App\Core\Blog\StructuredContent\Document\BlogDocumentTemplateRegistry;
use App\Core\Routing\PublicUrlPolicy;
use PHPUnit\Framework\TestCase;

final class BlogPublicArticleTaxonomyLinksTest extends TestCase
{
    public function testDefaultProjectionRemainsLinkFreeAndEscaped(): void
    {
        $renderer = new BlogPublicArticleTaxonomyRenderer();
        $article = $this->article();
        $html = $renderer->render($article);

        self::assertSame($html, $renderer->render($article, [], []));
        self::assertStringNotContainsString('<a ', $html);
        self::assertStringContainsString('<span dir="auto">News &amp; sport</span>', $html);
        self::assertStringContainsString('&lt;Competition&gt;', $html);
        self::assertSame('', $renderer->renderProjection('es', [], []));
    }

    public function testExplicitSafeLinksUseOnlyMatchingTaxonomyKeys(): void
    {
        $html = (new BlogPublicArticleTaxonomyRenderer())->render(
            $this->article(),
            ['categories' => '<Sections>'],
            [
                'categories' => ['news' => '/category/news/', 'unknown' => '/unknown/'],
                'tags' => ['competition' => '/tag/competition-2/'],
            ]
        );

        self::assertStringContainsString('<a dir="auto" href="/category/news/">News &amp; sport</a>', $html);
        self::assertStringContainsString('<a dir="auto" href="/tag/competition-2/">&lt;Competition&gt;</a>', $html);
        self::assertStringContainsString('&lt;Sections&gt;', $html);
        self::assertStringNotContainsString('href="/unknown/"', $html);
        self::assertSame(2, substr_count($html, '<a '));
    }

    public function testUnsafeAndMalformedLinkMapValuesDegradeToSpans(): void
    {
        $renderer = new BlogPublicArticleTaxonomyRenderer();
        foreach ([
            'javascript:alert(1)', '//evil.test/path', 'https://evil.test/path',
            '/category/../private/', '/./private/', '/%2e%2e/private/',
            '/%252e%252e/private/', '/category/%2f/private/', '/category\\private/',
            '/category/news/?x=1', '/category/news/#payload',
            '/category/news/" onclick="alert(1)', "/category/news/\nprivate/",
            ['/category/news/'], true, null,
        ] as $path) {
            $html = $renderer->render($this->article(), [], ['categories' => ['news' => $path]]);
            self::assertStringNotContainsString('<a ', $html, var_export($path, true));
            self::assertStringContainsString('<span dir="auto">News &amp; sport</span>', $html);
        }
        self::assertStringNotContainsString('<a ', $renderer->render(
            $this->article(), [], ['categories' => 'javascript:alert(1)']
        ));
    }

    public function testCategoryRoutesMatchExactLocaleAndSlugAndApplyPublicPolicy(): void
    {
        $config = $this->config(categories: [
            $this->route('news', '/es/category/noticias'),
            $this->route('news', '/eu/category/albisteak/', 'eu'),
        ]);
        $resolver = new BlogPublicArticleTaxonomyLinksResolver();
        self::assertSame(['news' => '/category/noticias/'], $resolver->resolve($config, $this->article())['categories']);
        self::assertSame(['news' => '/eu/category/albisteak/'], $resolver->resolve($config, $this->article(locale: 'eu'))['categories']);
        self::assertSame([], $resolver->resolve($this->config(), $this->article())['categories']);
    }

    public function testTagAliasesRequireExactTechnicalMembershipAcrossThreeGroups(): void
    {
        $first = $this->route('competition', '/tag/competition/');
        $first['article_slugs'] = ['wp-1'];
        $second = $this->route('competition', '/tag/competition-2/');
        $second['article_slugs'] = ['wp-2'];
        $empty = $this->route('competition', '/tag/competition-empty/');
        $empty['article_slugs'] = [];
        $config = $this->config(tags: [$first, $second, $empty]);
        $resolver = new BlogPublicArticleTaxonomyLinksResolver();
        foreach ([
            ['https://club.test/public-title-one/', ['competition' => '/tag/competition/']],
            ['https://club.test/public-title-two/', ['competition' => '/tag/competition-2/']],
            ['https://club.test/public-title-three/', []],
        ] as [$canonical, $expected]) {
            self::assertSame($expected, $resolver->resolve($config, $this->article($canonical))['tags']);
        }
    }

    public function testUnknownPublicPathAndWrongLocaleNeverGuessAnAlias(): void
    {
        $tag = $this->route('competition', '/tag/competition/');
        $tag['article_slugs'] = ['wp-1'];
        $config = $this->config(tags: [$tag]);
        $resolver = new BlogPublicArticleTaxonomyLinksResolver();
        foreach ([
            'https://club.test/wp-1/',
            'https://club.test/public-title-one/child/',
            'https://club.test/eu/public-title-one/',
        ] as $canonical) {
            $article = $this->article($canonical);
            $links = $resolver->resolve($config, $article);
            self::assertSame([], $links['tags']);
            self::assertStringNotContainsString('<a ', (new BlogPublicArticleTaxonomyRenderer())->render($article, [], $links));
        }
    }

    public function testAmbiguousAliasesStayTextAndAnUnrestrictedArchiveNeedsNoSlugGuess(): void
    {
        $general = $this->route('competition', '/tag/all-competition/');
        $alias = $this->route('competition', '/tag/competition/');
        $alias['article_slugs'] = ['wp-1'];
        $otherAlias = $this->route('competition', '/tag/competition-2/');
        $otherAlias['article_slugs'] = ['wp-1'];
        $resolver = new BlogPublicArticleTaxonomyLinksResolver();
        foreach ([[$alias, $otherAlias], [$general, $alias]] as $tags) {
            self::assertSame([], $resolver->resolve($this->config(tags: $tags), $this->article())['tags']);
        }
        self::assertSame(['competition' => '/tag/all-competition/'], $resolver->resolve(
            $this->config(tags: [$general]), $this->article('https://club.test/unknown/')
        )['tags']);
    }

    private function config(array $categories = [], array $tags = []): BlogConfig
    {
        return new BlogConfig(
            ['es' => '/es/news', 'eu' => '/eu/news'],
            '/blog-sitemap.xml',
            'ls_blog_',
            'fixture',
            publicIndex: new BlogPublicIndexConfig(
                ['es' => '/es/news/page/{page}', 'eu' => '/eu/news/page/{page}'],
                categoryArchives: new BlogCategoryArchiveRoutes($categories, ['es', 'eu']),
                tagArchives: new BlogTagArchiveRoutes($tags, ['es', 'eu'])
            ),
            publicUrlPolicy: new PublicUrlPolicy(['LANG_DEFAULT_PREFIX' => '0', 'URL_TRAILING_SLASH' => '1']),
            externalArticlePaths: new BlogExternalArticlePaths([
                'es' => [
                    'wp-1' => '/public-title-one/',
                    'wp-2' => '/public-title-two/',
                    'wp-3' => '/public-title-three/',
                ],
                'eu' => ['wp-1' => '/eu/public-title-one/'],
            ], ['es', 'eu'])
        );
    }

    private function route(string $slug, string $path, string $locale = 'es'): array
    {
        return ['locale' => $locale, 'slug' => $slug, 'path' => $path,
            'pagination_path' => rtrim($path, '/') . '/page/{page}/'];
    }

    private function article(
        string $canonical = 'https://club.test/public-title-one/',
        string $locale = 'es'
    ): BlogPublicArticleViewModel {
        $date = new DateTimeImmutable('2026-11-10T10:00:00Z');
        return new BlogPublicArticleViewModel(
            $locale, $canonical, [], [], $canonical, 'Title', 'Description',
            'Headline', 'Excerpt', '<p>Body</p>', '<p>Body</p>', '', null,
            BlogDocumentTemplateRegistry::ARTICLE_BASIC, $date, $date,
            taxonomies: [
                'categories' => [['locale' => $locale, 'slug' => 'news', 'name' => 'News & sport']],
                'tags' => [['locale' => $locale, 'slug' => 'competition', 'name' => '<Competition>']],
            ]
        );
    }
}
