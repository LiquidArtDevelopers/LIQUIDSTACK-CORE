<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar;

use DateTimeImmutable;
use DateTimeZone;

/** Bounded wall-clock recurrence; invalid month/leap/DST dates are skipped. */
final class CalendarRecurrenceExpander
{
    /** Last original occurrence end for SQL candidate selection; null is infinite. */
    public function seriesEndsAt(array $event): ?string
    {
        $rule=$event['recurrence'];
        if($rule['frequency']==='none')return $event['ends_at']??$event['starts_at'];
        if($rule['count']===null&&$rule['until']===null)return null;
        $zone=new DateTimeZone($event['timezone']);
        $base=CalendarEventInput::date($event['starts_local'],$event['timezone'],'starts_local');
        $duration=$this->wallDuration($event);
        $upper=$rule['until']===null?new DateTimeImmutable('2199-12-31T23:59',$zone):new DateTimeImmutable($rule['until'].'T23:59',$zone);
        $lower=$base;
        if($rule['count']===null) {
            $lookback=match($rule['frequency']){'daily'=>($rule['interval']*4).' days','weekly'=>($rule['interval']*28).' days','monthly'=>($rule['interval']*12).' months','yearly'=>($rule['interval']*8).' years'};
            $lower=$upper->modify('-'.$lookback);
            if($lower<$base)$lower=$base;
        }
        $last=null;$count=0;
        foreach($this->starts($event,$lower,$upper) as $start){$row=$this->row($event,$start,$duration,$start->format('Y-m-d\TH:i'));if($row!==null){$last=$row['ends_at']??$row['starts_at'];$count++;}}
        if($rule['count']!==null&&$count!==$rule['count'])CalendarEventInput::fail('recurrence.count','beyond_supported_range');
        return $last??$event['ends_at']??$event['starts_at'];
    }
    public function occurrences(array $event, DateTimeImmutable $from, DateTimeImmutable $to, int $limit = 2000): array
    {
        self::window($from,$to,$limit);
        $zone = new DateTimeZone($event['timezone']);
        $base = CalendarEventInput::date($event['starts_local'],$event['timezone'],'starts_local');
        $duration = $this->wallDuration($event);
        $lower = $from->setTimezone($zone)->modify('-'.(int)ceil(($duration??0)/86400).' days')->modify('-2 days');
        $upper = $to->setTimezone($zone)->modify('+2 days');
        $rule = $event['recurrence'];
        $exceptions = [];
        foreach ($event['exceptions'] ?? [] as $exception) $exceptions[$exception['occurrence_key']] = $exception;
        $result = [];
        foreach ($this->starts($event,$lower,$upper) as $start) {
            $key = $start->format('Y-m-d\TH:i');
            if (isset($exceptions[$key]) && $exceptions[$key]['action']==='move') continue;
            $row = $this->row($event,$start,$duration,$key);
            if($row!==null && isset($exceptions[$key]) && $exceptions[$key]['action']==='cancel') {$row['status']='cancelled';$row['exception_action']='cancel';}
            if ($row !== null && $this->overlaps($row,$from,$to)) $result[$key]=$row;
            if (count($result)>$limit) throw new CalendarException('calendar.query_limit');
        }
        // Exceptions are inspected independently so a moved old occurrence can
        // enter the requested window even when its original date is far away.
        foreach ($exceptions as $key=>$exception) {
            if ($exception['action'] !== 'move') continue;
            $original = $this->occurrence($event,$key,false);
            if ($original === null) continue;
            $start = CalendarEventInput::date($exception['starts_local'],$event['timezone'],'starts_local');
            $end = $exception['ends_local']===null?null:CalendarEventInput::date($exception['ends_local'],$event['timezone'],'ends_local');
            $row = $this->row($event,$start,null,$key);
            if ($row === null) continue;
            $row['ends_local']=$end?->format('Y-m-d\TH:i');
            $row['ends_at']=$end===null?null:CalendarEventInput::utc($end);
            $row['exception_action']='move';
            if ($this->overlaps($row,$from,$to)) $result[$key]=$row;
            if (count($result)>$limit) throw new CalendarException('calendar.query_limit');
        }
        $result=array_values($result);
        usort($result,static fn(array $a,array $b):int=>[$a['starts_at'],$a['event_public_id'],$a['occurrence_key']]<=>[$b['starts_at'],$b['event_public_id'],$b['occurrence_key']]);
        return $result;
    }

    /** Resolves membership without applying existing per-occurrence exceptions. */
    public function occurrence(array $event,string $key,bool $applyExceptions=true): ?array
    {
        $candidate=CalendarEventInput::date($key,$event['timezone'],'occurrence_key');
        foreach ($this->starts($event,$candidate->modify('-1 day'),$candidate->modify('+1 day')) as $start) {
            if ($start->format('Y-m-d\TH:i') !== $key) continue;
            $duration=$this->wallDuration($event);
            $row=$this->row($event,$start,$duration,$key);
            if($row===null || !$applyExceptions) return $row;
            foreach($event['exceptions']??[] as $exception) {
                if($exception['occurrence_key']!==$key) continue;
                $row['exception_action']=$exception['action'];
                if($exception['action']==='cancel') $row['status']='cancelled';
                elseif($exception['action']==='move') {
                    $movedStart=CalendarEventInput::date($exception['starts_local'],$event['timezone'],'starts_local');
                    $movedEnd=$exception['ends_local']===null?null:CalendarEventInput::date($exception['ends_local'],$event['timezone'],'ends_local');
                    $row['starts_local']=$exception['starts_local'];$row['ends_local']=$exception['ends_local'];
                    $row['starts_at']=CalendarEventInput::utc($movedStart);$row['ends_at']=$movedEnd===null?null:CalendarEventInput::utc($movedEnd);
                }
                break;
            }
            return $row;
        }
        return null;
    }

    public static function window(DateTimeImmutable $from,DateTimeImmutable $to,int $limit): void
    {
        if ($to <= $from || $to->getTimestamp()-$from->getTimestamp()>378*86400 || $limit<1 || $limit>2000) throw new CalendarException('calendar.query_window');
    }

    private function starts(array $event,DateTimeImmutable $lower,DateTimeImmutable $upper): \Generator
    {
        $base=CalendarEventInput::date($event['starts_local'],$event['timezone'],'starts_local');
        $rule=$event['recurrence']; $frequency=$rule['frequency']; $interval=$rule['interval']; $count=$rule['count'];
        $until=$rule['until'];
        if ($base>$upper) return;
        if ($base >= $lower && ($until===null || $base->format('Y-m-d')<=$until)) yield $base;
        if ($frequency==='none' || $count===1) return;
        $baseNaive=new DateTimeImmutable($base->format('Y-m-d\TH:i'),new DateTimeZone('UTC'));
        $wallDuration=$this->wallDuration($event);
        $lowerNaive=new DateTimeImmutable($lower->format('Y-m-d\TH:i'),new DateTimeZone('UTC'));
        $jump=0;
        if ($count===null && $lowerNaive>$baseNaive) {
            $jump=match($frequency) {
                'daily'=>(int)floor(($lowerNaive->getTimestamp()-$baseNaive->getTimestamp())/(86400*$interval))-2,
                'weekly'=>(int)floor(($lowerNaive->getTimestamp()-$baseNaive->getTimestamp())/(604800*$interval))-2,
                'monthly'=>(int)floor((((int)$lowerNaive->format('Y')-(int)$base->format('Y'))*12+(int)$lowerNaive->format('m')-(int)$base->format('m'))/$interval)-2,
                'yearly'=>(int)floor(((int)$lowerNaive->format('Y')-(int)$base->format('Y'))/$interval)-2,
            };
        }
        $ordinal=1;
        for($period=max(0,$jump);$period<120000;$period++) {
            $candidates=[];
            if($frequency==='weekly') {
                $week=$baseNaive->modify('-'.((int)$baseNaive->format('N')-1).' days')->modify('+'.($period*$interval*7).' days');
                foreach($rule['weekdays']?:[(int)$base->format('N')] as $day) $candidates[]=$week->modify('+'.($day-1).' days')->format('Y-m-d\TH:i');
            } elseif($frequency==='daily') $candidates[]=$baseNaive->modify('+'.($period*$interval).' days')->format('Y-m-d\TH:i');
            elseif($frequency==='monthly') {
                $month=$baseNaive->modify('first day of this month')->modify('+'.($period*$interval).' months');
                if((int)$base->format('d')<=(int)$month->format('t')) $candidates[]=$month->format('Y-m-').$base->format('d\TH:i');
                elseif($month>$upper) break;
            } else {
                $year=(int)$base->format('Y')+$period*$interval;
                if($year>2199) break;
                if(checkdate((int)$base->format('m'),(int)$base->format('d'),$year)) $candidates[]=sprintf('%04d-',$year).$base->format('m-d\TH:i');
            }
            foreach($candidates as $local) {
                if($local<=$event['starts_local']) continue;
                if(substr($local,0,4)>'2199' || ($until!==null && substr($local,0,10)>$until)) return;
                try{
                    $candidate=CalendarEventInput::date($local,$event['timezone'],'recurrence');
                    $candidateNaive=new DateTimeImmutable($local,new DateTimeZone('UTC'));
                    if($wallDuration!==null)CalendarEventInput::date($candidateNaive->modify('+'.$wallDuration.' seconds')->format('Y-m-d\TH:i'),$event['timezone'],'recurrence');
                }catch(CalendarException){continue;}
                if($candidate>$upper) return;
                $ordinal++;
                if($count!==null && $ordinal>$count) return;
                if($candidate>=$lower) yield $candidate;
            }
        }
    }

    private function wallDuration(array $event): ?int
    {
        if(($event['ends_local']??null)===null)return null;
        return (new DateTimeImmutable($event['ends_local'],new DateTimeZone('UTC')))->getTimestamp()-(new DateTimeImmutable($event['starts_local'],new DateTimeZone('UTC')))->getTimestamp();
    }
    private function row(array $event,DateTimeImmutable $start,?int $wallSeconds,string $key): ?array
    {
        $naive=new DateTimeImmutable($start->format('Y-m-d\TH:i'),new DateTimeZone('UTC'));
        $endLocal=$wallSeconds===null?null:$naive->modify('+'.$wallSeconds.' seconds')->format('Y-m-d\TH:i');
        try{$end=$endLocal===null?null:CalendarEventInput::date($endLocal,$event['timezone'],'recurrence');}catch(CalendarException){return null;}
        return array_replace($event,[
            'event_public_id'=>$event['public_id'],'occurrence_key'=>$key,
            'starts_at'=>CalendarEventInput::utc($start),'ends_at'=>$end===null?null:CalendarEventInput::utc($end),
            'starts_local'=>$start->format('Y-m-d\TH:i'),'ends_local'=>$endLocal,
        ]);
    }
    private function overlaps(array $row,DateTimeImmutable $from,DateTimeImmutable $to): bool
    {
        $start=new DateTimeImmutable($row['starts_at']);
        if(($row['ends_at']??null)===null||$row['ends_at']===$row['starts_at'])return $start>=$from&&$start<$to;
        return $start<$to && new DateTimeImmutable($row['ends_at'])>$from;
    }
}
