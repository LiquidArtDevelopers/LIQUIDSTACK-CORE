<?php

declare(strict_types=1);

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\WebAdmin\SchoolPressProvider;
use App\Core\Routing\ModuleRouteCollection;
use App\Core\SchoolPress\Classroom;
use App\Core\SchoolPress\RequestError;
use App\Core\SchoolPress\SchoolPress;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationRepository;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationService;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Authorization\WebAdminMutationActorGate;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Http\WebAdminHttpRuntime;
use App\Core\WebAdmin\Http\WebAdminHttpRuntimeFactoryInterface;
use App\Core\WebAdmin\Media\Http\WebAdminMediaHttpRuntime;
use App\Core\WebAdmin\Media\Http\WebAdminMediaHttpRuntimeFactoryInterface;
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

final class SchoolPressPhotosTest extends TestCase
{
    private const ONE = 'dee5cd65-48fe-4198-98cb-40de1ffe08aa';
    private const TWO = 'dee5cd65-48fe-4198-98cb-40de1ffe08bb';
    private const PHOTO = ['key'=>'media:' . self::ONE, 'title'=>'Zubia', 'alt'=>'Egurrezko zubia'];
    private const OTHER = ['key'=>'media:' . self::TWO, 'title'=>'Ibaia', 'alt'=>'Ur urdina'];
    private const STORY = [
        'id'=>'','version'=>0,'kind'=>'news','title'=>'Gaur','lead'=>'Hasiera',
        'body'=>'A','image'=>'media:' . self::ONE,'fastener'=>'tape',
    ];
    private const ADMIN = ['actor'=>'teacher','epoch'=>1,'csrf'=>'demo','canManagePhotos'=>true,'idleSeconds'=>300];
    private array $teacher = self::ADMIN;
    private array $pupil = [];
    private string $root;
    private PDO $db;
    private Classroom $staff;
    private Classroom $room;
    private SchoolPress $press;
    private ModuleRuntimeContext $context;
    private MediaService $media;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/schoolpress-photos-' . bin2hex(random_bytes(10));
        $project = $this->root . '/project';
        mkdir($project . '/App/config', 0700, true);
        $dir = $this->root . '/schoolpress';
        mkdir($dir, 0700);
        $identity = ['name'=>'Test', 'shortName'=>'T', 'school'=>'Eskola', 'tagline'=>'Egunkaria', 'theme'=>'baserri'];
        file_put_contents($project . '/App/config/schoolpress.php', '<?php return ' . var_export(compact('identity'), true) . ';');
        $context = new ModuleRuntimeContext($project, [
            'RAIZ'=>'https://example.test', 'LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT'=>$this->root . '/media',
        ]);
        $this->db = new PDO('sqlite::memory:');
        $this->db->exec('PRAGMA foreign_keys=ON');
        $tables = WebAdminTableNames::fromPdo($this->db, 'ls_webadmin_');
        $this->db->exec('CREATE TABLE ls_webadmin_media_assets (id INTEGER PRIMARY KEY, public_id TEXT, label TEXT);
            CREATE TABLE ls_webadmin_media_variants (asset_id INTEGER, width INTEGER, height INTEGER, bytes INTEGER, mime TEXT, storage_key TEXT, sha256 TEXT);
            CREATE TABLE ls_webadmin_media_quarantines (asset_id INTEGER)');
        foreach ([1=>self::ONE, 2=>self::TWO] as $id=>$uuid) {
            $this->db->prepare('INSERT INTO ls_webadmin_media_assets VALUES (?,?,?)')->execute([$id,$uuid,'Library-only name']);
            foreach ([480, 1280] as $width) {
                $this->db->prepare('INSERT INTO ls_webadmin_media_variants VALUES (?,?,?,?,?,?,?)')
                    ->execute([$id,$width,300,9,'image/avif','never-expose-me',str_repeat('a',64)]);
            }
        }
        $storage = $this->createStub(MediaStorageInterface::class);
        $storage->method('readVerified')->willReturnCallback(static fn(MediaStoredVariant $variant) =>
            new MediaFilePayload('avif:' . $variant->width(), $variant->width(), $variant->height()));
        $key = SecurityKey::fromRawBytes(random_bytes(32));
        $service = new MediaService(
            new PdoMediaRepository($this->db, $tables, true), $storage,
            $this->createStub(MediaImageProcessorInterface::class),
            new WebAdminMutationActorGate($this->db, $tables, WebAdminConfig::defaults(), $key), $key
        );
        $this->context = $context;
        $this->media = $service;
        $media = static fn(): MediaService => $service;
        $this->press = new SchoolPress($context, $media);
        $this->room = new Classroom($dir, $identity, media: $media);
        $this->staff = new Classroom($dir, $identity, self::ADMIN, $media);
        $this->teach(['action'=>'access','open'=>true]);
        $login = ['id'=>'fox','password'=>'1379'];
        $this->teach(['action'=>'profile','enabled'=>true,'layoutAllowed'=>true] + $login);
        $guest = $this->room->request($this->pupil);
        self::assertArrayNotHasKey('photos', $guest);
        $this->write(['action'=>'login'] + $login);
    }

    protected function tearDown(): void
    {
        unset($this->staff, $this->room, $this->press);
        (new Filesystem())->remove($this->root);
    }

    private function teach(array $post): array
    {
        return $this->staff->request($this->teacher, $post, $this->teacher['csrf']);
    }

    private function write(array $post): array
    {
        return $this->room->request($this->pupil, $post, $this->pupil['csrf']);
    }

    private function album(array $photos, int $revision = 0): array
    {
        return ['action'=>'photos','photos'=>$photos,'photosRevision'=>$revision];
    }

    private function denied(callable $run, int $code): void
    {
        try {
            $run();
            self::fail('Unexpected permission');
        } catch (RequestError $error) {
            self::assertSame($code, $error->getCode());
        }
    }

    private function get(string $path, array $query = []): Request
    {
        return Request::fromInput(['REQUEST_METHOD'=>'GET','REQUEST_URI'=>$path], $query);
    }

    private static function routes(SchoolPressProvider $provider, ModuleRuntimeContext $context): ModuleRouteCollection
    {
        $routes = new ModuleRouteCollection();
        $routes->claimPrefix('webadmin', '/panel', static fn() => SchoolPress::response(404),
            static fn() => SchoolPress::response(405));
        $provider->registerRoutes($routes, $context);
        return $routes;
    }

    public function testWithoutSchoolPressNeitherClassroomNorPhotoEndpointsAreInstalled(): void
    {
        $admin = $this->createMock(WebAdminHttpRuntimeFactoryInterface::class);
        $media = $this->createMock(WebAdminMediaHttpRuntimeFactoryInterface::class);
        $admin->expects(self::never())->method('create');
        $media->expects(self::never())->method('create');
        $project = $this->root . '/plain';
        mkdir($project . '/App/config/modules', 0700, true);
        file_put_contents($project . '/' . WebAdminConfig::PROJECT_CONFIG_PATH, "<?php return ['path'=>'/panel'];");
        $routes = self::routes(new SchoolPressProvider($admin, media: $media),
            new ModuleRuntimeContext($project, $this->context->environment()));
        self::assertSame(404, $routes->dispatch($this->get('/panel/schoolpress/api'))->status());
        self::assertNull($routes->dispatch($this->get('/egunkaria/ikasleak/api')));
        self::assertNull($routes->dispatch($this->get('/egunkaria/irudia/' . self::ONE)));
    }

    /** Keep native session state local, including when SQLite was loaded by a CLI -d option. */
    public function testProviderChecksTheLiveMediaCapabilityAndKeepsPupilAndStaffSessionsSeparate(): void
    {
        self::assertSame(PHP_SESSION_NONE, session_status());
        $cookies = $_COOKIE;
        $session = $_SESSION ?? null;
        $id = session_id();
        $settings = ini_get_all('session', false);
        try {
            session_id('');
            $this->exercisePhotoRoutes();
        } finally {
            if (session_status() === PHP_SESSION_ACTIVE) session_abort();
            $_COOKIE = $cookies;
            if ($session === null) unset($_SESSION);
            else $_SESSION = $session;
            session_id($id);
            foreach ($settings as $option => $value) {
                if (ini_get($option) !== $value) ini_set($option, $value);
            }
        }
    }

    private function exercisePhotoRoutes(): void
    {
        require_once dirname(__DIR__) . '/WebAdmin/Forms/FormsFixture.php';
        $fixture = new FormsFixture();
        $config = WebAdminConfig::defaults()->withBasePath('/panel');
        $file = $this->context->projectRoot() . '/' . WebAdminConfig::PROJECT_CONFIG_PATH;
        mkdir(dirname($file), 0700, true);
        file_put_contents($file, "<?php return ['path'=>'/panel'];");
        $tables = WebAdminTableNames::fromPdo($fixture->pdo, 'wa_');
        $auth = new WebAdminAuthenticationService(new WebAdminAuthenticationRepository($fixture->pdo, $tables),
            $config, $fixture->securityKey, $fixture->clock, new RandomUuidV4Generator());
        $access = new WebAdminAuthorizationService($fixture->pdo, $tables, $fixture->clock);
        $admin = $this->createStub(WebAdminHttpRuntimeFactoryInterface::class);
        $admin->method('create')->willReturn(new WebAdminHttpRuntime($config, $auth, $access));
        $media = $this->createStub(WebAdminMediaHttpRuntimeFactoryInterface::class);
        $media->method('create')->willReturn(new WebAdminMediaHttpRuntime($config, $auth, $access, $this->media));
        $routes = self::routes(new SchoolPressProvider($admin, media: $media), $this->context);
        $staff = '/panel/schoolpress/api';
        $pupil = '/egunkaria/ikasleak/api';
        $request = static function (string $path, ?array $post = null, string $csrf = '', array $query = []) use ($routes): Response {
            return $routes->dispatch(Request::fromInput([
                'REQUEST_METHOD'=>$post === null ? 'GET' : 'POST', 'REQUEST_URI'=>$path, 'HTTPS'=>'on',
            ], $query, cookies: $_COOKIE, headers: [
                'Host'=>'example.test', 'Origin'=>'https://example.test', 'Content-Type'=>'application/json', 'X-CSRF'=>$csrf,
            ], body: $post === null ? '' : json_encode($post, JSON_THROW_ON_ERROR)));
        };
        $json = static function (Response $response): array {
            self::assertSame(200, $response->status());
            return json_decode($response->body(), true, 16, JSON_THROW_ON_ERROR);
        };
        $revoke = $fixture->pdo->prepare("DELETE FROM wa_role_capabilities
            WHERE role_id=(SELECT id FROM wa_roles WHERE code='site_admin')
            AND capability_id=(SELECT id FROM wa_capabilities WHERE code=?)");
        $revoke->execute([MediaService::UPLOAD_CAPABILITY]);
        $_COOKIE = [$config->cookieName()=>$fixture->sid];
        $manager = $json($request($staff));
        self::assertTrue($manager['canManagePhotos']);
        $album = $this->album([self::PHOTO]);
        self::assertSame(403, $request($staff, $album, 'invalid')->status());
        self::assertSame([self::PHOTO], $json($request($staff, $album, $manager['csrf']))['photos']);

        // Even a browser with a valid teacher cookie must use a separate classroom login.
        $guest = $json($request($pupil));
        self::assertSame('guest', $guest['role']);
        self::assertArrayNotHasKey('photos', $guest);
        $_COOKIE['SCHOOLPRESS'] = session_id();
        $student = $json($request($pupil, ['action'=>'login','id'=>'fox','password'=>'1379'], $guest['csrf']));
        $_COOKIE['SCHOOLPRESS'] = session_id();
        self::assertSame('student', $student['role']);
        self::assertFalse($student['canManagePhotos']);
        self::assertSame([self::PHOTO], $student['photos']);
        $forged = $this->album([], 1) + ['canManagePhotos'=>true,'actor'=>'teacher'];
        self::assertSame(403, $request($pupil, $forged, $student['csrf'])->status());
        $query = ['photo'=>self::PHOTO['key'],'size'=>'thumb','print'=>'123'];
        self::assertSame('avif:480', $request($pupil, query: $query)->body());
        self::assertSame(404, $request($pupil, query: ['photo'=>self::OTHER['key']] + $query)->status());

        // Keep WebAdmin access and the same session, removing only the view permission.
        $revoke->execute([MediaService::VIEW_CAPABILITY]);
        $teacher = $json($request($staff));
        self::assertSame('teacher', $teacher['role']);
        self::assertFalse($teacher['canManagePhotos']);
        self::assertSame(403, $request($staff, $forged, $teacher['csrf'])->status());
        self::assertSame(1, $json($request($staff))['photosRevision']);
        unset($_COOKIE[$config->cookieName()]);
        self::assertSame(401, $request($staff)->status());
        $this->teach($this->album([], 1));
        self::assertSame(404, $request($pupil, query: $query)->status());
    }

    public function testV2UpgradePreservesSelectionPublicationAndOnlyCreatesOneBackup(): void
    {
        $this->publish();
        $dir = $this->root . '/schoolpress';
        $db = new PDO('sqlite:' . $dir . '/schoolpress.sqlite');
        $db->exec("DROP TABLE story_inline_photos; DROP TABLE layout_turns; DROP TABLE spelling_languages;
            DROP TABLE album_topics; DROP TABLE published_book_indexes; DROP INDEX chapters_by_book;
            ALTER TABLE stories DROP COLUMN bookId; ALTER TABLE stories DROP COLUMN inlineImages;
            ALTER TABLE photos DROP COLUMN grantId; DROP TABLE books; PRAGMA user_version=2");
        self::assertSame([self::PHOTO], $this->room->publication(1)['photos']);
        self::assertSame([], SchoolPress::selectedPhotos($this->context, fn()=>$this->media));
        self::assertSame(2, $db->query('PRAGMA user_version')->fetchColumn());
        $this->room->request($this->pupil);
        $after = $this->room->request($this->pupil);
        self::assertSame(3, $db->query('PRAGMA user_version')->fetchColumn());
        self::assertSame([self::PHOTO, self::OTHER], $after['photos']);
        self::assertSame([self::PHOTO], $this->room->publication(1)['photos']);
        self::assertCount(1, glob($dir . '/backups/v2-*'));
        self::assertSame([], $db->query('PRAGMA foreign_key_check')->fetchAll());
        self::assertCount(2, SchoolPress::selectedPhotos($this->context, fn()=>$this->media));
    }

    public function testSchoolStoriesRevokePicturesAcrossAlbumBooksAndPastIssues(): void
    {
        $key = self::PHOTO['key'];
        $album = $this->teach($this->album([self::PHOTO]))['album'];
        $grant = fn()=>SchoolPress::selectedPhotos($this->context, fn()=>$this->media)[$key]['grantId'];
        $active = $grant();
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $active);
        $topics = ['action'=>'album', 'topics'=>$album['topics'], 'revision'=>$album['revision'], 'assignments'=>[$key=>['books']]];
        $this->denied(fn()=>$this->write($topics), 403);
        $this->teach($topics);
        $this->denied(fn()=>$this->teach($topics), 409);
        self::assertSame(['books'], $this->room->request($this->pupil)['album']['images'][$key]);
        $this->teach($this->album([self::PHOTO], 1));
        self::assertSame($active, $grant());
        $inline = [['image'=>$key, 'after'=>0, 'align'=>'left']];
        $chapter = ['kind'=>'chapter', 'createId'=>bin2hex(random_bytes(16)), 'image'=>'', 'inlineImages'=>$inline, 'bookTitle'=>'Ipuina'] + self::STORY;
        $story = ['action'=>'save', 'story'=>$chapter];
        $saved = $this->write($story);
        $id = $saved['savedId'];
        self::assertSame($id, $this->write($story)['savedId']);
        self::assertCount(1, $saved['books']);
        $this->denied(fn()=>$this->write(['action'=>'save', 'story'=>['bookId'=>$saved['bookId'], 'createId'=>bin2hex(random_bytes(16))] + $chapter]), 403);
        $this->write(['action'=>'submit', 'id'=>$id, 'version'=>1]);
        $approved = $this->teach(['action'=>'review','id'=>$id,'version'=>2,'approve'=>true,'note'=>'']);
        self::assertSame($inline, $approved['books'][0]['chapters'][0]['inlineImages']);
        self::assertArrayNotHasKey('books', $this->room->publication(null));
        $this->write(['action'=>'layout','issueId'=>1,'layoutVersion'=>1,'pages'=>[[$id]]]);
        $this->write(['action'=>'submitIssue','issueId'=>1,'layoutVersion'=>2]);
        $this->teach(['action'=>'publishIssue','issueId'=>1,'layoutVersion'=>3]);
        self::assertSame([self::PHOTO], $this->room->publication(null)['photos']);
        self::assertSame($inline, $this->room->publication(1)['books'][0]['chapters'][0]['inlineImages']);
        $archive = $this->press->reader($this->get('/egunkaria/'))->body();
        self::assertStringContainsString('data-library', $archive);
        self::assertStringNotContainsString($active, $archive);
        $this->teach($this->album([], 2));
        $this->teach($this->album([self::PHOTO], 3));
        self::assertNotSame($active, $grant());
        self::assertSame([], $this->room->request($this->pupil)['album']['images'][$key]);
        self::assertSame([], $this->room->request($this->pupil)['books'][0]['chapters'][0]['inlineImages']);
        self::assertSame([], $this->room->publication(1)['stories'][0]['inlineImages']);
        self::assertSame([], $this->room->publication(null)['books'][0]['chapters'][0]['inlineImages']);
        self::assertStringNotContainsString(self::ONE, $this->press->reader($this->get('/egunkaria/'))->body());
    }

    public function testCultureImagesLanguageAndLayoutLockRespectTheClassroom(): void
    {
        $this->teach($this->album([self::PHOTO]));
        $photo = ['image'=>self::PHOTO['key'], 'after'=>1, 'align'=>'right'];
        $save = fn($images)=>$this->write(['action'=>'save','story'=>['kind'=>'culture','body'=>"A\nB",'inlineImages'=>$images]+self::STORY]);
        $this->denied(fn()=>$save([['image'=>self::OTHER['key']] + $photo]), 422);
        $this->denied(fn()=>$save([['after'=>2] + $photo]), 422);
        $this->denied(fn()=>$save(array_fill(0,4,$photo)), 422);
        $saved = $save([$photo]);
        self::assertSame([$photo], $saved['stories'][0]['inlineImages']);
        $this->teach(['action'=>'languages','studentLanguages'=>['eu','es'], 'spellingLanguages'=>['eu']]);
        self::assertSame(['eu'], $this->room->request($this->pupil)['spellingLanguages']);
        $this->denied(fn()=>$this->teach(['action'=>'languages','studentLanguages'=>['eu'], 'spellingLanguages'=>['es']]), 422);
        $turn = ['action'=>'layoutTurn','mode'=>'take','issueId'=>1,'tab'=>bin2hex(random_bytes(16))];
        $other = ['tab'=>bin2hex(random_bytes(16))] + $turn;
        self::assertTrue($this->write($turn)['turn']['mine']);
        self::assertFalse($this->teach($other)['turn']['mine']);
        self::assertSame([], $this->room->watch($this->pupil, 1, '')['stories']);
        $this->denied(fn()=>$this->teach(['action'=>'layout','issueId'=>1,'layoutVersion'=>1,'pages'=>[[]]]), 409);
        $this->write(['mode'=>'release'] + $turn);
        self::assertTrue($this->teach($other)['turn']['mine']);
        $this->teach(['action'=>'access','open'=>false]);
        $this->denied(fn()=>$this->room->watch($this->pupil,1,''), 401);
    }

    private function publish(): void
    {
        $this->teach($this->album([self::PHOTO,self::OTHER]));
        $id = $this->write(['action'=>'save','story'=>self::STORY])['savedId'];
        $this->write(['action'=>'submit','id'=>$id,'version'=>1]);
        $this->teach(['action'=>'review','id'=>$id,'version'=>2,'approve'=>true,'note'=>'']);
        $this->write(['action'=>'layout','issueId'=>1,'layoutVersion'=>1,'pages'=>[[$id]]]);
        $this->write(['action'=>'submitIssue','issueId'=>1,'layoutVersion'=>2]);
        self::assertSame(404, $this->press->reader($this->get('/egunkaria/irudia/' . self::ONE))->status());
        $state = $this->teach(['action'=>'publishIssue','issueId'=>1,'layoutVersion'=>3]);
        self::assertSame([self::PHOTO['key']], $state['photosUsed']);
    }

    public function testOnlyAuthorizedStaffChooseActiveMediaAndOnlyAuthenticatedReadersSeeTheSelection(): void
    {
        $album = $this->album([self::PHOTO]);
        $this->denied(fn()=>$this->write($album), 403);
        $this->denied(fn()=>$this->staff->request($this->teacher, $album, 'different'), 403);
        $teacher = ['canManagePhotos'=>false] + self::ADMIN;
        $post = Request::fromInput(['REQUEST_METHOD'=>'POST','REQUEST_URI'=>'/admin/schoolpress/api'],
            headers:['Origin'=>'https://example.test','Content-Type'=>'application/json','X-CSRF'=>'demo'],
            body: json_encode($album, JSON_THROW_ON_ERROR));
        self::assertSame(403, $this->press->api($post, $teacher)->status());
        foreach ([[self::PHOTO,self::PHOTO], [['key'=>'garden'] + self::PHOTO], [['alt'=>''] + self::PHOTO],
            [['alt'=>str_repeat('a',501)] + self::PHOTO], [['title'=>str_repeat('a',501)] + self::PHOTO], [['key'=>'media:dee5cd65-48fe-4198-98cb-40de1ffe08cc'] + self::PHOTO]] as $bad) {
            $this->denied(fn()=>$this->teach($this->album($bad)), 422);
        }
        self::assertSame(200, $this->press->api($post, self::ADMIN)->status());
        $this->denied(fn()=>$this->teach($album), 409);
        $state = $this->room->request($this->pupil);
        self::assertSame([self::PHOTO], $state['photos']);
        self::assertSame(1, $state['photosRevision']);
        self::assertFalse($state['canManagePhotos']);
        self::assertArrayNotHasKey('photosUsed', $state);
        $key = self::PHOTO['key'];
        $query = ['photo'=>$key,'size'=>'thumb'];
        $img = $this->press->api($this->get('/admin/schoolpress/api', $query), $teacher);
        self::assertSame('avif:480', $img->body());
        self::assertSame(['image/avif'], $img->headerValues('Content-Type'));
        self::assertSame(['no-store'], $img->headerValues('Cache-Control'));
        self::assertSame(404, $this->press->api($this->get('/egunkaria/ikasleak/api', $query))->status());
        self::assertSame('avif:1280', $this->room->photo($key, 'large', $this->pupil));
        self::assertNull($this->room->photo($key, 'original', $this->pupil));
        self::assertNull($this->room->photo(self::OTHER['key'], 'large', $this->pupil));
        self::assertNull($this->room->photo($key, 'thumb', ['activeAt'=>1] + $this->pupil));
        foreach (['bridge', self::OTHER['key'], 'https://example.test/picture', 'media:../../'] as $image) {
            $this->denied(fn()=>$this->write(['action'=>'save','story'=>['image'=>$image]+self::STORY]), 422);
        }
        $this->teach(['action'=>'access','open'=>false]);
        self::assertNull($this->room->photo($key, 'thumb', $this->pupil));
        $this->teach(['action'=>'access','open'=>true]);
        self::assertNull($this->room->photo($key, 'thumb', $this->pupil));
    }

    public function testRevocationSurvivesReauthorizationWithoutRewritingHistory(): void
    {
        $this->publish();
        $url = $this->get('/egunkaria/irudia/' . self::ONE);
        $response = $this->press->reader($url);
        self::assertSame('avif:1280', $response->body());
        self::assertSame([], $response->headerValues('Set-Cookie'));
        self::assertSame(404, $this->press->reader($this->get('/egunkaria/irudia/' . self::TWO))->status());
        self::assertSame([self::PHOTO], $this->room->publication(1)['photos']);
        $this->teach($this->album([['title'=>'Beste bat'] + self::PHOTO], 1));
        self::assertSame([self::PHOTO], $this->room->publication(1)['photos']);
        $published = $this->get('/egunkaria/1/');
        $html = $this->press->reader($published)->body();
        self::assertStringContainsString('Egurrezko zubia', $html);
        foreach (['Library-only name','never-expose-me',self::TWO] as $private) self::assertStringNotContainsString($private, $html);
        $this->teach($this->album([], 2));
        self::assertNull($this->room->photo(self::PHOTO['key'], 'thumb', $this->pupil));
        self::assertSame(404, $this->press->reader($url)->status());
        $this->denied(fn()=>$this->write(['action'=>'save','story'=>self::STORY]), 422);
        $this->teach($this->album([self::PHOTO], 3));
        self::assertSame('', $this->room->request($this->pupil)['stories'][0]['image']);
        self::assertSame([], $this->room->publication(1)['photos']);
        self::assertSame('A', $this->room->publication(1)['stories'][0]['body']);
        self::assertStringNotContainsString(self::ONE, $this->press->reader($published)->body());
        self::assertSame(404, $this->press->reader($url)->status());
    }

    public function testQuarantineAndWithdrawalRecheckLivePermissions(): void
    {
        $this->publish();
        $url = $this->get('/egunkaria/irudia/' . self::ONE);
        $this->db->exec('INSERT INTO ls_webadmin_media_quarantines VALUES (1)');
        self::assertSame([self::OTHER], $this->room->request($this->pupil)['photos']);
        self::assertSame([], $this->room->publication(1)['photos']);
        self::assertSame(404, $this->press->reader($url)->status());
        self::assertNull($this->room->photo(self::PHOTO['key'], 'large', $this->pupil));
        $this->denied(fn()=>$this->teach($this->album([self::PHOTO],1)), 422);
        $this->db->exec('DELETE FROM ls_webadmin_media_quarantines');
        $this->teach(['action'=>'withdrawIssue','issueId'=>1,'layoutVersion'=>4]);
        self::assertSame(404, $this->press->reader($url)->status());
        self::assertNotNull($this->room->photo(self::PHOTO['key'], 'large', $this->pupil));
    }

    public function testRemovingOneStoryLeavesTheAlbumAndOtherUsesOfThatPhotoIntact(): void
    {
        $this->teach($this->album([self::PHOTO]));
        $first = $this->write(['action'=>'save','story'=>self::STORY]);
        $second = $this->write(['action'=>'save','story'=>self::STORY]);
        $this->teach(['action'=>'deleteStory','id'=>$first['savedId'],'version'=>1,'confirmed'=>true,'placements'=>[]]);
        $after = $this->room->request($this->pupil);
        self::assertSame($second['photos'], $after['photos']);
        self::assertSame([$second['savedId']], array_column($after['stories'],'id'));
        self::assertSame(self::PHOTO['key'], $after['stories'][0]['image']);
        $db = new PDO('sqlite:' . $this->root . '/schoolpress/schoolpress.sqlite');
        self::assertSame([$second['savedId']], $db->query('SELECT story_id FROM story_photos')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testTemporaryOutageHidesPhotosButPreservesDraftAndAuthorization(): void
    {
        $this->teach($this->album([self::PHOTO]));
        $id = $this->write(['action'=>'save','story'=>self::STORY])['savedId'];
        $this->db->exec('ALTER TABLE ls_webadmin_media_variants RENAME TO unavailable');
        $state = $this->staff->request($this->teacher);
        self::assertTrue($state['photosUnavailable']);
        self::assertFalse($state['canManagePhotos']);
        self::assertSame('', $state['stories'][0]['image']);
        $this->denied(fn()=>$this->teach($this->album([], 1)), 503);
        $edit = ['id'=>$id,'version'=>1,'body'=>'B','image'=>'','keepPhoto'=>true] + self::STORY;
        $this->write(['action'=>'save','story'=>$edit]);
        $this->db->exec('ALTER TABLE unavailable RENAME TO ls_webadmin_media_variants');
        $restored = $this->room->request($this->pupil);
        self::assertSame('B', $restored['stories'][0]['body']);
        self::assertSame(self::PHOTO['key'], $restored['stories'][0]['image']);
        self::assertSame(1, $restored['photosRevision']);
    }

    public function testExistingIllustratedDraftSurvivesFirstUpgradeWithoutOfferingLegacyImages(): void
    {
        $dir = $this->root . '/schoolpress';
        $old = new PDO('sqlite:' . $dir . '/schoolpress.sqlite');
        $old->exec("DROP TABLE story_inline_photos; DROP TABLE layout_turns; DROP TABLE spelling_languages;
            DROP TABLE album_topics; DROP TABLE published_book_indexes; DROP INDEX chapters_by_book;
            ALTER TABLE stories DROP COLUMN bookId; ALTER TABLE stories DROP COLUMN inlineImages; DROP TABLE books;
            DROP TABLE issue_photos; DROP TABLE story_photos; DROP TABLE photos;
            CREATE TABLE settings_v1 (id INTEGER PRIMARY KEY, access_open INTEGER NOT NULL);
            INSERT INTO settings_v1 SELECT id,access_open FROM settings;
            DROP TABLE settings; ALTER TABLE settings_v1 RENAME TO settings;
            INSERT INTO stories (id,owner,kind,title,lead,body,image,fastener)
                VALUES ('old','fox','news','Atzo','Hasiera','Testua','garden','tape');
            PRAGMA user_version=1");
        self::assertSame(['stories'=>0,'issues'=>0], Classroom::pendingReviews($dir));
        self::assertSame([], $this->room->publication(null)['issues']);
        self::assertSame(1, $old->query('PRAGMA user_version')->fetchColumn());
        $state = $this->room->request($this->pupil);
        self::assertSame(3, $old->query('PRAGMA user_version')->fetchColumn());
        self::assertSame([], $state['photos']);
        self::assertSame('garden', $state['stories'][0]['image']);
        $edit = ['id'=>'old','version'=>1,'image'=>'garden'] + self::STORY;
        $this->denied(fn()=>$this->write(['action'=>'save','story'=>['image'=>'book'] + $edit]), 422);
        $after = $this->write(['action'=>'save','story'=>$edit]);
        self::assertSame('garden', $after['stories'][0]['image']);
        self::assertSame('Gaur', $after['stories'][0]['title']);
        $this->denied(fn()=>$this->write(['action'=>'save','story'=>['image'=>'garden'] + self::STORY]), 422);
    }
}
