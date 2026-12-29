<?php

declare(strict_types=1);

use App\Core\Http\Request;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\WebAdmin\SchoolPressProvider;
use App\Core\Routing\ModuleRouteCollection;
use App\Core\SchoolPress\Classroom;
use App\Core\SchoolPress\RequestError;
use App\Core\SchoolPress\SchoolPress;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Http\WebAdminHtmlRenderer;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalogFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class SchoolPressTest extends TestCase
{
    private string $root;
    private ModuleRuntimeContext $ctx;
    private Classroom $room;
    private Classroom $staff;
    private array $pupil = [];
    private array $teacher = ['csrf' => 'teacher-test', 'actor' => 'teacher', 'epoch' => 1];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/schoolpress-' . bin2hex(random_bytes(10));
        $project = $this->root . '/project';
        mkdir($project . '/App/config', 0700, true);
        mkdir($this->root . '/schoolpress', 0700);
        self::assertFalse(SchoolPressProvider::availableIn($project));
        $identity = ['name'=>'Test', 'shortName'=>'T', 'school'=>'Eskola', 'tagline'=>'Egunkaria', 'theme'=>'baserri'];
        file_put_contents($project . '/App/config/schoolpress.php', '<?php return ' . var_export(compact('identity'), true) . ';');
        self::assertTrue(SchoolPressProvider::availableIn($project));
        $this->ctx = new ModuleRuntimeContext($project, [
            'RAIZ'=>'https://example.test', 'LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT'=>$this->root . '/media',
        ]);
        $this->room = new Classroom($this->root . '/schoolpress', $identity);
        $this->staff = new Classroom($this->root . '/schoolpress', $identity, $this->teacher);
    }

    protected function tearDown(): void
    {
        unset($this->room, $this->staff);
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

    private function denied(array $post, int $status): void
    {
        try {
            $this->write($post);
            self::fail('Unexpected access');
        } catch (RequestError $e) {
            self::assertSame($status, $e->getCode());
        }
    }

    private function enter(): void
    {
        $first = $this->room->request($this->pupil);
        self::assertFalse($first['accessOpen']);
        self::assertSame([], $first['profiles']);
        $login = ['action'=>'login','id'=>'fox','password'=>'3419'];
        $teacher = $this->teach(['action'=>'profile','enabled'=>true,'layoutAllowed'=>true] + $login);
        self::assertSame([], $teacher['stories']);
        self::assertCount(10, $teacher['profiles']);
        self::assertSame(['eu'], $teacher['studentLanguages']);
        $this->denied($login, 401);
        $this->teach(['action'=>'access','open'=>true]);
        self::assertSame('student', $this->write($login)['role']);
    }

    public function testSwitchInvalidatesOldSessionsAndGuardsTeacherOperations(): void
    {
        $this->enter();
        $this->denied(['action'=>'access','open'=>false], 403);
        $this->denied(['action'=>'publishIssue','issueId'=>1], 403);
        $this->teach(['action'=>'access','open'=>false]);
        $this->denied(['action'=>'openIssue','issueId'=>1], 401);
        $this->teach(['action'=>'access','open'=>true]);
        self::assertSame('guest', $this->room->request($this->pupil)['role']);
        $bad = ['action'=>'login','id'=>'fox','password'=>'0000'];
        foreach ([401,401,429] as $status) $this->denied($bad, $status);
        self::assertCount(3, $this->staff->request($this->teacher)['failedAccess']);
    }

    private function addSiteMenu(): SchoolPress
    {
        $config = $this->ctx->projectRoot() . '/App/config/schoolpress.php';
        $original = require $config;
        file_put_contents($config, '<?php return ' . var_export($original, true) . <<<'PHP'
 + ['navigation' => static fn() => [
    'head' => '<link rel="stylesheet" href="/menu.css">',
    'menu' => '<nav id="school"><a href="/">Home</a></nav>',
]];
PHP);
        return new SchoolPress($this->ctx);
    }

    public function testOptionalSiteNavigationIsLimitedToTheReaderAndPupilEntry(): void
    {
        $request = Request::fromInput(['REQUEST_METHOD'=>'GET','REQUEST_URI'=>'/egunkaria/']);
        $plain = (new SchoolPress($this->ctx))->reader($request)->body();
        self::assertStringNotContainsString('site:head', $plain);
        self::assertStringContainsString('Eskolara itzuli', $plain);
        $press = $this->addSiteMenu();
        $archive = $press->reader($request);
        self::assertSame([], $archive->headerValues('Set-Cookie'));
        foreach ([$archive, $press->studio(pupilEntry: true)] as $view) {
            [$head, $body] = explode('</head>', $view->body(), 2);
            self::assertSame(1, substr_count($head, '/menu.css'));
            self::assertSame(1, substr_count($body, 'id="school"'));
            self::assertStringContainsString('id="school"', explode('</header>', $body)[0]);
        }
        self::assertStringNotContainsString('id="school"', $press->studio()->body());
        self::assertStringNotContainsString('/menu.css', $press->studio()->body());
    }

    public function testExampleIsLoadedOnlyForAuthenticatedTeacherHtml(): void
    {
        $config = $this->ctx->projectRoot() . '/App/config/schoolpress.php';
        $original = require $config;
        file_put_contents($config, '<?php return ' . var_export($original, true) . <<<'PHP'
 + ['teacherExample' => static function (): array {
    file_put_contents(__DIR__ . '/called', 'x', FILE_APPEND);
    return ['issue'=>['number'=>1,'date'=>'2026-01-01'], 'pages'=>[['demo']], 'stories'=>[
        ['id'=>'demo','kind'=>'news','title'=>'PRIVATE_EXAMPLE</script><script>','lead'=>'','body'=>'Demo',
         'image'=>'','fastener'=>'tape']
    ]];
}];
PHP);
        $marker = dirname($config) . '/called';
        $press = new SchoolPress($this->ctx);
        $get = static fn(string $path) => Request::fromInput([
            'REQUEST_METHOD'=>'GET', 'REQUEST_URI'=>$path, 'HTTPS'=>'on', 'HTTP_HOST'=>'example.test',
        ]);
        $routes = new ModuleRouteCollection();
        $routes->claimPrefix('webadmin', '/admin', static fn() => SchoolPress::response(404),
            static fn() => SchoolPress::response(405));
        (new SchoolPressProvider())->registerRoutes($routes, $this->ctx);
        self::assertSame(['/admin/login'], $routes->dispatch($get('/admin/schoolpress'))->headerValues('Location'));
        self::assertSame(401, $routes->dispatch($get('/admin/schoolpress/api'))->status());
        $this->teach(['action'=>'layout','issueId'=>1,'layoutVersion'=>1,'pages'=>[['widget-maze:34']]]);
        $this->teach(['action'=>'submitIssue','issueId'=>1,'layoutVersion'=>2]);
        $this->teach(['action'=>'publishIssue','issueId'=>1,'layoutVersion'=>3]);
        foreach ([
            $press->studio(), $press->studio(pupilEntry:true, teacherEntry:true),
            $routes->dispatch($get('/egunkaria/ikasleak/')),
            $routes->dispatch($get('/egunkaria/ikasleak/api')),
            $press->api($get('/admin/schoolpress/api'), $this->teacher + ['idleSeconds'=>300]),
            $press->reader($get('/egunkaria/')), $press->reader($get('/egunkaria/1/')),
        ] as $response) {
            self::assertSame(200, $response->status());
            self::assertStringNotContainsString('PRIVATE_EXAMPLE', $response->body());
            self::assertStringNotContainsString('teacher-example', $response->body());
        }
        self::assertSame([['path'=>'/egunkaria/'],['path'=>'/egunkaria/1/']], SchoolPress::sitemap($this->ctx));
        self::assertFileDoesNotExist($marker);
        $response = $press->studio(teacherEntry:true);
        self::assertSame('x', file_get_contents($marker));
        self::assertSame(['no-store'], $response->headerValues('Cache-Control'));
        self::assertStringContainsString('id="teacher-example"', $response->body());
        self::assertStringContainsString('PRIVATE_EXAMPLE\u003C', $response->body());
        self::assertStringNotContainsString('PRIVATE_EXAMPLE</script>', $response->body());
    }

    public function testTeacherDeskKeepsTheWebAdminDeadlineAndLoadsTheVersionedEntry(): void
    {
        $desk = new SchoolPress($this->ctx);
        $seconds = WebAdminConfig::DEFAULT_IDLE_TTL_SECONDS;
        $request = Request::fromInput(['REQUEST_METHOD'=>'GET','REQUEST_URI'=>'/admin/schoolpress/api']);
        $response = $desk->api($request, $this->teacher + ['idleSeconds' => $seconds]);
        self::assertSame(200, $response->status());
        self::assertSame($seconds, json_decode($response->body(), true, 32, JSON_THROW_ON_ERROR)['idleSeconds']);
        self::assertStringContainsString('/assets/egunkaria/ui.js?v=', $desk->studio(teacherEntry:true)->body());
    }

    public function testCachedStudioAndStyleReferencesFollowThePublishedBytes(): void
    {
        $dir = $this->ctx->projectRoot() . '/public/assets/egunkaria';
        mkdir($dir, 0700, true);
        $desk = new SchoolPress($this->ctx);
        file_put_contents($dir . '/photos.css', 'p{}');
        foreach (['revision-one', 'revision-two'] as $contents) {
            file_put_contents($dir . '/ui.js', $contents);
            foreach ([$desk->studio(teacherEntry:true), $desk->studio(pupilEntry:true)] as $result) {
                $html = $result->body();
                self::assertStringContainsString('ui.js?v=' . substr(hash('sha256', $contents), 0, 16) . '"', $html);
                self::assertStringContainsString('photos.css?v=' . substr(hash('sha256', 'p{}'), 0, 16) . '"', $html);
                self::assertStringNotContainsString('1.54.2', $html);
            }
        }
    }

    public function testPanelCountsOnlyWorkAwaitingReviewWithoutInstallingOrChangingThePaper(): void
    {
        $project = $this->ctx->projectRoot();
        $dir = $this->root . '/schoolpress';
        $file = $dir . '/schoolpress.sqlite';
        $other = $this->root . '/empty';
        mkdir($other);
        $missing = new ModuleRuntimeContext($project, ['LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT' => $other . '/media']);
        self::assertNull(SchoolPress::pendingReviews($missing));
        self::assertDirectoryDoesNotExist($other . '/schoolpress');
        mkdir($other . '/schoolpress');
        self::assertNull(SchoolPress::pendingReviews($missing));
        self::assertSame(['.', '..'], scandir($other . '/schoolpress'));
        $wal = new PDO('sqlite:' . $other . '/schoolpress/schoolpress.sqlite');
        $wal->query('PRAGMA journal_mode = WAL')->fetchColumn();
        $wal->exec('CREATE TABLE unrelated (id INTEGER)');
        unset($wal);
        $before = scandir($other . '/schoolpress');
        self::assertNull(SchoolPress::pendingReviews($missing));
        self::assertSame($before, scandir($other . '/schoolpress'));

        file_put_contents($project . '/composer.json', '{"require":{"liquidstack/webadmin":"*"}}');
        file_put_contents($project . '/App/config/schoolpress.php', '<?php throw new LogicException("do not load the studio");');
        $nav = WebAdminNavigationCatalogFactory::fromRegistry(ModuleRegistry::forProject($project), $this->ctx);
        $items = array_values(array_filter($nav->items(), static fn ($item) => $item->suffix() === '/schoolpress'));
        self::assertCount(1, $items);
        $link = static fn () => $nav->forAuthorizedViewer($items[0]);
        self::assertNull($link()->badge);
        $this->enter();
        $story = ['id'=>'','version'=>0,'kind'=>'news','title'=>'Private draft','lead'=>'Lead','body'=>'Content','image'=>'','fastener'=>'tape'];
        $id = $this->write(['action'=>'save','story'=>$story])['savedId'];
        self::assertNull($link()->badge);
        $this->write(['action'=>'submit','id'=>$id,'version'=>1]);
        self::assertSame('1 texto por revisar', $link()->badge->description);
        $this->teach(['action'=>'review','id'=>$id,'version'=>2,'approve'=>true,'note'=>'Private feedback']);
        self::assertNull($link()->badge);
        $this->write(['action'=>'layout','issueId'=>1,'layoutVersion'=>1,'pages'=>[[$id]]]);
        $this->write(['action'=>'submitIssue','issueId'=>1,'layoutVersion'=>2]);
        self::assertSame('1 número por revisar', $link()->badge->description);
        foreach (['Second', 'Third'] as $title) {
            $id = $this->write(['action'=>'save','story'=>['title'=>$title] + $story])['savedId'];
            $this->write(['action'=>'submit','id'=>$id,'version'=>1]);
        }
        $before = [scandir($dir), hash_file('sha256', $file)];
        $current = $link();
        self::assertSame(3, $current->badge->count);
        self::assertSame('2 textos y 1 número por revisar', $current->badge->description);
        self::assertNull($items[0]->badge);
        $html = (new WebAdminHtmlRenderer())->dashboard('/panel', 'test', moduleNavigation: [$current]);
        self::assertSame(2, substr_count($html, 'href="/panel/schoolpress"'));
        self::assertSame(2, substr_count($html, 'class="webadminShell-badge" aria-hidden="true"'));
        self::assertStringContainsString('webadminShell-visuallyHidden">, 2 textos y 1 número por revisar', $html);
        self::assertStringContainsString('<span>2 textos y 1 número por revisar</span>', $html);
        self::assertStringNotContainsString('Private', $html);
        self::assertSame($before, [scandir($dir), hash_file('sha256', $file)]);
        $this->teach(['action'=>'review','id'=>$id,'version'=>2,'approve'=>false,'note'=>'Try again']);
        $this->teach(['action'=>'publishIssue','issueId'=>1,'layoutVersion'=>3]);
        self::assertSame('1 texto por revisar', $link()->badge->description);
        $this->teach(['action'=>'withdrawIssue','issueId'=>1,'layoutVersion'=>4]);
        self::assertSame('1 texto por revisar', $link()->badge->description);
    }

    public function testOnlyRatifiedIssuesAreIndexableAndWithdrawalIsImmediate(): void
    {
        $this->enter();
        $saved = $this->write(['action'=>'save','story'=>[
            'id'=>'','version'=>0,'kind'=>'news','title'=>'Test & proof','lead'=>'Lead',
            'body'=>'Content','image'=>'','fastener'=>'tape',
        ]]);
        $id = $saved['savedId'];
        $this->write(['action'=>'submit','id'=>$id,'version'=>1]);
        $this->teach(['action'=>'review','id'=>$id,'version'=>2,'approve'=>true,'note'=>'Private feedback']);
        $this->write(['action'=>'layout','issueId'=>1,'layoutVersion'=>1,'pages'=>[[$id]]]);
        $this->write(['action'=>'submitIssue','issueId'=>1,'layoutVersion'=>2]);
        self::assertSame([['path'=>'/egunkaria/']],SchoolPress::sitemap($this->ctx));
        $state = $this->teach(['action'=>'publishIssue','issueId'=>1,'layoutVersion'=>3]);
        self::assertCount(3, $state['audit']);
        self::assertSame(['/egunkaria/','/egunkaria/1/'],array_column(SchoolPress::sitemap($this->ctx),'path'));
        $request = Request::fromInput(['REQUEST_METHOD'=>'GET','REQUEST_URI'=>'/egunkaria/1/']);
        $response = (new SchoolPress($this->ctx))->reader($request);
        self::assertSame(200, $response->status());
        self::assertStringContainsString('https://example.test/egunkaria/1/', $response->body());
        self::assertStringContainsString('Test &amp; proof', $response->body());
        self::assertStringNotContainsString('Private feedback', $response->body());
        self::assertStringNotContainsString('noindex', $response->body());
        $withMenu = $this->addSiteMenu()->reader($request)->body();
        self::assertSame(1, substr_count($withMenu, 'id="school"'));
        self::assertStringContainsString('Hemeroteka', $withMenu);
        $this->teach(['action'=>'withdrawIssue','issueId'=>1,'layoutVersion'=>4]);
        self::assertCount(1, SchoolPress::sitemap($this->ctx));
        $this->expectException(RequestError::class);
        $this->expectExceptionCode(404);
        (new SchoolPress($this->ctx))->reader($request);
    }
}
