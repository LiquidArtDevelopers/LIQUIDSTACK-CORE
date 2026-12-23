<?php
declare(strict_types=1);

final class CalendarPublicNativeFixtureClock implements \App\Core\WebAdmin\Support\ClockInterface
{
    public function now():DateTimeImmutable{return new DateTimeImmutable('2026-11-10T12:00:00Z');}
}
final class CalendarPublicNativeFixtureReader implements \App\Core\WebAdmin\Calendar\Public\CalendarPublicReadRepositoryInterface
{
    public array $calls=[];
    public function __construct(public array $events=[],public array $categories=[]){}
    public function publishedEvents(string $locale,?string $category=null):array{throw new RuntimeException('Public media must not hydrate the event inventory.');}
    public function findPublished(string $locale,string $slug):?array{foreach($this->events as $event)if(in_array($event['status'],['published','cancelled'],true)&&($event['localizations'][$locale]['slug']??null)===$slug)return $event;return null;}
    public function occurrences(DateTimeImmutable $from,DateTimeImmutable $to,string $locale,?string $category=null,int $limit=2000):array{
        $this->calls[]=[$from,$to,$locale,$category,$limit];$out=[];
        foreach($this->events as $event){if(!isset($event['localizations'][$locale])||!in_array($event['status'],['published','cancelled'],true))continue;if($category!==null&&!in_array($category,array_column($event['categories'],'slug'),true))continue;
            foreach((new \App\Core\WebAdmin\Calendar\CalendarRecurrenceExpander())->occurrences($event,$from,$to,$limit) as $row)$out[]=array_replace($row,$event['localizations'][$locale],['locale'=>$locale]);}
        usort($out,static fn(array $a,array $b):int=>[$a['starts_at'],$a['public_id']]<=>[$b['starts_at'],$b['public_id']]);return $out;
    }
    public function directories(string $kind):array{return $kind==='categories'?$this->categories:[];}
}
function calendarPublicNativeFixtureEvent(int $n=1,array $changes=[]):array
{
    return array_replace([
        'public_id'=>'30000000-0000-4000-8000-'.str_pad((string)$n,12,'0',STR_PAD_LEFT),'status'=>'published',
        'localizations'=>['es'=>['title'=>'Evento '.$n,'slug'=>'evento-'.$n,'description'=>'<p>Información real del evento '.$n.'.</p>']],
        'starts_at'=>'2026-11-11T17:00:00Z','ends_at'=>'2026-11-11T18:00:00Z','starts_local'=>'2026-11-11T18:00','ends_local'=>'2026-11-11T19:00','timezone'=>'Europe/Madrid','all_day'=>false,
        'recurrence'=>['frequency'=>'none','interval'=>1,'weekdays'=>[],'count'=>null,'until'=>null], 'exceptions'=>[],
        'categories'=>[['public_id'=>'40000000-0000-4000-8000-000000000001','name'=>'Deporte','slug'=>'deporte','color'=>'#0099cc','localizations'=>[]]],
        'organizer'=>['name'=>'Club','phone'=>'+34 943 000 000','website'=>'https://example.test/club'],'venue'=>['name'=>'Pista','address'=>'Dirección confirmada','map_url'=>'https://example.test/map'],
        'phone'=>'943000001','website'=>'https://example.test/event','featured_media_id'=>null,'featured_alt'=>'',
    ],$changes);
}
function calendarPublicNativeFixtureConfig(bool $enabled=true,array $views=[]):\App\Core\WebAdmin\Calendar\Public\CalendarPublicConfig
{
    return new \App\Core\WebAdmin\Calendar\Public\CalendarPublicConfig($enabled,[
        'es'=>['index'=>'/eventos/','event'=>'/evento/{slug}/','category'=>'/eventos/categoria/{slug}/'],
        'eu'=>['index'=>'/eu/ekitaldiak/','event'=>'/eu/ekitaldia/{slug}/'],
    ],'Europe/Madrid',views:$views,urlPolicy:new \App\Core\Routing\PublicUrlPolicy(['URL_TRAILING_SLASH'=>'1','LANG_DEFAULT_PREFIX'=>'0']),defaultLocale:'es');
}
