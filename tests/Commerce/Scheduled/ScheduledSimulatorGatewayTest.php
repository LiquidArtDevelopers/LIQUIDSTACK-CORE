<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use App\Core\Commerce\Scheduled\{Billing, Inventory, Schedule, Store, Transfers};
use App\Core\Commerce\Scheduled\Simulation\SimulatorGateway;

final class ScheduledSimulatorGatewayTest extends TestCase
{
    private Store $store;
    private Schedule $plan;
    private Inventory $inventory;
    private SimulatorGateway $gateway;
    private Billing $billing;
    private int $now;

    protected function setUp(): void
    {
        $this->now = time();
        $db = new PDO('sqlite::memory:');
        $db->exec('PRAGMA foreign_keys=ON');
        $this->store = new Store($db, fn()=>$this->now);
        foreach ([...$this->store->schema(), ...SimulatorGateway::schema(), ...SimulatorGateway::schema()] as $sql) {
            $db->exec($sql);
        }
        $db->exec("INSERT INTO sc_settings(name,value) VALUES ('inventory_mode','test')");
        $this->gateway = new SimulatorGateway($db);
        $this->plan = new Schedule($this->store, new DateTimeZone('UTC'));
        $this->inventory = new Inventory($this->store, $this->plan);
        $this->billing = new Billing($this->store, $this->inventory, $this->gateway, static function(int $id) {
            self::assertSame(1, $id);
        });
        $this->inventory->customer('demo', 'Persona ficticia', '000000000');
        foreach (['A','B'] as $label) {
            $this->plan->save([
                'product_id'=>'demo','title'=>'Remo','channel'=>'example','category'=>'Agua',
                'venue'=>'Puerto','room'=>$label,'label'=>$label,'capacity'=>1,
                'opens'=>gmdate('Y-m-d\TH:i',$this->now-86400), 'closes'=>gmdate('Y-m-d\TH:i',$this->now+86400),
                'starts'=>gmdate('Y-m-d',$this->now+2*86400),'ends'=>gmdate('Y-m-d',$this->now+65*86400),
                'amount'=>3000,'member_price'=>2100,'state'=>'open',
                'slots'=>[['day'=>1,'from'=>'09:00','to'=>'10:00']],
            ], 4);
        }
    }

    private function denied(callable $fn, string $reason): void
    {
        try {
            $fn();
            self::fail('Expected '.$reason);
        } catch (DomainException $error) {
            self::assertSame($reason,$error->getMessage());
        }
    }

    private function start(bool $member = false): array
    {
        $id = $this->inventory->hold(1, 'visitor', null, false, 'peer')['id'];
        $view = $this->billing->start($id, 'visitor', 1, $member);
        self::assertSame(['simulation'=>true,'account_id'=>'sim_merchant'], $view);
        $hold = $this->inventory->get($id);
        self::assertStringStartsWith('sim_pi_', $hold['intent_id']);
        self::assertSame($member?2100:3000, (int)$hold['amount']);
        self::assertSame(0, $this->plan->listing()[0]['free']);
        return $hold;
    }

    public function testOnlySQLiteExplicitlyBoundToTestIsEligible(): void
    {
        $other = $this->createMock(PDO::class);
        $other->expects(self::once())->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn('mysql');
        $other->expects(self::never())->method('prepare');
        $this->denied(fn()=>new SimulatorGateway($other), 'inventory_mode');
        $this->denied(fn()=>new SimulatorGateway(new PDO('sqlite::memory:')), 'inventory_mode');
        self::assertSame('test',$this->gateway->mode());
        self::assertTrue($this->gateway->status()['simulation']);
        $h = $this->start();
        $this->store->run("UPDATE sc_settings SET value='live' WHERE name='inventory_mode'");
        $this->denied(fn()=>new SimulatorGateway($this->store->db), 'inventory_mode');
        $this->denied(fn()=>$this->gateway->simulate($h['intent_id'],'authorize'), 'inventory_mode');
        $this->store->run("DELETE FROM sc_settings WHERE name='inventory_mode'");
        $this->denied(fn()=>new SimulatorGateway($this->store->db), 'inventory_mode');
        self::assertSame('requires_payment_method', $this->store->scalar('SELECT status FROM sc_sim_intents'));
    }

    public function testDoesNotProvideRealOnboardingOrAcceptExternalEvents(): void
    {
        $this->denied(fn()=>$this->gateway->createAccount('example.test'), 'disabled');
        $this->denied(fn()=>$this->gateway->managementSession(), 'disabled');
        $this->denied(fn()=>$this->gateway->onboarding('',''), 'disabled');
        $this->denied(fn()=>$this->gateway->webhook('',''), 'disabled');
        $this->denied(fn()=>$this->gateway->simulate('sim_pi_missing','authorize'), 'payment');
        $this->denied(fn()=>$this->gateway->simulate('sim_pi_missing','succeeded'), 'scenario');
        $this->denied(fn()=>$this->gateway->intent('demo', 2500, 'eur', time()), 'expired');
        $this->denied(fn()=>$this->gateway->intent('demo', 2500, 'eur', time()+600), 'expired');
        self::assertSame(0, (int)$this->store->scalar('SELECT COUNT(*) FROM sc_sim_intents'));
    }

    public function testDeclineThenRetryOneCaptureAndOneRefundPersistAcrossRequests(): void
    {
        $h = $this->start(true);
        $pi = $h['intent_id'];
        $this->gateway->simulate($pi,'decline');
        $newRequest = new SimulatorGateway($this->store->db);
        $newRequest->simulate($pi,'decline');
        self::assertTrue($newRequest->retrieve($pi)['declined']);
        self::assertSame('requires_payment_method',$newRequest->capture($pi,$h)['status']);
        self::assertSame('held',$this->billing->check($h)['status']);
        $this->billing->start($h['id'], 'visitor', 1, true);
        self::assertSame($pi, $this->inventory->get($h['id'])['intent_id']);
        self::assertSame(1, (int)$this->store->scalar('SELECT COUNT(*) FROM sc_sim_intents'));
        $newRequest->simulate($pi,'authorize');
        $this->gateway->simulate($pi,'authorize');
        $this->gateway->simulate($pi,'decline');
        self::assertFalse($newRequest->retrieve($pi)['declined']);
        self::assertSame('requires_capture', $this->gateway->retrieve($pi)['status']);
        $paid = $this->billing->check($h);
        self::assertSame('paid',$this->billing->check($paid)['status']);
        self::assertSame('succeeded', $newRequest->cancel($pi,$paid)['status']);
        self::assertSame(1, (int)$this->store->scalar("SELECT COUNT(*) FROM sc_events WHERE event_type='paid'"));
        $request = $this->inventory->refund($h['id'],4);
        $this->billing->settle($request);
        $this->billing->settle($request);
        $refunded = $this->inventory->get($h['id']);
        self::assertSame('refunded',$refunded['status']);
        self::assertStringStartsWith('sim_re_', $refunded['refund_id']);
        self::assertSame($refunded['refund_id'], $newRequest->refund($pi,$paid)['refund_id']);
        self::assertSame(2100,$newRequest->refundStatus($refunded['refund_id'],$refunded)['amount']);
        self::assertSame(1, (int)$this->store->scalar("SELECT COUNT(*) FROM sc_events WHERE event_type='refunded'"));
        self::assertSame(1, $this->plan->listing()[0]['free']);
    }

    public function testDeclinesMismatchedQuotesIntentAndRefundReferences(): void
    {
        $h = $this->start();
        $pi = $h['intent_id'];
        $this->denied(fn()=>$this->gateway->intent($h['id'], 55, 'eur', $h['expires_at']), 'payment');
        $this->denied(fn()=>$this->gateway->refund($pi,$h),'refund');
        $this->gateway->simulate($pi,'authorize');
        foreach (['id'=>'other','account_ref'=>'other','intent_id'=>'other','amount'=>55,'currency'=>'usd','expires_at'=>1] as $key=>$value) {
            $this->denied(fn()=>$this->gateway->capture($pi,[$key=>$value]+$h),'payment');
        }
        self::assertSame('requires_capture',$this->gateway->retrieve($pi)['status']);
        $paid = $this->billing->check($h);
        $this->denied(fn()=>$this->gateway->refundStatus('sim_re_fake',$paid),'refund');
        $this->denied(fn()=>$this->gateway->refund($pi,['refund_id'=>'sim_re_fake']+$paid),'refund');
        self::assertNull($this->store->scalar('SELECT refund_id FROM sc_sim_intents'));
    }

    public function testReleaseAndTimeoutCannotBeRevivedOrCharged(): void
    {
        $h = $this->start();
        $this->gateway->simulate($h['intent_id'],'authorize');
        $this->inventory->release($h['id'],'visitor',1);
        $this->billing->reconcile();
        self::assertSame('canceled', $this->gateway->capture($h['intent_id'],$h)['status']);
        self::assertSame('cancelled', $this->inventory->get($h['id'])['status']);
        $this->denied(fn()=>$this->gateway->simulate($h['intent_id'],'authorize'), 'expired');
        $late = $this->start();
        $this->gateway->simulate($late['intent_id'],'authorize');
        $this->now += 300;
        $this->billing->reconcile();
        self::assertSame('expired', $this->inventory->get($late['id'])['status']);
        self::assertSame('canceled',$this->gateway->retrieve($late['intent_id'])['status']);
        self::assertSame(1, $this->plan->listing()[0]['free']);
        self::assertSame(0, (int)$this->store->scalar("SELECT COUNT(*) FROM sc_events WHERE event_type='paid'"));
    }

    public function testTimeLimitIsEnforcedByTheSimulatorEvenBeforeReconciliation(): void
    {
        $now = time();
        $a = $this->gateway->intent('one', 2500, 'eur', $now+120)['intent_id'];
        $b = $this->gateway->intent('two', 2500, 'eur', $now+120)['intent_id'];
        $this->gateway->simulate($a,'authorize');
        $this->store->run('UPDATE sc_sim_intents SET expires_at=?', [$now]);
        $this->denied(fn()=>$this->gateway->simulate($b,'authorize'), 'expired');
        self::assertSame('canceled', $this->gateway->capture($a)['status']);
        self::assertSame('canceled', $this->gateway->capture($b)['status']);
        $this->denied(fn()=>$this->gateway->refund($a), 'refund');
    }

    public function testGroupMoveRetainsPaymentOrRefundsAfterRejection(): void
    {
        $h = $this->start();
        $this->gateway->simulate($h['intent_id'],'authorize');
        $this->billing->check($h);
        $moves = new Transfers($this->store,$this->plan);
        foreach ([true,false] as $accept) {
            [$from,$to] = $accept?[1,2]:[2,1];
            if (!$accept) {
                $group=$this->plan->describe($this->plan->group(1),$this->now);
                $this->plan->save(['state'=>'open','opens'=>$group['opens_local'],'closes'=>$group['closes_local']]+$group,4);
            }
            $review = Transfers::revisions($this->plan->listing(true),$this->store->rows('SELECT * FROM sc_holds'));
            $proposal = $moves->propose($from,$to,4,$review);
            $result = $moves->decide($proposal[1],1,$accept);
            self::assertSame($h['intent_id'],$result['intent_id']);
            self::assertSame(3000,(int)$result['amount']);
            self::assertSame(2,(int)$result['group_id']);
            self::assertSame($accept?'paid':'refunding',$result['status']);
            $this->billing->settle($result);
        }
        self::assertSame('refunded',$this->inventory->get($h['id'])['status']);
        self::assertSame(0, (int)$this->store->scalar("SELECT COUNT(*) FROM sc_holds WHERE status='paid'"));
        self::assertSame(1, (int)$this->store->scalar("SELECT COUNT(*) FROM sc_events WHERE event_type='refunded'"));
    }
}
