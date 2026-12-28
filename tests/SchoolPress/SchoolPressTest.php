<?php

declare(strict_types=1);

use App\Core\Http\Request;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\WebAdmin\SchoolPressProvider;
use App\Core\SchoolPress\Classroom;
use App\Core\SchoolPress\RequestError;
use App\Core\SchoolPress\SchoolPress;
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
        $this->teach(['action'=>'withdrawIssue','issueId'=>1,'layoutVersion'=>4]);
        self::assertCount(1, SchoolPress::sitemap($this->ctx));
        $this->expectException(RequestError::class);
        $this->expectExceptionCode(404);
        (new SchoolPress($this->ctx))->reader($request);
    }
}
