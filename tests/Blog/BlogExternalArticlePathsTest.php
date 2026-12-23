<?php
declare(strict_types=1);
use App\Core\Blog\Configuration\BlogExternalArticlePaths;
use App\Core\Blog\Configuration\BlogCategoryArchiveRoutes;
use App\Core\Blog\Configuration\BlogConfig;
use App\Core\Blog\Configuration\BlogConfigException;
use App\Core\Blog\Http\BlogSitemapRenderer;
use App\Core\Blog\Configuration\BlogPublicOrigin;
use App\Core\Blog\BlogSitemapEntry;
use PHPUnit\Framework\TestCase;

final class BlogExternalArticlePathsTest extends TestCase
{
    public function testRootAndLocalizedPermalinksNeverBecomeSlugsOrRootPrefixes(): void
    {
        $paths = new BlogExternalArticlePaths(['es'=>['internal-id'=>'/historical-public-title/'],'eu'=>['barne'=>'/eu/albistea/']], ['es','eu']);
        $config = new BlogConfig(['es'=>'/blog','eu'=>'/eu/blog'],'/blog-sitemap.xml','ls_blog_','fixture',externalArticlePaths:$paths);
        self::assertSame('/historical-public-title/',$config->articlePath('es','internal-id'));
        self::assertSame('/eu/albistea/',$config->articlePath('eu','barne'));
        self::assertSame('/blog/unmapped',$config->articlePath('es','unmapped'));
        self::assertSame(['/historical-public-title','/eu/albistea'],$paths->prefixes());
        self::assertNull($paths->match('/unknown/'));
        self::assertNull($paths->match('/historical-public-title/child/'));
        self::assertSame('internal-id',$paths->match('/historical-public-title/')['slug']);
    }
    public function testUnsafeRootAndDuplicateUrlsAreRejected(): void
    {
        foreach (['/','//evil.test/post/','/admin/../private/','/post/?x=1','/post/#bad','https://evil.test/p','/post/%2f/private'] as $path) {
            try { new BlogExternalArticlePaths(['es'=>['slug'=>$path]],['es']); self::fail('Unsafe external URL accepted'); }
            catch(BlogConfigException $error) { self::assertSame('config.external_article_paths_invalid',$error->issueCode()); }
        }
        $this->expectException(BlogConfigException::class);
        new BlogExternalArticlePaths(['es'=>['a'=>'/same/','b'=>'/same']],['es']);
    }
    public function testSitemapUsesTheSameExternalUrlsAndPublishedPostIdentity(): void
    {
        $paths=new BlogExternalArticlePaths(['es'=>['internal'=>'/old-url/'],'eu'=>['barne'=>'/eu/zaharra/']],['es','eu']);
        $config=new BlogConfig(['es'=>'/blog','eu'=>'/eu/blog'],'/blog-sitemap.xml','ls_blog_','fixture',externalArticlePaths:$paths);
        $id='aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';$date=new DateTimeImmutable('2026-11-09T10:00:00Z');
        $xml=(new BlogSitemapRenderer())->render([new BlogSitemapEntry('es','internal',$date,$date,$id),new BlogSitemapEntry('eu','barne',$date,$date,$id)],$config,BlogPublicOrigin::fromEnvironment(['RAIZ'=>'https://club.test','URL_TRAILING_SLASH'=>'1']));
        self::assertStringContainsString('https://club.test/old-url/',$xml);
        self::assertStringContainsString('https://club.test/eu/zaharra/',$xml);
        self::assertStringNotContainsString('/blog/internal',$xml);
    }
    public function testCategoryArchivePaginationAndTranslationAreExplicit(): void
    {
        $routes=new BlogCategoryArchiveRoutes([
            ['locale'=>'es','slug'=>'natacion','path'=>'/category/natacion/','pagination_path'=>'/category/natacion/page/{page}/','translation_key'=>'swimming'],
            ['locale'=>'eu','slug'=>'igeriketa','path'=>'/eu/category/igeriketa/','pagination_path'=>'/eu/category/igeriketa/page/{page}/','translation_key'=>'swimming'],
            ['locale'=>'es','slug'=>'tenis','path'=>'/category/tenis/','pagination_path'=>'/category/tenis/page/{page}/'],
        ],['es','eu']);
        $archive=$routes->forPath('es','/category/natacion/page/2/');
        self::assertSame('natacion',$archive['slug']);
        self::assertSame(['es'=>'/category/natacion/','eu'=>'/eu/category/igeriketa/'],$routes->equivalents($archive));
        self::assertSame(['es'=>'/category/tenis/'],$routes->equivalents($routes->forPath('es','/category/tenis/')));
        self::assertNull($routes->forPath('es','/category/natacion/page/00/'));
    }
}
