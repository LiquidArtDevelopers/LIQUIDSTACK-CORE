<?php
declare(strict_types=1);

use App\Core\Composer\ManagedFileRegistry;
use App\Core\Support\Paths;
use PHPUnit\Framework\TestCase;

use function App\Core\Support\controller;

final class SectionParticles02ContractTest extends TestCase
{
    private string $root;
    private array $saved = [];
    private array $env;

    protected function setUp(): void
    {
        $this->root = Paths::projectRoot();
        Paths::setProjectRoot(dirname(__DIR__, 2) . '/stubs');
        $this->env = $_ENV;
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => [$present, $value]) {
            if ($present) $GLOBALS[$name] = $value;
            else unset($GLOBALS[$name]);
        }
        $_ENV = $this->env;
        Paths::setProjectRoot($this->root);
    }

    private function copy(int $index, string $locale): void
    {
        $file = Paths::appPath() . "/config/languages/templates/{$locale}.json";
        $catalog = json_decode((string) file_get_contents($file), false, 512, JSON_THROW_ON_ERROR);
        foreach (['headerPrimary', 'p', 'pause', 'play'] as $suffix) {
            $name = sprintf('sectionParticles02_%02d_%s', $index, $suffix);
            $this->saved[$name] ??= [array_key_exists($name, $GLOBALS), $GLOBALS[$name] ?? null];
            $GLOBALS[$name] = $catalog->{'sectionParticles02_00_' . $suffix};
        }
    }

    public function testEditableLabelsAndHeadingBelongToTheirOwnInstance(): void
    {
        foreach (['es', 'eu', 'en'] as $locale) {
            $this->copy(4, $locale);
            $_ENV['DEV_MODE'] = '1';
            $html = controller('sectionParticles02', 4);
            self::assertStringStartsWith('<section class="sectionParticles02 sectionParticles02_04_classVar"', $html);
            self::assertSame(1, substr_count($html, '<h2 '));
            self::assertSame(1, substr_count($html, ' data-inline-group'));
            self::assertStringContainsString('aria-hidden="true" hidden></canvas>', $html);
            self::assertSame(40, substr_count($html, 'data-bh-'));
            self::assertDoesNotMatchRegularExpression('/\{[^}]+\}|<article|<header/', $html);
            preg_match_all('/data-lang="([^"]+)" data-lang-format="text"/', $html, $keys);
            self::assertCount(4, array_unique($keys[1]));
            foreach ($keys[1] as $key) {
                self::assertStringStartsWith('sectionParticles02_04_', $key);
                self::assertNotEmpty($GLOBALS[$key]->text);
                self::assertStringContainsString($GLOBALS[$key]->text, $html);
            }
            $_ENV['DEV_MODE'] = '0';
            $slot = '<a href="/visit">Visit</a>';
            $html = controller('sectionParticles02', 4, ['header_level' => 8, '{content}' => $slot]);
            self::assertStringContainsString('<h6 ', $html);
            self::assertStringContainsString($slot, $html);
            self::assertStringNotContainsString('data-inline-group', $html);
        }
    }

    public function testClampsControlsEscapesCopyAndRejectsOverridesOfProtectedBindings(): void
    {
        $this->copy(1, 'en');
        $GLOBALS['sectionParticles02_01_headerPrimary']->text = '<img onerror=alert()> & test';
        $html = controller('sectionParticles02', 1, [
            '{prefix}' => '" onclick="test', '{heading}' => 'script', '{title}' => 'spoofed',
            'header_level' => 1, '{classVar}' => 'a" onclick="test',
            '{black-hole-mass}' => INF, 'disk_rotation_speed' => '-200',
            '{disk-inner-radius}' => '100', 'disk_outer_radius' => '-1',
            'hole_x' => '0.5" onclick="test', 'hole_y' => '1e1000', 'mouse_influence' => [],
            'star_background_color' => '#fF0', 'nebula1_color' => 'red" onclick="test',
            'stars_enabled' => false, '{nebula-enabled}' => 'false',
            '{content}' => '<h1>spoofed</h1>',
        ]);
        self::assertStringContainsString('<h2 data-lang="sectionParticles02_01_headerPrimary"', $html);
        self::assertStringContainsString('&lt;img onerror=alert()&gt; &amp; test', $html);
        self::assertDoesNotMatchRegularExpression('/<img|<script|spoofed|onclick/', $html);
        foreach ([
            'black-hole-mass' => '0.4', 'disk-rotation-speed' => '-20',
            'disk-inner-radius' => '5', 'disk-outer-radius' => '6',
            'hole-x' => '0.68', 'hole-y' => '0.52', 'mouse-influence' => '0.06',
            'star-background-color' => '#fF0', 'nebula1-color' => '#113844',
            'stars-enabled' => 'false', 'nebula-enabled' => 'false',
        ] as $key => $value) {
            self::assertStringContainsString('data-bh-' . $key . '="' . $value . '"', $html);
        }
        $GLOBALS['sectionParticles02_01_headerPrimary']->text = ' ';
        self::assertSame('', controller('sectionParticles02', 1));
    }

    public function testManagedResourceOwnsAllFourFiles(): void
    {
        foreach ([
            'resources/js/_sectionParticles02.js',
            'resources/scss/_sectionParticles02.scss',
            'stubs/App/controllers/sectionParticles02.php',
            'stubs/App/templates/_sectionParticles02.html',
        ] as $path) {
            self::assertFileExists(dirname(__DIR__, 2) . '/' . $path);
            self::assertSame('resource:sectionParticles02', ManagedFileRegistry::groupForSource($path));
        }
    }

    public function testRuntimeLifecycle(): void
    {
        $file = escapeshellarg(__DIR__ . '/fixtures/section-particles02.test.mjs');
        exec('node --test ' . $file . ' 2>&1', $lines, $exit);
        self::assertSame(0, $exit, implode("\n", $lines));
    }
}
