<?php

declare(strict_types=1);

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\Podcast\PodcastProvider;
use App\Core\Podcast\Podcast;
use App\Core\Podcast\PodcastMediaUsage;
use App\Core\Routing\ModuleRouteCollection;
use App\Core\SchoolPress\SchoolPress;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalogFactory;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationRepository;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationService;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Authorization\WebAdminMutationActorGate;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Http\WebAdminHttpRuntime;
use App\Core\WebAdmin\Http\WebAdminHttpRuntimeFactoryInterface;
use App\Core\WebAdmin\Media\MediaFilePayload;
use App\Core\WebAdmin\Media\MediaImageProcessorInterface;
use App\Core\WebAdmin\Media\MediaService;
use App\Core\WebAdmin\Media\MediaStorageInterface;
use App\Core\WebAdmin\Media\MediaStoredVariant;
use App\Core\WebAdmin\Media\PdoMediaRepository;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Security\SecurityKey;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class PodcastTest extends TestCase
{
    private string $root;
    private ModuleRuntimeContext $ctx;
    private Podcast $app;
    private const ADMIN = ['id'=>'panel', 'role'=>'admin', 'idleSeconds'=>300, 'languages'=>['es','eu']];
    private const STAFF = ['userId'=>'staff', 'actor'=>'teacher', 'csrf'=>'webadmin', 'epoch'=>1, 'idleSeconds'=>300];
    private const PUPIL = ['role'=>'student', 'actor'=>'fox', 'csrf'=>'class', 'studentLanguages'=>['eu'], 'idleSeconds'=>900];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/podcast-test-' . bin2hex(random_bytes(10));
        $project = $this->root . '/project';
        mkdir($project . '/App/config', 0700, true);
        file_put_contents($project . '/composer.json', '{"require":{"liquidstack/podcast":"*"}}');
        file_put_contents($project . '/App/config/podcast.php', "<?php return ['school'=>true, 'title'=>'Irratia'];");
        $this->ctx = new ModuleRuntimeContext($project, [
            'RAIZ'=>'https://example.test', 'LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT'=>$this->root . '/media',
        ]);
        $this->app = new Podcast($this->ctx, '/admin');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    private function installSchool(): SchoolPress
    {
        $identity = ['name'=>'Test', 'shortName'=>'T', 'school'=>'Eskola', 'tagline'=>'Egunkaria', 'theme'=>'baserri'];
        file_put_contents($this->ctx->projectRoot() . '/App/config/schoolpress.php',
            '<?php return ' . var_export(compact('identity'), true) . ';');
        return new SchoolPress($this->ctx);
    }

    private function routes(): ModuleRouteCollection
    {
        $routes = new ModuleRouteCollection();
        $routes->claimPrefix('webadmin', '/admin', static fn() => Podcast::response(404), static fn() => Podcast::response(405));
        (new PodcastProvider())->registerRoutes($routes, $this->ctx);
        return $routes;
    }

    private static function get(string $path = '/podcast/feed', array $params = [], array $headers = []): Request
    {
        return Request::fromInput(['REQUEST_METHOD'=>'GET', 'REQUEST_URI'=>$path, 'HTTPS'=>'on', 'HTTP_HOST'=>'example.test'],
            $params, headers:$headers);
    }

    private function post(array $data, string $csrf = 'webadmin', ?string $audio = null, string $origin = 'https://example.test'): Request
    {
        $server = ['REQUEST_METHOD'=>'POST', 'REQUEST_URI'=>'/admin/schoolpress/api', 'HTTPS'=>'on', 'HTTP_HOST'=>'example.test'];
        $headers = ['X-CSRF'=>$csrf,'Origin'=>$origin];
        $payload = json_encode($data, JSON_THROW_ON_ERROR);
        if ($audio === null) {
            return Request::fromInput($server + ['CONTENT_TYPE'=>'application/json'], ['podcast'=>'1'], headers:$headers, body:$payload);
        }
        $file = $this->root . '/chunk-file';
        file_put_contents($file, $audio);
        clearstatcache();
        return Request::fromInput($server + ['CONTENT_TYPE'=>'multipart/form-data; boundary=example'],
            ['podcast'=>'1'], ['payload'=>$payload], headers:$headers, files:['audio'=>[
                'name'=>'take.wav', 'type'=>'audio/wav', 'size'=>strlen($audio), 'error'=>UPLOAD_ERR_OK, 'tmp_name'=>$file,
            ]]);
    }

    private static function state(Response $response, int $status = 200): array
    {
        self::assertSame($status, $response->status(), substr($response->body(), 0, 100));
        return json_decode($response->body(), true, 32, JSON_THROW_ON_ERROR);
    }

    private static function wav(int $length = 4800): string
    {
        return 'RIFF'.pack('V',$length+36).'WAVEfmt '.pack('VvvVVvv',16,1,1,24000,48000,2,16)
            .'data'.pack('V',$length).str_repeat("\x01\xff",$length/2);
    }

    private static function recording(): array
    {
        return ['op'=>'append', 'id'=>'', 'version'=>0, 'lang'=>'eu', 'cover'=>'mic', 'title'=>'Lehen saioa'];
    }

    public function testTheModuleIsOptionalAndTheStudioRequiresWebAdmin(): void
    {
        $project = $this->ctx->projectRoot();
        $registry = ModuleRegistry::forProject($project);
        self::assertTrue($registry->isEnabled('webadmin'));
        self::assertTrue($registry->isEnabled('podcast'));
        self::assertContains(PodcastProvider::class, array_column($registry->routeProviders(), 'class'));
        self::assertContains(PodcastProvider::class, array_column($registry->webAdminNavigationProviders(), 'class'));
        WebAdminNavigationCatalogFactory::fromRegistry($registry, $this->ctx);
        self::assertFalse(Podcast::inSchool($this->ctx));
        $routes = $this->routes();
        self::assertSame(['/admin/login'], $routes->dispatch(self::get('/admin/podcast'))->headerValues('Location'));
        self::assertSame(401, $routes->dispatch(self::get('/admin/podcast/api'))->status());
        self::assertSame(404, $routes->dispatch(self::get('/podcast/studio',['mode'=>'admin']))->status());
        self::assertSame(404, $routes->dispatch(self::get('/podcast/studio',['mode'=>'student']))->status());
        self::assertStringContainsString('data-school="0"', $routes->dispatch(self::get('/podcast/'))->body());
        self::assertSame(['episodes'=>[]], self::state($routes->dispatch(self::get())));
        foreach (['/podcast/ui/expiry.js','/podcast/ui/studio.js','/podcast/sounds/horn.wav'] as $path) {
            self::assertSame(200, $routes->dispatch(self::get($path))->status(), $path);
        }
        self::assertSame(404, $routes->dispatch(self::get('/podcast/ui/studio.php'))->status());
        self::assertDirectoryDoesNotExist($this->root . '/podcast');
        $this->installSchool();
        self::assertTrue(Podcast::availableFor($this->ctx, 'teacher'));
        self::assertFalse(Podcast::availableFor($this->ctx, 'student'));
        file_put_contents($project . '/composer.json', '{"require":{"liquidstack/webadmin":"*"}}');
        self::assertFalse(Podcast::availableFor($this->ctx, 'teacher'));
        file_put_contents($project . '/composer.json', '{"require":{"liquidstack/podcast":"*"}}');
        unlink($project . '/App/config/podcast.php');
        self::assertNotContains(PodcastProvider::class, array_column(ModuleRegistry::forProject($project)->routeProviders(), 'class'));
        self::assertNull($this->routes()->dispatch(self::get('/podcast/')));
    }

    public function testClassroomUsesActualTeacherSessionAndMediatesPublication(): void
    {
        $school = $this->installSchool();
        $teach = static fn(Request $request): Response => $school->api($request, self::STAFF);
        $pupil = fn(Request $request, array $data = self::PUPIL): Response => Podcast::school($this->ctx, $request, $data, null);
        $get = self::get('/admin/schoolpress/api',['podcast'=>'1']);
        self::assertSame('teacher', self::state($teach($get))['role']);
        self::assertSame(401, $pupil($get, ['role'=>'guest'])->status());
        self::assertSame(403, $pupil($get)->status());
        $open = ['op'=>'enable', 'enabled'=>true];
        self::assertSame(403, $teach($this->post($open, 'bad'))->status());
        self::assertSame(403, $teach($this->post($open, 'webadmin', null, 'https://other.test'))->status());
        self::assertTrue(self::state($teach($this->post($open)))['enabled']);
        self::assertSame(403, $pupil($this->post($open,'class'))->status());
        self::assertSame(422, $pupil($this->post(['lang'=>'es'] + self::recording(),'class',self::wav()))->status());
        $data = self::state($pupil($this->post(self::recording(), 'class', self::wav())));
        self::assertSame('fox', $data['animal']);
        self::assertSame(['eu'], $data['languages']);
        $id = $data['selected'];
        $audio = self::get('/podcast/feed', ['episode'=>$id]);
        self::assertSame(404, $pupil($audio,['actor'=>'owl'] + self::PUPIL)->status());
        self::assertSame([], self::state($teach($get))['episodes']);
        self::assertSame(404, $this->app->reader($audio)->status());
        $change = static fn(string $op, int $version): array => ['op'=>$op, 'id'=>$id, 'version'=>$version];
        self::assertSame(403, $pupil($this->post($change('publish',1), 'class'))->status());
        self::state($pupil($this->post($change('submit',1), 'class')));
        self::assertSame(1, Podcast::store($this->ctx)->reviewCount());
        self::assertSame(409, $teach($this->post($change('publish',1)))->status());
        self::state($teach($this->post($change('return',2) + ['note'=>'Aldatu'])));
        self::state($pupil($this->post($change('submit',3), 'class')));
        self::state($teach($this->post($change('publish',4))));
        self::assertSame(0, Podcast::store($this->ctx)->reviewCount());
        $feed = self::state($this->app->reader(self::get()));
        self::assertSame($id, $feed['episodes'][0]['id']);
        self::assertSame([], array_intersect(['owner','role','takes','note','version','status'], array_keys($feed['episodes'][0])));
        self::assertSame(self::wav(), $this->app->reader($audio)->body());
        self::assertSame(404, $this->app->reader(self::get('/podcast/feed', ['episode'=>$id,'take'=>$data['episodes'][0]['takes'][0]['id']]))->status());
        self::state($teach($this->post($change('withdraw',5))));
        self::assertSame(404, $this->app->reader($audio)->status());
        self::state($teach($this->post($change('delete',6))));
        self::assertSame([], self::state($pupil($get))['episodes']);
        self::state($teach($this->post(['op'=>'enable', 'enabled'=>false])));
        self::assertSame(403, $pupil($get)->status());
    }

    public function testIndependentChunkedRecordingAndHttpPlayback(): void
    {
        $admin = fn(Request $request) => $this->app->api($request, self::ADMIN, 'webadmin');
        self::assertSame(403, $admin($this->post(['op'=>'enable','enabled'=>true]))->status());
        $pcm = self::wav(1056000);
        $part = self::recording() + ['upload'=>str_repeat('a',32), 'size'=>strlen($pcm)];
        $first = $this->post($part + ['offset'=>0], 'webadmin', substr($pcm, 0, 1048576));
        self::assertSame(1048576, self::state($admin($first))['next']);
        self::assertSame([], self::state($admin(self::get()))['episodes']);
        $last = $this->post($part + ['offset'=>1048576], 'webadmin', substr($pcm, 1048576));
        self::assertSame(409, $this->app->api($last,['id'=>'other'] + self::ADMIN,'webadmin')->status());
        $state = self::state($admin($last));
        $id = $state['selected'];
        self::assertCount(1, $state['episodes'][0]['takes']);
        self::state($admin($this->post(['op'=>'publish','id'=>$id,'version'=>1])));
        self::assertSame($pcm, $this->app->reader(self::get('/podcast/feed', ['episode'=>$id]))->body());
        $range = fn(string $range) => $this->app->reader(self::get('/podcast/feed', ['episode'=>$id], ['Range'=>$range]));
        self::assertSame(206, $range('bytes=0-43')->status());
        self::assertSame(substr($pcm,0,44), $range('bytes=0-43')->body());
        self::assertSame('bytes 0-43/'.strlen($pcm), $range('bytes=0-43')->headerValues('Content-Range')[0]);
        self::assertSame(substr($pcm,-60), $range('bytes=-60')->body());
        self::assertSame(substr($pcm, 1048570, 20), $range('bytes=1048570-1048589')->body());
        self::assertSame(substr($pcm, 1048576, 40), $range('bytes=1048576-1048615')->body());
        self::assertSame(substr($pcm, 29, 48), $range('bytes=29-76')->body());
        self::assertSame(416, $range('bytes=9999999-')->status());
        self::assertSame([], (new PodcastMediaUsage($this->ctx))->usedPublicIds(['unknown']));
    }

    public function testReorderRemoveAndPlayAcrossTakeBoundaries(): void
    {
        $admin = fn(Request $request) => $this->app->api($request, self::ADMIN, 'webadmin');
        $one = self::wav(10);
        $two = substr(self::wav(6),0,44) . '123456';
        $first = self::state($admin($this->post(self::recording(),'webadmin',$one)));
        $id = $first['selected'];
        $second = self::state($admin($this->post(['id'=>$id,'version'=>1]+self::recording(),'webadmin',$two)));
        $takes = array_column($second['episodes'][0]['takes'],'id');
        $save = ['op'=>'save','id'=>$id,'version'=>2,'takes'=>array_reverse($takes)] + self::recording();
        $invalid = ['takes'=>[$takes[0],$takes[0]]] + $save;
        self::assertSame(422, $admin($this->post($invalid))->status());
        self::state($admin($this->post($save)));
        $range = self::get('/admin/podcast/api',['episode'=>$id],['Range'=>'bytes=47-52']);
        self::assertSame('456' . substr($one,44,3), $admin($range)->body());
        self::state($admin($this->post(['version'=>3,'takes'=>[$takes[1]]] + $save)));
        self::assertSame($two, $admin(self::get('/admin/podcast/api',['episode'=>$id]))->body());
        self::assertSame(404, $admin(self::get('/admin/podcast/api',['episode'=>$id,'take'=>$takes[0]]))->status());
    }

    public function testWebAdminSessionAndCustomRouteAreVerifiedForEveryOperation(): void
    {
        require_once dirname(__DIR__) . '/WebAdmin/Forms/FormsFixture.php';
        $fixture = new FormsFixture();
        $config = WebAdminConfig::defaults()->withBasePath('/panel');
        $file = $this->ctx->projectRoot() . '/' . WebAdminConfig::PROJECT_CONFIG_PATH;
        mkdir(dirname($file), 0700, true);
        file_put_contents($file, "<?php return ['path'=>'/panel'];");
        $tables = WebAdminTableNames::fromPdo($fixture->pdo, 'wa_');
        $auth = new WebAdminAuthenticationService(new WebAdminAuthenticationRepository($fixture->pdo, $tables),
            $config, $fixture->securityKey, $fixture->clock, new RandomUuidV4Generator());
        $access = new WebAdminAuthorizationService($fixture->pdo, $tables, $fixture->clock);
        $admin = $this->createStub(WebAdminHttpRuntimeFactoryInterface::class);
        $admin->method('create')->willReturn(new WebAdminHttpRuntime($config, $auth, $access));

        $routes = new ModuleRouteCollection();
        $routes->claimPrefix('webadmin', '/panel', static fn() => Podcast::response(404), static fn() => Podcast::response(405));
        (new PodcastProvider($admin))->registerRoutes($routes, $this->ctx);
        $get = static fn(string $path) => $routes->dispatch(Request::fromInput(
            ['REQUEST_METHOD'=>'GET', 'REQUEST_URI'=>$path, 'HTTPS'=>'on'],
            cookies:[$config->cookieName()=>$fixture->sid], headers:['Host'=>'example.test']
        ));
        self::assertStringContainsString('data-base="/panel"', $get('/panel/podcast')->body());
        $session = self::state($get('/panel/podcast/api'));
        self::assertSame('admin', $session['role']);
        self::assertSame($fixture->csrf, $session['csrf']);
        $fixture->pdo->exec('DELETE FROM wa_sessions');
        self::assertSame(401, $get('/panel/podcast/api')->status());
    }

    private function catalog(array $ids): Closure
    {
        $db = new PDO('sqlite::memory:');
        $db->exec('PRAGMA foreign_keys=ON');
        $tables = WebAdminTableNames::fromPdo($db, 'ls_webadmin_');
        $db->exec('CREATE TABLE ls_webadmin_media_assets (id INTEGER PRIMARY KEY, public_id TEXT, label TEXT,
            source_width INTEGER, source_height INTEGER, created_at TEXT);
            CREATE TABLE ls_webadmin_media_variants (asset_id INTEGER, width INTEGER, height INTEGER, bytes INTEGER, mime TEXT, storage_key TEXT, sha256 TEXT, created_at TEXT);
            CREATE TABLE ls_webadmin_media_quarantines (asset_id INTEGER)');
        foreach ($ids as $i=>$uuid) {
            $id = $i + 1;
            $db->prepare('INSERT INTO ls_webadmin_media_assets VALUES (?,?,?,?,?,?)')
                ->execute([$id,$uuid,'Library-only name',1280,300,'2026-01-03 00:01:00.000000']);
            foreach ([480, 1280] as $width) {
                $db->prepare('INSERT INTO ls_webadmin_media_variants VALUES (?,?,?,?,?,?,?,?)')
                    ->execute([$id,$width,300,9,'image/avif',"de/$uuid/$width.avif",str_repeat('a',64),'2026-01-03 00:01:00.000000']);
            }
        }
        $storage = $this->createStub(MediaStorageInterface::class);
        $storage->method('readVerified')->willReturnCallback(static fn(MediaStoredVariant $variant) =>
            new MediaFilePayload('avif:' . $variant->width(), $variant->width(), $variant->height()));
        $key = SecurityKey::fromRawBytes(random_bytes(32));
        $service = new MediaService(
            new PdoMediaRepository($db, $tables, true), $storage,
            $this->createStub(MediaImageProcessorInterface::class),
            new WebAdminMutationActorGate($db, $tables, WebAdminConfig::defaults(), $key), $key
        );

        return static fn(): MediaService => $service;
    }

    public function testIndependentCatalogueIsPagedPrivateAndUsageProtected(): void
    {
        $ids = array_map(static fn(int $i): string => sprintf('dee5cd65-48fe-4198-98cb-40de1ffe%04d',$i), range(1,25));
        $catalog = $this->catalog($ids);
        $app = new Podcast($this->ctx, '/admin', $catalog);
        $api = static fn(Request $request, bool $canView = true): Response => $app->api($request, self::ADMIN + ['media'=>$canView], 'webadmin');
        self::assertSame([], self::state($api(self::get(),false))['album']);
        $first = self::state($api(self::get()));
        self::assertTrue($first['moreCovers']);
        self::assertCount(24,$first['album']);
        $second = self::state($api(self::get('/admin/podcast/api',['coversPage'=>'2'])));
        self::assertFalse($second['moreCovers']);
        $cover = 'media:' . $ids[0];
        self::assertSame([$cover],array_keys($second['album']));
        $public = self::get('/podcast/feed',['cover'=>$cover]);
        self::assertSame(404, $app->reader($public)->status());
        self::assertSame(404, $api($public,false)->status());
        self::assertSame('avif:480', $api($public)->body());
        $request = $this->post(['cover'=>$cover] + self::recording(), 'webadmin', self::wav());
        self::assertSame(422, $api($request,false)->status());
        $episode = self::state($api($request));
        self::assertSame([$ids[0]], (new PodcastMediaUsage($this->ctx))->usedPublicIds($ids));
        self::assertSame(404, $app->reader($public)->status());
        self::state($api($this->post(['op'=>'publish','id'=>$episode['selected'],'version'=>1])));
        self::assertSame('avif:480', $app->reader($public)->body());
        self::assertStringNotContainsString('Library-only name', $app->reader(self::get())->body());
    }

    public function testRevocationAndReselectionDoNotRepublishPreviouslyGrantedPhotos(): void
    {
        $this->installSchool();
        $uuid = 'dee5cd65-48fe-4198-98cb-40de1ffe08aa';
        $media = $this->catalog([$uuid]);
        $room = new SchoolPress($this->ctx, $media);
        $app = new Podcast($this->ctx, '/admin', $media);
        $staff = self::STAFF + ['canManagePhotos'=>true];
        $photo = ['key'=>'media:' . $uuid, 'title'=>'Zubia', 'alt'=>'Egurrezko zubia'];
        $select = static function (array $photos, int $revision) use ($room,$staff): void {
            $request = Request::fromInput(['REQUEST_METHOD'=>'POST','REQUEST_URI'=>'/admin/schoolpress/api'],
                headers:['origin'=>'https://example.test', 'X-CSRF'=>'webadmin', 'Content-Type'=>'application/json'],
                body:json_encode(['action'=>'photos','photos'=>$photos,'photosRevision'=>$revision], JSON_THROW_ON_ERROR));
            self::state($room->api($request, $staff));
        };
        $select([$photo],0);
        $request = self::get('/admin/schoolpress/api', ['podcast'=>'1']);
        $album = self::state($room->api($request,$staff))['album'];
        $cover = array_key_first($album);
        self::assertSame('Zubia', $album[$cover]);
        self::assertStringNotContainsString($uuid, $cover);
        $public = self::get('/podcast/feed', ['cover'=>$cover]);
        self::assertSame(404, $app->reader($public)->status());
        $episode = self::state($room->api($this->post(['cover'=>$cover] + self::recording(), 'webadmin', self::wav()),$staff));
        self::state($room->api($this->post(['op'=>'publish','id'=>$episode['selected'],'version'=>1]),$staff));
        self::assertSame('avif:480', $app->reader($public)->body());
        self::assertCount(1, self::state($app->reader(self::get()))['episodes']);
        $select([],1);
        self::assertSame(404, $app->reader($public)->status());
        $select([$photo],2);
        self::assertNotSame($cover, array_key_first(self::state($room->api($request,$staff))['album']));
        self::assertSame([], self::state($app->reader(self::get()))['episodes']);
        self::assertSame(404, $app->reader(self::get('/podcast/feed',['episode'=>$episode['selected']]))->status());
        self::assertSame(404, $app->reader($public)->status());
    }
}
