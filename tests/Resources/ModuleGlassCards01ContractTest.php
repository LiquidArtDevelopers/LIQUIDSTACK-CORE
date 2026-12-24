<?php

declare(strict_types=1);

use App\Core\Support\Paths;
use PHPUnit\Framework\TestCase;

use function App\Core\Support\controller;

final class ModuleGlassCards01ContractTest extends TestCase
{
    private string $root;
    private array $originals = [];

    protected function setUp(): void
    {
        $this->root = Paths::projectRoot();
        Paths::setProjectRoot(dirname(__DIR__, 2) . '/stubs');
    }

    protected function tearDown(): void
    {
        foreach ($this->originals as $key => [$present, $value]) {
            if ($present) $GLOBALS[$key] = $value;
            else unset($GLOBALS[$key]);
        }
        Paths::setProjectRoot($this->root);
    }

    public function testEditableShowroomCardsAndRelativeHeadings(): void
    {
        foreach (['es', 'eu', 'en'] as $locale) {
            $catalog = json_decode(
                (string) file_get_contents(Paths::appPath() . "/config/languages/templates/{$locale}.json"),
                false, 512, JSON_THROW_ON_ERROR
            );
            foreach ($catalog as $key => $record) {
                if (!str_starts_with($key, 'moduleGlassCards01_00_')) continue;
                $this->originals[$key] ??= [array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null];
                $GLOBALS[$key] = $record;
            }
            $html = controller('moduleGlassCards01', 0, ['items' => 5, 'layout' => 'rail']);
            self::assertStringStartsWith('<div ', $html);
            self::assertSame(5, substr_count($html, '<article '));
            self::assertSame(5, substr_count($html, '<h3 '));
            self::assertSame(5, substr_count($html, 'href="/' . $locale . '/showroom/'));
            self::assertStringNotContainsString('<section', $html);
            self::assertDoesNotMatchRegularExpression('/\{[a-z0-9-]+\}/i', $html);
            preg_match_all('/data-lang="([^"]+)"/', $html, $bindings);
            self::assertCount(22, array_unique($bindings[1]));
            foreach ($bindings[1] as $binding) {
                self::assertStringContainsString($catalog->{$binding}->text, $html);
            }
            self::assertSame('', controller('moduleGlassCards01', 0, ['items' => 0]));
            self::assertSame(3, substr_count(controller('moduleGlassCards01'), '<article '));
            $one = controller('moduleGlassCards01', 0, ['items' => 1, 'layout' => 'rail', 'header_level' => 5]);
            self::assertStringContainsString('<h6 ', $one);
            self::assertStringNotContainsString('data-glass-controls', $one);
        }
    }

    public function testRuntimeRowsKeepMarkupConfinedToServerSlots(): void
    {
        self::assertSame('', controller('moduleGlassCards01', 7, ['items_data' => []]));
        $row = ['title' => 'Rock & roll', 'summary' => '<i>Text</i>', 'href' => '/en/details/'];
        $html = controller('moduleGlassCards01', 7, [
            'items_data' => array_fill(0, 40, $row),
            'slots' => [['{action}' => '<button>Save</button>']],
            'layout' => 'grid',
        ]);
        self::assertSame(26, substr_count($html, '<article '));
        self::assertStringContainsString('<button>Save</button>', $html);
        self::assertStringContainsString('Rock &amp; roll', $html);
        self::assertStringContainsString('&lt;i&gt;Text&lt;/i&gt;', $html);
        self::assertStringNotContainsString('data-lang', $html);
        self::assertStringNotContainsString('data-glass-controls', $html);
        foreach (['javascript:void(0)', '//example.org', '/\\remote', "https://a:b@example.org", '/a%0db'] as $href) {
            $row['href'] = $href;
            self::assertStringNotContainsString('<a ', controller('moduleGlassCards01', 1, ['items_data' => [$row]]));
        }
    }
}
