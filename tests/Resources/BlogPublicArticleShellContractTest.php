<?php

declare(strict_types=1);

use App\Core\Blog\Http\BlogPublicArticleShellContext;
use App\Core\Blog\PublicShell\BlogPublicShellSecurityContext;
use App\Core\Blog\StructuredContent\Presentation\BlogH1ModuleCatalog;
use App\Core\Blog\StructuredContent\Presentation\BlogHeroCatalog;
use PHPUnit\Framework\TestCase;

final class BlogPublicArticleShellContractTest extends TestCase
{
    public function testViewComposesTheTypedArticleInsideTheProjectShell(): void
    {
        $source = $this->source('App/views/blog-article.php');

        foreach ([
            "require __DIR__ . '/../app/_moduleBlogPublicArticle.php'",
            "include_once __DIR__ . '/../includes/_globalHead.php'",
            "include_once __DIR__ . '/../includes/_globalBody.php'",
            "include __DIR__ . '/../includes/_nav.php'",
            "include __DIR__ . '/../includes/_footer.php'",
            'id="smooth-wrapper"',
            'id="smooth-content"',
            'class="blogArticleMain blog-article artBlogArticle01',
            'data-blog-analytics-enabled="true"',
            'data-blog-analytics-retention-days=',
            'data-blog-analytics-session-timeout=',
            'data-blog-analytics-page-grant=',
            '$articleCustomCss',
            '$cspNonce',
            '$blogPublicRuntimeUrl',
            '$articleHero',
            '$articleTaxonomiesHtml',
            '$articleMain',
            "controller('sectionBlogRelated01'",
            "controller('moduleButtonType04'",
            "'{cta-link-attributes}' => ' rel=\"up\"'",
        ] as $contract) {
            self::assertStringContainsString($contract, $source);
        }

        $doctype = strpos($source, '<!DOCTYPE html>');
        $bootstrap = strpos($source, '_moduleBlogPublicArticle.php');
        $hero = strpos($source, '<?= $articleHero ?>');
        $taxonomies = strpos($source, '<?= $articleTaxonomiesHtml ?>');
        $article = strpos($source, '<?= $articleMain ?>');
        $related = strpos($source, "controller('sectionBlogRelated01'");
        $footer = strpos($source, "../includes/_footer.php");

        foreach ([
            $doctype,
            $bootstrap,
            $hero,
            $taxonomies,
            $article,
            $related,
            $footer,
        ] as $position) {
            self::assertIsInt($position);
        }
        self::assertLessThan($doctype, $bootstrap);
        self::assertSame(
            "<?php declare(strict_types=1); require __DIR__ . '/../app/_moduleBlogPublicArticle.php'; ?>",
            trim((string) preg_replace('/\s+/', ' ', substr($source, 0, $doctype)))
        );
        self::assertLessThan($taxonomies, $hero);
        self::assertLessThan($article, $taxonomies);
        self::assertLessThan($related, $article);
        self::assertLessThan($footer, $related);

        foreach ([
            'AIWA',
            'AIWAsesores',
            'ARRO',
            'arro-comunicacion',
            'aiwasesores.com',
            'new PDO',
            'header(',
            '$_ENV',
            'getenv(',
        ] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $source);
        }
    }

    public function testArticleNavigationUsesTheProjectCatalogAndLocalizedFallbacks(): void
    {
        $nonce = '1234567890abcdef';
        $shell = new BlogPublicArticleShellContext(
            new BlogPublicShellSecurityContext($nonce, [
                'Content-Security-Policy' => "script-src 'nonce-{$nonce}'",
            ])
        );
        self::assertSame(
            ['related' => 'Noticias relacionadas', 'index' => 'Ver todas las noticias'],
            $shell->navigationLabels('es-ES', [])
        );
        self::assertSame(
            ['related' => 'Lotutako albisteak', 'index' => 'Albiste guztiak ikusi'],
            $shell->navigationLabels('EU', [
                'blog_article_related_heading' => (object) ['text' => '  '],
                'blog_article_all_news_label' => ['text' => false],
            ])
        );
        self::assertSame(
            ['related' => 'Related news', 'index' => 'View all news'],
            $shell->navigationLabels('en', [])
        );
        self::assertSame(
            ['related' => 'One & two', 'index' => 'Browse "all"'],
            $shell->navigationLabels('en', [
                'blog_article_related_heading' => (object) ['text' => ' One & two '],
                'blog_article_all_news_label' => ['text' => 'Browse "all" '],
            ])
        );
        $view = $this->source('App/views/blog-article.php');
        self::assertStringContainsString('$blogArticleShell->navigationLabels(', $view);
        self::assertSame(2, substr_count($view, '$escape($articleNavigationLabels[\'index\'])'));
    }

    public function testRuntimeUsesAContentDigestOnlyAfterTheFilesystemCheck(): void
    {
        $path = '/assets/modules/blog/blog-public.js';
        $digest = hash_file('sha256', dirname(__DIR__, 2) . '/modules/blog/published/assets/blog-public.js');
        $url = $path . '?v=' . substr($digest, 0, 12);
        self::assertSame($url, BlogPublicArticleShellContext::versionedAssetUrl($path));
        foreach ([$url, '/assets/js/blogArticle-a1b2.js', 'https://example.test/blog-public.js'] as $other) {
            self::assertSame($other, BlogPublicArticleShellContext::versionedAssetUrl($other));
        }
        $source = $this->source('App/app/_moduleBlogPublicArticle.php');
        $check = strpos($source, 'is_file(Paths::publicPath() . $blogPublicRuntimeUrl)');
        $version = strpos($source, '$blogArticleShell::versionedAssetUrl($blogPublicRuntimeUrl)');
        self::assertIsInt($check);
        self::assertIsInt($version);
        self::assertGreaterThan($check, $version);
    }

    public function testJavascriptEntryOwnsGlobalAndLanguageRuntimes(): void
    {
        $source = $this->source('src/js/blogArticle.js');

        foreach ([
            "import '../scss/blogArticle.scss'",
            "import './_global.js'",
            "from './resources/_languagePreference.mjs'",
            'bindLanguageNavigation(window, document)',
            'import.meta.hot.dispose(unbindLanguageNavigation)',
        ] as $contract) {
            self::assertStringContainsString($contract, $source);
        }

        foreach (['localStorage', 'sessionStorage', 'document.cookie'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $source);
        }
    }

    public function testStylesheetLoadsEverySelectableHeaderResource(): void
    {
        $source = $this->source('src/scss/blogArticle.scss');
        $resources = array_merge(
            (new BlogHeroCatalog())->toSafeArray(),
            (new BlogH1ModuleCatalog())->toSafeArray()
        );

        foreach ($resources as $item) {
            self::assertStringContainsString(
                "@use './resources/{$item['resource']}'",
                $source,
                $item['resource']
            );
        }
    }

    public function testStylesheetUsesOnlyNeutralThemeAndBlogResources(): void
    {
        $source = $this->source('src/scss/blogArticle.scss');

        foreach ([
            "@use './config' as c",
            "@use './global'",
            "@use './resources/hero00'",
            "@use './resources/hero06'",
            "@use './resources/hero07'",
            "@use './resources/moduleH1Type01'",
            "@use './resources/moduleH1Type03'",
            "@use './resources/moduleH1Type04'",
            "@use './resources/artBlogArticle01'",
            "@use './resources/moduleButtonType04'",
            "@use './resources/sectionBlogRelated01'",
            'body.blog-article-page',
            '.blogArticleHero-signature',
            '.blogArticleHero-author',
            '.blogArticleHero-role',
            '.blogArticleHero-date',
            '.blog-article',
            '.artBlogArticle01-footer--newsIndex',
        ] as $contract) {
            self::assertStringContainsString($contract, $source);
        }

        foreach ([
            'Aiwa',
            'AIWA',
            'Arro',
            'ARRO',
            'preFooter',
            '$color04',
            '$color05',
            'http://',
            'https://',
        ] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $source);
        }
    }

    private function source(string $relative): string
    {
        $path = dirname(__DIR__, 2)
            . '/modules/blog/resources/project/'
            . $relative;
        $source = file_get_contents($path);
        self::assertIsString($source, $relative);

        return $source;
    }
}
