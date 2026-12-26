<?php

declare(strict_types=1);

use App\Core\Support\Paths;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use function App\Core\Support\generarSitemapMultilingue;
use function App\Core\Support\getMatchRouteByLang;
use function App\Core\Support\homePath;
use function App\Core\Support\hreflangAlternates;
use function App\Core\Support\resolve_localized_href;
use function App\Core\Support\schemaWebPageAccessibility;

final class PublicUrlHelpersTest extends TestCase
{
    private array $previousEnv;
    private string $previousRoot;
    private string $fixtureRoot;
    private Filesystem $filesystem;
    private array $routes = [
        'es' => [
            '/unica/' => ['content' => 'shared', 'translation_key' => 'orphan'],
            '/tenis/' => ['content' => 'shared', 'translation_key' => 'tennis'],
        ],
        'eu' => [
            '/eu/tenisa/' => ['content' => 'shared', 'translation_key' => 'tennis'],
        ],
    ];

    protected function setUp(): void
    {
        $this->previousEnv = $_ENV;
        $this->previousRoot = Paths::projectRoot();
        $this->fixtureRoot = sys_get_temp_dir() . '/ls-url-helpers-' . bin2hex(random_bytes(6));
        $this->filesystem = new Filesystem();
        $this->filesystem->mkdir($this->fixtureRoot . '/App/config/routes');
        $this->filesystem->dumpFile(
            $this->fixtureRoot . '/App/config/routes/get.php',
            '<?php return ' . var_export($this->routes, true) . ';'
        );
        Paths::setProjectRoot($this->fixtureRoot);
        $_ENV = [
            'RAIZ' => 'https://example.test',
            'LANG_DEFAULT' => 'es',
            'LANG_DEFAULT_PREFIX' => '0',
            'URL_TRAILING_SLASH' => '1',
        ];
        $GLOBALS['arrayRutasGet'] = $this->routes;
    }

    protected function tearDown(): void
    {
        $_ENV = $this->previousEnv;
        Paths::setProjectRoot($this->previousRoot);
        unset($GLOBALS['arrayRutasGet'], $GLOBALS['lang']);
        $this->filesystem->remove($this->fixtureRoot);
    }

    public function testLocalizedLinksFollowOptInPolicyWithoutChangingExternalLinks(): void
    {
        $GLOBALS['lang'] = 'es';
        self::assertSame('https://example.test/tenis/?q=1#horarios', resolve_localized_href('tenis?q=1#horarios'));
        self::assertSame('/', homePath('es'));
        self::assertSame('/eu/', homePath('eu'));
        $GLOBALS['lang'] = 'eu';
        self::assertSame('https://example.test/eu/tenisa/', resolve_localized_href('tenisa'));
        self::assertSame('https://example.test/eu/tenisa/', resolve_localized_href('/eu/tenisa/', ['include_lang' => false]));
        self::assertSame('https://example.test/assets/logo.avif', resolve_localized_href('/assets/logo.avif', ['include_lang' => false]));
        self::assertSame('#horarios', resolve_localized_href('#horarios'));
        self::assertSame('https://external.test/no-slash', resolve_localized_href('https://external.test/no-slash'));
    }

    public function testLanguageNavigationAndHreflangUseExplicitIdentity(): void
    {
        self::assertSame('/eu/tenisa/', getMatchRouteByLang('/tenis/', 'eu'));
        self::assertNull(getMatchRouteByLang('/unica/', 'eu'));
        $translated = hreflangAlternates('es', '/tenis/');
        self::assertStringContainsString('hreflang="eu" href="https://example.test/eu/tenisa/"', $translated);
        self::assertStringContainsString('hreflang="x-default" href="https://example.test/tenis/"', $translated);
        self::assertStringNotContainsString('hreflang="eu"', hreflangAlternates('es', '/unica/'));
    }

    public function testSchemaAndSitemapRetainEveryOrphanAndTranslation(): void
    {
        $schema = schemaWebPageAccessibility('es', '/unica/', 'One', 'Description');
        self::assertStringNotContainsString('/eu/tenisa/', $schema);
        generarSitemapMultilingue($this->routes, $this->fixtureRoot);
        $xml = (string) file_get_contents($this->fixtureRoot . '/sitemap.xml');
        self::assertSame(3, substr_count($xml, '<loc>'));
        self::assertStringContainsString('<loc>https://example.test/unica/</loc>', $xml);
        self::assertStringContainsString('<loc>https://example.test/tenis/</loc>', $xml);
        self::assertStringContainsString('<loc>https://example.test/eu/tenisa/</loc>', $xml);
    }

    public function testStaticSitemapRespectsBothInteriorPrefixPolicies(): void
    {
        foreach (['0' => '/deporte/', '1' => '/es/deporte/'] as $prefix => $expected) {
            $routes = ['es' => [$expected => ['content' => 'sport']], 'eu' => ['/eu/kirola/' => ['content' => 'sport']]];
            $_ENV['LANG_DEFAULT_PREFIX'] = (string) $prefix;
            $_ENV['ES_SIMPLIFICADO'] = '1';
            generarSitemapMultilingue($routes, $this->fixtureRoot);
            $document = file_get_contents($this->fixtureRoot . '/sitemap.xml');
            self::assertStringContainsString('<loc>https://example.test' . $expected . '</loc>', $document);
            self::assertSame(2, substr_count($document, 'hreflang="es" href="https://example.test' . $expected . '"'));
            self::assertStringContainsString('<loc>https://example.test/eu/kirola/</loc>', $document);
        }
    }

    public function testMismatchedProjectKeysCannotInventPublicRoutes(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('sitemap.route_policy_mismatch');
        generarSitemapMultilingue(['es' => ['/es/deporte' => ['content' => 'sport']]], $this->fixtureRoot);
    }

    public function testSitemapNeverPublishesRouterPatternsOrTheirHreflang(): void
    {
        $routes = $this->routes;
        $routes['es']['/actualidad/page/{page}/'] = ['content' => 'news-page', 'translation_key' => 'news-page'];
        $routes['eu']['/eu/gaurkotasuna/page/{page}/'] = ['content' => 'news-page', 'translation_key' => 'news-page'];
        $routes['es']['/category/noticias/page/{page}/'] = ['content' => 'category-page'];
        generarSitemapMultilingue($routes, $this->fixtureRoot);
        $xml = (string) file_get_contents($this->fixtureRoot . '/sitemap.xml');
        self::assertSame(3, substr_count($xml, '<loc>'));
        self::assertStringNotContainsString('{page}', $xml);
        self::assertStringNotContainsString('news-page', $xml);
        self::assertStringContainsString('<loc>https://example.test/tenis/</loc>', $xml);
    }
}
