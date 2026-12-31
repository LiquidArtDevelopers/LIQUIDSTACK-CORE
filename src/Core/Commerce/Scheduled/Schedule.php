<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled;

use DomainException;
use DateTimeImmutable;
use DateTimeZone;

/** Local wall times for recurring classes, UTC instants for sales and payments. */
final class Schedule
{
    public function __construct(private readonly Store $s, private readonly DateTimeZone $zone) {}

    public static function text(mixed $v,int $size,bool $required=true): string {
        if (!is_string($v) || ($required && trim($v)==='') || preg_match('/[\x00-\x1f\x7f]/',$v)
            || !preg_match('//u',$v) || mb_strlen($v)>$size) throw new DomainException('field');
        return trim($v);
    }
    public static function number(mixed $v,int $max,int $min=1): int {
        if ((!is_int($v)&&!is_string($v))||!preg_match('/^(0|[1-9][0-9]*)$/D',(string)$v)||(int)$v<$min||(int)$v>$max) throw new DomainException('number');
        return (int)$v;
    }
    public function date(string $value, string $pattern): DateTimeImmutable {
        $dt=DateTimeImmutable::createFromFormat('!'.$pattern,$value,$this->zone);
        if (!$dt || $dt->format($pattern)!==$value) throw new DomainException('date');
        return $dt;
    }
    public function validate(array $data): array {
        $g=[];
        foreach (['product_id'=>64,'title'=>180,'title_alt'=>180,'category'=>90,'channel'=>40,'venue'=>160,'room'=>100,'teacher'=>120,'label'=>100] as $k=>$size) {
            $g[$k]=self::text($data[$k]??'',$size,!in_array($k,['teacher','room','title_alt'],true));
        }
        $g['course_type']=self::text($data['course_type']??'',90,false);
        if (!preg_match('/^[a-z0-9-]+$/D',$g['channel'])) throw new DomainException('channel');
        $start=$this->date($data['starts']??'','Y-m-d');
        $end=$this->date($data['ends']??'','Y-m-d');
        $g['starts']=$start->format('Y-m-d');
        $g['ends']=$end->format('Y-m-d');
        foreach (['opens','closes'] as $k) $g[$k]=$this->date($data[$k]??'','Y-m-d\TH:i')->getTimestamp();
        if ($end<$start || $g['opens']>=$g['closes'] || $g['closes']>$end->modify('+1 day')->getTimestamp()) throw new DomainException('dates');
        $slots=$data['slots']??null;
        if (!is_array($slots)||!$slots||count($slots)>21) throw new DomainException('slots');
        $list=[];
        foreach ($slots as $slot) {
            $day=self::number($slot['day']??null,7);
            $a=$this->date($slot['from']??'','H:i')->format('H:i');
            $b=$this->date($slot['to']??'','H:i')->format('H:i');
            $offset=($day+7-(int)$start->format('N'))%7;
            if ($a>=$b || $start->modify("+$offset days")>$end) throw new DomainException('slots');
            foreach ($list as $l) if ($l['day']===$day && $l['from']<$b && $l['to']>$a) throw new DomainException('overlap');
            $list[]=['day'=>$day,'from'=>$a,'to'=>$b];
        }
        sort($list);
        $g['slots']=json_encode($list,JSON_THROW_ON_ERROR);
        $g['capacity']=self::number($data['capacity']??null,10000);
        $g['amount']=self::number($data['amount']??null,99999999,50);
        $g['member_price']=self::number($data['member_price']??$g['amount'],99999999,50);
        $g['currency']='eur';
        $g['state']=$data['state']??'draft';
        if (!in_array($g['state'],['draft','open','standby','closed'],true)) throw new DomainException('state');
        $g['predecessor']=$g['state']==='standby'?self::number($data['predecessor']??null,PHP_INT_MAX):null;
        return $g;
    }
    public function today(int $instant): string {
        return (new DateTimeImmutable('@'.$instant))->setTimezone($this->zone)->format('Y-m-d');
    }
    public function group(int $id): array {
        return $this->s->one("SELECT g.*, COALESCE(t.course_type,'') AS course_type FROM sc_groups g
            LEFT JOIN sc_group_types t ON t.group_id=g.id WHERE g.id=?",[$id])??throw new DomainException('group');
    }
    public function counts(int $id,int $now): array {
        $r=$this->s->one('SELECT '.self::OCCUPANCY.' FROM sc_holds h
            LEFT JOIN sc_cancellations c ON c.hold_id=h.id WHERE h.group_id=?',[$now,$id]);
        $r['offers']=$this->s->scalar("SELECT COUNT(*) FROM sc_moves WHERE to_id=? AND state='pending'",[$id]);
        return self::totals($r);
    }
    // Keep financial status on the hold. A withdrawal can keep a seat unavailable
    // without counting the attendee among active registrations.
    private const OCCUPANCY = "SUM(CASE WHEN h.status IN ('paid','refunding') AND c.hold_id IS NULL THEN 1 ELSE 0 END) AS enrolled,
        SUM(CASE WHEN c.seat_action='retain' THEN 1 ELSE 0 END) AS retained_seats,
        SUM(CASE WHEN h.status='capturing' OR (h.status='held' AND h.expires_at>?) THEN 1 ELSE 0 END) AS reserved";
    private static function totals(array $r): array {
        $counts=['paid'=>(int)$r['enrolled'],'held'=>(int)$r['reserved'],'offered'=>(int)$r['offers']];
        if ((int)$r['retained_seats']) $counts['retained']=(int)$r['retained_seats'];
        return $counts;
    }
    public function describe(array $g,int $now,?array $counts=null): array {
        $counts??=$this->counts((int)$g['id'],$now);
        $g['slots']=json_decode($g['slots'],true,16,JSON_THROW_ON_ERROR);
        $g['free']=max(0,(int)$g['capacity']-array_sum($counts));
        $g['active']=$g['state']==='open' && $now>=(int)$g['opens'] && $now<(int)$g['closes'];
        $g['opens_local']=(new DateTimeImmutable('@'.$g['opens']))->setTimezone($this->zone)->format('Y-m-d\TH:i');
        $g['closes_local']=(new DateTimeImmutable('@'.$g['closes']))->setTimezone($this->zone)->format('Y-m-d\TH:i');
        return $g+$counts;
    }
    public function listing(bool $admin=false): array {
        $where=$admin?'':" WHERE g.state IN ('open','closed')";
        $now=$this->s->now();
        // A notification can refresh many clients at once. Fetch all counts
        // with one consistent snapshot, independently of the number of groups.
        $rows=$this->s->rows("SELECT g.*, COALESCE(t.course_type,'') AS course_type, h.enrolled, h.reserved, h.retained_seats, m.offers FROM sc_groups g
            LEFT JOIN sc_group_types t ON t.group_id=g.id
            LEFT JOIN (
                SELECT h.group_id, ".self::OCCUPANCY."
                FROM sc_holds h LEFT JOIN sc_cancellations c ON c.hold_id=h.id
                WHERE h.status IN ('paid','refunding','capturing','held') OR c.hold_id IS NOT NULL GROUP BY h.group_id
            ) h ON h.group_id=g.id
            LEFT JOIN (SELECT to_id, COUNT(*) AS offers FROM sc_moves WHERE state='pending' GROUP BY to_id) m ON m.to_id=g.id
            $where ORDER BY g.category,g.title,g.starts,g.id",[$now]);
        return array_map(function(array $g) use ($now) {
            $counts=self::totals($g);
            unset($g['enrolled'],$g['reserved'],$g['retained_seats'],$g['offers']);
            return $this->describe($g,$now,$counts);
        },$rows);
    }
    public function save(array $input,int $actor,?CourseOptions $options=null): int {
        $g=$this->validate($input);
        $id=self::number($input['id']??0,PHP_INT_MAX,0);
        return $this->s->transaction(function(int $now) use ($g,$input,$id,$actor,$options) {
            if (!$id && isset($input['request_id'])) {
                $g['request_id']=self::text($input['request_id'],80);
                $previous=$this->s->scalar('SELECT id FROM sc_groups WHERE request_id=?',[$g['request_id']]);
                if ($previous) return (int)$previous;
                if ($this->s->scalar("SELECT 1 FROM sc_audit WHERE action='group.retired_request' AND target=?",[$g['request_id']])) {
                    throw new DomainException('changed');
                }
            }
            $options?->remember($g,$input['options_revision']??null);
            $type=$g['course_type'];
            unset($g['course_type']);
            if ($p=$g['predecessor']) {
                $prior=$this->group($p);
                if ($prior['product_id']!==$g['product_id'] || $p===$id || ($id && $p>$id) ||
                    $this->s->scalar('SELECT 1 FROM sc_groups WHERE predecessor=? AND id<>?',[$p,$id])) throw new DomainException('predecessor');
            }
            if ($id) {
                $old=$this->group($id);
                if ($old['product_id']!==$g['product_id'] || (int)$old['version']!==($input['version']??null)) throw new DomainException('changed');
                $used=array_sum($this->counts($id,$now));
                if ($used>$g['capacity']) throw new DomainException('capacity');
                if ($used) {
                    if ($g['state']==='draft'||$g['state']==='standby') throw new DomainException('occupied');
                    foreach (['starts','ends','slots','venue','room'] as $k) if ($old[$k]!==$g[$k]) throw new DomainException('move_required');
                }
                $this->s->run('UPDATE sc_groups SET '.implode('=?,',array_keys($g)).'=?,version=version+1 WHERE id=?',[...array_values($g),$id]);
            } else {
                $this->s->run('INSERT INTO sc_groups ('.implode(',',array_keys($g)).',version) VALUES ('.str_repeat('?,',count($g)).'1)',array_values($g));
                $id=(int)$this->s->db->lastInsertId();
            }
            $this->s->run('DELETE FROM sc_group_types WHERE group_id=?',[$id]);
            if ($type!=='') $this->s->run('INSERT INTO sc_group_types(group_id,course_type) VALUES(?,?)',[$id,$type]);
            $this->s->mark($id);
            $this->s->audit($actor,'group.save',(string)$id,$now);
            if ($p) $this->advance($p,$now);
            $this->advance($id,$now);
            return $id;
        });
    }
    /** A zero occupancy count does not imply an empty history. Include expired
     * holds and both ends of a move, even after it was accepted or withdrawn. */
    private const UNUSED = "g.state='draft'
        AND NOT EXISTS (SELECT 1 FROM sc_holds h WHERE h.group_id=g.id)
        AND NOT EXISTS (SELECT 1 FROM sc_moves m WHERE m.to_id=g.id OR m.from_id=g.id)
        AND NOT EXISTS (SELECT 1 FROM sc_groups child WHERE child.predecessor=g.id)";

    public function removableDrafts(): array {
        return array_fill_keys($this->s->run('SELECT g.id FROM sc_groups g WHERE '.self::UNUSED)->fetchAll(\PDO::FETCH_COLUMN),true);
    }

    public function removeDraft(int $id,int $version,int $actor,CourseOptions $options): void {
        $this->s->transaction(function(int $now) use ($id,$version,$actor,$options) {
            $group=$this->group($id);
            if ((int)$group['version']!==$version) throw new DomainException('changed');
            if (!$this->s->scalar('SELECT 1 FROM sc_groups g WHERE g.id=? AND '.self::UNUSED,[$id])) {
                throw new DomainException('not_removable');
            }
            // Removing the final group must not erase the reusable labels or a
            // Commerce product. Keep the creation token retired on network retries.
            $options->remember($group,null);
            if ($group['request_id']!==null) $this->s->audit($actor,'group.retired_request',$group['request_id'],$now);
            $this->s->run('DELETE FROM sc_group_types WHERE group_id=?',[$id]);
            $this->s->run('DELETE FROM sc_groups WHERE id=?',[$id]);
            $this->s->audit($actor,'group.delete',(string)$id,$now);
            $this->s->mark($id);
        });
    }

    public function advance(int $id,int $now): void {
        $g=$this->group($id);
        $next=$this->s->one("SELECT id FROM sc_groups WHERE predecessor=? AND state='standby'",[$id]);
        if ($next && (int)$this->s->scalar("SELECT COUNT(*) FROM sc_holds h LEFT JOIN sc_cancellations c ON c.hold_id=h.id
            WHERE h.group_id=? AND ((h.status='paid' AND c.hold_id IS NULL) OR c.seat_action='retain')",[$id])>=(int)$g['capacity']) {
            $this->s->run("UPDATE sc_groups SET state='open',version=version+1 WHERE id=?",[$next['id']]);
            $this->s->mark((int)$next['id']);
            $this->s->audit(0,'group.advance',(string)$next['id'],$now);
        }
    }
}
