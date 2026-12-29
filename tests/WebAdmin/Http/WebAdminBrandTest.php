<?php

declare(strict_types=1);

use App\Core\WebAdmin\Http\WebAdminAuthHtmlRenderer;
use App\Core\WebAdmin\Http\WebAdminBrand;
use App\Core\WebAdmin\Http\WebAdminHtmlRenderer;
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

    private function projectBrand(array|stdClass|null $config): ?WebAdminBrand
    {
        if ($config !== null) {
            file_put_contents(
                $this->root . '/App/config/webadmin-brand.php',
                '<?php return ' . var_export($config, true) . ';'
            );
        }
        return WebAdminBrand::forProject($this->root);
    }

    private function render(array|stdClass|null $config): string
    {
        $shell = new WebAdminShellContext('/manage', null, brand: $this->projectBrand($config));

        return (new WebAdminShellRenderer())->render('Resumen', '<h1>Resumen</h1>', $shell);
    }

    /** @return array<string, string> */
    private function credentialScreens(?array $config): array
    {
        $renderer = new WebAdminHtmlRenderer(
            authRenderer: new WebAdminAuthHtmlRenderer(brand: $this->projectBrand($config))
        );

        return [
            'login' => $renderer->login('/manage', 'csrf', false),
            'forgotPassword' => $renderer->forgotPassword('/manage', 'csrf'),
            'forgotPasswordSent' => $renderer->forgotPasswordSent('/manage'),
            'forgotPasswordUnavailable' => $renderer->forgotPasswordUnavailable('/manage'),
            'invite' => $renderer->credentialAction('/manage', 'invite', 'csrf', false),
            'password_reset' => $renderer->credentialAction('/manage', 'password_reset', 'csrf', false),
            'actionUnavailable' => $renderer->actionUnavailable('/manage'),
        ];
    }

    public function testCredentialScreensUseEscapedConsumerIdentityWithoutLoadingThePublicSite(): void
    {
        $config = ['name' => 'Mi <sitio> & hijos', 'logo' => '/assets/img/brand.svg'];
        foreach ($this->credentialScreens($config) as $screen => $html) {
            self::assertStringContainsString('artAuth02--webadmin', $html, $screen);
            self::assertStringContainsString(
                'class="webadminAccess-studio" role="img" aria-label="Liquid Art Developers"',
                $html,
                $screen
            );
            self::assertMatchesRegularExpression(
                '~<title>[^<]*Mi &lt;sitio&gt; &amp; hijos[^<]*</title>~',
                $html,
                $screen
            );
            self::assertStringNotContainsString('<sitio>', $html, $screen);
            self::assertStringContainsString('src="/assets/img/brand.svg" alt=""', $html, $screen);
            self::assertDoesNotMatchRegularExpression(
                '~<(?:script|link)\b[^>]*\b(?:src|href)="(?!/assets/modules/webadmin/|/favicon\.ico")~i',
                $html,
                $screen
            );
        }
    }

    public function testCredentialScreensFallBackToLiquidStackWithoutConfiguration(): void
    {
        foreach ($this->credentialScreens(null) as $screen => $html) {
            self::assertStringContainsString('artAuth02--webadmin', $html, $screen);
            self::assertStringContainsString('LiquidStack', $html, $screen);
            self::assertStringNotContainsString('<img ', $html, $screen);
        }
    }

    public function testProfilePasswordUsesTheAccessLanguageAndConfiguredAdminPrefix(): void
    {
        $brand = $this->projectBrand(['name' => 'Gure Eskola', 'locale' => 'eu-ES']);
        $html = (new WebAdminAuthHtmlRenderer(brand: $brand))->profilePasswordForm(
            '/kudeatu', 'csrf', 'user&team@example.test', 'wrongPassword'
        );
        self::assertStringContainsString('lang="eu" open', $html);
        self::assertStringContainsString('Aldatu pasahitza', $html);
        self::assertStringContainsString('Oraingo pasahitza ez da zuzena.', $html);
        self::assertStringContainsString('Pasahitz berria', $html);
        self::assertStringContainsString('user&amp;team@example.test', $html);
        self::assertStringContainsString('action="/kudeatu/profile/password"', $html);
        self::assertStringNotContainsString('name="email"', $html);
    }

    public function testBasqueAccessFormsIdentifyTheConfiguredSiteAndPreserveRoutes(): void
    {
        $this->projectBrand(['name' => 'Gure Eskola', 'locale' => 'eu-ES']);
        $renderer = new WebAdminHtmlRenderer(authRenderer: WebAdminAuthHtmlRenderer::forProject(
            $this->root,
            ['RAIZ' => 'https://eskola.example.test/', 'HTTP_HOST' => 'unexpected.example.test']
        ));
        $login = $renderer->login('/kudeatu', 'csrf', true);
        $reset = $renderer->credentialAction('/kudeatu', 'password_reset', 'csrf', true, 'test&test@example.test');
        $activation = $renderer->credentialAction('/kudeatu', 'invite', 'csrf', false);
        $forgot = $renderer->forgotPassword('/kudeatu', 'csrf');
        foreach ([
            $login, $reset, $activation, $forgot, $renderer->actionUnavailable('/kudeatu'),
            $renderer->forgotPasswordSent('/kudeatu'), $renderer->forgotPasswordUnavailable('/kudeatu'),
        ] as $html) {
            self::assertStringContainsString('<html lang="eu">', $html);
            self::assertStringContainsString('Gure Eskola', $html);
            self::assertStringContainsString('>eskola.example.test</bdi>', $html);
            self::assertStringContainsString('Administrazio-panela', $html);
            self::assertStringContainsString('Joan webgunera', $html);
            self::assertStringNotContainsString('unexpected.example.test', $html);
            self::assertStringNotContainsString('contrase&ntilde;a', $html);
            if ($html !== $reset) {
                self::assertStringNotContainsString('webadminAccess-account', $html);
            }
        }
        self::assertStringContainsString('action="/kudeatu/login"', $login);
        self::assertStringContainsString('Hasi saioa', $login);
        self::assertStringContainsString('Helbide elektronikoa', $login);
        self::assertStringContainsString('Sortu edo berreskuratu pasahitza', $login);
        self::assertStringContainsString('lehen pasahitza sortu', $forgot);
        self::assertSame('eu', $renderer->accessLanguage());
        self::assertStringContainsString('Ezin izan da saioa hasi', $login);
        self::assertStringContainsString('data-auth-label-hide="Ezkutatu pasahitza"', $login);
        self::assertStringContainsString('Eskatu jarraibideak', $forgot);
        self::assertStringContainsString('Aktibatu kontua', $activation);
        self::assertStringContainsString('Aukeratu pasahitza', $reset);
        self::assertStringContainsString('Gutxienez 8 karaktere', $reset);
        self::assertStringContainsString('Berretsi pasahitza', $reset);
        self::assertStringContainsString('Gorde pasahitza', $reset);
        self::assertStringContainsString('Kontua <bdi dir="ltr">test&amp;test@example.test</bdi>', $reset);
        self::assertStringNotContainsString('name="email"', $reset);
        self::assertStringContainsString('Kontua aktibatu da', $renderer->loginNotice(true));
        self::assertStringContainsString('Pasahitza aldatu da', $renderer->loginNotice(false));
    }

    public function testCanonicalDomainCanIdentifyAnUnbrandedLoginAndInvalidConfigurationIsNotEchoed(): void
    {
        $login = WebAdminAuthHtmlRenderer::forProject($this->root, ['RAIZ' => 'https://site.example.test:8443'])
            ->login('/manage', 'csrf', false);
        self::assertStringContainsString('<strong>site.example.test:8443</strong>', $login);
        self::assertStringContainsString('<html lang="es">', $login);
        $this->projectBrand(['name' => 'Taller', 'locale' => 'unsupported']);
        $bad = WebAdminAuthHtmlRenderer::forProject($this->root, [
            'RAIZ' => 'https://secret@unexpected.example.test/',
            'HTTP_HOST' => 'unexpected.example.test',
        ])->login('/manage', 'csrf', false);
        self::assertStringContainsString('<html lang="es">', $bad);
        self::assertStringContainsString('<strong>Taller</strong>', $bad);
        self::assertStringNotContainsString('unexpected.example.test', $bad);
        self::assertStringNotContainsString('secret', $bad);
    }

    public function testCredentialScreensKeepTheConsumerNameWhenTheLogoCannotBeServed(): void
    {
        foreach (['https://example.test/a.png', '//example.test/a.png', '/assets/img/missing.svg'] as $path) {
            $config = ['name' => 'Taller', 'logo' => $path];
            foreach ($this->credentialScreens($config) as $screen => $html) {
                self::assertMatchesRegularExpression('~<title>[^<]*Taller[^<]*</title>~', $html, $screen);
                self::assertStringNotContainsString('<img ', $html, $screen);
                self::assertStringNotContainsString($path, $html, $screen);
            }
        }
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
