<?php

declare(strict_types=1);

use App\Core\SchoolPress\Classroom;
use App\Core\SchoolPress\RequestError;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class SchoolPressRetryTest extends TestCase
{
    private const IDENTITY = ['name'=>'Test', 'shortName'=>'T', 'school'=>'Eskola', 'tagline'=>'Egunkaria', 'theme'=>'baserri'];
    private const STORY = [
        'id'=>'', 'version'=>0, 'kind'=>'news', 'title'=>'Gaur', 'lead'=>'Lead', 'body'=>'A',
        'image'=>'garden', 'fastener'=>'tape', 'createId'=>'1234567890abcdef1234567890abcdef',
    ];
    private string $root;
    private Classroom $room;
    private Classroom $staff;
    private array $teacher = ['csrf'=>'demo', 'actor'=>'teacher', 'epoch'=>1];
    private array $pupil = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/schoolpress-retry-' . bin2hex(random_bytes(10));
        mkdir($this->root, 0700, true);
        $this->room = new Classroom($this->root, self::IDENTITY);
        $this->staff = new Classroom($this->root, self::IDENTITY, $this->teacher);
        $this->teach(['action'=>'access', 'open'=>true]);
        $this->enable('fox');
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

    private function enable(string $animal): void
    {
        $login = ['id'=>$animal, 'password'=>'1754'];
        $this->teach(['action'=>'profile', 'enabled'=>true, 'layoutAllowed'=>true] + $login);
        $this->pupil = [];
        $this->room->request($this->pupil);
        $this->write(['action'=>'login'] + $login);
    }

    private function write(array $post): array
    {
        return $this->room->request($this->pupil, $post, $this->pupil['csrf']);
    }

    private function denied(callable $run, int $status, string $reason): void
    {
        try {
            $run();
            self::fail('Unexpected write');
        } catch (RequestError $e) {
            self::assertSame($status, $e->getCode());
            self::assertSame($reason, $e->getMessage());
        }
    }

    public function testFirstSaveRetrySurvivesReopeningWithoutMergingDistinctDrafts(): void
    {
        $post = ['action'=>'save', 'story'=>self::STORY];
        $first = $this->write($post);
        $this->room = new Classroom($this->root, self::IDENTITY);
        $replay = $this->write($post);
        self::assertSame($first['savedId'], $replay['savedId']);
        self::assertSame($first['stories'], $replay['stories']);
        self::assertCount(1, $replay['stories']);
        self::assertSame(1, $replay['stories'][0]['version']);

        $second = $this->write(['action'=>'save', 'story'=>['createId'=>str_repeat('f', 32)] + self::STORY]);
        self::assertNotSame($first['savedId'], $second['savedId']);
        self::assertCount(2, $second['stories']);
        $this->enable('owl');
        $other = $this->write($post);
        self::assertNotSame($first['savedId'], $other['savedId']);
        self::assertCount(1, $other['stories']);
        self::assertSame('owl', $other['stories'][0]['owner']);
        self::assertCount(3, $this->staff->request($this->teacher)['stories']);
    }

    public function testRetryCannotAcknowledgeDifferentContentOrUndoAnEditOrSubmission(): void
    {
        $post = ['action'=>'save', 'story'=>self::STORY];
        $first = $this->write($post);
        $changed = ['body'=>'B'] + self::STORY;
        $this->denied(fn()=>$this->write(['action'=>'save', 'story'=>$changed]), 409, 'conflict');
        $edit = ['id'=>$first['savedId'], 'version'=>1] + $changed;
        $this->write(['action'=>'save', 'story'=>$edit]);
        $this->denied(fn()=>$this->write($post), 409, 'conflict');
        $this->write(['action'=>'submit', 'id'=>$first['savedId'], 'version'=>2]);
        $this->denied(fn()=>$this->write($post), 409, 'conflict');
        $stories = $this->room->request($this->pupil)['stories'];
        self::assertCount(1, $stories);
        self::assertSame('B', $stories[0]['body']);
        self::assertSame('sent', $stories[0]['status']);
        self::assertSame(3, $stories[0]['version']);
    }

    public function testLostEditAndSubmissionResponsesAreSafeToRetryButConflictingChangesAreNot(): void
    {
        $id = $this->write(['action'=>'save', 'story'=>self::STORY])['savedId'];
        $edit = ['id'=>$id, 'version'=>1, 'title'=>'B'] + self::STORY;
        $this->write(['action'=>'save', 'story'=>$edit]);
        $again = $this->write(['action'=>'save', 'story'=>$edit]);
        self::assertSame(2, $again['stories'][0]['version']);
        $other = ['image'=>'bridge'] + $edit;
        $this->denied(fn()=>$this->write(['action'=>'save', 'story'=>$other]), 409, 'conflict');
        $send = ['action'=>'submit', 'id'=>$id, 'version'=>2];
        $this->write($send);
        $again = $this->write($send);
        self::assertSame('sent', $again['stories'][0]['status']);
        self::assertSame(3, $again['stories'][0]['version']);
        $this->teach(['action'=>'review', 'id'=>$id, 'version'=>3, 'approve'=>false, 'note'=>'Zuzendu']);
        $this->denied(fn()=>$this->write($send), 409, 'conflict');
    }

    public function testInterviewRetryAndInvalidCreationKeys(): void
    {
        $interview = [
            'kind'=>'interview', 'guest'=>'cow', 'farewell'=>'Gero arte',
            'pairs'=>[['question'=>'Zer?', 'answer'=>'Hori!']],
        ] + self::STORY;
        foreach (['', null, [], 123, str_repeat('g', 32), str_repeat('0', 33)] as $key) {
            $this->denied(fn()=>$this->write(['action'=>'save', 'story'=>['createId'=>$key] + $interview]), 422, 'invalid');
        }
        $first = $this->write(['action'=>'save', 'story'=>$interview]);
        self::assertSame($first['savedId'], $this->write(['action'=>'save', 'story'=>$interview])['savedId']);
        $this->denied(fn()=>$this->write(['action'=>'save', 'story'=>['farewell'=>'Agur'] + $interview]), 409, 'conflict');
        self::assertSame($interview['pairs'], $first['stories'][0]['pairs']);
        self::assertCount(1, $this->room->request($this->pupil)['stories']);
    }

    public function testPreviousClientsKeepSingleIssueSupportButCannotOverwriteAnotherIssue(): void
    {
        $legacy = self::STORY;
        unset($legacy['createId']);
        $id = $this->write(['action'=>'save', 'story'=>$legacy])['savedId'];
        $this->write(['action'=>'submit', 'id'=>$id, 'version'=>1]);
        $this->teach(['action'=>'review', 'id'=>$id, 'version'=>2, 'note'=>'', 'approve'=>true]);
        $first = $this->teach(['action'=>'layout', 'layoutVersion'=>1, 'layout'=>[$id]]);
        self::assertSame([[$id]], $first['pages']);
        $this->teach(['action'=>'createIssue', 'date'=>'2026-12-29']);
        $second = $this->write(['action'=>'layout', 'layoutVersion'=>1, 'issueId'=>2, 'pages'=>[['widget-maze:23']]]);
        self::assertSame($first['layoutVersion'], $second['layoutVersion']);
        foreach ([['layout'=>[$id]], ['pages'=>[['widget-weather']]]] as $items) {
            $post = ['action'=>'layout', 'layoutVersion'=>2] + $items;
            $this->denied(fn()=>$this->teach($post), 422, 'invalid');
            $this->denied(fn()=>$this->write($post), 422, 'invalid');
        }
        foreach ([$first, $second] as $expected) {
            $actual = $this->teach(['action'=>'openIssue', 'issueId'=>$expected['issue']['id']]);
            self::assertSame($expected['pages'], $actual['pages']);
            self::assertSame($expected['layoutVersion'], $actual['layoutVersion']);
        }
    }
}
