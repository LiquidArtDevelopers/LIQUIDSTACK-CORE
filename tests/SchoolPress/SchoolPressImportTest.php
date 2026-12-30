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
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Http\WebAdminHttpRuntime;
use App\Core\WebAdmin\Http\WebAdminHttpRuntimeFactoryInterface;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;
use App\Core\WebAdmin\UserManagement\ActiveModuleSet;
use App\Core\WebAdmin\UserManagement\UserManagementRepository;
use App\Core\WebAdmin\UserManagement\UserManagementService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class SchoolPressImportTest extends TestCase
{
    private const IDENTITY = ['name'=>'Test', 'shortName'=>'T', 'school'=>'Eskola', 'tagline'=>'Egunkaria', 'theme'=>'baserri'];
    private const NEWS = [
        'kind'=>'news', 'title'=>'Test', 'lead'=>'', 'body'=>'A', 'image'=>'garden',
        'fastener'=>'tape', 'createId'=>'1234567890abcdef1234567890abcdef',
    ];
    private const INTERVIEW = [
        'kind'=>'interview', 'title'=>'Test', 'lead'=>'', 'image'=>'', 'fastener'=>'peg',
        'createId'=>'abcdef1234567890abcdef1234567890', 'guest'=>'cow', 'farewell'=>'Agur',
        'pairs'=>[['question'=>'Zer?', 'answer'=>"A\nB"]],
    ];
    private const POST = ['action'=>'importStory', 'owner'=>'fox', 'story'=>self::NEWS];
    private string $root;
    private Classroom $room;
    private array $teacher = ['csrf'=>'test'];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/schoolpress-import-' . bin2hex(random_bytes(10));
        mkdir($this->root . '/schoolpress', 0700, true);
        $this->room = new Classroom($this->root . '/schoolpress', self::IDENTITY, $this->teacher + [
            'userId'=>'teacher-id', 'name'=>'Irakaslea', 'canImportStory'=>static fn(): bool => true,
        ]);
    }

    protected function tearDown(): void
    {
        unset($this->room);
        (new Filesystem())->remove($this->root);
    }

    private function send(?array $post = null): array
    {
        return $this->room->request($this->teacher, $post, $this->teacher['csrf']);
    }

    private function reject(array $post, int $status): void
    {
        try {
            $this->send($post);
            self::fail('Unexpected import');
        } catch (RequestError $error) {
            self::assertSame($status, $error->getCode());
        }
    }

    public function testRetryKeepsProfilesAndClassroomClosedAndCannotOverwriteReviewOrReviveDeletedStory(): void
    {
        $initial = $this->send();
        self::assertFalse($initial['accessOpen']);
        $saved = $this->send(self::POST);
        self::assertTrue($saved['imported']);
        self::assertFalse($saved['accessOpen']);
        self::assertSame($initial['profiles'], $saved['profiles']);
        self::assertSame($initial['issues'], $saved['issues']);
        self::assertSame($initial['pages'], $saved['pages']);
        $id = $saved['savedId'];
        $story = $saved['stories'][0];
        self::assertSame($id, $story['id']);
        self::assertSame('sent', $story['status']);
        self::assertSame('garden', $story['image']);
        self::assertSame('fox', $story['owner']);
        self::assertArrayNotHasKey('createId', $story);
        self::assertSame('importStory', $saved['audit'][0]['type']);
        self::assertSame('Irakaslea', $saved['audit'][0]['by']);
        $retry = $this->send(self::POST);
        self::assertFalse($retry['imported']);
        self::assertSame($id, $retry['savedId']);
        self::assertSame($saved['audit'], $retry['audit']);
        self::assertSame($saved['stories'], $retry['stories']);
        $this->reject(['story'=>['body'=>'B'] + self::NEWS] + self::POST, 409);
        $this->reject(['note'=>'Berrikusi'] + self::POST, 409);
        $approved = $this->send(['action'=>'review', 'id'=>$id, 'version'=>1, 'approve'=>true, 'note'=>'']);
        $this->reject(self::POST, 409);
        self::assertSame($approved['stories'], $this->send()['stories']);
        $this->send(['action'=>'deleteStory','id'=>$id,'version'=>2,'placements'=>[],'confirmed'=>true]);
        $this->reject(self::POST, 409);
        self::assertSame([], $this->send()['stories']);
        self::assertSame([], $this->room->publication(null)['issues']);
    }

    public function testReturnedInterviewKeepsLiteralAnswersAndDoesNotAffectAnotherOwnerOrExistingWork(): void
    {
        $first = $this->send(self::POST);
        $post = ['story'=>self::INTERVIEW, 'owner'=>'owl', 'note'=>'Berrikusi'] + self::POST;
        $imported = $this->send($post);
        self::assertSame($first['stories'][0], $imported['stories'][1]);
        $story = $imported['stories'][0];
        self::assertSame('returned', $story['status']);
        self::assertSame('Berrikusi', $story['note']);
        self::assertSame('cow', $story['guest']);
        self::assertSame('Agur', $story['farewell']);
        self::assertSame(self::INTERVIEW['pairs'], $story['pairs']);
        self::assertSame("— Zer?\n— A\nB\n\n— Agur", $story['body']);
        $post['story']['pairs'][0] = array_reverse($post['story']['pairs'][0], true);
        self::assertFalse($this->send($post)['imported']);
        self::assertSame(['stories'=>1,'issues'=>0], Classroom::pendingReviews($this->root . '/schoolpress'));
        $this->reject(['note'=>'Aldatu'] + $post, 409);
        self::assertSame($imported['stories'], $this->send()['stories']);
    }

    public function testExistingPupilCanCorrectReturnedWorkButCannotImportOrUseItsCreationKeyToOverwriteIt(): void
    {
        $pupil = new Classroom($this->root . '/schoolpress', self::IDENTITY);
        $session = [];
        $login = ['id'=>'fox', 'password'=>'1754'];
        $this->send(['action'=>'profile', 'enabled'=>true, 'layoutAllowed'=>true]+$login);
        $this->send(['action'=>'access', 'open'=>true]);
        $pupil->request($session);
        $pupil->request($session, ['action'=>'login']+$login, $session['csrf']);
        $saved = $this->send(['note'=>'Berrikusi']+self::POST);
        $state = $pupil->request($session);
        self::assertSame('fox', $state['actor']);
        self::assertSame('returned', $state['stories'][0]['status']);
        self::assertSame('Berrikusi', $state['stories'][0]['note']);
        self::assertArrayNotHasKey('audit', $state);
        try {
            $pupil->request($session, ['actor'=>'teacher', 'canImportStory'=>true]+self::POST, $session['csrf']);
            self::fail('Pupil forged teacher role');
        } catch (RequestError $error) {
            self::assertSame(403, $error->getCode());
        }
        $new = ['id'=>'', 'version'=>0, 'image'=>'']+self::NEWS;
        $draft = $pupil->request($session, ['action'=>'save','story'=>$new], $session['csrf']);
        self::assertNotSame($saved['savedId'], $draft['savedId']);
        $edit = ['id'=>$saved['savedId'], 'version'=>1, 'body'=>'Aldatuta']+self::NEWS;
        $pupil->request($session, ['action'=>'save','story'=>$edit], $session['csrf']);
        $this->reject(['note'=>'Berrikusi']+self::POST, 409);
        $work = array_column($this->send()['stories'], null, 'id');
        self::assertSame('Aldatuta', $work[$saved['savedId']]['body']);
        self::assertSame('garden', $work[$saved['savedId']]['image']);
    }

    public function testStrictImportDoesNotAdmitCredentialsInternalStatePathsMediaOrIncompleteWork(): void
    {
        foreach ([
            ['owner'=>'teacher'], ['owner'=>'missing'], ['owner'=>[]], ['note'=>'  '], ['note'=>null],
            ['note'=>str_repeat('a',1001)], ['approved'=>true], ['story'=>null],
        ] as $invalid) {
            $this->reject($invalid + self::POST, 422);
        }
        foreach ([
            ['createId'=>null], ['createId'=>'short'], ['createId'=>str_repeat('x',32)], ['version'=>0], ['id'=>''],
            ['status'=>'approved'], ['owner'=>'owl'], ['kind'=>'custom'], ['title'=>"\n"], ['title'=>str_repeat('x',141)],
            ['body'=>''], ['body'=>str_repeat('x',6001)], ['lead'=>null], ['fastener'=>'other'], ['pairs'=>[]],
            ['image'=>'../garden'], ['image'=>'media:dee5cd65-48fe-4198-98cb-40de1ffe08aa'], ['keepPhoto'=>true],
        ] as $invalid) {
            $this->reject(['story'=>$invalid + self::NEWS] + self::POST, 422);
        }
        foreach ([['pairs'=>[]], ['pairs'=>[['question'=>'Zer?', 'answer'=>'']]],
            ['guest'=>'unknown'], ['farewell'=>str_repeat('x',6000)], ['body'=>'Different']] as $invalid) {
            $this->reject(['story'=>$invalid + self::INTERVIEW] + self::POST, 422);
        }
        $noKey = self::NEWS;
        unset($noKey['createId']);
        $this->reject(['story'=>$noKey] + self::POST, 422);
        $state = $this->send();
        self::assertSame([], $state['stories']);
        self::assertSame([], $state['audit']);
    }

    public function testOnlyLiveProtectedRoleAndTeacherCsrfCanImportOnCustomWebAdminRoute(): void
    {
        require_once dirname(__DIR__) . '/WebAdmin/Forms/FormsFixture.php';
        $fixture = new FormsFixture();
        $project = $this->root . '/project';
        mkdir($project . '/App/config/modules', 0700, true);
        file_put_contents($project . '/App/config/schoolpress.php',
            '<?php return ' . var_export(['identity'=>self::IDENTITY], true) . ';');
        file_put_contents($project . '/' . WebAdminConfig::PROJECT_CONFIG_PATH, "<?php return ['path'=>'/panel'];");
        $ctx = new ModuleRuntimeContext($project, [
            'RAIZ'=>'https://example.test', 'LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT'=>$this->root . '/media',
        ]);
        $config = WebAdminConfig::defaults()->withBasePath('/panel');
        $tables = WebAdminTableNames::fromPdo($fixture->pdo, 'wa_');
        $uuid = new RandomUuidV4Generator();
        $auth = new WebAdminAuthenticationService(new WebAdminAuthenticationRepository($fixture->pdo, $tables),
            $config, $fixture->securityKey, $fixture->clock, $uuid);
        $access = new WebAdminAuthorizationService($fixture->pdo, $tables, $fixture->clock);
        $users = new UserManagementService(new UserManagementRepository($fixture->pdo, $tables),
            new ActiveModuleSet(['webadmin']), $config, $fixture->securityKey, $fixture->clock, $uuid);
        $factory = $this->createStub(WebAdminHttpRuntimeFactoryInterface::class);
        $factory->method('create')->willReturn(new WebAdminHttpRuntime($config, $auth, $access, userManagement:$users));
        $routes = new ModuleRouteCollection();
        $routes->claimPrefix('webadmin', '/panel', static fn() => SchoolPress::response(404),
            static fn() => SchoolPress::response(405));
        (new SchoolPressProvider($factory))->registerRoutes($routes, $ctx);
        $post = static fn(string $csrf, bool $cookie = true): Response => $routes->dispatch(Request::fromInput([
            'REQUEST_METHOD'=>'POST', 'REQUEST_URI'=>'/panel/schoolpress/api', 'HTTPS'=>'on',
        ], [], cookies:$cookie ? [$config->cookieName()=>$fixture->sid] : [], headers:[
            'Host'=>'example.test', 'Origin'=>'https://example.test', 'Content-Type'=>'application/json', 'X-CSRF'=>$csrf,
        ], body:json_encode(self::POST, JSON_THROW_ON_ERROR)));
        self::assertSame(401, $post($fixture->csrf, false)->status());
        self::assertSame(403, $post($fixture->csrf)->status()); // Manual assignment is not a protected owner.
        $fixture->pdo->exec("UPDATE wa_user_roles SET source='bootstrap'");
        self::assertSame(403, $post('wrong')->status());
        $created = $post($fixture->csrf);
        self::assertSame(200, $created->status());
        self::assertTrue(json_decode($created->body(),true,16,JSON_THROW_ON_ERROR)['imported']);
        $fixture->pdo->exec("UPDATE wa_user_roles SET role_id=(SELECT id FROM wa_roles WHERE code='system_superadmin')");
        $retry = $post($fixture->csrf);
        self::assertSame(200, $retry->status());
        self::assertFalse(json_decode($retry->body(),true,16,JSON_THROW_ON_ERROR)['imported']);
        $fixture->pdo->exec("UPDATE wa_user_roles SET source='manual',role_id=(SELECT id FROM wa_roles WHERE code='editor')");
        self::assertSame(403, $post($fixture->csrf)->status());
        self::assertCount(1, $this->send()['stories']);
    }
}
