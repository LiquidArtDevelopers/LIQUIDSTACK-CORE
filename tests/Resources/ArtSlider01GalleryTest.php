<?php

declare(strict_types=1);

use App\Core\Composer\ManagedFileRegistry;
use App\Core\Support\Paths;
use PHPUnit\Framework\TestCase;

use function App\Core\Support\controller;

final class ArtSlider01GalleryTest extends TestCase
{
    private string $root;
    private array $saved = [];

    protected function setUp(): void
    {
        $this->root = Paths::projectRoot();
        Paths::setProjectRoot(dirname(__DIR__, 2) . '/stubs');
        $this->saveGlobal('lang');
    }

    private function saveGlobal(string $name): void
    {
        $this->saved[$name] ??= [array_key_exists($name, $GLOBALS), $GLOBALS[$name] ?? null];
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => [$present, $value]) {
            if ($present) $GLOBALS[$name] = $value;
            else unset($GLOBALS[$name]);
        }
        Paths::setProjectRoot($this->root);
    }

    public function testEditableShowroomGalleryAndLegacySliderCanCoexist(): void
    {
        foreach (['es', 'eu', 'en'] as $language) {
            $GLOBALS['lang'] = $language;
            $catalog = json_decode(file_get_contents(Paths::appPath() . "/config/languages/templates/$language.json"),
                false, 512, JSON_THROW_ON_ERROR);
            foreach ($catalog as $key => $entry) {
                if (!str_starts_with($key, 'artSlider01_01_')) continue;
                $this->saveGlobal($key);
                $GLOBALS[$key] = $entry;
            }
            $params = ['gallery' => true, 'items' => 4, 'header_level' => 2];
            $html = controller('artSlider01', 1, $params);
            self::assertStringContainsString('<h2 data-lang="artSlider01_01_headerPrimary"', $html);
            self::assertStringContainsString($catalog->artSlider01_01_pause->text, $html);
            self::assertStringContainsString($catalog->artSlider01_01_resume->text, $html);
            self::assertStringContainsString($catalog->artSlider01_01_close->text, $html);
            self::assertStringContainsString($catalog->artSlider01_01_previous->text, $html);
            self::assertStringContainsString($catalog->artSlider01_01_next->text, $html);
            self::assertSame(4, substr_count($html, '<figure '));
            self::assertSame(4, substr_count($html, 'srcset="'));
            self::assertSame(4, substr_count($html, 'aria-haspopup="dialog"'));
            self::assertStringContainsString('dummy02-899.avif 899w', $html);
            self::assertStringContainsString('data-lang="artSlider01_01_carda_img"', $html);
            self::assertStringContainsString('data-lang="artSlider01_01_carda_caption"', $html);
            self::assertStringNotContainsString(' id="', $html);
            self::assertDoesNotMatchRegularExpression('/\{[a-z-]+\}/', $html);
            $GLOBALS['artSlider01_01_carda_caption'] = (object) ['text' => 'A & B'];
            self::assertStringContainsString('A &amp; B', controller('artSlider01', 1, $params));
            self::assertSame('', controller('artSlider01', 1, ['items_data' => []] + $params));
            $legacy = controller('artSlider01', 1, ['items' => 1]);
            self::assertStringContainsString('<div class="artSlider01-card">', $legacy);
            self::assertStringNotContainsString('<dialog', $legacy);
        }
    }

    public function testRuntimePhotosAreEscapedBoundedAndNotCopiedToTheCatalogue(): void
    {
        $photo = [
            'src' => '/media/900.avif', 'width' => 900, 'height' => 1200,
            'srcset' => '/media/900.avif 900w, javascript:bad 600w, /media/480.avif 480w',
            'alt' => 'A "portrait"', 'caption' => '<em>Photo</em>',
        ];
        $params = ['gallery' => true, '{classVar}' => 'custom', '{header-primary}' => '<h4>Photos</h4>'];
        $html = controller('artSlider01', 49, $params + ['items_data' => [
            ['src' => 'javascript:bad'] + $photo,
            ['width' => 0] + $photo,
            ['src' => '//invalid.example/asset'] + $photo,
            $photo,
        ]]);
        self::assertSame(1, substr_count($html, '<figure '));
        self::assertStringContainsString('artSlider01--photos-1 artSlider01--portrait custom', $html);
        self::assertStringContainsString('<h4>Photos</h4>', $html);
        self::assertStringContainsString('A &quot;portrait&quot;', $html);
        self::assertStringContainsString('&lt;em&gt;Photo&lt;/em&gt;', $html);
        self::assertStringContainsString('480.avif 480w, ', $html);
        self::assertStringContainsString('artSlider01-close', $html);
        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringNotContainsString('data-lang="artSlider01_49_card', $html);
        self::assertStringNotContainsString('artSlider01-playback', $html);
        $many = controller('artSlider01', 49, $params + ['items_data' => array_fill(0, 51, $photo)]);
        self::assertSame(\App\Core\Commerce\CommerceMediaLimits::GALLERY, substr_count($many, '<figure '));
        self::assertStringContainsString('artSlider01-playback', $many);
    }

    public function testPhotoViewersShareADistributedGeometryModule(): void
    {
        $root = dirname(__DIR__, 2) . '/';
        $module = 'resources/js/_photoFrame.mjs';
        self::assertFileExists($root . $module);
        self::assertSame(ManagedFileRegistry::POLICY_MANAGED, ManagedFileRegistry::policyForSource($module));
        foreach (['_artSlider01Gallery.js', '_sectionSkewGallery01.js'] as $viewer) {
            $source = file_get_contents($root . 'resources/js/' . $viewer);
            self::assertMatchesRegularExpression(
                '~import\s*\{\s*photoFrame,\s*pointerRatio\s*\}\s*from\s*[\'"]\./_photoFrame\.mjs[\'"]~',
                $source, $viewer
            );
        }
    }

    public function testAuxiliariesAreDistributedWithTheirSlider(): void
    {
        foreach ([
            'resources/js/_artSlider01Gallery.js',
            'stubs/App/controllers/_artSlider01Gallery.php',
            'stubs/App/templates/_artSlider01Viewer.html',
            'stubs/App/templates/_artSlider01Photo.html',
        ] as $path) {
            self::assertFileExists(dirname(__DIR__, 2) . '/' . $path);
            self::assertSame('resource:artSlider01', ManagedFileRegistry::groupForSource($path));
        }
    }
}
