<?php

declare(strict_types=1);

use App\Core\Blog\Configuration\BlogConfigLoader;
use App\Core\Blog\Configuration\BlogPublicOrigin;
use App\Core\Blog\Routing\BlogPublicationRouteGuard;
use App\Core\Blog\Sitemap\Cache\BlogSitemapCacheIdentity;
use App\Core\Commerce\Configuration\CommerceConfigLoader;
use App\Core\Modules\Blog\BlogPublicRouteProvider;
use App\Core\Modules\Commerce\CommercePublicRouteProvider;
use App\Core\Modules\ModuleRuntimeContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ModulePublicUrlPolicyTest extends TestCase
{
    private string $root;
    private Filesystem $files;
    private const POLICY = ['LANG_DEFAULT_PREFIX' => '0', 'URL_TRAILING_SLASH' => '1'];

    protected function setUp(): void
    {
        $this->files = new Filesystem();
        $this->root = sys_get_temp_dir() . '/ls-public-policy-' . bin2hex(random_bytes(8));
        $this->files->mkdir($this->root . '/App/config/modules');
        $this->files->dumpFile($this->root . '/App/config/langs.php', "<?php return ['es', 'eu'];");
        $this->files->dumpFile($this->root . '/App/config/modules/blog.php', "<?php return ['public_paths' => ['es' => '/es/blog', 'eu' => '/eu/blog']];");
        $this->files->dumpFile($this->root . '/App/config/modules/commerce.php', "<?php return ['public' => ['enabled' => true], 'public_paths' => ['es' => '/es/comercio', 'eu' => '/eu/merkataritza']];");
    }

    protected function tearDown(): void
    {
        $this->files->remove($this->root);
    }

    public function testConfigPolicyIsExplicitAndKeepsOriginalPersistentLookupCandidates(): void
    {
        $legacy = (new BlogConfigLoader())->load($this->root, ['es', 'eu']);
        self::assertSame('/es/blog', $legacy->publicPath('es'));
        self::assertSame('/es/blog/matrix', $legacy->publicUrlPath('/es/blog/matrix'));
        $blog = (new BlogConfigLoader())->load($this->root, ['es', 'eu'], self::POLICY);
        self::assertSame(['es' => '/blog', 'eu' => '/eu/blog'], $blog->publicPaths());
        self::assertSame('/blog/matrix/', $blog->publicUrlPath('/es/blog/matrix'));
        self::assertSame('/blog/page/{page}/', $blog->publicIndex()->paginationPath('es'));
        self::assertSame('/eu/blog/page/2/', $blog->publicIndex()->pathForPage('eu', 2, '/eu/blog'));
        self::assertSame('/blog/', $blog->publicIndex()->pathForPage('es', 1, '/blog'));
        $commerce = (new CommerceConfigLoader())->load($this->root, ['es', 'eu'], self::POLICY);
        self::assertSame('/comercio', $commerce->publicPath('es'));
        self::assertSame('/comercio/inquiry/', $commerce->publicUrlPath($commerce->inquiryPath('es')));
        self::assertSame(['/comercio/mesas/mesa', '/es/comercio/mesas/mesa'], $commerce->storageLookupPaths('/comercio/mesas/mesa/', 'es'));
        self::assertSame('/comercio/?page=2#catalog', $commerce->publicUrlPath('/es/comercio?page=2#catalog'));
        self::assertSame('/_liquidstack/commerce/media/uuid/480.avif', $commerce->publicUrlPath('/_liquidstack/commerce/media/uuid/480.avif'));
    }

    public function testMetadataClaimsTransformOnlyPublicNamespaces(): void
    {
        $context = new ModuleRuntimeContext($this->root, self::POLICY);
        self::assertSame(['/blog', '/eu/blog', '/blog-sitemap.xml', '/_liquidstack/blog-media'], BlogPublicRouteProvider::publicRoutePrefixes($context));
        self::assertSame(['/comercio', '/eu/merkataritza', '/commerce-sitemap.xml', '/_liquidstack/commerce/media'], CommercePublicRouteProvider::publicRoutePrefixes($context));
        self::assertSame(['/blog-sitemap.xml'], BlogPublicRouteProvider::preBootstrapPublicRoutePaths($context));
        self::assertSame(['/commerce-sitemap.xml'], CommercePublicRouteProvider::preBootstrapPublicRoutePaths($context));
    }

    public function testSitemapCacheIdentityCannotReuseLegacySpellingAfterPolicyOptIn(): void
    {
        $origin = BlogPublicOrigin::fromEnvironment([BlogPublicOrigin::ENV => 'https://example.test']);
        $legacy = (new BlogConfigLoader())->load($this->root, ['es', 'eu']);
        $canonical = (new BlogConfigLoader())->load($this->root, ['es', 'eu'], self::POLICY);
        self::assertNotSame(BlogSitemapCacheIdentity::fromContract($legacy, $origin)->hash(), BlogSitemapCacheIdentity::fromContract($canonical, $origin)->hash());
    }

    public function testPublicationGuardChecksCanonicalProjectRouteBeforeAnyPublication(): void
    {
        $this->files->dumpFile($this->root . '/App/config/routes/get.php', "<?php return ['es' => ['/blog/matrix/' => ['view' => 'static.php']]];");
        $this->files->dumpFile($this->root . '/App/config/routes/post.php', "<?php return [];");
        $config = (new BlogConfigLoader())->load($this->root, ['es', 'eu'], self::POLICY);
        try {
            (new BlogPublicationRouteGuard())->assertAvailable($this->root, $config, 'es', 'matrix');
            self::fail('A canonical static route must block publication.');
        } catch (\App\Core\Blog\BlogException $exception) {
            self::assertSame(\App\Core\Blog\BlogException::SLUG_CONFLICT, $exception->issueCode());
        }
    }
}
