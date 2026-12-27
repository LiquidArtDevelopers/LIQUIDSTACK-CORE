<?php

declare(strict_types=1);

use App\Core\Support\Paths;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use function App\Core\Support\controller;

final class InstagramModuleTest extends TestCase
{
    private string $originalCwd;
    private string $originalRoot;

    protected function setUp(): void
    {
        $this->originalCwd = getcwd();
        $this->originalRoot = Paths::projectRoot();
        Paths::setProjectRoot(dirname(__DIR__, 2) . '/stubs');
        chdir(Paths::projectRoot());
    }

    protected function tearDown(): void
    {
        chdir($this->originalCwd);
        Paths::setProjectRoot($this->originalRoot);
        unset($GLOBALS['moduleInstagram01_07_a_title'], $GLOBALS['moduleInstagram01_07_b_title'],
            $GLOBALS['moduleInstagram01_07_consent'], $GLOBALS['moduleInstagram01_07_action']);
    }

    private static function gallery(string ...$urls): string
    {
        return controller('moduleInstagram01', 7, [
            'items_data' => array_map(static fn(string $url): array => ['permalink' => $url], $urls),
        ]);
    }

    public function testNoticeCopySupportsAllLocalesAndCanBeSuppliedByTheParent(): void
    {
        $options = ['items' => 1, 'items_data' => [
            ['permalink' => 'https://www.instagram.com/instagram/'],
            ['permalink' => 'https://www.instagram.com/p/Ejemplo/'],
        ]];
        foreach (['es', 'eu', 'en'] as $lang) {
            $catalog = json_decode(file_get_contents("App/config/languages/templates/{$lang}.json"), false, 512, JSON_THROW_ON_ERROR);
            foreach (['a_title', 'b_title', 'c_title', 'consent', 'action'] as $key) {
                $entry = $catalog->{"moduleInstagram01_00_{$key}"};
                self::assertNotEmpty($entry->text);
                if (!in_array($key, ['b_title', 'c_title'], true)) {
                    $GLOBALS["moduleInstagram01_07_{$key}"] = $entry;
                }
            }
            $html = controller('moduleInstagram01', 7, $options);
            self::assertSame(1, substr_count($html, 'data-instagram-path='));
            self::assertStringContainsString('data-instagram-consent', $html);
            self::assertStringContainsString($catalog->moduleInstagram01_00_action->text, $html);
            self::assertStringContainsString($catalog->moduleInstagram01_00_consent->text, $html);
            self::assertStringNotContainsString('data-instagram-consent', controller('moduleInstagram01', 7, ['show_consent' => false] + $options));
        }
        self::assertSame('', controller('moduleInstagram01', 7, ['items' => 0] + $options));
    }

    public function testSingleMediaShowroomRegistration(): void
    {
        $core = dirname(__DIR__, 2);
        self::assertSame(1, substr_count(file_get_contents('App/views/showroom/_media.php'), "controller('moduleInstagram01'"));
        self::assertSame(1, substr_count(file_get_contents($core . '/src/js/showroom/media.js'), 'initModuleInstagram01()'));
        self::assertSame(1, substr_count(file_get_contents($core . '/src/scss/showroom/media.scss'), "@use '../resources/moduleInstagram01';"));
    }

    public function testServerRendersInertProfilePostAndReelWithEscapedLocalTitles(): void
    {
        $title = 'Haur «Eskola» & "Lagunen" <img src="https://example.test/x"> \'2026\'';
        $GLOBALS['moduleInstagram01_07_a_title'] = (object) ['text' => $title];
        $GLOBALS['moduleInstagram01_07_b_title'] = (object) ['text' => 'Zer egiten dugu?'];
        $html = self::gallery(
            'https://instagram.com/eskola.test/',
            'https://www.instagram.com/p/Eskola_test',
            'https://www.instagram.com/reel/Eskola-01/',
        );

        self::assertStringContainsString('moduleInstagram01_07_classVar', $html);
        self::assertStringContainsString(htmlspecialchars($title, ENT_QUOTES, 'UTF-8'), $html);
        $doc = new DOMDocument();
        self::assertTrue($doc->loadHTML('<!doctype html><meta charset="UTF-8">' . $html, LIBXML_NONET));
        $xpath = new DOMXPath($doc);
        self::assertSame(1, $xpath->query('//ul[@data-instagram-gallery and @hidden]')->length);
        self::assertSame(0, $xpath->query('//*[@src or @href or @srcset] | //iframe | //script | //img')->length);
        $cards = $xpath->query('//li[@data-instagram-path]');
        self::assertSame(3, $cards->length);
        foreach (['eskola.test', 'p/Eskola_test', 'reel/Eskola-01'] as $i => $path) {
            self::assertSame($path, $cards->item($i)->getAttribute('data-instagram-path'));
        }
        $labels = $xpath->query('//a/span[@data-lang and @data-lang-format="text"]');
        self::assertSame(3, $labels->length);
        self::assertSame('moduleInstagram01_07_a_title', $labels->item(0)->getAttribute('data-lang'));
        self::assertSame($title, $labels->item(0)->textContent);
        self::assertSame('Zer egiten dugu?', $labels->item(1)->textContent);
        self::assertSame('Instagram 3', $labels->item(2)->textContent);
    }

    public static function invalidUrls(): iterable
    {
        yield 'sin HTTPS' => ['http://www.instagram.com/p/ABCde/'];
        yield 'sin dominio' => ['/p/ABCde/'];
        yield 'dominio parecido' => ['https://instagram.com.example.test/p/ABCde/'];
        yield 'usuario en URL' => ['https://instagram.com@example.test/p/ABCde/'];
        yield 'subdominio' => ['https://other.instagram.com/p/ABCde/'];
        yield 'consulta' => ['https://www.instagram.com/p/ABCde/?tracking=1'];
        yield 'fragmento' => ['https://www.instagram.com/reel/ABCde/#fragment'];
        yield 'ruta adicional' => ['https://www.instagram.com/reel/ABCde/embed/'];
        yield 'perfil demasiado largo' => ['https://www.instagram.com/' . str_repeat('a', 31) . '/'];
        yield 'perfil con punto inicial' => ['https://www.instagram.com/.eskola/'];
        yield 'perfil con puntos consecutivos' => ['https://www.instagram.com/eskola..test/'];
        yield 'perfil con punto final' => ['https://www.instagram.com/eskola./'];
        yield 'perfil reservado' => ['https://www.instagram.com/AccOUNts/'];
        yield 'historias' => ['https://www.instagram.com/stories/ABCde/'];
        yield 'código ausente' => ['https://www.instagram.com/reel/'];
        yield 'código corto' => ['https://www.instagram.com/p/Abc1/'];
        yield 'código largo' => ['https://www.instagram.com/reel/' . str_repeat('a', 33) . '/'];
        yield 'atributo HTML' => ['https://www.instagram.com/p/ABCde" onclick="alert(1)'];
        yield 'salto de línea' => ["https://www.instagram.com/p/ABCde/\n"];
    }

    #[DataProvider('invalidUrls')]
    public function testInvalidLinksDoNotRenderCards(string $url): void
    {
        self::assertSame('', self::gallery($url));
    }

    public function testEmptyOrMalformedDataDoesNotRenderEmptyGallery(): void
    {
        self::assertSame('', controller('moduleInstagram01'));
        foreach (['', [], [null, 'invalid', []], [['permalink' => ['invalid']]]] as $items) {
            self::assertSame('', controller('moduleInstagram01', 7, ['items_data' => $items]));
        }
    }

    public function testCanonicalVariantsDoNotDuplicatePosts(): void
    {
        $html = self::gallery(
            'https://www.instagram.com/p/Eskola_1/',
            'https://instagram.com/p/Eskola_1',
            'https://instagram.com/reel/Eskola_1',
            'https://instagram.com/p/Eskola_2',
        );
        self::assertSame(2, substr_count($html, 'data-instagram-path='));
        self::assertSame(1, substr_count($html, 'data-instagram-path="p/Eskola_1"'));
        self::assertSame(1, substr_count($html, 'data-instagram-path="p/Eskola_2"'));
    }

    public function testLimitAndTitleKeysApplyToVisibleCardsAfterFiltering(): void
    {
        $html = self::gallery(
            'https://example.test/invalid/',
            'https://instagram.com/Eskola.Test/',
            'https://www.instagram.com/eskola.test/',
            'https://www.instagram.com/p/Abc01/',
            'https://www.instagram.com/p/abc01/',
            'https://www.instagram.com/p/Eskola_4/',
        );
        preg_match_all('/data-instagram-path="([^"]+)"/', $html, $matches);
        self::assertSame(['eskola.test', 'p/Abc01', 'p/abc01'], $matches[1]);
        preg_match_all('/data-lang="([^"]+)"/', $html, $labels);
        self::assertSame([
            'moduleInstagram01_07_a_title', 'moduleInstagram01_07_b_title', 'moduleInstagram01_07_c_title',
        ], $labels[1]);
    }
}
