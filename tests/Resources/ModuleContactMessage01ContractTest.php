<?php

declare(strict_types=1);

use App\Core\Composer\ManagedFileRegistry;
use App\Core\Support\Paths;
use PHPUnit\Framework\TestCase;

final class ModuleContactMessage01ContractTest extends TestCase
{
    private string $root;
    private array $env;

    protected function setUp(): void
    {
        $this->root = Paths::projectRoot();
        $this->env = $_ENV;
        Paths::setProjectRoot(dirname(__DIR__, 2) . '/stubs');
        $_ENV['DEV_MODE'] = '0';
    }

    protected function tearDown(): void
    {
        Paths::setProjectRoot($this->root);
        $_ENV = $this->env;
    }

    private function catalog(string $locale): array
    {
        $path = Paths::appPath() . "/config/languages/templates/$locale.json";
        $catalog = (array) json_decode(file_get_contents($path), false, 128, JSON_THROW_ON_ERROR);
        return array_filter($catalog, static fn ($key) => str_starts_with($key, 'moduleContactMessage01_00_'), ARRAY_FILTER_USE_KEY);
    }

    public function testPreviewIsLocalizedEditableAndHasNoTransport(): void
    {
        $_ENV['DEV_MODE'] = '1';
        foreach (['es', 'eu', 'en'] as $locale) {
            $catalog = $this->catalog($locale);
            self::assertCount(21, $catalog);
            $html = controller('moduleContactMessage01', 0, [
                'catalog' => $catalog, 'preview' => true, 'phone' => true, 'header_level' => 2,
                'async' => true, 'action' => '/ignored', 'state' => ['csrf' => 'never-render'],
            ]);
            self::assertStringContainsString('method="dialog" data-contact-preview', $html);
            self::assertStringContainsString('<h2 ', $html);
            self::assertStringContainsString('data-contact-preview-status', $html);
            self::assertStringContainsString('data-inline-group', $html);
            self::assertDoesNotMatchRegularExpression('/action=|name="csrf"|never-render|data-contact-async|company_website/', $html);
            foreach ($catalog as $key => $entry) {
                self::assertSame(1, substr_count($html, 'data-lang="' . $key . '"'), $key);
            }
        }
    }

    public function testNativeFallbackEscapesVisitorDataAndScopesLabelsByInstance(): void
    {
        $catalog = [];
        foreach ($this->catalog('eu') as $key => $entry) {
            $catalog[str_replace('_00_', '_09_', $key)] = $entry;
        }
        $catalog['moduleContactMessage01_09_name']->text = '<label>';
        $html = controller('moduleContactMessage01', 9, [
            'catalog' => $catalog, 'header_level' => 4, 'locale' => 'eu', 'action' => '/contact',
            'state' => [
                'csrf' => 'token"', 'status' => 'invalid', 'errors' => ['privacy'],
                'values' => ['name' => '"A & B"', 'message' => '</textarea><script>'],
            ],
            '{id}' => 'ignored', '{submission}' => 'ignored', '{status}' => 'ignored',
        ]);
        self::assertStringContainsString('method="post" action="/contact"', $html);
        self::assertStringContainsString('name="csrf" value="token&quot;"', $html);
        self::assertStringContainsString('name="company_website" value="" hidden', $html);
        self::assertStringContainsString('href="/eu/showroom"', $html);
        self::assertStringContainsString('<h4 ', $html);
        self::assertStringContainsString('&lt;label&gt;', $html);
        self::assertStringContainsString('value="&quot;A &amp; B&quot;"', $html);
        self::assertStringContainsString('&lt;/textarea&gt;&lt;script&gt;', $html);
        self::assertStringContainsString('aria-invalid="true" aria-describedby="moduleContactMessage01-09-privacy-error"', $html);
        self::assertStringContainsString('id="moduleContactMessage01-09-privacy-error"', $html);
        self::assertDoesNotMatchRegularExpression('/ignored|name="phone"|data-contact-async|data-inline-group|<(?:input|textarea)\b[^>]*data-lang=/', $html);
        foreach (['name', 'email', 'message', 'privacy'] as $name) {
            self::assertStringContainsString('id="moduleContactMessage01-09-' . $name . '"', $html);
            self::assertStringContainsString('for="moduleContactMessage01-09-' . $name . '"', $html);
        }
    }

    public function testAsyncIsOptInAndUnsafeDestinationsOrMissingStateFailClosed(): void
    {
        $params = [
            'locale' => 'es', 'action' => '/contact', 'catalog' => $this->catalog('es'),
            'async' => true, 'phone' => true, 'state' => ['csrf' => 'token'],
        ];
        $html = controller('moduleContactMessage01', 0, $params);
        self::assertStringContainsString('data-contact-async', $html);
        self::assertStringContainsString('name="phone" type="tel"', $html);
        self::assertStringContainsString('data-contact-status="uncertain" hidden', $html);
        foreach ([['action' => '//outside.test'], ['action' => '/a/../b'], ['state' => ['csrf' => '']],
            ['locale' => '../es'], ['id' => 'a"'], ['catalog' => []]] as $bad) {
            self::assertSame('', controller('moduleContactMessage01', 0, $bad + $params));
        }
        $params['catalog']['moduleContactMessage01_00_privacy']->href = 'https://outside.test';
        self::assertSame('', controller('moduleContactMessage01', 0, $params));
    }

    public function testShowroomAndSupportFilesHaveOneOwner(): void
    {
        $root = dirname(__DIR__, 2) . '/';
        foreach (['stubs/App/controllers/moduleContactMessage01.php', 'stubs/App/templates/_moduleContactMessage01.html',
            'stubs/App/templates/_moduleContactMessage01Phone.html', 'stubs/App/templates/_moduleContactMessage01Post.html',
            'resources/js/_moduleContactMessage01.js', 'resources/scss/_moduleContactMessage01.scss'] as $source) {
            self::assertFileExists($root . $source);
            self::assertSame('resource:moduleContactMessage01', ManagedFileRegistry::groupForSource($source));
        }
        foreach ([
            'stubs/App/views/showroom/_forms-interactive.php' => "controller('moduleContactMessage01'",
            'src/scss/showroom/forms-interactive.scss' => 'resources/moduleContactMessage01',
            'src/js/showroom/forms-interactive.js' => 'resources/_moduleContactMessage01.js',
        ] as $path => $needle) {
            self::assertSame(1, substr_count(file_get_contents($root . $path), $needle));
        }
    }
}
