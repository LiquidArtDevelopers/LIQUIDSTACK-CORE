<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use App\Core\Commerce\Scheduled\{Inventory,Schedule,Store,Transfers};

final class ScheduledInventoryTest extends TestCase
{
    private int $now=1800000000;
    private Store $store;
    private Schedule $plan;
    private Inventory $inventory;
    private array $input;
    private array $signals=[];

    protected function setUp(): void {
        $this->store=new Store(new PDO('sqlite::memory:'),fn()=>$this->now,function($id,$deadlines) {
            self::assertFalse($this->store->db->inTransaction());
            $this->signals[]=$id;
        });
        $this->store->db->exec('PRAGMA foreign_keys=ON');
        foreach (array_merge($this->store->schema(),$this->store->schema()) as $sql) $this->store->db->exec($sql);
        $this->plan=new Schedule($this->store,new DateTimeZone('Europe/Madrid'));
        $this->inventory=new Inventory($this->store,$this->plan);
        foreach (range(1,3) as $i) $this->inventory->customer('account'.$i,'Test '.$i,'650000100');
        $this->input=['title'=>'Yoga','category'=>'Indoor','channel'=>'guided','venue'=>'Centro','room'=>'A','label'=>'A','product_id'=>'yoga',
            'starts'=>'2027-01-11','ends'=>'2027-06-20','opens'=>'2026-12-01T10:00','closes'=>'2027-02-01T20:00','amount'=>20000,'member_price'=>15000,
            'slots'=>[['day'=>1,'from'=>'18:30','to'=>'19:25'],['day'=>3,'from'=>'18:30','to'=>'19:25']],'capacity'=>1,'state'=>'open'];
        $this->plan->save($this->input,1);
    }
    private function denied(callable $fn,string $message): void {
        try {$fn();self::fail('accepted '.$message);} catch(DomainException $e){self::assertSame($message,$e->getMessage());}
    }
    private function order(int $group=1,int $u=1): array {
        $h=$this->inventory->hold($group,'visitor'.$u,$u,false,'client'.$u);
        $intent=['intent_id'=>'pi_'.$h['id'],'account_id'=>'acct_staff'];
        $this->inventory->bind($h['id'],'visitor'.$u,$u,$intent);
        return ['event_id'=>'evt_'.$h['id'],'type'=>'authorized','hold_id'=>$h['id'],'amount'=>20000,'currency'=>'eur']+$intent;
    }
    private function paid(array $order): array {
        $this->inventory->event($order);
        return $this->inventory->event(['type'=>'paid','event_id'=>'paid_'.$order['hold_id']]+$order);
    }
    public function testOnlyUnusedDraftsCanBeRemovedAndReplayingTheirCreationCannotResurrectThem(): void {
        $options=new App\Core\Commerce\Scheduled\CourseOptions($this->store,['channels'=>['guided'=>'Clases']]);
        $draft=['state'=>'draft','request_id'=>'draft-qa-04','course_type'=>'Movilidad']+$this->input;
        $id=$this->plan->save($draft,2,$options);
        self::assertSame([$id=>true],$this->plan->removableDrafts());
        $this->denied(fn()=>$this->plan->removeDraft(1,1,2,$options),'not_removable');
        $this->denied(fn()=>$this->plan->removeDraft($id,2,2,$options),'changed');
        $this->plan->removeDraft($id,1,2,$options);
        self::assertSame([],$this->plan->removableDrafts());
        self::assertCount(1,$this->plan->listing(true));
        self::assertSame(0,(int)$this->store->scalar('SELECT COUNT(*) FROM sc_group_types'));
        self::assertSame(1,(int)$this->store->scalar("SELECT COUNT(*) FROM sc_taxonomy WHERE kind='course_type'"));
        self::assertSame($id,end($this->signals));
        $this->denied(fn()=>$this->plan->save($draft,2,$options),'changed');
        $this->denied(fn()=>$this->plan->removeDraft($id,1,2,$options),'group');
        self::assertSame(1,(int)$this->store->scalar("SELECT COUNT(*) FROM sc_audit WHERE action='group.delete' AND actor=2"));
    }
    public function testEvenAReleasedHoldOrAWaitingChildProtectsADraft(): void {
        $options=new App\Core\Commerce\Scheduled\CourseOptions($this->store,['channels'=>['guided'=>'Clases']]);
        $hold=$this->inventory->hold(1,'test',null,false,'qa-history');
        $this->inventory->release($hold['id'],'test',null);
        $this->plan->save(['id'=>1,'version'=>1,'state'=>'draft']+$this->input,1);
        $this->denied(fn()=>$this->plan->removeDraft(1,2,1,$options),'not_removable');
        $parent=$this->plan->save(['state'=>'draft']+$this->input,1);
        $this->plan->save(['state'=>'standby','predecessor'=>$parent]+$this->input,1);
        self::assertSame([],$this->plan->removableDrafts());
        $this->denied(fn()=>$this->plan->removeDraft($parent,1,1,$options),'not_removable');
        self::assertCount(3,$this->plan->listing(true));
    }
    public function testDeadlineAndRetryAreIndependentOfBrowserAndOfCron(): void {
        $a=$this->inventory->hold(1,'first',null,false,'ip');
        $this->now+=299;
        self::assertSame($a,$this->inventory->hold(1,'first',null,false,'ip'));
        $this->denied(fn()=>$this->inventory->hold(1,'second',2,false,'ip'),'full');
        $this->denied(fn()=>$this->inventory->claim($a['id'],'other',1,true),'owner');
        self::assertSame(15000,$this->inventory->claim($a['id'],'first',1,true)['amount']);
        $this->now++;
        $this->denied(fn()=>$this->inventory->claim($a['id'],'first',1,true),'expired');
        self::assertSame(1,$this->plan->listing()[0]['free']);
        $this->order(1,2);
        self::assertSame(1,$this->inventory->sweep());
        self::assertSame(0,$this->plan->listing()[0]['free']);
    }
    public function testOnlyPaidOpensSuccessorAndRefundDoesNotCloseIt(): void {
        $next=$this->plan->save(['label'=>'B','room'=>'B','state'=>'standby','predecessor'=>1]+$this->input,1);
        $order=$this->order();
        self::assertCount(1,$this->plan->listing());
        $this->denied(fn()=>$this->inventory->event(['amount'=>1]+$order),'payment');
        $this->denied(fn()=>$this->inventory->event(['account_id'=>'acct_wrong']+$order),'payment');
        $this->inventory->event($order);
        self::assertCount(1,$this->plan->listing());
        $h=$this->paid($order);
        self::assertSame('paid',$this->paid($order)['status']);
        self::assertSame('open',$this->plan->group($next)['state']);
        self::assertSame(1,$this->plan->listing()[0]['paid']);
        $this->inventory->refund($h['id'],1);
        self::assertSame(0,$this->plan->listing()[0]['free']);
        $this->inventory->event(['type'=>'refunded','event_id'=>'refunded','refund_id'=>'re_1']+$order);
        self::assertSame(1,$this->plan->listing()[0]['free']);
        self::assertSame('refunded',$this->paid($order)['status']);
        self::assertCount(2,$this->plan->listing());
    }
    public function testLatePaymentCannotStealAReassignedPlace(): void {
        $order=$this->order();
        $this->now+=301;
        $this->paid($this->order(1,2));
        self::assertSame('late_refund',$this->paid($order)['status']);
        self::assertSame(['paid'=>1,'held'=>0,'offered'=>0],$this->plan->counts(1,$this->now));
    }
    private function directory(): App\Core\Commerce\Scheduled\Directory {
        return new App\Core\Commerce\Scheduled\Directory($this->store,new App\Core\Commerce\Scheduled\Communications\Recipients($this->store->db,'ls_accounts_'),
            new App\Core\Commerce\Scheduled\Communications\Communications($this->store->db,fn()=>$this->now),static fn()=>null);
    }
    private function review(): array {
        return Transfers::revisions($this->plan->listing(true),$this->directory()->bookings(null));
    }
    public function testWithdrawalRequiresAnExplicitSeatDecisionAndAPaidBookingInTheReviewedGroup(): void {
        $order=$this->order();
        $id=$order['hold_id'];
        $this->denied(fn()=>$this->inventory->cancel($id,7,1,'release'),'booking');
        $this->inventory->event($order);
        $this->denied(fn()=>$this->inventory->cancel($id,7,1,'retain'),'booking');
        $this->paid($order);
        $this->denied(fn()=>$this->inventory->cancel($id,0,1,'retain'),'admin');
        foreach (['','yes','0','RETAIN'] as $choice) {
            $this->denied(fn()=>$this->inventory->cancel($id,7,1,$choice),'field');
        }
        $this->plan->save(['room'=>'B']+$this->input,1);
        $moves=new Transfers($this->store,$this->plan);
        $offer=$moves->propose(1,2,7,$this->review())[1];
        $moves->decide($offer,1,true);
        $this->denied(fn()=>$this->inventory->cancel($id,7,1,'release'),'changed');
        $this->inventory->refund($id,7);
        $this->denied(fn()=>$this->inventory->cancel($id,7,2,'retain'),'booking');
        $this->inventory->event(['type'=>'refunded','event_id'=>'refunded','refund_id'=>'re_1']+$order);
        $this->denied(fn()=>$this->inventory->cancel($id,7,2,'release'),'booking');
        self::assertSame(0,(int)$this->store->scalar('SELECT COUNT(*) FROM sc_cancellations'));
    }
    public function testReleasedSeatCanBeBookedAgainWithoutLosingTheOriginalReceipt(): void {
        $order=$this->order();
        $paid=$this->paid($order);
        $id=$paid['id'];
        $this->signals=[];
        $this->now+=50;
        $receipt=$this->inventory->cancel($id,7,1,'release');
        self::assertSame(['id'=>$id,'user_id'=>1,'group_id'=>1,'status'=>'withdrawn',
            'seat_action'=>'release','cancelled_at'=>$this->now],$receipt);
        $this->now+=20;
        self::assertSame($receipt,$this->inventory->cancel($id,8,1,'release'));
        $this->denied(fn()=>$this->inventory->cancel($id,7,1,'retain'),'changed');
        $this->denied(fn()=>$this->inventory->refund($id,7),'refund');
        self::assertSame([1],$this->signals);
        self::assertSame([7],$this->store->run("SELECT actor FROM sc_audit WHERE action='booking.cancel.release' AND target=?",[$id])->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame($paid,$this->inventory->get($id));
        self::assertSame('withdrawn',$this->inventory->bookingStatus($id));
        $booking=$this->directory()->bookings(1)[0];
        self::assertSame('paid',$booking['payment_status']);
        self::assertSame($receipt,array_intersect_key($booking,$receipt));
        self::assertSame([],$this->directory()->bookings(2));
        self::assertSame(1,$this->plan->listing()[0]['free']);
        $replacement=$this->paid($this->order());
        self::assertNotSame($id,$replacement['id']);
        $this->denied(fn()=>$this->order(),'duplicate');
        foreach (['authorized','paid','canceled'] as $type) {
            $this->inventory->event(['type'=>$type,'event_id'=>'delayed_'.$type]+$order);
        }
        self::assertSame($paid,$this->inventory->get($id));
        self::assertSame(1,$this->plan->counts(1,$this->now)['paid']);
        self::assertSame(['paid','withdrawn'],array_column($this->directory()->bookings(1),'status'));
    }
    public function testRetainedSeatCountsAgainstCapacityAndNeverMovesWithTheRemainingParticipants(): void {
        $this->plan->save(['capacity'=>2,'id'=>1,'version'=>1]+$this->input,1);
        $this->plan->save(['room'=>'B']+$this->input,1);
        $moves=new Transfers($this->store,$this->plan);
        $order=$this->order();
        $id=$this->paid($order)['id'];
        $review=$this->review();
        $this->inventory->cancel($id,7,1,'retain');
        $this->denied(fn()=>$moves->propose(1,2,7,$review),'changed');
        $next=$this->plan->save(['room'=>'C','state'=>'standby','predecessor'=>1]+$this->input,1);
        self::assertSame('standby',$this->plan->group($next)['state']);
        $this->paid($this->order(1,2));
        self::assertSame('open',$this->plan->group($next)['state']);
        $group=$this->plan->listing()[0];
        self::assertSame(1,$group['paid']);
        self::assertSame(1,$group['retained']);
        self::assertSame(0,$group['free']);
        $this->denied(fn()=>$this->order(1,3),'full');
        $this->denied(fn()=>$this->plan->save(['id'=>1,'version'=>2]+$this->input,7),'capacity');
        self::assertSame([2],array_keys($moves->propose(1,2,7,$this->review())));
        foreach (['refund_pending','refund_failed','refunded'] as $type) {
            $this->inventory->event(['type'=>$type,'event_id'=>$type,'refund_id'=>'re_1']+$order);
            self::assertSame(1,$this->plan->counts(1,$this->now)['retained']);
            self::assertSame(0,$this->plan->listing()[0]['free']);
            self::assertSame('withdrawn',$this->inventory->bookingStatus($id));
        }
        self::assertSame('refunded',$this->directory()->bookings(1)[0]['payment_status']);
    }
    public function testWithdrawalRevokesThePendingMoveAndInvalidatesBothGroupsAfterCommit(): void {
        $this->plan->save(['room'=>'B']+$this->input,1);
        $id=$this->paid($this->order())['id'];
        $moves=new Transfers($this->store,$this->plan);
        $offer=$moves->propose(1,2,7,$this->review())[1];
        $this->signals=[];
        $this->store->db->exec("CREATE TRIGGER reject_cancel BEFORE INSERT ON sc_audit
            WHEN NEW.action='booking.cancel.retain' BEGIN SELECT RAISE(ABORT,'audit failed'); END");
        try {
            $this->inventory->cancel($id,7,1,'retain');
            self::fail('Missing audit failure');
        } catch (PDOException $error) {
            self::assertStringContainsString('audit failed',$error->getMessage());
        }
        self::assertSame([],$this->signals);
        self::assertSame('paid',$this->inventory->bookingStatus($id));
        self::assertSame(1,$this->plan->counts(2,$this->now)['offered']);
        $this->store->db->exec('DROP TRIGGER reject_cancel');
        $this->inventory->cancel($id,7,1,'retain');
        self::assertEqualsCanonicalizing([1,2],$this->signals);
        self::assertSame('withdrawn',$this->store->scalar('SELECT state FROM sc_moves'));
        self::assertSame(0,$this->plan->counts(2,$this->now)['offered']);
        self::assertNull($this->directory()->bookings(1)[0]['move_id']);
        $this->denied(fn()=>$moves->decide($offer,1,true),'move');
        $this->denied(fn()=>$moves->decide($offer,1,false),'move');
        $this->denied(fn()=>$moves->withdraw($offer,7),'move');
        self::assertSame('paid',$this->inventory->get($id)['status']);
    }
    public function testTransferCannotSendToReplacedParticipantsOrChangedGroups(): void {
        $this->plan->save(['room'=>'B','capacity'=>3]+$this->input,1);
        $moves=new Transfers($this->store,$this->plan);
        $first=$this->order();
        $h=$this->paid($first);
        $review=$this->review();
        $this->plan->save(['room'=>'C','id'=>2,'version'=>1,'capacity'=>3]+$this->input,2);
        $this->denied(fn()=>$moves->propose(1,2,1,$review),'changed');
        $review=$this->review();
        $this->plan->save(['id'=>1,'version'=>1,'state'=>'closed']+$this->input,2);
        $this->denied(fn()=>$moves->propose(1,2,1,$review),'changed');
        $this->plan->save(['id'=>1,'version'=>2]+$this->input,2);
        $review=$this->review();
        $this->inventory->refund($h['id'],2);
        $this->inventory->event(['type'=>'refunded','event_id'=>'refunded','refund_id'=>'re_1']+$first);
        $this->paid($this->order(1,2));
        self::assertSame(1,$this->plan->counts(1,$this->now)['paid']);
        self::assertSame(3,(int)$this->plan->group(1)['version']);
        $this->denied(fn()=>$moves->propose(1,2,1,$review),'changed');
        $review=$this->review();
        $this->paid($this->order(2,3));
        $this->denied(fn()=>$moves->propose(1,2,1,$review),'changed');
        self::assertSame('open',$this->plan->group(1)['state']);
        self::assertSame(0,(int)$this->store->scalar("SELECT COUNT(*) FROM sc_moves"));
        self::assertSame([2],array_keys($moves->propose(1,2,1,$this->review())));
    }
    public function testCannotMergeIntoAnotherPaidOrReservedPlaceForTheSamePerson(): void {
        $this->plan->save(['room'=>'B','capacity'=>3]+$this->input,1);
        $moves=new Transfers($this->store,$this->plan);
        $this->paid($this->order());
        $other=$this->order(2,1);
        $this->denied(fn()=>$moves->propose(1,2,1,$this->review()),'busy');
        $this->paid($other);
        $this->denied(fn()=>$moves->propose(1,2,1,$this->review()),'busy');
        self::assertSame(0,(int)$this->store->scalar("SELECT COUNT(*) FROM sc_moves"));
    }
    public function testMoveReservesBothUntilChoiceAndNeverMovesSilently(): void {
        $this->plan->save(['capacity'=>2,'id'=>1,'version'=>1]+$this->input,1);
        $this->plan->save(['room'=>'B','capacity'=>2]+$this->input,1);
        $a=$this->paid($this->order());
        $b=$this->paid($this->order(1,2));
        $this->denied(fn()=>$this->plan->save(['room'=>'C','id'=>1,'capacity'=>2,'version'=>2]+$this->input,1),'move_required');
        $moves=new Transfers($this->store,$this->plan);
        $ids=$moves->propose(1,2,1,$this->review());
        self::assertSame(1,$this->inventory->get($a['id'])['group_id']);
        $this->denied(fn()=>$this->order(2,3),'full');
        $this->denied(fn()=>$moves->decide($ids[1],2,true),'move');
        self::assertSame(2,$moves->decide($ids[1],1,true)['group_id']);
        self::assertSame('refunding',$moves->decide($ids[2],2,false)['status']);
        self::assertSame(1,$this->inventory->get($b['id'])['group_id']);
        self::assertSame(1,$this->plan->listing()[1]['free']);
    }
    public function testTransfersCannotOutliveTheirNotificationsOrTheClass(): void {
        $messages=new App\Core\Commerce\Scheduled\Communications\Communications($this->store->db,fn()=>$this->now,'34');
        $messages->install();
        $this->plan->save(['room'=>'B']+$this->input,1);
        $h=$this->paid($this->order());
        $moves=new Transfers($this->store,$this->plan,$messages);
        $enqueue=function(array $ids) use ($messages) {
            $messages->send(1,8,'Cambio de horario','transfer-'.$ids[1]);
            $messages->queue(8,'transfer-batch-'.$ids[1],[['id'=>1,'email'=>'qa@example.org','name'=>'Ana']],'Horario','Revisa tus horarios.');
        };
        $this->denied(fn()=>$moves->propose(1,2,8,$this->review(),static function($ids) use ($enqueue) {
            $enqueue($ids);
            throw new DomainException('rollback');
        }),'rollback');
        foreach (['sc_mail_jobs','sc_chat_messages','sc_moves'] as $table) {
            self::assertSame(0,(int)$this->store->scalar("SELECT COUNT(*) FROM $table"));
        }
        self::assertSame('open',$this->plan->group(1)['state']);
        $first=$moves->propose(1,2,8,$this->review(),$enqueue)[1];
        self::assertSame(1,(int)$this->store->scalar('SELECT COUNT(*) FROM sc_mail_jobs'));
        self::assertSame(1,$moves->withdraw($first,8));
        $this->denied(fn()=>$moves->decide($first,1,true),'move');
        self::assertSame(0,$this->plan->counts(2,$this->now)['offered']);
        $second=$moves->propose(1,2,8,$this->review(),$enqueue)[1];
        $this->now=strtotime('2027-06-21T00:01:00+02:00');
        $this->denied(fn()=>$moves->decide($second,1,true),'move');
        self::assertSame(1,$moves->expire());
        self::assertSame(0,$moves->expire());
        self::assertSame(1,$this->inventory->get($h['id'])['group_id']);
        self::assertSame('paid',$this->inventory->get($h['id'])['status']);
    }

    public function testBothQuotesRemainFixedWhenMemberLogsInAfterPriceChange(): void {
        $first=$this->inventory->hold(1,'first',null,false,'peer');
        $this->plan->save(['capacity'=>3,'id'=>1,'version'=>1,'amount'=>25000,'member_price'=>21000]+$this->input,1);
        self::assertSame(15000,$this->inventory->claim($first['id'],'first',1,true)['amount']);
        $second=$this->inventory->hold(1,'second',null,false,'peer');
        self::assertSame(25000,$second['amount']);
        $this->plan->save(['capacity'=>3,'id'=>1,'version'=>2,'amount'=>29000,'member_price'=>24000]+$this->input,1);
        self::assertSame(25000,$this->inventory->claim($second['id'],'second',2,false)['amount']);
        self::assertSame(24000,$this->inventory->hold(1,'third',3,true,'peer')['amount']);
    }
    public function testScheduleCanBeReopenedOnlyByCurrentVersion(): void {
        $this->plan->save(['id'=>1,'version'=>1,'state'=>'closed']+$this->input,1);
        $this->denied(fn()=>$this->order(),'closed');
        $this->denied(fn()=>$this->plan->save(['id'=>1,'version'=>1]+$this->input,1),'changed');
        $this->plan->save(['id'=>1,'version'=>2]+$this->input,1);
        $this->denied(fn()=>$this->plan->save(['slots'=>array_fill(0,2,$this->input['slots'][0])]+$this->input,1),'overlap');
        self::assertSame('held',$this->inventory->hold(1,'first',null,false,'ip')['status']);
    }
}
