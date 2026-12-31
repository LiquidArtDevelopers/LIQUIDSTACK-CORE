<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled;

use DomainException;

/** Server-owned deadlines. A captured enrolment occupies the same seat as its hold. */
final class Inventory
{
    public const TTL=300;
    public const CART_LIMIT=5;
    private ?int $batchTime=null;
    public function __construct(private readonly Store $s, private readonly Schedule $plan) {}

    /**
     * Share one inventory lock, admission check and transactional outbox across
     * several line items. Only the scoped copy can join the transaction.
     * Its caller may perform local operations only, never provider/network I/O.
     */
    public function batch(\Closure $operation): mixed {
        return $this->s->transaction(function(int $now) use ($operation) {
            $scoped=clone $this;
            $scoped->batchTime=$now;
            try { return $operation($scoped,$now); }
            finally { $scoped->batchTime=null; }
        });
    }

    private function change(\Closure $operation): mixed {
        return $this->batchTime===null ? $this->s->transaction($operation) : $operation($this->batchTime);
    }

    public function customer(string $account,string $name,string $phone): int {
        $name=Schedule::text($name,120);
        $phone=Schedule::text($phone,32);
        if (!preg_match('/^\+?[\d ()-]{7,30}$/D',$phone)||strlen(preg_replace('/\D/','',$phone))<7) throw new DomainException('phone');
        return $this->s->transaction(function(int $now) use ($account,$name,$phone) {
            $id=$this->s->scalar('SELECT id FROM sc_users WHERE account_id=?',[$account]);
            if ($id) {
                $this->s->run('UPDATE sc_users SET name=?,phone=?,consent_at=? WHERE id=?',[$name,$phone,$now,$id]);
                return (int)$id;
            }
            $this->s->run('INSERT INTO sc_users(account_id,name,phone,consent_at) VALUES (?,?,?,?)',[$account,$name,$phone,$now]);
            return (int)$this->s->db->lastInsertId();
        });
    }

    private function duplicate(int $group,int $user,int $now,string $exclude=''): void {
        if ($this->s->scalar("SELECT 1 FROM sc_holds h WHERE id<>? AND group_id=? AND user_id=?
            AND (status IN ('capturing','paid','refunding') OR (status='held' AND expires_at>?))
            AND NOT EXISTS (SELECT 1 FROM sc_cancellations c WHERE c.hold_id=h.id)",[$exclude,$group,$user,$now]) ||
            $this->s->scalar("SELECT 1 FROM sc_moves m JOIN sc_holds h ON m.hold_id=h.id WHERE m.state='pending' AND m.to_id=? AND h.user_id=? AND h.id<>?",[$group,$user,$exclude])) {
            throw new DomainException('duplicate');
        }
    }
    public function hold(int $group,string $owner,?int $user,bool $member,string $client,bool $cart=false): array {
        if ($owner===''||$client==='') throw new DomainException('session');
        return $this->s->transaction(function(int $now) use ($group,$owner,$user,$member,$client,$cart) {
            $active=$this->byOwner($owner,$now);
            $expires=$now+self::TTL;
            $same=null;
            foreach ($active as $existing) {
                if ($existing['user_id'] && $user!==(int)$existing['user_id']) throw new DomainException('existing');
                if ((int)$existing['group_id']===$group) $same=$existing;
                elseif (!$cart || $existing['status']!=='held') throw new DomainException('existing');
                // Removing the original line must never extend the remaining holds.
                $expires=min($expires,(int)$existing['expires_at']);
            }
            if ($same) return $same;
            if (count($active)>=self::CART_LIMIT) throw new DomainException('limit');
            if ($user) $this->duplicate($group,$user,$now);
            $g=$this->plan->describe($this->plan->group($group),$now);
            if (!$g['active']) throw new DomainException('closed');
            if (!$g['free']) throw new DomainException('full');
            foreach ([['peer',$client,20],['visitor',$owner,5]] as [$kind,$key,$max]) {
                $bucket=$kind.hash('sha256',$key);
                $this->s->run('DELETE FROM sc_limits WHERE until_at<=?',[$now]);
                $n=$this->s->scalar('SELECT attempts FROM sc_limits WHERE bucket=?',[$bucket]);
                if ($n>=$max) throw new DomainException('limit');
                if ($n) $this->s->run('UPDATE sc_limits SET attempts=attempts+1 WHERE bucket=?',[$bucket]);
                else $this->s->run('INSERT INTO sc_limits(bucket,until_at,attempts) VALUES (?,?,1)',[$bucket,$now+900]);
            }
            $id=bin2hex(random_bytes(16));
            // Both offers are fixed for the full hold, including a member who logs in later.
            $this->s->run("INSERT INTO sc_holds(id,group_id,user_id,owner_hash,status,created_at,expires_at,amount,member_amount,currency)
                VALUES (?,?,?,?,'held',?,?,?,?,?)",[$id,$group,$user,$owner,$now,$expires,
                    $user && $member?$g['member_price']:$g['amount'],$g['member_price'],$g['currency']]);
            $this->s->mark($group);
            return $this->get($id);
        });
    }
    public function get(string $id): array {
        return $this->s->one('SELECT * FROM sc_holds WHERE id=?',[$id])??throw new DomainException('booking');
    }
    /** A paid receipt remains valid after withdrawal, but no longer proves enrolment. */
    public function bookingStatus(string $id): string {
        return $this->s->scalar("SELECT CASE WHEN c.hold_id IS NULL THEN h.status ELSE 'withdrawn' END
            FROM sc_holds h LEFT JOIN sc_cancellations c ON c.hold_id=h.id WHERE h.id=?",[$id])
            ?:throw new DomainException('booking');
    }
    public function active(string $owner,?int $user): ?array {
        return $this->s->one("SELECT * FROM sc_holds WHERE owner_hash=? AND (user_id IS NULL OR user_id=?)
            AND ((status='held' AND expires_at>?) OR status='capturing')",[$owner,$user,$this->s->now()]);
    }
    private function byOwner(string $owner,int $now): array {
        return $this->s->rows("SELECT * FROM sc_holds WHERE owner_hash=?
            AND ((status='held' AND expires_at>?) OR status='capturing')
            ORDER BY created_at,".($this->s->mysql()?'id':'rowid'),[$owner,$now]);
    }
    public function cart(string $owner,?int $user): array {
        return array_values(array_filter($this->byOwner($owner,$this->batchTime??$this->s->now()),
            static fn(array $h)=>$h['user_id']===null || (int)$h['user_id']===$user));
    }
    private function check(string $id,string $owner,?int $user,int $now): array {
        $h=$this->get($id);
        if (!hash_equals($h['owner_hash'],$owner) || ($h['user_id'] && (int)$h['user_id']!==$user)) throw new DomainException('owner');
        if ($h['status']!=='held'||(int)$h['expires_at']<=$now) throw new DomainException('expired');
        return $h;
    }
    public function release(string $id,string $owner,?int $user): void {
        $this->change(function(int $now) use ($id,$owner,$user) {
            $h=$this->check($id,$owner,$user,$now);
            $this->s->run("UPDATE sc_holds SET status='cancelled' WHERE id=?",[$id]);
            $this->s->mark((int)$h['group_id']);
        });
    }
    public function claim(string $id,string $owner,int $user,bool $member): array {
        return $this->change(function(int $now) use ($id,$owner,$user,$member) {
            $h=$this->check($id,$owner,$user,$now);
            $group=(int)$h['group_id'];
            $this->duplicate($group,$user,$now,$id);
            if (!$h['user_id']) {
                $price=$member?$h['member_amount']:$h['amount'];
                $this->s->run('UPDATE sc_holds SET user_id=?,amount=? WHERE id=?',[$user,$price,$id]);
                $this->s->mark($group);
            }
            return $this->get($id);
        });
    }
    public function bind(string $id,string $owner,int $user,array $intent): void {
        $this->change(function(int $now) use($id,$owner,$user,$intent) {
            $h=$this->check($id,$owner,$user,$now);
            if (!$h['user_id']||empty($intent['intent_id'])||empty($intent['account_id'])||
                ($h['intent_id']!==null&&($h['intent_id']!==$intent['intent_id']||$h['account_ref']!==$intent['account_id']))) throw new DomainException('payment');
            $this->s->run('UPDATE sc_holds SET intent_id=?,account_ref=? WHERE id=?',[$intent['intent_id'],$intent['account_id'],$id]);
        });
    }

    /** A contradictory snapshot may be older than the event already applied. */
    public static function needsRefundStatus(array $h,array $e): bool {
        if ($e['type']==='refund_failed') {
            return $h['status']==='refunded' && $h['refund_id']===$e['refund_id'];
        }
        return $e['type']==='refunded' && (
            ($h['status']==='late_refund' && $h['refund_reason']==='review') ||
            ($h['status']==='refunded' && $h['refund_id']!==$e['refund_id'])
        );
    }

    /** Only verified provider messages reach here. Store the decision before doing network I/O. */
    public function event(array $e,?array $currentRefund=null): ?array {
        if ($e['type']==='ignored') return null;
        return $this->change(function(int $now) use($e,$currentRefund) {
            $id=$e['hold_id'];
            $h=$this->get($id);
            // An unbound intent can be voided by an unusually slow checkout setup.
            // Its client_secret was never returned and it must not change another attempt.
            if ($e['type']==='canceled' && !$h['intent_id']) return null;
            if (!$h['user_id'] || !$h['intent_id'] || $h['intent_id']!==$e['intent_id'] || $h['account_ref']!==$e['account_id']
                || (isset($e['expires_at']) && (int)$h['expires_at']!==$e['expires_at'])
                || (int)$h['amount']!==$e['amount'] || $h['currency']!==$e['currency'] || !$e['event_id']) throw new DomainException('payment');
            if ($this->s->scalar('SELECT 1 FROM sc_events WHERE id=?',[$e['event_id']])) return $h;
            $this->s->run('INSERT INTO sc_events(id,event_type,received_at) VALUES (?,?,?)',[$e['event_id'],$e['type'],$now]);
            $gid=(int)$h['group_id'];
            $old=$h['status'];
            $live=$old==='held' && $now<(int)$h['expires_at'];
            $verified=self::needsRefundStatus($h,$e);
            if ($verified) {
                // Recheck under the inventory lock. If the order changed while Stripe
                // was being queried, roll back the event ID so delivery can retry.
                if (!$currentRefund || $currentRefund['previous_id']!==$h['refund_id'] ||
                    $currentRefund['refund_id']!==$e['refund_id'] || $currentRefund['intent_id']!==$h['intent_id'] ||
                    $currentRefund['currency']!==$h['currency'] || $currentRefund['amount']!==(int)$h['amount'] ||
                    $currentRefund['status']==='pending') throw new \RuntimeException('stripe_refund_recheck');
                if (($e['type']==='refunded')!==($currentRefund['status']==='succeeded')) return $h;
            }
            switch ($e['type']) {
                case 'authorized':
                    if ($old==='held') $this->s->run('UPDATE sc_holds SET status=? WHERE id=?',[$live?'capturing':'expired',$id]);
                    break;
                case 'paid':
                    if (in_array($old,['paid','refunding','refunded','late_refund'],true)) break;
                    // A late unsolicited payment can never take a seat that has been released.
                    if ($old!=='capturing') {
                        $this->s->run("UPDATE sc_holds SET status='late_refund',paid_at=?,refund_reason='late' WHERE id=?",[$e['paid_at']??$now,$id]);
                    } else {
                        $this->s->run("UPDATE sc_holds SET status='paid',paid_at=? WHERE id=?",[$e['paid_at']??$now,$id]);
                        $this->plan->advance($gid,$now);
                    }
                    break;
                case 'canceled':
                    if (in_array($old,['held','capturing','expired','cancelled'],true)) {
                        $this->s->run("UPDATE sc_holds SET status=?,refund_reason='void' WHERE id=?",[$old==='expired'?'expired':'cancelled',$id]);
                    }
                    break;
                case 'refunded':
                    if (empty($e['refund_id'])||($h['refund_id'] && $h['refund_id']!==$e['refund_id'] && $h['refund_reason']!=='review' && !$verified)) throw new DomainException('refund');
                    if ($old==='refunded' && !$verified) break;
                    $this->s->run("UPDATE sc_holds SET status='refunded',refund_id=?,refunded_at=?,refund_reason=NULL WHERE id=?",[$e['refund_id'],$now,$id]);
                    $this->stopMoves($id,$now);
                    break;
                case 'refund_pending':
                case 'refund_failed':
                    if (empty($e['refund_id'])) throw new DomainException('refund');
                    if ($old==='refunded') {
                        if (!$verified) break;
                        // The seat may already belong to someone else. Never re-enrol
                        // the original customer or send a second refund automatically.
                        $this->s->run("UPDATE sc_holds SET status='late_refund',refund_reason='review',refunded_at=NULL WHERE id=?",[$id]);
                        $this->s->audit(0,'refund.reversed',$id,$now);
                        break;
                    }
                    if ($h['refund_reason']==='review' && ($e['type']==='refund_pending' || $h['refund_id']!==$e['refund_id'])) break;
                    // A refunded payment may arrive before the capture webhook.
                    // Keep the seat only if it was durably taken for capture.
                    $target=in_array($old,['capturing','paid','refunding'],true)?'refunding':'late_refund';
                    $reason=$e['type']==='refund_pending'?'pending':'review';
                    $this->s->run('UPDATE sc_holds SET status=?,refund_id=?,refund_reason=? WHERE id=?',[$target,$e['refund_id'],$reason,$id]);
                    $this->stopMoves($id,$now);
                    break;
                default: throw new DomainException('event');
            }
            $this->s->mark($gid);
            return $this->get($id);
        });
    }
    private function stopMoves(string $id,int $now): void {
        $move=$this->s->one("SELECT * FROM sc_moves WHERE hold_id=? AND state='pending'",[$id]);
        if ($move) {
            $this->s->run("UPDATE sc_moves SET state='withdrawn',answered_at=? WHERE id=?",[$now,$move['id']]);
            $this->s->mark((int)$move['to_id']);
        }
    }
    /** End enrolment without changing the payment or starting a refund. */
    public function cancel(string $id,int $actor,int $groupId,string $seatAction): array {
        if ($actor<1) throw new DomainException('admin');
        if (!in_array($seatAction,['release','retain'],true)) throw new DomainException('field');
        return $this->s->transaction(function(int $now) use ($id,$actor,$groupId,$seatAction) {
            $h=$this->get($id);
            if ((int)$h['group_id']!==$groupId) throw new DomainException('changed');
            $previous=$this->s->one('SELECT seat_action,cancelled_at FROM sc_cancellations WHERE hold_id=?',[$id]);
            if ($previous) {
                if ($previous['seat_action']!==$seatAction) throw new DomainException('changed');
            } else {
                if ($h['status']!=='paid' || !$h['user_id']) throw new DomainException('booking');
                $this->s->run('INSERT INTO sc_cancellations(hold_id,seat_action,actor,cancelled_at) VALUES (?,?,?,?)',
                    [$id,$seatAction,$actor,$now]);
                $this->stopMoves($id,$now);
                $this->s->audit($actor,'booking.cancel.'.$seatAction,$id,$now);
                $this->s->mark($groupId);
            }
            return ['id'=>$id,'user_id'=>(int)$h['user_id'],'group_id'=>$groupId,'status'=>'withdrawn',
                'seat_action'=>$seatAction,'cancelled_at'=>(int)($previous['cancelled_at']??$now)];
        });
    }
    public function refund(string $id,int $actor): array {
        return $this->s->transaction(function(int $now) use ($id,$actor) {
            $h=$this->get($id);
            if (!in_array($h['status'],['paid','refunding','late_refund'],true)
                || $this->s->scalar('SELECT 1 FROM sc_cancellations WHERE hold_id=?',[$id])) throw new DomainException('refund');
            if ($h['status']==='paid') {
                $this->s->run("UPDATE sc_holds SET status='refunding',refund_reason='admin' WHERE id=?",[$id]);
                $this->stopMoves($id,$now);
                $this->s->audit($actor,'refund.request',$id,$now);
                $this->s->mark((int)$h['group_id']);
            }
            return $this->get($id);
        });
    }
    public function sweep(): int {
        return $this->s->transaction(function(int $now) {
            foreach ($this->s->rows("SELECT DISTINCT group_id FROM sc_holds WHERE status='held' AND expires_at<=?",[$now]) as $group) {
                $this->s->mark((int)$group['group_id']);
            }
            $n=$this->s->run("UPDATE sc_holds SET status='expired' WHERE status='held' AND expires_at<=?",[$now])->rowCount();
            $this->s->run("DELETE FROM sc_holds WHERE user_id IS NULL AND intent_id IS NULL AND expires_at<?",[$now-86400]);
            return $n;
        });
    }
}
