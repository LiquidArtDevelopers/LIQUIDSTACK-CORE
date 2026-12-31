<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled;

use DomainException;

/** Preserve the paid booking and its original price until its owner has decided. */
final class Transfers
{
    public function __construct(private readonly Store $s,private readonly Schedule $plan,
        private readonly ?Communications\Communications $messages=null) {}

    /**
     * Bind the admin review to both the schedule version and its actual occupants.
     * A cancellation followed by another payment can leave every count unchanged.
     * Keep the request small even for groups with thousands of enrolments.
     */
    public static function revisions(array $groups,array $bookings): array {
        $members=$revisions=[];
        foreach ($bookings as $h) {
            if (!in_array($h['status'],['paid','refunding','capturing','held'],true)) continue;
            $group=(int)$h['group_id'];
            $destination=(int)($h['destination']??0);
            $row=json_encode([$h['id'],(int)$h['user_id'],$group,$h['status'],
                (int)($h['move_id']??0),$destination],JSON_THROW_ON_ERROR);
            $members[$group][]=$row;
            if ($destination) $members[$destination][]=$row;
        }
        foreach ($groups as $g) {
            $id=(int)$g['id'];
            $rows=$members[$id]??[];
            sort($rows,SORT_STRING);
            // held also covers anonymous reservations, absent from the admin directory.
            $revisions[$id]=hash('sha256',json_encode([$id,(int)$g['version'],(int)$g['paid'],
                (int)$g['held'],(int)$g['offered'],(int)($g['retained']??0),$rows],JSON_THROW_ON_ERROR));
        }
        return $revisions;
    }

    public function propose(int $from,int $to,int $staff,array $review,?\Closure $enqueue=null): array {
        return $this->s->transaction(function(int $now) use ($from,$to,$staff,$review,$enqueue) {
            $a=$this->plan->describe($this->plan->group($from),$now);
            $b=$this->plan->describe($this->plan->group($to),$now);
            // Store holds sc_lock until both the invitations and the mail jobs commit.
            $bookings=$this->s->rows("SELECT h.id,h.user_id,h.group_id,h.status,m.id AS move_id,m.to_id AS destination
                FROM sc_holds h LEFT JOIN sc_moves m ON m.hold_id=h.id AND m.state='pending'
                WHERE h.user_id IS NOT NULL AND (h.group_id IN (?,?) OR m.to_id IN (?,?))
                AND NOT EXISTS (SELECT 1 FROM sc_cancellations c WHERE c.hold_id=h.id)
                AND (h.status IN ('paid','refunding','capturing') OR (h.status='held' AND h.expires_at>?))",
                [$from,$to,$from,$to,$now]);
            foreach (self::revisions([$a,$b],$bookings) as $id=>$revision) {
                if (($review[$id]??null)!==$revision) throw new DomainException('changed');
            }
            if ($from===$to||$a['product_id']!==$b['product_id']||$b['state']!=='open'||$b['closes']<=$now) throw new DomainException('target');
            if ($a['held']||$a['offered']) throw new DomainException('busy');
            // Use the reviewed rows themselves rather than looking up each attendee again.
            $rows=$occupied=[];
            foreach ($bookings as $h) {
                if ((int)$h['group_id']===$from) $rows[]=$h;
                if ((int)$h['group_id']===$to || (int)$h['destination']===$to) $occupied[(int)$h['user_id']]=true;
            }
            if (count($rows)!==$a['paid']) throw new DomainException('busy');
            if (!$rows||count($rows)>$b['free']) throw new DomainException('capacity');
            $users=[];
            foreach ($rows as $h) {
                $user=(int)$h['user_id'];
                if ($h['status']!=='paid' || $h['move_id'] || isset($occupied[$user]) || isset($users[$user])) throw new DomainException('busy');
                $this->s->run("INSERT INTO sc_moves(hold_id,from_id,to_id,state,created_at) VALUES (?,?,?,'pending',?)",[$h['id'],$from,$to,$now]);
                $users[$user]=(int)$this->s->db->lastInsertId();
            }
            $this->s->run("UPDATE sc_groups SET state='closed',version=version+1 WHERE id=?",[$from]);
            $this->s->audit($staff,'group.merge',"$from/$to",$now);
            $this->s->mark($from);
            $this->s->mark($to);
            if ($enqueue) $enqueue($users,$a,$b);
            return $users;
        },$this->messages);
    }

    public function withdraw(int $move,int $staff,?\Closure $enqueue=null): int {
        return $this->s->transaction(function(int $now) use ($move,$staff,$enqueue) {
            $m=$this->s->one("SELECT m.*,h.user_id FROM sc_moves m JOIN sc_holds h ON h.id=m.hold_id
                WHERE m.id=? AND m.state='pending' AND h.status='paid'
                AND NOT EXISTS (SELECT 1 FROM sc_cancellations c WHERE c.hold_id=h.id)",[$move]);
            if (!$m) throw new DomainException('move');
            $this->s->run("UPDATE sc_moves SET state='withdrawn',answered_at=? WHERE id=?",[$now,$move]);
            $this->s->audit($staff,'group.withdraw',(string)$move,$now);
            $this->s->mark((int)$m['to_id']);
            $this->s->mark((int)$m['from_id']);
            $user=(int)$m['user_id'];
            if ($enqueue) $enqueue($user,$this->plan->group((int)$m['from_id']));
            return $user;
        },$this->messages);
    }

    public function expire(): int {
        return $this->s->transaction(function(int $now) {
            $offers=$this->s->rows("SELECT m.id,m.to_id,m.from_id FROM sc_moves m JOIN sc_groups g ON g.id=m.to_id
                WHERE m.state='pending' AND g.ends<?",[$this->plan->today($now)]);
            foreach ($offers as $m) {
                $this->s->run("UPDATE sc_moves SET state='expired',answered_at=? WHERE id=?",[$now,$m['id']]);
                $this->s->mark((int)$m['to_id']);
                $this->s->mark((int)$m['from_id']);
            }
            return count($offers);
        });
    }
    public function decide(int $move,int $user,bool $accept): array {
        return $this->s->transaction(function(int $now) use ($move,$user,$accept) {
            $m=$this->s->one("SELECT m.* FROM sc_moves m JOIN sc_holds h ON m.hold_id=h.id
                WHERE m.id=? AND h.user_id=? AND h.status='paid' AND m.state='pending'
                AND NOT EXISTS (SELECT 1 FROM sc_cancellations c WHERE c.hold_id=h.id)",[$move,$user]);
            if (!$m) throw new DomainException('move');
            if ($this->plan->group((int)$m['to_id'])['ends']<$this->plan->today($now)) throw new DomainException('move');
            $this->s->run("UPDATE sc_moves SET state=?,answered_at=? WHERE id=?",[$accept?'accepted':'declined',$now,$move]);
            if ($accept) {
                $this->s->run('UPDATE sc_holds SET group_id=? WHERE id=?',[$m['to_id'],$m['hold_id']]);
                $this->plan->advance((int)$m['to_id'],$now);
            } else {
                $this->s->run("UPDATE sc_holds SET status='refunding',refund_reason='declined' WHERE id=?",[$m['hold_id']]);
            }
            $this->s->mark((int)$m['from_id']);
            $this->s->mark((int)$m['to_id']);
            return $this->s->one('SELECT * FROM sc_holds WHERE id=?',[$m['hold_id']]);
        });
    }
}
