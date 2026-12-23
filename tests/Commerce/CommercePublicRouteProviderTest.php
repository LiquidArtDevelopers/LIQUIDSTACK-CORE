<?php

declare(strict_types=1);

namespace Tests\Commerce;

use App\Core\Commerce\Http\CommercePublicMediaRoute;
use App\Core\Modules\Commerce\CommercePublicRouteProvider;
use App\Core\Modules\ModuleRuntimeContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CommercePublicRouteProviderTest extends TestCase
{
    private string $root;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->root = sys_get_temp_dir() . '/ls-commerce-routes-'
            . bin2hex(random_bytes(8));
        $this->filesystem->mkdir($this->root . '/App/config/modules');
        $this->filesystem->dumpFile(
            $this->root . '/App/config/langs.php',
            "<?php return ['es', 'eu'];\n"
        );
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->root);
    }

    public function testPublicPrefixesAreMetadataOnlyAndConfigDriven(): void
    {
        $this->filesystem->dumpFile(
            $this->root . '/App/config/modules/commerce.php',
            <<<'PHP'
<?php
return [
    'public' => ['enabled' => true],
    'public_paths' => [
        'es' => '/es/comercio',
        'eu' => '/eu/merkataritza',
    ],
    'inquiry_paths' => [
        'es' => '/es/comercio/lista-interes',
        'eu' => '/eu/merkataritza/interes-zerrenda',
    ],
    'sitemap_path' => '/commerce-sitemap.xml',
];
PHP
        );
        $context = new ModuleRuntimeContext($this->root);

        self::assertSame(
            [
                '/es/comercio',
                '/eu/merkataritza',
                '/commerce-sitemap.xml',
                '/_liquidstack/commerce/media',
            ],
            CommercePublicRouteProvider::publicRoutePrefixes($context)
        );
        self::assertSame(
            ['/commerce-sitemap.xml'],
            CommercePublicRouteProvider::preBootstrapPublicRoutePaths(
                $context
            )
        );
        self::assertSame(
            ['/_liquidstack/commerce/media'],
            CommercePublicRouteProvider::preBootstrapPublicRoutePrefixes(
                $context
            )
        );
    }

    public function testOptInCatalogShellAndHeadUseNativeProviderWithoutPdoOrPostRedirect(): void
    {
        $this->filesystem->dumpFile($this->root . '/App/config/modules/commerce.php', "<?php return ['public' => ['enabled' => true], 'public_paths' => ['es' => '/es/comercio', 'eu' => '/eu/merkataritza']];");
        $this->filesystem->dumpFile($this->root . '/App/views/commerce.php', '<?php echo "<!DOCTYPE html><h1>Catalog</h1>";');
        $this->filesystem->dumpFile($this->root . '/App/views/commerce-inquiry.php', '<?php echo "<!DOCTYPE html><h1>Inquiry</h1>";');
        $context = new ModuleRuntimeContext($this->root, ['LANG_DEFAULT_PREFIX' => '0', 'URL_TRAILING_SLASH' => '1', 'RAIZ' => 'https://example.test', 'DEV_MODE' => '0']);
        $routes = new \App\Core\Routing\ModulePublicRouteCollection('commerce', CommercePublicRouteProvider::publicRoutePrefixes($context));
        (new CommercePublicRouteProvider())->registerPublicRoutes($routes, $context);
        foreach (['/comercio/', '/eu/merkataritza/', '/comercio/inquiry/'] as $path) {
            $get = $routes->dispatch(\App\Core\Http\Request::fromServer(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $path]));
            self::assertSame(200, $get->status());
            self::assertArrayNotHasKey('Location', $get->headers());
            $head = $routes->dispatch(\App\Core\Http\Request::fromServer(['REQUEST_METHOD' => 'HEAD', 'REQUEST_URI' => $path]));
            self::assertSame(200, $head->status());
            self::assertSame('', $head->body());
            $post = $routes->dispatch(\App\Core\Http\Request::fromServer(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => $path]));
            self::assertSame(405, $post->status());
            self::assertArrayNotHasKey('Location', $post->headers());
        }
    }

    public function testPublicMediaRouteIsFixedAndStrict(): void
    {
        $publicId = '99999999-9999-4999-8999-999999999999';
        $path = CommercePublicMediaRoute::path($publicId, 640);

        self::assertSame(
            '/_liquidstack/commerce/media/' . $publicId . '/640.avif',
            $path
        );
        self::assertSame(
            ['public_id' => $publicId, 'width' => 640],
            CommercePublicMediaRoute::match($path)
        );
        self::assertNull(CommercePublicMediaRoute::match(
            '/_liquidstack/commerce/media/' . $publicId . '/0.avif'
        ));
        self::assertNull(CommercePublicMediaRoute::match(
            '/_liquidstack/commerce/media/not-an-id/640.avif'
        ));
    }
}
