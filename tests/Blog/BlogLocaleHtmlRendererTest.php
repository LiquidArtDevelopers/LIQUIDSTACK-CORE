<?php

declare(strict_types=1);

use App\Core\Blog\Http\BlogLocaleHtmlRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BlogLocaleHtmlRendererTest extends TestCase
{
    public function testEachFlagHasAnAccessibleNameAndNoVisibleCode(): void
    {
        foreach (['es' => 'Español', 'eu' => 'Euskera', 'en' => 'Inglés'] as $locale => $label) {
            $badge = BlogLocaleHtmlRenderer::badge($locale);
            self::assertStringContainsString('title="' . $label . '"', $badge);
            self::assertStringContainsString('alt="" aria-hidden="true"', $badge);
            self::assertSame($label, strip_tags($badge));
            self::assertSame('', strip_tags((string) preg_replace(
                '/<span class="webadmin-srOnly">[^<]+<\/span>/',
                '',
                $badge
            )));
        }
        $svg = dirname(__DIR__, 2) . '/modules/blog/published/assets/flags/es.svg';
        self::assertStringContainsString(
            'es.svg?v=' . substr(hash_file('sha256', $svg), 0, 12),
            BlogLocaleHtmlRenderer::badge('es')
        );
    }

    public function testNativeChoicesRetainPathsAndProvideTextForUnmappedLocales(): void
    {
        $html = BlogLocaleHtmlRenderer::choices(
            ['eu' => '/eu/berriak', 'pt-br' => '/br/a&b'],
            'locales',
            'Idioma y ruta'
        );

        self::assertStringContainsString('<legend>Idioma y ruta</legend>', $html);
        self::assertStringContainsString('aria-label="Euskera — /eu/berriak"', $html);
        self::assertStringContainsString('aria-label="PT-BR — /br/a&amp;b"', $html);
        self::assertStringContainsString('<code>/br/a&amp;b</code>', $html);
        self::assertStringContainsString('class="blogAdminPage__localeFallback">PT-BR</span>', $html);
        self::assertSame(2, substr_count($html, ' required'));
        self::assertStringNotContainsString(' checked', $html);
        self::assertSame(1, substr_count($html, '<img'));
    }

    public function testCatalogRadioGroupAlwaysAllowsClearingTheLanguage(): void
    {
        $html = BlogLocaleHtmlRenderer::choices(
            ['es' => '/es/blog', 'eu' => '/eu/blog'],
            'locales',
            'Idioma',
            filter: true,
            showPaths: false
        );
        self::assertStringContainsString('name="locale" value="" checked data-blog-locale-filter', $html);
        self::assertSame(3, substr_count($html, 'aria-controls="blog-admin-results"'));
        self::assertStringNotContainsString('<code>', $html);
        self::assertStringNotContainsString(' required', $html);
    }

    public static function invalidPaths(): iterable
    {
        yield [[]];
        yield [['es' => '/same', 'eu' => '/same']];
        yield [['es' => 'https://example.test/']];
        yield [['es' => '/blog?x=3']];
        yield [['../../logo' => '/blog']];
    }

    #[DataProvider('invalidPaths')]
    public function testInvalidLocaleOrPathIsNeverRendered(array $paths): void
    {
        $this->expectException(InvalidArgumentException::class);
        BlogLocaleHtmlRenderer::choices($paths, 'locales', 'Idioma');
    }
}
