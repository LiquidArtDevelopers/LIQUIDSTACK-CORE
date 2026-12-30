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
        'image'=>'', 'fastener'=>'tape', 'createId'=>'1234567890abcdef1234567890abcdef',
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
        $other = ['lead'=>'Edited lead'] + $edit;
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

    public function testTeacherDeletionRequiresConfirmationAndCannotBeUndoneByDelayedAutosaves(): void
    {
        $save = ['action'=>'save', 'story'=>self::STORY];
        $saved = $this->write($save);
        $id = $saved['savedId'];
        $delete = ['action'=>'deleteStory', 'id'=>$id, 'version'=>1, 'confirmed'=>true, 'placements'=>[]];
        self::assertArrayNotHasKey('storyPlacements', $saved);
        $this->denied(fn()=>$this->write($delete), 403, 'forbidden'); // Author with layout permission.
        $this->denied(fn()=>$this->staff->request($this->teacher, $delete, 'wrong'), 403, 'csrf');
        $this->denied(fn()=>$this->teach(['confirmed'=>'true'] + $delete), 422, 'invalid');
        $this->denied(fn()=>$this->teach(['version'=>0] + $delete), 409, 'conflict');
        $this->denied(fn()=>$this->teach(['id'=>'other'] + $delete), 409, 'conflict');
        self::assertSame($saved['stories'], $this->room->request($this->pupil)['stories']);
        $after = $this->teach($delete);
        self::assertSame([], $after['stories']);
        self::assertCount(1, $after['audit']);
        self::assertSame('deleteStory', $after['audit'][0]['type']);
        self::assertSame(self::STORY['title'], $after['audit'][0]['title']);
        self::assertSame('', $after['audit'][0]['note']);
        $this->denied(fn()=>$this->teach($delete), 409, 'conflict');
        $this->denied(fn()=>$this->write($save), 409, 'conflict');
        $this->denied(fn()=>$this->write(['action'=>'save','story'=>['id'=>$id,'version'=>1]+self::STORY]), 403, 'forbidden');
        self::assertSame([], $this->room->request($this->pupil)['stories']);
    }

    public function testSentAndReturnedInterviewsCanBeDeletedWithoutApprovingThem(): void
    {
        foreach (['sent', 'returned'] as $status) {
            $story = ['kind'=>'interview','createId'=>bin2hex(random_bytes(16)),
                'pairs'=>[['question'=>'Zer?', 'answer'=>'Hori!']]] + self::STORY;
            $id = $this->write(['action'=>'save', 'story'=>$story])['savedId'];
            $this->write(['action'=>'submit', 'id'=>$id, 'version'=>1]);
            if ($status === 'returned') {
                $this->teach(['action'=>'review', 'id'=>$id, 'version'=>2, 'approve'=>false, 'note'=>'Berrikusi']);
            }
            $after = $this->teach(['action'=>'deleteStory', 'id'=>$id, 'version'=>$status==='sent' ? 2 : 3,
                'confirmed'=>true, 'placements'=>[]]);
            self::assertSame([], $after['stories']);
            self::assertSame(['stories'=>0, 'issues'=>0], Classroom::pendingReviews($this->root));
        }
    }

    public function testDeleteIsAtomicAcrossPublishedReviewAndDraftIssuesAndPreservesPageBreaks(): void
    {
        $id = $this->write(['action'=>'save', 'story'=>self::STORY])['savedId'];
        $this->write(['action'=>'submit', 'id'=>$id, 'version'=>1]);
        $this->teach(['action'=>'review', 'id'=>$id, 'version'=>2, 'note'=>'', 'approve'=>true]);
        $first = ['action'=>'layout', 'issueId'=>1, 'layoutVersion'=>1, 'pages'=>[
            ['widget-maze:34'], [$id], ['widget-weather','widget-sudoku:23:4'],
        ]];
        $this->teach($first);
        $this->teach(['action'=>'submitIssue', 'issueId'=>1, 'layoutVersion'=>2]);
        $this->teach(['action'=>'createIssue', 'date'=>'2026-12-29']);
        $this->teach(['action'=>'layout', 'issueId'=>2, 'layoutVersion'=>1, 'pages'=>[[$id,'widget-weather']]]);
        $this->teach(['action'=>'submitIssue', 'issueId'=>2, 'layoutVersion'=>2]);
        $published = $this->teach(['action'=>'publishIssue', 'issueId'=>2, 'layoutVersion'=>3]);
        $public = $this->room->publication(2);
        $delete = ['action'=>'deleteStory', 'id'=>$id, 'version'=>3, 'confirmed'=>true,
            'placements'=>$published['storyPlacements'][$id]];
        self::assertSame([[1,3],[2,4]], $delete['placements']);
        $this->denied(fn()=>$this->teach($delete), 409, 'conflict');
        $this->denied(fn()=>$this->teach(['placements'=>[]] + $delete), 409, 'conflict');
        self::assertSame($public, $this->room->publication(2));
        $preserved = $this->teach(['action'=>'openIssue','issueId'=>1]);
        self::assertSame('review', $preserved['issue']['status']);
        self::assertSame($first['pages'], $preserved['pages']);
        self::assertSame($published['audit'], $preserved['audit']);

        $withdrawn = $this->teach(['action'=>'withdrawIssue', 'issueId'=>2, 'layoutVersion'=>4]);
        $this->denied(fn()=>$this->teach($delete), 409, 'conflict'); // Stale confirmation dialog.
        $this->teach(['action'=>'createIssue', 'date'=>'2026-12-30']);
        $other = $this->teach(['action'=>'layout', 'issueId'=>3, 'layoutVersion'=>1, 'pages'=>[['widget-maze:8']]]);
        $deleted = $this->teach(['placements'=>$withdrawn['storyPlacements'][$id]] + $delete);
        self::assertSame($other['issue'], $deleted['issue']);
        self::assertSame($other['pages'], $deleted['pages']);
        self::assertSame([], $deleted['stories']);
        self::assertSame([], $deleted['storyPlacements']);
        $one = $this->teach(['action'=>'openIssue','issueId'=>1]);
        self::assertSame('draft', $one['issue']['status']);
        self::assertSame(4, $one['layoutVersion']);
        self::assertSame([['widget-maze:34'],[],['widget-weather','widget-sudoku:23:4']], $one['pages']);
        $this->denied(fn()=>$this->teach(['action'=>'submitIssue','issueId'=>1,'layoutVersion'=>4]), 422, 'emptyIssue');
        $this->denied(fn()=>$this->write(['layoutVersion'=>3]+$first), 409, 'conflict');
        $this->denied(fn()=>$this->write(['layoutVersion'=>4]+$first), 422, 'layout');
        $two = $this->teach(['action'=>'openIssue','issueId'=>2]);
        self::assertSame([['widget-weather']], $two['pages']);
        self::assertSame(6, $two['layoutVersion']);
        $this->teach(['action'=>'submitIssue','issueId'=>2,'layoutVersion'=>6]);
        $this->teach(['action'=>'publishIssue','issueId'=>2,'layoutVersion'=>7]);
        self::assertSame([], $this->room->publication(2)['stories']);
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
