<?php
declare(strict_types=1);
require_once __DIR__.'/CalendarPublicFixtures.php';

final class CalendarPublicCollectionFixtureReader implements \App\Core\WebAdmin\Calendar\Public\CalendarPublicScopedReadRepositoryInterface
{
    public array $reads=[];
    public function __construct(public array $events=[],public array $categories=[]) {}
    public function publishedEvents(string $locale,?string $category=null):array { throw new RuntimeException('An embedded collection must not hydrate the inventory.'); }
    public function findPublished(string $locale,string $slug):?array { return (new CalendarPublicNativeFixtureReader($this->events,$this->categories))->findPublished($locale,$slug); }
    public function occurrences(DateTimeImmutable $from,DateTimeImmutable $to,string $locale,?string $category=null,int $limit=2000):array { throw new RuntimeException('A registered collection cannot perform an unscoped read.'); }
    public function occurrencesInCategories(DateTimeImmutable $from,DateTimeImmutable $to,string $locale,array $categoryIds,int $limit=2000,?string $fallbackLocale=null):array
    {
        $this->reads[]=$categoryIds;
        if($categoryIds===[])throw new RuntimeException('Empty scopes are forbidden.');
        $events=array_values(array_filter($this->events,static fn(array $event):bool=>array_intersect($categoryIds,array_column($event['categories'],'public_id'))!==[]));
        $out=[];
        foreach($events as $event){$selected=isset($event['localizations'][$locale])?$locale:$fallbackLocale;if($selected===null)continue;
            array_push($out,...(new CalendarPublicNativeFixtureReader([$event],$this->categories))->occurrences($from,$to,$selected,null,$limit));}
        usort($out,static fn(array $a,array $b):int=>[$a['starts_at'],$a['public_id']]<=>[$b['starts_at'],$b['public_id']]);return $out;
    }
    public function directories(string $kind):array { return $kind==='categories'?$this->categories:[]; }
}
function calendarCollectionFixtureCategories():array
{
    $out=[];foreach(['first','second','outside'] as $index=>$slug)$out[]=['public_id'=>'40000000-0000-4000-8000-'.str_pad((string)($index+1),12,'0',STR_PAD_LEFT),'slug'=>$slug,'name'=>ucfirst($slug),'color'=>['#0099cc','#dddddd','#880000'][$index],'localizations'=>['eu'=>['name'=>'EU '.$slug,'slug'=>'eu-'.$slug]]];return $out;
}
function calendarCollectionFixtureEvent(int $n=1,array $categoryIndexes=[0]):array
{
    $categories=calendarCollectionFixtureCategories();return calendarPublicNativeFixtureEvent($n,['categories'=>array_map(static fn(int $i):array=>$categories[$i],$categoryIndexes),'localizations'=>['es'=>['title'=>'Evento '.$n,'slug'=>'evento-'.$n,'description'=>'Evento ficticio.'],'eu'=>['title'=>'Ekitaldia '.$n,'slug'=>'ekitaldia-'.$n,'description'=>'Ekitaldi sintetikoa.']]]);
}
function calendarCollectionFixtureConfig():\App\Core\WebAdmin\Calendar\Public\CalendarPublicConfig
{
    return new \App\Core\WebAdmin\Calendar\Public\CalendarPublicConfig(true,['es'=>['index'=>'/eventos/','event'=>'/evento/{slug}/','category'=>'/eventos/categoria/{slug}/','collection'=>'/eventos/coleccion/{slug}/'],'eu'=>['index'=>'/eu/ekitaldiak/','event'=>'/eu/ekitaldia/{slug}/','collection'=>'/eu/ekitaldiak/bilduma/{slug}/']],'Europe/Madrid',urlPolicy:new \App\Core\Routing\PublicUrlPolicy(['URL_TRAILING_SLASH'=>'1','LANG_DEFAULT_PREFIX'=>'0']),defaultLocale:'es');
}
function calendarCollectionFixtureDefinition(array $categories=['first'],string $key='registered'): \App\Core\WebAdmin\Calendar\Public\CalendarPublicCollectionDefinition
{
    return \App\Core\WebAdmin\Calendar\Public\CalendarPublicCollectionDefinition::fromArray($key,['paths'=>['es'=>'/seccion/','eu'=>'/eu/atala/'],'content'=>['es'=>'source-es','eu'=>'source-eu'],'category_slugs'=>$categories,'copy_keys'=>['heading'=>'sectionCalendar01_80_title','intro'=>'sectionCalendar01_80_intro','upcoming'=>'sectionCalendarSlider01_80_title','empty'=>'moduleCalendarGrid01_80_empty','all'=>'sectionCalendar01_80_all'],'instance'=>80]);
}
function calendarCollectionFixtureCopy():array
{
    return ['heading'=>['key'=>'sectionCalendar01_80_title','text'=>'Calendario de esta sección'],'intro'=>['key'=>'sectionCalendar01_80_intro','text'=>'Fechas verificadas y eventos publicados de esta sección.'],'upcoming'=>['key'=>'sectionCalendarSlider01_80_title','text'=>'Próximas citas de esta sección'],'empty'=>['key'=>'moduleCalendarGrid01_80_empty','text'=>'Sin citas de esta sección en el período elegido.'],'all'=>['key'=>'sectionCalendar01_80_all','text'=>'Todas las categorías de esta sección']];
}
