<?php
declare(strict_types=1);

use App\Core\Support\Paths;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public static function showroomClouds(): array
    {
        return [
            'free' => ['moduleBubbleCloud01', 96, 8],
            'magnetic' => ['moduleBubbleCloud02', 97, 10],
        ];
    }

    #[DataProvider('showroomClouds')]
    public function testTheShowroomOwnsItsHeadingAndAllTermsRemainEditable(
        string $resource,
        int $sectionIndex,
        int $count
    ): void
    {
        foreach (['es', 'eu', 'en'] as $locale) {
            $catalog = json_decode(
                (string) file_get_contents(Paths::appPath() . "/config/languages/templates/{$locale}.json"),
                false, 512, JSON_THROW_ON_ERROR
            );
            foreach ($catalog as $key => $record) {
                if (!str_starts_with($key, "{$resource}_00_")
                    && !str_starts_with($key, "sectionEditorial01_{$sectionIndex}_")) continue;
                $this->originals[$key] ??= [array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null];
                $GLOBALS[$key] = $record;
            }
            self::assertSame('', controller($resource, 0, ['items' => 0]));
            self::assertSame(1, substr_count(controller($resource, 0, ['items' => 1]), '<button '));
            $html = controller($resource, 0, ['items' => $count]);
            self::assertStringStartsWith('<div ', $html);
            self::assertStringContainsString('<canvas aria-hidden="true">', $html);
            self::assertSame($count, substr_count($html, '<li><button type="button" disabled'));
            self::assertSame($count, substr_count($html, 'aria-describedby="' . $resource . '-00-hint"'));
            self::assertDoesNotMatchRegularExpression('/<h[1-6]|<section|\{[a-z0-9-]+\}/i', $html);
            preg_match_all('/data-lang="([^"]+)" data-lang-format="text"/', $html, $bindings);
            self::assertCount($count + 1, array_unique($bindings[1]));
            foreach ($bindings[1] as $binding) {
                self::assertNotEmpty($catalog->{$binding}->text);
                self::assertStringContainsString($catalog->{$binding}->text, $html);
            }
            $section = controller('sectionEditorial01', $sectionIndex, ['{content}' => $html]);
            self::assertSame(1, substr_count($section, '<h2 '));
            self::assertStringContainsString($resource . ' · sectionEditorial01', $section);
        }
    }

    public function testGestureForcesCanBeConfiguredSeparatelyFromDirectInteraction(): void
    {
        foreach (['moduleBubbleCloud01', 'moduleBubbleCloud02'] as $name) {
            $params = ['labels' => ['One', 'Two']];
            self::assertStringContainsString('data-scroll-push="0.65" data-pointer-push="0.6"', controller($name, 0, $params));
            $custom = controller($name, 0, $params + ['scroll_push' => -1, 'pointer_push' => 2]);
            self::assertStringContainsString('data-scroll-push="0" data-pointer-push="1"', $custom);
            self::assertSame(2, substr_count($custom, '<button '));
        }
    }

    public function testMagneticLinksHaveIndependentSettingsAndSafeBounds(): void
    {
        $params = ['labels' => ['<b>Node</b>', 'Signal'], 'hint' => 'Drag', '{classVar}' => 'custom-cloud'];
        $html = controller('moduleBubbleCloud02', 4, $params + [
            'gravity' => 0.01, 'bounce' => 0.68, 'magnetism' => 0.65, 'reach' => 200,
        ]);
        self::assertStringContainsString('class="moduleBubbleCloud02 custom-cloud"', $html);
        self::assertStringContainsString('data-gravity="0.01" data-bounce="0.68"', $html);
        self::assertStringContainsString('data-magnetism="0.65" data-reach="200"', $html);
        self::assertStringContainsString('id="moduleBubbleCloud02-04-hint"', $html);
        self::assertStringContainsString('&lt;b&gt;Node&lt;/b&gt;', $html);
        self::assertDoesNotMatchRegularExpression('/data-lang|data-links|moduleBubbleCloud01|<b>/', $html);
        foreach ([[-1, 21, 0, 80], [2, 900, 1, 400]] as [$strength, $reach, $bounded, $distance]) {
            $limited = controller('moduleBubbleCloud02', 5, $params + ['magnetism' => $strength, 'reach' => $reach]);
            self::assertStringContainsString('data-magnetism="' . $bounded . '" data-reach="' . $distance . '"', $limited);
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
