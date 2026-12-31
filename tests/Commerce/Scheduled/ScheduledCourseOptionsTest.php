<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use App\Core\Commerce\Scheduled\{CourseOptions, Schedule, Store};

final class ScheduledCourseOptionsTest extends TestCase
{
    private Store $store;
    private Schedule $plan;
    private CourseOptions $options;
    private bool $allowed = true;
    private array $marked = [];

    protected function setUp(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->exec('PRAGMA foreign_keys=ON');
        $this->store = new Store($db, fn()=>1800000000,
            function(int $id) { $this->marked[] = $id; },
            function() { if (!$this->allowed) throw new DomainException('admin'); });
        foreach ($this->store->schema() as $sql) $db->exec($sql);
        $this->plan = new Schedule($this->store, new DateTimeZone('UTC'));
        $this->options = new CourseOptions($this->store, ['channels'=>['guided'=>'Clases']]);
    }

    private function group(array $overrides = []): array
    {
        return $overrides + [
            'product_id'=>'demo', 'channel'=>'guided', 'title'=>'Turno', 'course_type'=>'Yoga',
            'label'=>'Mañanas', 'category'=>'Interior', 'venue'=>'Norte', 'room'=>'A',
            'capacity'=>5, 'amount'=>1500, 'state'=>'draft', 'starts'=>'2031-02-01', 'ends'=>'2031-03-01',
            'opens'=>'2031-01-01T10:00', 'closes'=>'2031-02-01T10:00',
            'slots'=>[['day'=>1, 'from'=>'09:00', 'to'=>'10:00']],
        ];
    }

    private function state(): array
    {
        return $this->options->listing($this->plan->listing(true));
    }

    private function save(string $kind, string $label, ?string $id = null, ?string $parent = null): string
    {
        return $this->options->change('options.save', [
            'kind'=>$kind, 'id'=>$id, 'label'=>$label, 'parent_id'=>$parent, 'revision'=>$this->state()['revision'],
        ], 7)['id'];
    }

    private function delete(string $kind, string $id): void
    {
        $this->options->change('options.delete', ['kind'=>$kind, 'id'=>$id, 'revision'=>$this->state()['revision']], 7);
    }

    private function denied(string $code, callable $call): void
    {
        try {
            $call();
            self::fail('Expected '.$code);
        } catch (DomainException $error) {
            self::assertSame($code, $error->getMessage());
        }
    }

    public function testNewOptionsStartWithoutGroupReferencesWithOrWithoutAnIdField(): void
    {
        foreach ([[], ['id'=>null]] as $i=>$fields) {
            $created = $this->options->change('options.save', $fields + [
                'kind'=>'category', 'label'=>'Curso '.($i + 1), 'revision'=>$this->state()['revision'],
            ], 7);
            $items = array_column($this->state()['items'], null, 'id');
            self::assertSame(0, $items[$created['id']]['used']);
            self::assertFalse($items[$created['id']]['locked']);
        }
    }

    public function testManagerPermissionsValidationAndRoomOwnership(): void
    {
        $this->allowed = false;
        $this->denied('admin', fn()=>$this->save('category','Interior'));
        $this->allowed = true;
        $this->denied('field', fn()=>$this->save('channel','Private'));
        $this->denied('field', fn()=>$this->save('course_type',str_repeat('ñ',91)));
        $this->denied('field', fn()=>$this->save('category','  '));
        $this->denied('field', fn()=>$this->save('category',"\u{00a0}"));
        $this->denied('channel', fn()=>$this->options->check($this->group(['channel'=>'unknown'])));
        $this->denied('options_venue', fn()=>$this->save('room','A'));
        $category = $this->save('category','Interior');
        $this->denied('options_venue', fn()=>$this->save('room','A',null,$category));
        $north = $this->save('venue','Norte');
        $south = $this->save('venue','Sur');
        $this->denied('options_duplicate', fn()=>$this->save('venue','  NORTE  '));
        $room = $this->save('room','A',null,$north);
        $this->denied('options_used', fn()=>$this->delete('venue',$north));
        $this->denied('options_room', fn()=>$this->options->check($this->group(['venue'=>'Sur'])));
        $other = $this->save('room','A',null,$south);
        self::assertNotSame($room, $other);
        $this->options->check($this->group(['venue'=>'Sur']));
        $this->denied('options_duplicate', fn()=>$this->save('room','a',$other,$north));
        $this->delete('room',$other);
        $this->save('room','A',$room,$south);
        $this->delete('venue',$north);
        self::assertCount(3,$this->state()['items']);
        self::assertSame(8,(int)$this->store->scalar("SELECT COUNT(*) FROM sc_audit WHERE actor=7 AND action LIKE 'options.%'"));
    }

    public function testReadOnlyLegacyAdoptionAndTransactionalRename(): void
    {
        $first = $this->plan->save($this->group(), 7);
        $second = $this->plan->save($this->group(['venue'=>'Sur']), 7);
        $before = $this->state();
        self::assertCount(6,$before['items']);
        self::assertSame(0,(int)$this->store->scalar('SELECT COUNT(*) FROM sc_taxonomy'));
        $ids = array_column($before['items'],'id','label');
        $rooms = array_filter($before['items'], fn($row)=>$row['parent_id'] === $ids['Norte']);
        $room = reset($rooms)['id'];
        $this->denied('options_used',fn()=>$this->delete('course_type',$ids['Yoga']));
        $this->denied('options_used',fn()=>$this->save('room','B',$room,$ids['Sur']));
        $this->marked = [];
        $this->save('room','B',$room,$ids['Norte']);
        self::assertSame([$first],$this->marked);
        self::assertSame('A',$this->plan->group($second)['room']);
        $this->save('venue','Oeste',$ids['Norte']);
        $this->save('course_type','Pilates',$ids['Yoga']);
        $this->save('category','Bienestar',$ids['Interior']);
        $one = $this->plan->group($first);
        self::assertSame(['Oeste','B','Pilates','Bienestar',5],
            [$one['venue'],$one['room'],$one['course_type'],$one['category'],(int)$one['version']]);
        self::assertSame(3,(int)$this->plan->group($second)['version']);
        $this->denied('options_changed',fn()=>$this->options->change('options.save',[
            'revision'=>$before['revision'], 'kind'=>'category', 'label'=>'Stale',
        ],7));
        $this->denied('options_changed',fn()=>$this->plan->save($this->group(['options_revision'=>$before['revision']]),7,$this->options));
        $this->plan->removeDraft($first,5,7,$this->options);
        self::assertCount(6,$this->state()['items']);
        $this->delete('room',$room);
        $this->delete('venue',$ids['Norte']);
        self::assertCount(4,$this->state()['items']);
    }

    public function testQuickCreationRetriesAndRollbackProtectExistingBookings(): void
    {
        $group = $this->group(['request_id'=>'request-001', 'options_revision'=>$this->state()['revision']]);
        $this->options->check($group);
        $first = $this->plan->save($group,7,$this->options);
        $this->options->check($group);
        self::assertSame($first,$this->plan->save($group,7,$this->options));
        $second = $this->plan->save($this->group(['course_type'=>'']),7,$this->options);
        self::assertSame(4,(int)$this->store->scalar('SELECT COUNT(*) FROM sc_taxonomy'));
        $this->denied('changed',fn()=>$this->plan->save($this->group(['id'=>$first,'version'=>0,'category'=>'Orphan']),7,$this->options));
        self::assertSame(4,(int)$this->store->scalar('SELECT COUNT(*) FROM sc_taxonomy'));
        $this->store->run("INSERT INTO sc_holds (id,group_id,owner_hash,status,created_at,expires_at,amount,member_amount,currency)
            VALUES('hold',?,'owner','held',1800000000,1800000060,1500,1500,'eur')", [$second]);
        $ids = array_column($this->state()['items'],'id','label');
        $this->marked = [];
        $locked = array_column($this->state()['items'],'locked','label');
        self::assertTrue($locked['Norte']);
        self::assertTrue($locked['A']);
        self::assertFalse($locked['Interior']);
        $this->denied('options_occupied',fn()=>$this->save('venue','Este',$ids['Norte']));
        $this->denied('options_occupied',fn()=>$this->save('room','Grande',$ids['A'],$ids['Norte']));
        self::assertSame([],$this->marked);
        self::assertSame(1,(int)$this->plan->group($first)['version']);
        self::assertSame('Norte',$this->plan->group($first)['venue']);
        self::assertSame('A',$this->plan->group($second)['room']);
    }
}
