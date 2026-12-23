<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar;

use App\Core\WebAdmin\Authorization\WebAdminMutationActorGate;
use App\Core\WebAdmin\Support\ClockInterface;
use App\Core\WebAdmin\Support\SystemClock;
use App\Core\WebAdmin\Support\UuidGeneratorInterface;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;

final class CalendarService
{
    private readonly ClockInterface $clock;
    private readonly UuidGeneratorInterface $uuids;
    public function __construct(private readonly PdoCalendarRepository $repository,private readonly WebAdminMutationActorGate $actorGate,?ClockInterface $clock=null,?UuidGeneratorInterface $uuids=null)
    {
        $this->clock=$clock??new SystemClock();$this->uuids=$uuids??new RandomUuidV4Generator();
    }
    public function saveEvent(array $input,#[\SensitiveParameter]string $sid,#[\SensitiveParameter]string $csrf): array
    {
        return $this->repository->transaction(function()use($input,$sid,$csrf):array{
            $actor=$this->actorGate->authorize($sid,$csrf,'webadmin.calendar.manage');
            if($actor===null)throw new CalendarException('calendar.unauthorized');
            $data=CalendarEventInput::event($input);$data['public_id']??=$this->uuids->generateV4();
            $old=$this->repository->lockEvent($data['public_id']);
            if($data['all_day'])foreach($old['exceptions']??[] as $exception){
                if(($exception['action']??null)!=='move')continue;
                $moveStart=$exception['starts_local']??null;$moveEnd=$exception['ends_local']??null;
                if(!is_string($moveStart)||!is_string($moveEnd)||$moveEnd<=$moveStart||substr($moveStart,-5)!=='00:00'||substr($moveEnd,-5)!=='00:00')CalendarEventInput::fail('all_day','incompatible_exception');
                CalendarEventInput::date($moveStart,$data['timezone'],'starts_local');CalendarEventInput::date($moveEnd,$data['timezone'],'ends_local');
            }
            if((in_array($data['status'],['published','cancelled'],true)||in_array($old['status']??'',['published','cancelled'],true))&&$this->actorGate->authorize($sid,$csrf,'webadmin.calendar.publish')===null)throw new CalendarException('calendar.unauthorized');
            return $this->repository->putEvent($data,$actor,$this->clock->now(),$this->uuids->generateV4());
        });
    }
    public function saveDirectory(string $kind,array $input,#[\SensitiveParameter]string $sid,#[\SensitiveParameter]string $csrf): array
    {
        return $this->repository->transaction(function()use($kind,$input,$sid,$csrf):array{
            $actor=$this->actorGate->authorize($sid,$csrf,'webadmin.calendar.manage');if($actor===null)throw new CalendarException('calendar.unauthorized');
            $data=CalendarEventInput::directory($kind,$input);$data['public_id']??=$this->uuids->generateV4();
            return $this->repository->putDirectory($kind,$data,$actor,$this->clock->now(),$this->uuids->generateV4());
        });
    }
    /** Published editorial edit: no draft publication, slug or recurrence mutation. */
    public function patchCopy(string $id,string $locale,string $field,string $value,int $expectedRevision,string $expectedHash,#[\SensitiveParameter]string $sid,#[\SensitiveParameter]string $csrf): array
    {
        return $this->repository->transaction(function()use($id,$locale,$field,$value,$expectedRevision,$expectedHash,$sid,$csrf):array{
            $actor=$this->actorGate->authorize($sid,$csrf,'webadmin.calendar.manage');
            if($actor===null||$this->actorGate->authorize($sid,$csrf,'webadmin.calendar.view')===null||$this->actorGate->authorize($sid,$csrf,'webadmin.calendar.publish')===null)throw new CalendarException('calendar.unauthorized');
            CalendarEventInput::uuid($id);$old=$this->repository->lockEvent($id);
            if($old===null)throw new CalendarException('calendar.not_found');
            if(!in_array($old['status'],['published','cancelled'],true))throw new CalendarException('calendar.inline_unpublished');
            if($old['lock_version']!==$expectedRevision||!hash_equals(CalendarInlineCopyInput::fingerprint($old),$expectedHash))throw new CalendarException('calendar.conflict');
            $input=CalendarInlineCopyInput::patch($old,$locale,$field,$value);
            if($input['featured_media_id']!==$old['featured_media_id']&&$this->actorGate->authorize($sid,$csrf,'webadmin.media.view')===null)throw new CalendarException('calendar.unauthorized');
            if($input['all_day'])foreach($old['exceptions']??[] as $exception){
                if(($exception['action']??null)!=='move')continue;
                $moveStart=$exception['starts_local']??null;$moveEnd=$exception['ends_local']??null;
                if(!is_string($moveStart)||!is_string($moveEnd)||$moveEnd<=$moveStart||substr($moveStart,-5)!=='00:00'||substr($moveEnd,-5)!=='00:00')CalendarEventInput::fail('all_day','incompatible_exception');
                CalendarEventInput::date($moveStart,$input['timezone'],'starts_local');CalendarEventInput::date($moveEnd,$input['timezone'],'ends_local');
            }
            return $this->repository->putEvent($input,$actor,$this->clock->now(),$this->uuids->generateV4());
        });
    }
    public function saveException(array $input,#[\SensitiveParameter]string $sid,#[\SensitiveParameter]string $csrf): array
    {
        return $this->repository->transaction(function()use($input,$sid,$csrf):array{
            $actor=$this->actorGate->authorize($sid,$csrf,'webadmin.calendar.manage');if($actor===null)throw new CalendarException('calendar.unauthorized');
            CalendarEventInput::keys($input,['event_public_id','lock_version','occurrence_key','action','starts_local','ends_local']);
            $eventId=CalendarEventInput::uuid($input['event_public_id']??null,'event_public_id');
            $version=$input['lock_version']??0;if(!is_int($version)||$version<0)CalendarEventInput::fail('lock_version');
            $event=$this->repository->lockEvent($eventId);if($event===null)throw new CalendarException('calendar.not_found');
            if(in_array($event['status'],['published','cancelled'],true)&&$this->actorGate->authorize($sid,$csrf,'webadmin.calendar.publish')===null)throw new CalendarException('calendar.unauthorized');
            $key=$input['occurrence_key']??null;CalendarEventInput::date($key,$event['timezone'],'occurrence_key');
            if((new CalendarRecurrenceExpander())->occurrence($event,$key,false)===null)CalendarEventInput::fail('occurrence_key','not_in_series');
            $action=$input['action']??null;if(!in_array($action,['cancel','move','restore'],true))CalendarEventInput::fail('action');
            $data=['event_public_id'=>$eventId,'lock_version'=>$version,'occurrence_key'=>$key,'action'=>$action,'starts_local'=>null,'ends_local'=>null,'starts_at'=>null,'ends_at'=>null];
            if($action==='move'){
                $start=CalendarEventInput::date($input['starts_local']??null,$event['timezone'],'starts_local');
                $endValue=$input['ends_local']??null;
                $end=$endValue===null||$endValue===''?null:CalendarEventInput::date($endValue,$event['timezone'],'ends_local');
                if($end!==null&&($end<$start||$end->getTimestamp()-$start->getTimestamp()>367*86400))CalendarEventInput::fail('ends_local','invalid_interval');
                if($event['all_day']&&$end===null)CalendarEventInput::fail('ends_local','required_end');
                if($event['all_day']&&$end==$start)CalendarEventInput::fail('ends_local','all_day_zero_interval');
                if($event['all_day']&&($start->format('H:i')!=='00:00'||$end?->format('H:i')!=='00:00'))CalendarEventInput::fail('all_day');
                $data['starts_local']=$start->format('Y-m-d\TH:i');$data['ends_local']=$end?->format('Y-m-d\TH:i');
                $data['starts_at']=CalendarEventInput::utc($start);$data['ends_at']=$end===null?null:CalendarEventInput::utc($end);
            }
            return $this->repository->putException($data,$actor,$this->clock->now(),$this->uuids->generateV4(),$this->uuids->generateV4());
        });
    }
}
