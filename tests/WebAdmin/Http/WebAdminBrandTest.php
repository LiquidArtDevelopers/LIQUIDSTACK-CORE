<?php

declare(strict_types=1);

use App\Core\WebAdmin\Http\WebAdminBrand;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;
use PHPUnit\Framework\TestCase;

final class WebAdminBrandTest extends TestCase
{
    private string $root;
    private ?string $previousDocumentRoot;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/webadmin-brand-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/App/config', 0700, true);
        mkdir($this->root . '/public/assets/img', 0700, true);
        touch($this->root . '/public/assets/img/brand.svg');
        $this->previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $this->root . '/public';
    }

    protected function tearDown(): void
    {
        if ($this->previousDocumentRoot === null) {
            unset($_SERVER['DOCUMENT_ROOT']);
        } else {
            $_SERVER['DOCUMENT_ROOT'] = $this->previousDocumentRoot;
        }
        $file = $this->root . '/App/config/webadmin-brand.php';
        if (is_file($file)) {
            unlink($file);
        }
        unlink($this->root . '/public/assets/img/brand.svg');
        foreach (['/App/config', '/App', '/public/assets/img', '/public/assets', '/public', ''] as $directory) {
            rmdir($this->root . $directory);
        }
    }

    private function render(array|stdClass|null $config): string
    {
        if ($config !== null) {
            file_put_contents(
                $this->root . '/App/config/webadmin-brand.php',
                '<?php return ' . var_export($config, true) . ';'
            );
        }
        $shell = new WebAdminShellContext('/manage', null, brand: WebAdminBrand::forProject($this->root));

        return (new WebAdminShellRenderer())->render('Resumen', '<h1>Resumen</h1>', $shell);
    }

    public function testConsumerOwnsIdentityAndStackAttributionMovesToFooter(): void
    {
        $html = $this->render(['name' => 'Mi <sitio> & hijos', 'logo' => '/assets/img/brand.svg']);
        self::assertStringContainsString('class="webadminShell-brand" href="/manage"', $html);
        self::assertStringContainsString('src="/assets/img/brand.svg" alt=""', $html);
        self::assertStringContainsString('Mi &lt;sitio&gt; &amp; hijos', $html);
        self::assertStringContainsString('Powered by <strong>LiquidStack</strong>', $html);
        self::assertSame(1, substr_count($html, 'LiquidStack'));
        self::assertStringNotContainsString('Tu espacio de trabajo', $html);
    }

    public function testLogoUsesTheServedDocumentRootInsteadOfAnUnpublishedPublicCopy(): void
    {
        $www = $this->root . '/www';
        mkdir($www . '/assets', 0700, true);
        touch($www . '/assets/live.svg');
        $_SERVER['DOCUMENT_ROOT'] = $www;
        try {
            $html = $this->render(['name' => 'Taller', 'logo' => '/assets/live.svg']);
            self::assertStringContainsString('src="/assets/live.svg" alt=""', $html);
            self::assertStringNotContainsString($www, $html);
            $html = $this->render(['name' => 'Taller', 'logo' => '/assets/img/brand.svg']);
            self::assertStringNotContainsString('<img ', $html);
            self::assertStringContainsString('<span>Taller<small>', $html);
        } finally {
            unlink($www . '/assets/live.svg');
            rmdir($www . '/assets');
            rmdir($www);
        }
    }

    public function testMissingOrInvalidConfigurationUsesDefaultWithoutDoubleAttribution(): void
    {
        foreach ([null, (object) ['name' => 'Taller'], ['name' => '  '], ['logo' => '/assets/img/brand.svg']] as $config) {
            $html = $this->render($config);
            self::assertStringContainsString('<span>LiquidStack<small>', $html);
            self::assertStringNotContainsString('Powered by', $html);
            self::assertStringNotContainsString('<img ', $html);
        }
    }

    public function testUnavailableOrExternalImagesAreNotLoaded(): void
    {
        foreach (['https://example.test/a.png', '//example.test/a.png', '/assets/../a.svg',
                  '/assets/img/missing.svg', '/assets/img/brand.svg?tracking=1'] as $path) {
            $html = $this->render(['name' => 'Taller', 'logo' => $path]);
            self::assertStringNotContainsString('<img ', $html);
            self::assertStringContainsString('<span>Taller<small>', $html);
        }
    }
}
