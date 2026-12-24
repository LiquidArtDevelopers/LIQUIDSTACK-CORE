<?php

declare(strict_types=1);

use App\Core\Support\Paths;
use PHPUnit\Framework\TestCase;

final class ModuleReleaseNotice01ContractTest extends TestCase
{
    private string $previousRoot;

    protected function setUp(): void
    {
        $this->previousRoot = Paths::projectRoot();
        Paths::setProjectRoot(dirname(__DIR__, 2) . '/stubs');
    }

    protected function tearDown(): void
    {
        Paths::setProjectRoot($this->previousRoot);
    }

    private function catalog(string $locale): array
    {
        $path = Paths::appPath() . "/config/languages/templates/$locale.json";
        return (array) json_decode(file_get_contents($path), false, 128, JSON_THROW_ON_ERROR);
    }

    public function testOptInOnlyAllowsLocalScriptMarkers(): void
    {
        $catalog = $this->catalog('es');
        self::assertSame('', controller('moduleReleaseNotice01', 0, compact('catalog')));
        foreach (['/../run.js', '//example.org/x.js', '/asset.js?u=test', '/api/notice.php', 'x.js'] as $url) {
            $model = ['version' => 'version1', 'marker' => $url];
            self::assertSame('', controller('moduleReleaseNotice01', 0, compact('catalog', 'model')));
        }
        $model = ['version' => 'v" onload="run"', 'marker' => '/marker.js'];
        self::assertSame('', controller('moduleReleaseNotice01', 0, compact('catalog', 'model')));
    }

    public function testPreviewIsEditableAndCannotPollOrRedirect(): void
    {
        foreach (['es', 'eu', 'en'] as $locale) {
            $catalog = $this->catalog($locale);
            $html = controller('moduleReleaseNotice01', 0, [
                'catalog' => $catalog,
                'preview' => true,
                'header_level' => 3,
                'model' => ['version' => 'version1', 'marker' => '/marker.js'],
            ]);
            self::assertStringContainsString('data-release-launch', $html);
            self::assertStringContainsString('<h3 ', $html);
            self::assertStringNotContainsString('data-release-marker', $html);
            self::assertStringNotContainsString('data-release-version', $html);
            foreach (['title','body','changes','refresh','later','preview'] as $name) {
                self::assertStringContainsString('data-lang="moduleReleaseNotice01_00_'.$name.'"', $html);
            }
        }
    }

    public function testMultipleInstancesOwnTheirTextAndTargets(): void
    {
        $model = ['version' => 'version1', 'marker' => '/assets/marker.js'];
        foreach ([0, 1, 49] as $i) {
            $catalog = [];
            $prefix = sprintf('moduleReleaseNotice01_%02d_', $i);
            foreach (['title','body','changes','refresh','later'] as $name) {
                $catalog[$prefix . $name] = (object) ['text' => '<b>Text</b>'];
            }
            $html = controller('moduleReleaseNotice01', $i, compact('model', 'catalog') + [
                'header_level' => 4, '{id}' => '"><script>', '{marker}' => 'bad',
            ]);
            self::assertStringContainsString('<h4 ', $html);
            self::assertStringContainsString('data-release-marker="/assets/marker.js"', $html);
            self::assertStringContainsString('&lt;b&gt;Text&lt;/b&gt;', $html);
            self::assertStringContainsString(sprintf('id="moduleReleaseNotice01-%02d"', $i), $html);
            self::assertStringNotContainsString('<script>', $html);
            self::assertStringNotContainsString('data-release-launch', $html);
            self::assertStringNotContainsString('{', $html);
        }
    }
}
