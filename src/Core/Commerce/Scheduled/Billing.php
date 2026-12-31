<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled;

use App\Core\Commerce\Scheduled\Payments\PaymentGateway;
use DomainException;

/** Network I/O is outside inventory locks. State drives retry, including lost responses. */
final class Billing
{
    public function __construct(private readonly Store $s,private readonly Inventory $seats,
        private readonly PaymentGateway $stripe,private readonly \Closure $notify) {}

    public function start(string $id,string $owner,int $user,bool $member): array {
        $h=$this->seats->claim($id,$owner,$user,$member);
        $intent=$this->stripe->intent($id,(int)$h['amount'],$h['currency'],(int)$h['expires_at']);
        try {
            $this->seats->bind($id,$owner,$user,$intent);
        } catch (\Throwable $e) {
            $latest=$this->seats->get($id);
            // A second tab may already have linked the same idempotent intent.
            if (in_array($latest['status'],['expired','cancelled'],true)
                || ($latest['status']==='held' && $latest['intent_id']!==$intent['intent_id'])) {
                $this->stripe->cancel($intent['intent_id']);
            }
            throw $e;
        }
        unset($intent['intent_id']);
        return $intent;
    }
    public function webhook(string $body,string $signature): void {
        $event=$this->stripe->webhook($body,$signature);
        $h=$this->record($event);
        if (!$h) return;
        // A notification about a refund must never initiate another refund.
        if (!str_starts_with($event['type'],'refund')) $this->settle($h);
        ($this->notify)((int)$h['user_id']);
    }

    private function record(array $event): ?array {
        $proof=null;
        if (in_array($event['type'],['refund_failed','refunded'],true)) {
            $hold=$this->seats->get($event['hold_id']);
            if (Inventory::needsRefundStatus($hold,$event) && !$this->s->scalar('SELECT 1 FROM sc_events WHERE id=?',[$event['event_id']])) {
                $proof=['previous_id'=>$hold['refund_id']]+$this->stripe->refundStatus($event['refund_id'],$hold);
            }
        }
        return $this->seats->event($event,$proof);
    }

    /** User return or recovery of a missing webhook. Never trust a browser result. */
    public function check(array $h): array {
        if ($h['status']==='held' && $h['intent_id']) {
            $observed=$this->stripe->retrieve($h['intent_id']);
            if ($observed['hold_id']!==$h['id']) throw new DomainException('payment');
            $type=match($observed['status']) {
                'requires_capture'=>'authorized',
                'canceled'=>'canceled',
                'succeeded'=>'paid',
                default=>null,
            };
            if ($type) {
                $h=$this->seats->event(['event_id'=>$type.'_'.$h['intent_id'],'type'=>$type]+$observed);
                ($this->notify)((int)$h['user_id']);
            }
        }
        $this->settle($h);
        return $this->seats->get($h['id']);
    }

    public function reconcile(): void {
        $this->seats->sweep();
        $errors=0;
        // Rotate the recovery window so that long-pending refunds cannot starve new payments.
        $cursor=(string)$this->s->scalar("SELECT value FROM sc_settings WHERE name='billing_cursor'");
        $batch=$this->s->rows("SELECT * FROM sc_holds WHERE intent_id IS NOT NULL AND
            (status IN ('expired','cancelled','capturing','late_refund','refunding') OR (status='held' AND expires_at<=?))
            AND COALESCE(refund_reason,'') NOT IN ('review','void')
            ORDER BY CASE WHEN id>? THEN 0 ELSE 1 END,id LIMIT 100",[$this->s->now()+75,$cursor]);
        foreach ($batch as $h) {
            try { $this->check($h); } catch (\Throwable) { ++$errors; }
        }
        if (count($batch)===100 || $cursor!=='') {
            $next=count($batch)===100?end($batch)['id']:'';
            $this->s->transaction(function() use ($next) {
                $this->s->run("DELETE FROM sc_settings WHERE name='billing_cursor'");
                if ($next!=='') $this->s->run("INSERT INTO sc_settings(name,value) VALUES ('billing_cursor',?)",[$next]);
            });
        }
        if ($errors) throw new \RuntimeException('scheduled.reconcile');
    }
    public function settle(array $h): void {
        if (!$h['intent_id'] || in_array($h['refund_reason'],['review','void'],true)) return;
        if (in_array($h['status'],['refunding','late_refund'],true)) {
            // After a no-refund withdrawal we may only observe an external refund.
            if ($this->seats->bookingStatus($h['id'])==='withdrawn') {
                if (!$h['refund_id']) throw new DomainException('refund');
                $r=$this->stripe->refundStatus($h['refund_id'],$h);
            } else {
                $r=$this->stripe->refund($h['intent_id'],$h);
            }
            if ($r['intent_id']!==$h['intent_id']||$r['currency']!==$h['currency']
                || ($r['amount']!==(int)$h['amount'] && $r['status']!=='requires_action')) throw new DomainException('refund');
            if ($r['status']==='succeeded') {
                $this->record(['type'=>'refunded','event_id'=>'confirmed_'.$r['refund_id'],'hold_id'=>$h['id'],'account_id'=>$h['account_ref']]+$r);
                ($this->notify)((int)$h['user_id']);
            } else {
                $this->s->transaction(function() use ($h,$r) {
                    $this->s->run("UPDATE sc_holds SET refund_id=?, refund_reason=? WHERE id=? AND status IN ('refunding','late_refund')
                        AND COALESCE(refund_reason,'')<>'review'",
                        [$r['refund_id'],$r['status']==='pending'?'pending':'review',$h['id']]);
                });
            }
            return;
        }
        if (!in_array($h['status'],['capturing','expired','cancelled'],true)) return;
        $r=$h['status']==='capturing'?$this->stripe->capture($h['intent_id'],$h):$this->stripe->cancel($h['intent_id'],$h);
        if ($r['hold_id']!==$h['id']) throw new DomainException('payment');
        if (in_array($r['status'],['succeeded','canceled'],true)) {
            $ok=$r['status']==='succeeded';
            $updated=$this->seats->event(['type'=>$ok?'paid':'canceled','event_id'=>$r['status'].'_'.$r['intent_id'],'paid_at'=>$this->s->now()]+$r);
            if ($updated['status']==='late_refund') $this->settle($updated);
            ($this->notify)((int)$h['user_id']);
        }
    }
}
