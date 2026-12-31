<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled;

use DomainException;
use App\Core\Commerce\Scheduled\Communications\{Communications,Push,Recipients};

final class Directory
{
    public function __construct(private readonly Store $s,private readonly Recipients $recipients,
        private readonly Communications $comm,private readonly \Closure $notify) {}

    /** Calculate the audience on the server. Multiple constraints must match the same booking. */
    public function people(array $filters=[],?array $bookings=null): array {
        if (array_diff(array_keys($filters),['group_ids','statuses','user_ids'])) throw new DomainException('filter');
        foreach ($filters as $values) if (!is_array($values)||!array_is_list($values)) throw new DomainException('filter');
        $persons=[];
        foreach ($this->recipients->directory() as $u) {
            $id=(int)$u['id'];
            if (!empty($filters['user_ids'])&&!in_array($id,$filters['user_ids'],true)) continue;
            $persons[$id]=['id'=>$id,'name'=>$u['name'],'phone'=>$u['phone'],'whatsapp'=>$this->comm->whatsapp($u['phone']),
                'email'=>$u['email'],'group_ids'=>[],'statuses'=>[]];
        }
        foreach ($bookings??$this->bookings(null) as $h) {
            $id=(int)$h['user_id'];$g=(int)$h['group_id'];$state=$h['status'];
            // A withdrawn booking is historical. Group mail must explicitly target its status.
            if ($state==='withdrawn' && !empty($filters['group_ids']) && empty($filters['statuses'])) continue;
            if (!isset($persons[$id])||(!empty($filters['group_ids'])&&!in_array($g,$filters['group_ids'],true))
                || (!empty($filters['statuses'])&&!in_array($state,$filters['statuses'],true))) continue;
            if (!in_array($g,$persons[$id]['group_ids'],true)) $persons[$id]['group_ids'][]=$g;
            if (!in_array($state,$persons[$id]['statuses'],true)) $persons[$id]['statuses'][]=$state;
        }
        if (!empty($filters['group_ids'])||!empty($filters['statuses'])) $persons=array_filter($persons,fn($p)=>$p['group_ids']);
        return array_values($persons);
    }
    public function bookings(?int $user): array {
        $now=$this->s->now();
        $rows=$this->s->rows("SELECT h.id,h.user_id,h.group_id,h.amount,h.currency,h.status,h.created_at,h.paid_at,h.expires_at,h.refunded_at,h.refund_reason,
            m.id AS move_id,m.to_id AS destination,c.seat_action,c.cancelled_at
            FROM sc_holds h LEFT JOIN sc_moves m ON m.hold_id=h.id AND m.state='pending'
            LEFT JOIN sc_cancellations c ON c.hold_id=h.id
            WHERE h.user_id IS NOT NULL ".($user===null?'':' AND h.user_id=?').' ORDER BY h.created_at DESC',$user===null?[]:[$user]);
        foreach ($rows as &$h) {
            if ($h['status']==='held' && $h['expires_at']<=$now) $h['status']='expired';
            if ($h['cancelled_at']!==null) {
                $h['payment_status']=$h['status'];
                $h['status']='withdrawn';
                $h['cancelled_at']=(int)$h['cancelled_at'];
            } else {
                unset($h['seat_action'],$h['cancelled_at']);
            }
            foreach (['user_id','group_id','amount','move_id','destination'] as $k) if (isset($h[$k])) $h[$k]=(int)$h[$k];
        }
        return $rows;
    }
    public function chat(string $action,array $data,?int $user,?int $staff,Push $push): array {
        $admin=$staff!==null;
        $c=$this->comm;
        if (!$admin&&(!$user||isset($data['user_id']))) throw new DomainException('access');
        if ($action==='chat.count') return ['unread'=>$c->unread($user,$staff)];
        if ($admin) {
            if ($action==='chat.inbox') return ['inbox'=>$c->inbox($staff,100,Schedule::number($data['offset']??0,10000000,0))];
            if ($action==='chat.campaigns') return ['campaigns'=>$c->campaigns()];
            if ($action==='chat.preview'||$action==='chat.queue') {
                $people=$c->audience($this->people($data['filters']??throw new DomainException('filter')));
                $fingerprint=hash('sha256',json_encode($people,JSON_THROW_ON_ERROR));
                if ($action==='chat.preview') return compact('people','fingerprint');
                if (!hash_equals($fingerprint,$data['fingerprint']??'')) throw new DomainException('changed');
                return $c->queue($staff,$data['token']??'',$people,$data['subject']??'',$data['body']??'');
            }
            $user=Schedule::number($data['user_id']??null,PHP_INT_MAX);
            if (!$this->s->scalar('SELECT 1 FROM sc_users WHERE id=?',[$user])) throw new DomainException('profile');
        } else {
            if ($action==='chat.subscribed') return ['subscribed'=>$push->subscribed($user,$data['endpoint']??'')];
            if ($action==='chat.subscribe') {
                $push->subscribe($user,$data['subscription']??[],$data['locale']??'es');
                return ['ok'=>true];
            }
            if ($action==='chat.unsubscribe') {
                $push->unsubscribe($user,$data['endpoint']??'');
                return ['ok'=>true];
            }
        }
        if ($action==='chat.thread') return $c->thread($user,$admin,Schedule::number($data['after']??0,PHP_INT_MAX,0),$staff,
            Schedule::number($data['before']??0,PHP_INT_MAX,0));
        if ($action==='chat.read') {
            $result=['unread'=>$c->read($user,$admin,Schedule::number($data['through']??null,PHP_INT_MAX),$staff)];
        } elseif ($action==='chat.send') {
            $result=$c->send($user,$staff,$data['body']??'',$data['token']??'');
        } else throw new DomainException('action');
        ($this->notify)($user);
        return $result;
    }
}
