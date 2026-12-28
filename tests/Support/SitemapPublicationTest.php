<?php
declare(strict_types=1);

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

    private function build(string $config): void
    {
        $this->fs->dumpFile($this->root.'/App/config/sitemaps.php', '<?php return ["mode"=>"auto",'.$config.'];');
        $process = new Process([PHP_BINARY, $this->root.'/App/tools/build-sitemap.php'], $this->root);
        self::assertSame(0, $process->run(), $process->getErrorOutput());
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
