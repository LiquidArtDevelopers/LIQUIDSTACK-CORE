<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar;

use App\Core\WebAdmin\Authorization\WebAdminMutationActorGate;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicCollectionRegistry;
use App\Core\WebAdmin\Support\ClockInterface;
use App\Core\WebAdmin\Support\SystemClock;
use App\Core\WebAdmin\Support\UuidGeneratorInterface;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;

final class CalendarService
{
    private readonly ClockInterface $clock;
    private readonly UuidGeneratorInterface $uuids;
    public function __construct(
        private readonly PdoCalendarRepository $repository,
        private readonly WebAdminMutationActorGate $actorGate,
        ?ClockInterface $clock = null,
        ?UuidGeneratorInterface $uuids = null,
        private readonly ?CalendarPublicCollectionRegistry $collections = null,
        private readonly ?array $dayLocales = null,
    )
    {
        $this->clock=$clock??new SystemClock();$this->uuids=$uuids??new RandomUuidV4Generator();
    }
    public function collectionFallback(string $scope): ?string
    {
        return $this->collections?->get($scope)?->contentFallbackLocale;
    }

    /** Empty scope is the standalone agenda. Collections never inherit its rules. */
    public function dayScopes(?string $projectRoot = null): array
    {
        $scopes = ['' => 'Agenda general'];
        $headings = [];
        foreach ($this->collections?->all() ?? [] as $definition) {
            $scopes[$definition->key] = ucfirst(str_replace('-', ' ', $definition->key));
            if ($projectRoot === null) continue;
            // Only the editor needs the public heading. An absent translation never changes scope.
            foreach ($this->dayLocales ?? [] as $locale) {
                if ($definition->path($locale) === null) continue;
                try {
                    $copy = $this->collections->copy($projectRoot, $definition, $locale);
                    $label = trim($copy['heading']['text'] ?? '');
                    if ($label === '' || strlen($label) > 240) continue;
                    $headings[$definition->key] = $label;
                    break;
                } catch (\Throwable) {
                    continue;
                }
            }
        }
        $counts = array_count_values($headings);
        foreach ($headings as $key => $label) {
            if ($counts[$label] === 1 && !in_array($label, $scopes, true)) $scopes[$key] = $label;
        }
        return $scopes;
    }

    public function saveDayPlan(array $input, #[\SensitiveParameter] string $sid, #[\SensitiveParameter] string $csrf): array
    {
        return $this->repository->transaction(function () use ($input, $sid, $csrf): array {
            $actor = $this->actorGate->authorize($sid, $csrf, 'webadmin.calendar.manage');
            if ($actor === null || $this->actorGate->authorize($sid, $csrf, 'webadmin.calendar.view') === null
                || $this->actorGate->authorize($sid, $csrf, 'webadmin.calendar.publish') === null) {
                throw new CalendarException('calendar.unauthorized');
            }
            $plan = CalendarDayPlan::normalize($input, $this->dayLocales);
            if (!isset($this->dayScopes()[$plan['scope']])) throw new CalendarException('calendar.not_found');
            return $this->repository->dayPlans()->save($plan, $actor, $this->clock->now(), $this->uuids->generateV4());
        });
    }

    public function saveEvent(array $input,#[\SensitiveParameter]string $sid,#[\SensitiveParameter]string $csrf): array
    {
        return $this->repository->transaction(function()use($input,$sid,$csrf):array{
            $actor=$this->actorGate->authorize($sid,$csrf,'webadmin.calendar.manage');
            if($actor===null)throw new CalendarException('calendar.unauthorized');
            $data=CalendarEventInput::event($input);$data['public_id']??=$this->uuids->generateV4();
            $old=$this->repository->lockEvent($data['public_id']);
            // An omitted picker leaves the attachment in place. Only an explicit
            // empty selection removes it, under the same gate as inline editing.
            if ($old !== null) {
                if (!array_key_exists('featured_media_id', $input)) {
                    $data['featured_media_id'] = $old['featured_media_id'];
                }
                if ($data['featured_media_id'] === $old['featured_media_id'] && !array_key_exists('featured_alt', $input)) {
                    $data['featured_alt'] = $old['featured_alt'];
                }
            }
            $this->authorizeMediaChange($old['featured_media_id'] ?? null, $data['featured_media_id'], $sid, $csrf);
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
            $this->authorizeMediaChange($old['featured_media_id'], $input['featured_media_id'], $sid, $csrf);
            if($input['all_day'])foreach($old['exceptions']??[] as $exception){
                if(($exception['action']??null)!=='move')continue;
                $moveStart=$exception['starts_local']??null;$moveEnd=$exception['ends_local']??null;
                if(!is_string($moveStart)||!is_string($moveEnd)||$moveEnd<=$moveStart||substr($moveStart,-5)!=='00:00'||substr($moveEnd,-5)!=='00:00')CalendarEventInput::fail('all_day','incompatible_exception');
                CalendarEventInput::date($moveStart,$input['timezone'],'starts_local');CalendarEventInput::date($moveEnd,$input['timezone'],'ends_local');
            }
            return $this->repository->putEvent($input,$actor,$this->clock->now(),$this->uuids->generateV4());
        });
    }
    private function authorizeMediaChange(?string $current, ?string $next, #[\SensitiveParameter] string $sid, #[\SensitiveParameter] string $csrf): void
    {
        if ($current !== $next && $this->actorGate->authorize($sid, $csrf, 'webadmin.media.view') === null) {
            throw new CalendarException('calendar.unauthorized');
        }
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
