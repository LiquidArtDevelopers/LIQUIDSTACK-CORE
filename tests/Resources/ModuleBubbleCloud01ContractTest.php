<?php
declare(strict_types=1);

use App\Core\Support\Paths;
use PHPUnit\Framework\TestCase;

use function App\Core\Support\controller;

final class ModuleBubbleCloud01ContractTest extends TestCase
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

    public function testTheShowroomOwnsItsHeadingAndAllTermsRemainEditable(): void
    {
        foreach (['es', 'eu', 'en'] as $locale) {
            $catalog = json_decode(
                (string) file_get_contents(Paths::appPath() . "/config/languages/templates/{$locale}.json"),
                false, 512, JSON_THROW_ON_ERROR
            );
            foreach ($catalog as $key => $record) {
                if (!str_starts_with($key, 'moduleBubbleCloud01_00_')
                    && !str_starts_with($key, 'sectionEditorial01_96_')) continue;
                $this->originals[$key] ??= [array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null];
                $GLOBALS[$key] = $record;
            }
            self::assertSame('', controller('moduleBubbleCloud01', 0, ['items' => 0]));
            self::assertSame(1, substr_count(controller('moduleBubbleCloud01', 0, ['items' => 1]), '<button '));
            $html = controller('moduleBubbleCloud01', 0, ['items' => 8]);
            self::assertStringStartsWith('<div ', $html);
            self::assertStringContainsString('<canvas aria-hidden="true">', $html);
            self::assertSame(8, substr_count($html, '<li><button type="button" disabled'));
            self::assertSame(8, substr_count($html, 'aria-describedby="moduleBubbleCloud01-00-hint"'));
            self::assertDoesNotMatchRegularExpression('/<h[1-6]|<section|\{[a-z0-9-]+\}/i', $html);
            preg_match_all('/data-lang="([^"]+)" data-lang-format="text"/', $html, $bindings);
            self::assertCount(9, array_unique($bindings[1]));
            foreach ($bindings[1] as $binding) {
                self::assertNotEmpty($catalog->{$binding}->text);
                self::assertStringContainsString($catalog->{$binding}->text, $html);
            }
            $section = controller('sectionEditorial01', 96, ['{content}' => $html]);
            self::assertSame(1, substr_count($section, '<h2 '));
            self::assertStringContainsString('moduleBubbleCloud01 · sectionEditorial01', $section);
        }
    }

    public function testExternalLabelsArePlainTextAndTheSnippetControlsTheSimulation(): void
    {
        foreach ([[], null, ['', ' ', []], [' ']] as $labels) {
            self::assertSame('', controller('moduleBubbleCloud01', 1, compact('labels')));
        }
        $html = controller('moduleBubbleCloud01', 3, [
            'labels' => ['<b>Term</b>', 'A&B', '', 'Other'],
            'hint' => '<i>Drag</i>',
            'items' => 3,
            'gravity' => 2,
            'bounce' => -0.5,
            'links' => false,
            '{classVar}' => 'custom-class',
            '{items}' => '<script>alert(1)</script>',
        ]);
        self::assertStringContainsString('class="moduleBubbleCloud01 custom-class"', $html);
        self::assertStringContainsString('data-gravity="1" data-bounce="0" data-links="0"', $html);
        self::assertStringContainsString('id="moduleBubbleCloud01-03-hint"', $html);
        self::assertStringContainsString('&lt;i&gt;Drag&lt;/i&gt;', $html);
        self::assertStringContainsString('&lt;b&gt;Term&lt;/b&gt;', $html);
        self::assertStringContainsString('A&amp;B', $html);
        self::assertSame(2, substr_count($html, '<button '));
        self::assertDoesNotMatchRegularExpression('/data-lang|<script|Other/', $html);
        $max = controller('moduleBubbleCloud01', 5, [
            'labels' => array_fill(0, 40, 'test'),
            '{classVar}' => 'x" onclick="alert(1)',
            'bounce' => '<script>',
            'gravity' => NAN,
        ]);
        self::assertSame(26, substr_count($max, '<button '));
        self::assertStringContainsString('data-gravity="0.18" data-bounce="0.72" data-links="1"', $max);
        self::assertDoesNotMatchRegularExpression('/onclick|<script|aria-describedby/', $max);
    }
}
