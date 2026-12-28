<?php
declare(strict_types=1);

use App\Core\Blog\Configuration\BlogConfig;
use App\Core\Blog\Configuration\BlogPublicOrigin;
use App\Core\Blog\Http\BlogSitemapRenderer;
use App\Core\Http\Request;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Routing\ModulePublicRouteDispatcher;
use App\Core\Seo\SitemapEndpoint;
use App\Core\Seo\SitemapPlan;
use App\Core\Seo\SitemapPublication as Maps;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class SitemapPublicationTest extends TestCase
{
    private const HOST = 'https://example.test';
    private string $root;
    private Filesystem $fs;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->root = sys_get_temp_dir() . '/sm-' . bin2hex(random_bytes(6));
        $this->fs->dumpFile($this->root . '/composer.json', '{"name":"test/app","require":{"liquidstack/core":"*"}}');
        $this->fs->dumpFile($this->root . '/App/config/routes/get.php', <<<'PHP'
<?php return ['es'=>[
    '/'=>['content'=>'home'], '/private'=>['content'=>'secret','private'=>true],
    '/hide'=>['content'=>'hidden'], '/visible'=>['content'=>'hidden','translation_key'=>'visible','robots'=>'index,follow']
]];
PHP);
        $this->fs->dumpFile($this->root . '/App/config/languages/hidden/es.json','{"robots":{"content":"noindex,follow"}}');
        $this->fs->dumpFile($this->root . '/public/robots.txt', "User-agent: *\nDisallow: /admin\nSitemap: https://old.test/sitemap.xml\n");
        $this->fs->dumpFile($this->root . '/.env', "RAIZ=" . self::HOST . "\nLANG_DEFAULT=es\nDEV_MODE=0\n");
        $source = dirname(__DIR__,2);
        $this->fs->dumpFile($this->root . '/vendor/autoload.php','<?php require '.var_export($source.'/vendor/autoload.php',true).';');
        $this->fs->copy($source.'/stubs/App/tools/build-sitemap.php',$this->root.'/App/tools/build-sitemap.php');
    }

    protected function tearDown(): void
    {
        $this->fs->remove($this->root);
    }

    private function build(string $config, ?string $expectedError = null): void
    {
        $this->fs->dumpFile($this->root.'/App/config/sitemaps.php', '<?php return ["mode"=>"auto",'.$config.'];');
        $process = new Process([PHP_BINARY, $this->root.'/App/tools/build-sitemap.php'], $this->root);
        $status = $process->run();
        $output = $process->getErrorOutput() . $process->getOutput();
        if ($expectedError === null) {
            self::assertSame(0, $status, $output);
        } else {
            self::assertNotSame(0, $status, $output);
            self::assertStringContainsString($expectedError, $output);
        }
        clearstatcache();
    }

    private function request(string $path, string $method = 'GET', array $vars = [], bool $dev = false)
    {
        $env = ['RAIZ'=>self::HOST, 'DEV_MODE'=>$dev?'1':'0', 'DOCUMENT_ROOT'=>$this->root.'/public'];
        return SitemapEndpoint::dispatch(Request::fromServer(['REQUEST_METHOD'=>$method,'REQUEST_URI'=>$path]+$vars),
            new ModuleRuntimeContext($this->root,$env),ModulePublicRouteDispatcher::forProject($this->root,$env));
    }

    public function testStaticDynamicAndFirstPublicationWithoutBuild(): void
    {
        $this->build('');
        $index = $this->root.'/public/sitemap_index.xml';
        self::assertFileExists($index);
        self::assertSame([self::HOST.'/',self::HOST.'/visible'],Maps::locations(self::HOST,file_get_contents($this->root.'/public/sitemap.xml')));
        $config = <<<'PHP'
'providers'=>['/items.xml'=>static function($ctx) {
    $file = $ctx->projectRoot().'/live';
    if (!is_file($file)) return [];
    return [['path'=>'/product','alternates'=>['es'=>'/product'],'lastmod'=>'2026-01-02']];
}],
'aliases'=>['/legacy.xml'=>'/items.xml','/legacy-index.xml'=>'/sitemap_index.xml']
PHP;
        $this->build($config);
        self::assertFileDoesNotExist($index);
        $robots = file_get_contents($this->root.'/public/robots.txt');
        self::assertStringContainsString('Disallow: /admin',$robots);
        self::assertSame(1,substr_count($robots,'Sitemap:'));
        $this->build($config);
        self::assertSame($robots,file_get_contents($this->root.'/public/robots.txt'));
        $before = $this->request('/sitemap_index.xml');
        self::assertSame(200,$before->status());
        self::assertStringNotContainsString('items.xml',$before->body());
        touch($this->root.'/live');
        $after = $this->request('/sitemap_index.xml');
        self::assertStringContainsString('/items.xml',$after->body());
        self::assertSame($after->body(),$this->request('/legacy-index.xml')->body());
        self::assertSame([], $after->headerValues('Set-Cookie'));
        self::assertSame(304,$this->request('/sitemap_index.xml','GET',['HTTP_IF_NONE_MATCH'=>$after->headers()['ETag']])->status());
        self::assertSame('',$this->request('/legacy.xml','HEAD')->body());
        self::assertSame(405,$this->request('/legacy.xml','POST')->status());
        self::assertSame([self::HOST.'/product'],Maps::locations(self::HOST,$this->request('/legacy.xml')->body()));
        self::assertNull($this->request('/other.xml'));
        self::assertSame(404,$this->request('/sitemap_index.xml','GET',[],true)->status());
        unlink($this->root.'/live');
        self::assertSame($before->body(),$this->request('/sitemap_index.xml')->body());
        $this->build("'publish'=>false");
        self::assertStringNotContainsString('Sitemap:',file_get_contents($this->root.'/public/robots.txt'));
        self::assertSame(404,$this->request('/sitemap_index.xml')->status());
        self::assertSame([],Maps::locations(self::HOST,file_get_contents($this->root.'/public/sitemap.xml')));
    }

    public function testFailedSourceDoesNotSilentlyDisappear(): void
    {
        $this->build("'providers'=>['/catalog.xml'=>static fn()=>throw new RuntimeException('internal')]");
        $response = $this->request('/sitemap_index.xml');
        self::assertSame(503,$response->status());
        self::assertSame('no-store',$response->headers()['Cache-Control']);
        self::assertSame('',$response->body());
    }

    public function testInvalidSettingsNeverPublishOrReplaceThePreviousBuild(): void
    {
        $this->build('');
        $before = file_get_contents($this->root.'/public/sitemap.xml');
        foreach (['publish','snapshot','index_path','providers','aliases','disabled','exclude','omit_paths','additional_paths'] as $key) {
            $this->build("'$key'=>null", 'sitemap.config_invalid');
            self::assertSame($before, file_get_contents($this->root.'/public/sitemap.xml'));
            self::assertSame(503, $this->request('/sitemap_index.xml')->status());
        }
        $this->fs->dumpFile($this->root.'/App/config/sitemaps.php', '<?php return ["mode"=>"autoo"];');
        self::assertSame(503, $this->request('/sitemap_index.xml')->status());
        $this->fs->dumpFile($this->root.'/App/config/sitemaps.php', '<?php return ["index_path"=>"/index.xml"];');
        self::assertNull($this->request('/index.xml'));
    }

    public function testPublicationOffOverridesAnExcludedModule(): void
    {
        $this->fs->dumpFile($this->root.'/App/config/langs.php', "<?php return ['es'];");
        $this->fs->dumpFile($this->root.'/composer.json',
            '{"name":"test/app","require":{"liquidstack/core":"*","liquidstack/blog":"*"}}');
        $this->fs->dumpFile($this->root.'/App/config/modules/blog.php',
            "<?php return ['public_paths'=>['es'=>'/es/noticias'],'sitemap_path'=>'/blog-sitemap.xml'];");
        $this->build("'exclude'=>['blog']");
        self::assertNull($this->request('/blog-sitemap.xml'));
        foreach (["'exclude'=>['blog']", "'aliases'=>['/old.xml'=>'/blog-sitemap.xml']"] as $config) {
            $this->build("'publish'=>false,".$config);
            foreach (['/sitemap_index.xml','/blog-sitemap.xml','/sitemap.xml'] as $path) {
                foreach (['GET','HEAD'] as $method) {
                    $response = $this->request($path, $method);
                    self::assertSame(404, $response->status());
                    self::assertSame('no-store', $response->headers()['Cache-Control']);
                }
            }
        }
        self::assertSame(404, $this->request('/old.xml')->status());
        self::assertStringNotContainsString('Sitemap:', file_get_contents($this->root.'/public/robots.txt'));
        self::assertFileDoesNotExist($this->root.'/public/sitemap_index.xml');
        self::assertSame([], Maps::locations(self::HOST, file_get_contents($this->root.'/public/sitemap.xml')));
    }

    public function testEmptyBlogKeepsActiveChildrenAndCannotProduceAnEmptyIndex(): void
    {
        $empty = (new BlogSitemapRenderer())->render(
            [], BlogConfig::defaults(['es']), BlogPublicOrigin::fromEnvironment(['RAIZ'=>self::HOST])
        );
        $blog = ['/blog-sitemap.xml'=>static fn() => $empty];
        $pages = ['/sitemap.xml'=>static fn() => Maps::collection(self::HOST, [['path'=>'/']])];
        $index = Maps::index(self::HOST, '/sitemap_index.xml', $blog + $pages);
        self::assertStringContainsString(self::HOST.'/sitemap.xml', $index);
        self::assertStringNotContainsString('/blog-sitemap.xml', $index);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('sitemap.no_publishable_routes');
        Maps::index(self::HOST, '/sitemap_index.xml', $blog);
    }

    public function testDistinctRoutesNeverSilentlyOverwriteEachOther(): void
    {
        $this->build('');
        $before = file_get_contents($this->root.'/public/sitemap.xml');
        $this->fs->dumpFile($this->root.'/App/config/routes/get.php', <<<'PHP'
<?php return ['es'=>['/uno'=>['content'=>'page'],'/dos'=>['content'=>'page']]];
PHP);
        $this->build('', 'sitemap.duplicate_translation_key: es /uno and /dos');
        self::assertSame($before, file_get_contents($this->root.'/public/sitemap.xml'));
        $this->fs->dumpFile($this->root.'/App/config/routes/get.php', <<<'PHP'
<?php return ['es'=>['/uno'=>['content'=>'page'],'/dos'=>['content'=>'page','translation_key'=>'second'],
    '/omit'=>['content'=>'page','sitemap'=>false],'/hidden'=>['content'=>'page','noindex'=>true],
    '/admin'=>['content'=>'page','private'=>true], '/blog/{slug}'=>['content'=>'page']],
    'eu'=>['/eu/bat'=>['content'=>'page']]];
PHP);
        $this->build('');
        self::assertSame([self::HOST.'/uno',self::HOST.'/eu/bat',self::HOST.'/dos'],
            Maps::locations(self::HOST, file_get_contents($this->root.'/public/sitemap.xml')));
    }

    public function testDynamicOnlySitePublishesWithoutAStaticChildAndFailsClosedWhenEmpty(): void
    {
        $this->fs->dumpFile($this->root.'/App/config/routes/get.php', <<<'PHP'
<?php return ['es'=>['/admin'=>['content'=>'page','private'=>true],'/'=>['content'=>'hidden']]];
PHP);
        $this->build('', 'sitemap.no_publishable_routes');
        $provider = "'providers'=>['/dynamic.xml'=>static fn()=>[['path'=>'/public']]]";
        $this->build($provider.",'snapshot'=>true");
        $snapshot = file_get_contents($this->root.'/public/sitemap_index.xml');
        self::assertStringContainsString('/dynamic.xml', $snapshot);
        self::assertStringNotContainsString('/sitemap.xml', $snapshot);
        $this->build($provider);
        self::assertFileDoesNotExist($this->root.'/public/sitemap_index.xml');
        self::assertSame([], Maps::locations(self::HOST, file_get_contents($this->root.'/public/sitemap.xml')));
        $index = $this->request('/sitemap_index.xml');
        self::assertSame(200, $index->status());
        self::assertSame($snapshot, $index->body());
        self::assertSame([self::HOST.'/public'], Maps::locations(self::HOST, $this->request('/dynamic.xml')->body()));
        $this->build("'providers'=>['/dynamic.xml'=>static fn()=>[]]");
        $empty = $this->request('/sitemap_index.xml');
        self::assertSame(503, $empty->status());
        self::assertSame('300', $empty->headers()['Retry-After']);
        self::assertSame('no-store', $empty->headers()['Cache-Control']);
    }

    public function testCrossOriginNestedInvalidDuplicateAndAliasesAreRejected(): void
    {
        $valid = Maps::collection(self::HOST,[['path'=>'/item']]);
        foreach (['<sitemapindex/>','<foo/>',str_replace(self::HOST,'https://other.test',$valid),$valid] as $bad) {
            try {
                Maps::index(self::HOST,'/index.xml',['/a.xml'=>fn()=>$valid,'/b.xml'=>fn()=>$bad]);
                self::fail('Unexpected valid inventory');
            } catch (RuntimeException $e) { self::assertStringStartsWith('sitemap.',$e->getMessage()); }
        }
        self::assertSame([],Maps::locations(self::HOST, Maps::filter(self::HOST,$valid,['/item'])));
        $this->expectException(RuntimeException::class);
        SitemapPlan::create(new ModuleRuntimeContext($this->root),['mode'=>'auto','aliases'=>['/cycle.xml'=>'/cycle.xml']]);
    }
}
