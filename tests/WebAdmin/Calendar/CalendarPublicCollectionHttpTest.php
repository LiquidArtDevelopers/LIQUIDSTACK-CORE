<?php
declare(strict_types=1);
use App\Core\Http\Request;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Calendar\Public\{CalendarPublicBootstrap,CalendarPublicCollectionRegistry,CalendarPublicConfig,CalendarPublicMediaDelivery,CalendarPublicPageBuilder};
use PHPUnit\Framework\TestCase;
require_once __DIR__.'/CalendarPublicCollectionFixtures.php';

/** Array reader + injected native view, no SQL/session/app environment. */
final class CalendarPublicCollectionHttpTest extends TestCase
{
    private string $root;
    protected function setUp():void
    {
        $this->root=sys_get_temp_dir().'/calendar-collection-http-'.bin2hex(random_bytes(6));mkdir($this->root);
        file_put_contents($this->root.'/index.php','<?php echo "<!doctype html><html lang=\"".$calendarPage->locale."\"><head><link rel=\"canonical\" href=\"".$calendarPage->canonicalPath."\"></head><body><section id=\"calendario-".$calendarPage->data["collection"]["key"]."-80\" data-calendar-region></section></body></html>";');
    }
    protected function tearDown():void{unlink($this->root.'/index.php');rmdir($this->root);}
    private function runtime():CalendarPublicBootstrap
    {
        $config=new CalendarPublicConfig(true,['es'=>['index'=>'/eventos/','event'=>'/evento/{slug}/','collection'=>'/eventos/coleccion/{slug}/']],'Europe/Madrid',views:['index'=>$this->root.'/index.php']);
        $reader=new CalendarPublicCollectionFixtureReader([calendarCollectionFixtureEvent()],calendarCollectionFixtureCategories());
        $definition=calendarCollectionFixtureDefinition();
        $registry=new CalendarPublicCollectionRegistry(['registered'=>['paths'=>$definition->paths,'content'=>$definition->content,'category_slugs'=>$definition->categorySlugs,'copy_keys'=>$definition->copyKeys]]);
        // Media is never invoked for an HTML collection; no PDO or filesystem
        // storage needs to be constructed merely to test the transport adapter.
        $media=(new ReflectionClass(CalendarPublicMediaDelivery::class))->newInstanceWithoutConstructor();
        return new CalendarPublicBootstrap($config,new CalendarPublicPageBuilder($reader,$config,new CalendarPublicNativeFixtureClock()),$media,new ModuleRuntimeContext($this->root,['RAIZ'=>'https://calendar.example','DEV_MODE'=>false]),$registry);
    }
    private function request(string $key='registered',array $query=[],string $method='GET'):Request { return Request::fromInput(['REQUEST_METHOD'=>$method,'REQUEST_URI'=>'/eventos/coleccion/'.$key.'/','HTTP_HOST'=>'calendar.example'], $query); }
    public function testCollectionUsesNativeRenderSecurityAndNoindexWhileCanonicalRemainsStatic():void
    {
        $response=$this->runtime()->handle($this->request(query:['date'=>'2026-11-11']));self::assertSame(200,$response->status());self::assertSame(['noindex, nofollow'],$response->headerValues('X-Robots-Tag'));self::assertSame(['no-store, private'],$response->headerValues('Cache-Control'));self::assertStringContainsString('href="/seccion/"',$response->body());self::assertStringContainsString('data-calendar-region',$response->body());
        $head=$this->runtime()->handle($this->request(query:['date'=>'2026-11-11'],method:'HEAD'));self::assertSame(200,$head->status());self::assertSame('',$head->body());
    }
    public function testUnknownCollectionsAndOutOfScopeOrMalformedFiltersFailClosed():void
    {
        self::assertSame(404,$this->runtime()->handle($this->request('not-registered'))->status());
        self::assertSame(400,$this->runtime()->handle($this->request(query:['category'=>'outside']))->status());
        self::assertSame(400,$this->runtime()->handle($this->request(query:['category'=>['first']]))->status());
        self::assertSame(400,$this->runtime()->handle($this->request(query:['date'=>'2026-02-30']))->status());
        self::assertSame(405,$this->runtime()->handle($this->request(method:'POST'))->status());
    }
}
