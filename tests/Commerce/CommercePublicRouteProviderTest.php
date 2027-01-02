<?php

declare(strict_types=1);

namespace Tests\Commerce;

use App\Core\Commerce\Http\CommercePublicMediaRoute;
use App\Core\Http\Request;
use App\Core\Modules\Commerce\CommercePublicRouteProvider;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Routing\ModulePublicRouteDispatcher;
use App\Core\Routing\ModuleRouteDispatcher;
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
            foreach ([$get, $head] as $response) {
                if ($path === '/comercio/inquiry/') {
                    self::assertSame('no-store, no-cache, must-revalidate, max-age=0', $response->headers()['Cache-Control']);
                    self::assertSame('noindex, follow', $response->headers()['X-Robots-Tag']);
                } else {
                    self::assertSame('public, no-cache, must-revalidate', $response->headers()['Cache-Control']);
                    self::assertSame('Cookie', $response->headers()['Vary']);
                    self::assertSame('index, follow', $response->headers()['X-Robots-Tag']);
                }
            }
            $post = $routes->dispatch(\App\Core\Http\Request::fromServer(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => $path]));
            self::assertSame(405, $post->status());
            self::assertArrayNotHasKey('Location', $post->headers());
        }

        $catalog = $routes->dispatch(Request::fromInput(
            ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/comercio/'],
            cookies: ['ls_commerce_basket' => str_repeat('A', 43)]
        ));
        self::assertSame(200, $catalog->status());
        self::assertStringContainsString('no-store', $catalog->headers()['Cache-Control']);
        self::assertSame('Cookie', $catalog->headers()['Vary']);
        self::assertSame('noindex, follow', $catalog->headers()['X-Robots-Tag']);
    }

    public function testInvalidItemPathsFallThroughToProject404WithoutOpeningCatalog(): void
    {
        $this->filesystem->dumpFile(
            $this->root . '/composer.json',
            '{"require":{"liquidstack/commerce":"*"}}'
        );
        $this->filesystem->dumpFile(
            $this->root . '/App/config/langs.php',
            "<?php return ['es', 'eu', 'en', 'fr'];"
        );
        $this->filesystem->dumpFile(
            $this->root . '/App/config/modules/commerce.php',
            <<<'PHP'
<?php
return [
    'public' => ['enabled' => true],
    'public_paths' => [
        'es' => '/productos',
        'eu' => '/eu/produktuak',
        'en' => '/en/products',
        'fr' => '/fr/produits',
    ],
];
PHP
        );
        // A valid product lookup would fail closed in this fixture.
        $dispatcher = ModulePublicRouteDispatcher::forProject(
            $this->root,
            ['DEV_MODE' => '0', 'RAIZ' => 'https://example.test'],
            environmentUsable: false
        );
        foreach (['GET', 'HEAD'] as $method) {
            foreach ([
                '/productos/api/validate-key.php',
                '/eu/produktuak/plataformak/api/validate-key.php',
                '/en/products/tools/image.png',
                '/fr/produits/ancien_slug',
                '/productos/' . str_repeat('a', 1024),
            ] as $path) {
                $request = Request::fromServer([
                    'REQUEST_METHOD' => $method,
                    'REQUEST_URI' => $path,
                ]);
                self::assertTrue($dispatcher->claimsPublicRead($request));
                self::assertNull($dispatcher->dispatch($request), $method . ' ' . $path);
            }

            $valid = Request::fromServer([
                'REQUEST_METHOD' => $method,
                'REQUEST_URI' => '/productos/mesas/mesa-modular',
            ]);
            self::assertSame(503, $dispatcher->dispatch($valid)?->status());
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

    public function testInquiryDoesNotShadowPublicMediaBeforeLegacyBootstrap(): void
    {
        $this->filesystem->dumpFile(
            $this->root . '/composer.json',
            '{"require":{"liquidstack/commerce":"*","liquidstack/webadmin":"*"}}'
        );
        $this->filesystem->dumpFile($this->root . '/App/config/routes/get.php', '<?php return [];');
        $this->filesystem->dumpFile($this->root . '/App/config/modules/commerce.php',
            "<?php return ['public' => ['enabled' => true], 'public_paths' => ['es' => '/es/shop', 'eu' => '/eu/denda']];");
        $env = ['RAIZ' => 'https://example.test', 'DEV_MODE' => '0'];
        $private = ModuleRouteDispatcher::forProject($this->root, $env);
        $public = ModulePublicRouteDispatcher::forProject($this->root, $env);
        $path = CommercePublicMediaRoute::path('99999999-9999-4999-8999-999999999999', 640);
        foreach (['GET', 'HEAD'] as $method) {
            $request = Request::fromServer(['REQUEST_METHOD' => $method, 'REQUEST_URI' => $path]);
            self::assertNull($private->dispatch($request));
            // This project deliberately has no database. A real media path reaches
            // the public runtime and fails closed before touching the legacy site.
            self::assertSame(503, $public->dispatchBeforeLegacy($request)?->status());
            $invalid = Request::fromServer([
                'REQUEST_METHOD' => $method,
                'REQUEST_URI' => CommercePublicMediaRoute::PREFIX . '/unknown/640.avif',
            ]);
            self::assertNull($private->dispatch($invalid));
            $response = $public->dispatchBeforeLegacy($invalid);
            self::assertSame(404, $response?->status());
            self::assertSame('no-store', $response->headers()['Cache-Control']);
            self::assertSame($method === 'HEAD' ? '' : 'Not found', $response->body());
        }
        foreach (['basket/add', 'basket/remove', 'inquiry/submit'] as $action) {
            $url = '/_liquidstack/commerce/' . $action;
            $get = Request::fromServer(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $url]);
            $post = Request::fromServer(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => $url]);
            self::assertSame(405, $private->dispatch($get)?->status());
            self::assertSame(503, $private->dispatch($post)?->status());
            self::assertNull($public->dispatchBeforeLegacy($post));
        }
    }
}
