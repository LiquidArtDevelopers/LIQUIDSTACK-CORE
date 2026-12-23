<?php
declare(strict_types=1);
use App\Core\Http\Request;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicBootstrap;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicMediaDelivery;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicPageBuilder;
use App\Core\WebAdmin\Media\MediaDeletionCandidate;
use App\Core\WebAdmin\Media\MediaFileMetadata;
use App\Core\WebAdmin\Media\MediaFilePayload;
use App\Core\WebAdmin\Media\MediaQuarantineLease;
use App\Core\WebAdmin\Media\MediaStorageInterface;
use App\Core\WebAdmin\Media\MediaStoredVariant;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use PHPUnit\Framework\TestCase;
require_once __DIR__.'/CalendarPublicFixtures.php';

final class CalendarPublicNativeFixtureStorage implements MediaStorageInterface
{
    public int $probes=0;public int $reads=0;public bool $fail=false;
    public function createStagingDirectory():string{throw new LogicException('read only');}
    public function promote(string $stagingDirectory,string $publicId):void{throw new LogicException('read only');}
    public function removeStaging(string $stagingDirectory):void{throw new LogicException('read only');}
    public function removeAsset(string $publicId):void{throw new LogicException('read only');}
    public function quarantine(MediaDeletionCandidate $candidate,string $requestId):MediaQuarantineLease{throw new LogicException('read only');}
    public function storageKey(string $publicId,int $width):string{throw new LogicException('read only');}
    public function probeVerified(MediaStoredVariant $variant):MediaFileMetadata{++$this->probes;if($this->fail)throw new RuntimeException('integrity failure');return new MediaFileMetadata($variant->width(),$variant->height(),$variant->bytes());}
    public function readVerified(MediaStoredVariant $variant):MediaFilePayload{++$this->reads;if($this->fail)throw new RuntimeException('integrity failure');return new MediaFilePayload('verified-avif',$variant->width(),$variant->height());}
    public function diagnostic(?array $knownPublicIds=null):array{throw new LogicException('read only');}
}
final class CalendarPublicHttpMediaTest extends TestCase
{
    private PDO $pdo;private CalendarPublicNativeFixtureStorage $storage;private string $uuid='50000000-0000-4000-8000-000000000001';
    protected function setUp():void
    {
        $this->pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$this->storage=new CalendarPublicNativeFixtureStorage();
        foreach([
            'CREATE TABLE cal_calendar_events(public_id TEXT PRIMARY KEY,featured_media_id TEXT,status TEXT)',
            'CREATE TABLE cal_calendar_locales(event_public_id TEXT,locale TEXT)',
            'CREATE TABLE cal_media_assets(id INTEGER PRIMARY KEY,public_id TEXT)',
            'CREATE TABLE cal_media_variants(asset_id INTEGER,mime TEXT,storage_key TEXT,width INTEGER,height INTEGER,bytes INTEGER,sha256 TEXT)',
            'CREATE TABLE cal_media_quarantines(asset_id INTEGER)',
        ] as $sql)$this->pdo->exec($sql);
        $this->pdo->prepare('INSERT INTO cal_media_assets VALUES(1,?)')->execute([$this->uuid]);
        $this->pdo->prepare('INSERT INTO cal_media_variants VALUES(1,?,?,?,?,?,?)')->execute(['image/avif',$this->uuid.'/640.avif',640,480,strlen('verified-avif'),hash('sha256','verified-avif')]);
        $this->pdo->prepare('INSERT INTO cal_calendar_events VALUES(?,?,?)')->execute(['event-1',$this->uuid,'published']);$this->pdo->exec("INSERT INTO cal_calendar_locales VALUES('event-1','es')");
    }
    private function delivery():CalendarPublicMediaDelivery{return new CalendarPublicMediaDelivery($this->pdo,WebAdminTableNames::fromPdo($this->pdo,'cal_'),$this->storage,calendarPublicNativeFixtureConfig());}
    private function request(string $path,string $method='GET',array $query=[]):Request{return Request::fromInput(['REQUEST_METHOD'=>$method,'REQUEST_URI'=>$path],$query);}
    public function testMediaHeadVerifiesStorageButNeverReadsPayloadAndGetUsesScopedUrl():void
    {
        $media=$this->delivery();$url='/calendar/media/'.$this->uuid.'/640.avif';$head=$media->response($this->request($url,'HEAD'));
        self::assertSame(200,$head->status());self::assertSame('',$head->body());self::assertSame(1,$this->storage->probes);self::assertSame(0,$this->storage->reads);self::assertSame('image/avif',$head->headers()['Content-Type']);
        self::assertSame('verified-avif',$media->response($this->request($url))->body());self::assertSame(1,$this->storage->reads);
        $image=$media->image($this->uuid,'Fotografía confirmada');self::assertSame($url,$image['src']);self::assertSame('Fotografía confirmada',$image['alt']);self::assertArrayNotHasKey('storage_key',$image);
    }
    public function testDraftArchivedUntranslatedAndQuarantinedReferencesNeverExposeMedia():void
    {
        foreach(['draft','archived'] as $status){$this->pdo->prepare('UPDATE cal_calendar_events SET status=?')->execute([$status]);self::assertNull($this->delivery()->image($this->uuid));}
        $this->pdo->exec("UPDATE cal_calendar_events SET status='cancelled'");self::assertNotNull($this->delivery()->image($this->uuid));
        $this->pdo->exec("UPDATE cal_calendar_locales SET locale='fr'");self::assertNull($this->delivery()->image($this->uuid));
        $this->pdo->exec("UPDATE cal_calendar_locales SET locale='es'");$this->pdo->exec('INSERT INTO cal_media_quarantines VALUES(1)');self::assertNull($this->delivery()->image($this->uuid));
    }
    public function testWrongWidthUuidAndIntegrityFailureArePrivate404():void
    {
        $media=$this->delivery();foreach(['/calendar/media/'.$this->uuid.'/999.avif','/calendar/media/not-a-uuid/640.avif','/calendar/media/'.$this->uuid.'/640.avif/../../x'] as $path)self::assertSame(404,$media->response($this->request($path))->status());
        $this->storage->fail=true;$response=$media->response($this->request('/calendar/media/'.$this->uuid.'/640.avif'));self::assertSame(404,$response->status());self::assertSame('Not found',$response->body());self::assertStringNotContainsString($this->uuid,$response->body());
    }
    public function testMissingMediaConfigurationDoesNotBlockTextOnlyCalendarAndBadImagesFailClosed():void
    {
        $attempts=0;$media=new CalendarPublicMediaDelivery($this->pdo,WebAdminTableNames::fromPdo($this->pdo,'cal_'),static function()use(&$attempts):MediaStorageInterface{++$attempts;throw new RuntimeException('webadmin.media.configuration_missing');},calendarPublicNativeFixtureConfig());
        self::assertSame(0,$attempts);$reader=new CalendarPublicNativeFixtureReader([calendarPublicNativeFixtureEvent()]);$builder=new CalendarPublicPageBuilder($reader,calendarPublicNativeFixtureConfig(),new CalendarPublicNativeFixtureClock(),$media->image(...));
        self::assertSame('Evento 1',$builder->event('es','evento-1')->title);self::assertSame(0,$attempts,'No storage config or Imagick is needed without photographs');
        $reader->events[0]['featured_media_id']=$this->uuid;self::assertNull($builder->event('es','evento-1')->event['media']);self::assertGreaterThan(0,$attempts);
        self::assertSame(404,$media->response($this->request('/calendar/media/'.$this->uuid.'/640.avif'))->status());
    }
    public function testHtmlHeadNeverExecutesConsumerViewOrSessionAndGetRendersOnce():void
    {
        $file=tempnam(sys_get_temp_dir(),'calendar-view-');file_put_contents($file,'<?php $GLOBALS["calendar_test_rendered"]=($GLOBALS["calendar_test_rendered"]??0)+1; ?><header><h1><?= htmlspecialchars($calendarPage->title) ?></h1></header><main>Calendario</main>');
        try{
            $config=calendarPublicNativeFixtureConfig(views:['index'=>$file,'event'=>$file]);$reader=new CalendarPublicNativeFixtureReader([calendarPublicNativeFixtureEvent()]);
            $runtime=new CalendarPublicBootstrap($config,new CalendarPublicPageBuilder($reader,$config,new CalendarPublicNativeFixtureClock()),$this->delivery(),new ModuleRuntimeContext(dirname(__DIR__),['RAIZ'=>'http://127.0.0.1:8890','DEV_MODE'=>'1']));
            $head=$runtime->handle($this->request('/eventos/','HEAD'));self::assertSame(200,$head->status());self::assertSame('',$head->body());self::assertSame(0,$GLOBALS['calendar_test_rendered']??0);self::assertSame('no-store, private',$head->headers()['Cache-Control']);self::assertArrayNotHasKey('Set-Cookie',$head->headers());
            $get=$runtime->handle($this->request('/eventos/'));self::assertSame(200,$get->status());self::assertSame(1,$GLOBALS['calendar_test_rendered']);self::assertStringContainsString('<h1>Calendario de eventos</h1>',$get->body());
            self::assertSame(301,$runtime->handle($this->request('/eventos'))->status());self::assertNull($runtime->handle($this->request('/admin')));
            self::assertSame(404,$runtime->handle($this->request('/evento/evento-1/','GET',['occurrence'=>['bad']]))->status());
            self::assertSame(400,$runtime->handle($this->request('/eventos/','GET',['date'=>'2026-02-30']))->status());
        }finally{unlink($file);unset($GLOBALS['calendar_test_rendered']);}
    }
}
