<?php
declare(strict_types=1);

use App\Core\Blog\Configuration\BlogConfig;
use App\Core\Blog\Configuration\BlogConfigException;
use App\Core\Blog\Configuration\BlogPublicIndexConfig;
use App\Core\Blog\Configuration\BlogPublicOrigin;
use App\Core\Blog\Configuration\BlogTagArchiveRoutes;
use App\Core\Blog\PublicFeed\BlogPublicArchivePeriodsQuery;
use App\Core\Blog\PublicFeed\BlogPublicArchiveQuery;
use App\Core\Blog\PublicFeed\BlogPublicCatalogQuery;
use App\Core\Blog\PublicFeed\PdoBlogPublicCatalogRepository;
use App\Core\Blog\PublicIndex\BlogPublicIndex;
use App\Core\Blog\PublicIndex\BlogPublicIndexFeedInterface;
use App\Core\Blog\PublicIndex\BlogPublicIndexInput;
use App\Core\Blog\PublicIndex\BlogPublicIndexTextCatalog;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Routing\PublicUrlPolicy;
use PHPUnit\Framework\TestCase;

final class BlogTagArchiveTest extends TestCase
{
    private function route(string $path = '/tag/competition/'): array
    {
        return ['locale'=>'es','slug'=>'competition','path'=>$path,'pagination_path'=>$path.'page/{page}/',
            'title'=>'Competition','page_size'=>5,'allow_empty'=>true,'noindex'=>true,'article_slugs'=>['wp-1','wp-2']];
    }
    public function testAliasesCanShareTagAndRetainDistinctMembershipAndCanonical(): void
    {
        $first=$this->route(); $second=$this->route('/tag/competition-2/'); $second['article_slugs']=['wp-7'];
        $routes=new BlogTagArchiveRoutes([$first,$second],['es','eu']);
        self::assertSame(['wp-7'],$routes->forPath('es','/tag/competition-2/page/2/')['article_slugs']);
        self::assertNull($routes->forPath('eu','/tag/competition-2/'));
        self::assertSame(['es'=>'/tag/competition-2/'],$routes->equivalents($second));
        $config=new BlogPublicIndexConfig(['es'=>'/blog/page/{page}'],tagArchives:$routes);
        self::assertSame(5,$config->pageSizeForBase('es','/tag/competition-2/'));
        self::assertSame('/tag/competition-2/page/3/',$config->pathForPage('es',3,'/tag/competition-2/'));
        self::assertSame(12,$config->pageSizeForBase('es','/blog/'));
    }
    public function testInvalidTagArchiveCannotRegisterPathsOrUnboundedMembership(): void
    {
        foreach ([['path'=>'//bad/'],['slug'=>'bad/path'],['article_slugs'=>['bad/path']],['article_slugs'=>array_fill(0,1001,'wp-1')],['noindex'=>'yes']] as $bad) {
            try { new BlogTagArchiveRoutes([array_replace($this->route(),$bad)],['es']); self::fail(); }
            catch (BlogConfigException $e) { self::assertSame('config.tag_archive_invalid',$e->issueCode()); }
        }
    }
    public function testLoaderOptInPreservesDefaultsAndRejectsPrivateArchiveClaims(): void
    {
        $root=sys_get_temp_dir().'/tag-config-'.bin2hex(random_bytes(8));mkdir($root.'/App/config/modules',0700,true);
        try {
            $loader=new \App\Core\Blog\Configuration\BlogConfigLoader();
            $empty=$loader->load($root,['es']);
            self::assertSame([],$empty->publicIndex()->tagArchives()->toArray());
            self::assertArrayNotHasKey('tag_archives',$empty->publicIndex()->toSafeArray());
            file_put_contents($root.'/App/config/modules/blog.php','<?php return '.var_export(['public_index'=>['tag_archives'=>[$this->route()]]],true).';');
            $configured=$loader->load($root,['es']);
            self::assertSame('competition',$configured->publicIndex()->tagArchives()->forBase('es','/tag/competition/')['slug']);
            $bad=$this->route('/admin/competition/');
            file_put_contents($root.'/App/config/modules/blog.php','<?php return '.var_export(['public_index'=>['tag_archives'=>[$bad]]],true).';');
            try{$loader->load($root,['es']);self::fail();}
            catch(BlogConfigException $e){self::assertSame('config.webadmin_route_collision',$e->issueCode());}
        }finally{unlink($root.'/App/config/modules/blog.php');rmdir($root.'/App/config/modules');rmdir($root.'/App/config');rmdir($root.'/App');rmdir($root);}
    }
    public function testTagIndexUsesNativeQueryPaginationNoindexAndHead(): void
    {
        $route=$this->route(); unset($route['article_slugs']);
        $feed=new TagArchiveFeedFixture();
        for($i=1;$i<=6;$i++)$feed->cards[]=['locale'=>'es','slug'=>'wp-'.$i,'url'=>'/article-'.$i.'/',
            'h1'=>'Article '.$i,'excerpt'=>'Summary','published_at'=>'2026-01-01T00:00:00Z','updated_at'=>'2026-01-02T00:00:00Z'];
        $config=new BlogConfig(['es'=>'/blog','eu'=>'/eu/blog'],'/blog-sitemap.xml','ls_blog_','fixture',
            publicIndex:new BlogPublicIndexConfig(['es'=>'/blog/page/{page}','eu'=>'/eu/blog/page/{page}'],tagArchives:new BlogTagArchiveRoutes([$route],['es','eu'])),
            publicUrlPolicy:new PublicUrlPolicy(['URL_TRAILING_SLASH'=>'1']));
        $index=new BlogPublicIndex($config,BlogPublicOrigin::fromEnvironment(['RAIZ'=>'https://example.test','URL_TRAILING_SLASH'=>'1']),$feed);
        $copy=BlogPublicIndexTextCatalog::fromGlobals([]);
        $input=static fn(string $path,array $params=[],string $method='GET',array $query=[]):BlogPublicIndexInput=>new BlogPublicIndexInput('es',$query,$params,['REQUEST_METHOD'=>$method,'REQUEST_URI'=>$path]);
        $first=$index->resolve($input('/tag/competition/'),$copy)->page();
        self::assertSame(200,$first->statusCode());self::assertSame(5,$first->cardCount());
        self::assertSame(['competition'],$feed->queries[0]->tagSlugs());
        self::assertSame('https://example.test/tag/competition/',$first->canonicalUrl());
        self::assertSame('noindex, follow',$first->robotsDirective());
        self::assertSame('/tag/competition/page/2/#blog-results',$first->nextUrl());
        self::assertSame([],$first->filters());
        $last=$index->resolve($input('/tag/competition/page/2/',['page'=>'2'],'HEAD'),$copy)->page();
        self::assertSame(200,$last->statusCode());self::assertSame(1,$last->cardCount());
        self::assertSame('https://example.test/tag/competition/page/2/',$last->canonicalUrl());
        self::assertSame(404,$index->resolve($input('/tag/competition/page/3/',['page'=>'3']),$copy)->page()->statusCode());
        self::assertSame(404,$index->resolve($input('/tag/unknown/'),$copy)->page()->statusCode());
        self::assertSame(404,$index->resolve($input('/tag/competition/',[],'GET',['category'=>'other']),$copy)->page()->statusCode());
        $feed->cards=[];
        self::assertSame(200,$index->resolve($input('/tag/competition/'),$copy)->page()->statusCode());
        self::assertSame('noindex, follow',$index->resolve($input('/tag/competition/'),$copy)->page()->robotsDirective());
    }
    public function testPdoTagAndAliasPredicatesExcludeDraftOtherLocaleAndUnrelatedMembersWithoutWrites(): void
    {
        $pdo=new PDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$pdo->exec('PRAGMA foreign_keys=ON');
        $pdo->exec('CREATE TABLE tag_posts(id INTEGER PRIMARY KEY); CREATE TABLE tag_post_localizations(id INTEGER PRIMARY KEY,public_id TEXT,post_id INTEGER,locale TEXT,slug TEXT,h1 TEXT,excerpt TEXT,body_text TEXT,status TEXT,published_at TEXT,updated_at TEXT); CREATE TABLE tag_post_categories(post_id INTEGER,category_id INTEGER); CREATE TABLE tag_category_locales(category_id INTEGER,locale TEXT,slug TEXT); CREATE TABLE tag_tags(id INTEGER PRIMARY KEY,locale TEXT,slug TEXT); CREATE TABLE tag_localization_tags(localization_id INTEGER,tag_id INTEGER);');
        $pdo->exec("INSERT INTO tag_tags VALUES(1,'es','competition'),(2,'eu','competition'),(3,'es','other')");
        $insert=$pdo->prepare('INSERT INTO tag_post_localizations VALUES(?,?,?,?,?,?,?,?,?,?,?)');
        foreach([[1,'es','published',1],[2,'es','published',1],[3,'es','draft',1],[4,'eu','published',2],[5,'es','published',3]] as [$id,$locale,$status,$tag]) {
            $pdo->exec('INSERT INTO tag_posts VALUES('.$id.')');
            $insert->execute([$id,'public-'.$id,$id,$locale,'wp-'.$id,'Article '.$id,'Summary','Body',$status,'2026-01-01 00:00:00.000000','2026-01-02 00:00:00.000000']);
            $pdo->exec('INSERT INTO tag_localization_tags VALUES('.$id.','.$tag.')');
        }
        $repository=new PdoBlogPublicCatalogRepository($pdo,MigrationScope::forTablePrefix('blog','tag_'),true);
        $before=$pdo->query('SELECT total_changes()')->fetchColumn();
        $all=$repository->search(new BlogPublicCatalogQuery('es',tagSlugs:['competition']));
        self::assertSame(['wp-1','wp-2'],array_map(static fn($card)=>$card->slug(),$all));
        $alias=$repository->search(new BlogPublicCatalogQuery('es',tagSlugs:['competition'],articleSlugs:['wp-2','wp-3','wp-4']));
        self::assertSame(['wp-2'],array_map(static fn($card)=>$card->slug(),$alias));
        self::assertSame([],$repository->search(new BlogPublicCatalogQuery('es',tagSlugs:['competition'],articleSlugs:[])));
        self::assertSame($before,$pdo->query('SELECT total_changes()')->fetchColumn());
    }
}
final class TagArchiveFeedFixture implements BlogPublicIndexFeedInterface
{
    public array $cards=[];public array $queries=[];
    public function filters(string $locale):array{return [];}
    public function cardsForQuery(BlogPublicCatalogQuery $query):array{$this->queries[]=$query;return array_slice($this->cards,$query->offset(),$query->limit());}
    public function cardsForArchive(BlogPublicArchiveQuery $query):array{return [];}
    public function archivePeriods(BlogPublicArchivePeriodsQuery $query):array{return [];}
}
