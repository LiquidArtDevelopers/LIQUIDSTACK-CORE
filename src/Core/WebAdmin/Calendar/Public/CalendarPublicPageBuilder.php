<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Public;

use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Calendar\CalendarDayPlan;
use App\Core\WebAdmin\Display\ResourceSettings;
use App\Core\WebAdmin\Calendar\CalendarRecurrenceExpander;
use App\Core\WebAdmin\Support\ClockInterface;
use App\Core\WebAdmin\Support\SystemClock;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Read-only native projections. Templates never query storage or infer dates. */
final class CalendarPublicPageBuilder
{
    private ?ModuleRuntimeContext $displayContext = null;
    private readonly ?Closure $imageResolver;
    /** @var null|Closure(string): ?array */
    private readonly ?Closure $dayPlanResolver;
    public function __construct(
        private readonly CalendarPublicReadRepositoryInterface $repository,
        private readonly CalendarPublicConfig $config,
        private readonly ClockInterface $clock = new SystemClock(),
        ?callable $imageResolver = null,
        private readonly ?CalendarPublicInlineContext $inlineContext = null,
        ?callable $dayPlanResolver = null,
    ) {
        $this->imageResolver = $imageResolver === null ? null : Closure::fromCallable($imageResolver);
        $this->dayPlanResolver = $dayPlanResolver === null ? null : Closure::fromCallable($dayPlanResolver);
    }

    public function withDisplayContext(ModuleRuntimeContext $context): self
    {
        $builder = clone $this;
        $builder->displayContext = $context;
        return $builder;
    }

    /** null means unrestricted. An empty intersection must never reach an unrestricted query. */
    private function displayScope(string $path, string $locale, string $id = 'agenda', ?array $fixed = null): ?CalendarPublicCategoryScope
    {
        $context = $this->displayContext;
        $chosen = [];
        if ($context !== null) {
            $settings = ResourceSettings::calendar($context->projectRoot(), $path, $id, $context->environment());
            if (!$settings['visible']) return CalendarPublicCategoryScope::closed();
            $chosen = $settings['categories'];
        }
        if ($fixed === null && $chosen === []) return null;

        $directories = $this->repository->directories('categories');
        if ($chosen === []) return CalendarPublicCategoryScope::resolve($fixed, $directories, $locale);
        // Keep the host's fixed boundary, even if an administrator chooses more categories.
        // Deleted directory entries cannot turn a previous choice into “all”.
        $allowed = $fixed ?? array_column($directories, 'slug');
        $slugs = array_values(array_intersect($allowed, $chosen, array_column($directories, 'slug')));
        if ($slugs === []) return CalendarPublicCategoryScope::closed();
        return CalendarPublicCategoryScope::resolve($slugs, $directories, $locale, localizedSlugs: $fixed === null);
    }

    public function collection(CalendarPublicCollectionDefinition $definition,string $locale,array $query=[],array $copy=[]):CalendarPublicPage
    {
        $context=$this->collectionContext($definition,$locale,$copy);
        if(!array_key_exists('view',$query))$query['view']=$definition->defaultView;
        return $this->index($locale,$query,null,$context);
    }
    public function collectionContext(CalendarPublicCollectionDefinition $definition,string $locale,array $copy=[]):CalendarPublicCollectionContext
    {
        $endpoint=$this->config->collectionPath($locale,$definition->key);
        if($endpoint===null||$definition->path($locale)===null)throw new RuntimeException('calendar.public.not_found');
        if($definition->contentFallbackLocale!==null&&!in_array($definition->contentFallbackLocale,$this->config->locales(),true))throw new InvalidArgumentException('calendar.public.collection_invalid');
        $scope = $this->displayScope($definition->path($locale), $locale, fixed: $definition->categorySlugs);
        return new CalendarPublicCollectionContext($definition,$scope,$locale,$endpoint,$copy);
    }
    public function index(string $locale,array $query=[],?string $categoryRoute=null,?CalendarPublicCollectionContext $context=null):CalendarPublicPage
    {
        $index=$context?->definition->path($locale)??$this->config->indexPath($locale);if($index===null)throw new RuntimeException('calendar.public.not_found');
        $labels=CalendarPublicText::labels($locale);$now=$this->clock->now();$window=CalendarPublicWindow::fromQuery($query,$this->config->timezone(),$now);
        $category = $categoryRoute ?? self::queryCategory($query);
        $scope = $context?->scope ?? $this->displayScope($index, $locale);
        if ($scope?->isClosed()) {
            $data = [
                'visible' => false, 'labels' => $labels, 'categories' => [], 'periods' => [], 'day_plan' => [],
                'index_url' => $index, 'metadata' => $this->config->metadata($locale, $index),
            ];
            if ($context !== null) $data['collection'] = ['visible' => false] + $context->publicData();
            $alternates = [];
            foreach ($this->config->locales() as $language) {
                $path = $context === null ? $this->config->indexPath($language) : $context->definition->path($language);
                if ($path !== null) $alternates[$language] = $path;
            }
            return new CalendarPublicPage('index', $locale, $index, $labels['title'], $labels['title'], $data, $alternates);
        }
        $categories = $scope?->categories ?? $this->categories($locale);
        $selected=null;foreach($categories as $item)if($item['slug']===$category)$selected=$item;
        if($category!==null&&$selected===null){if($context!==null)throw new InvalidArgumentException('calendar.public.category_outside_scope');throw new RuntimeException('calendar.public.not_found');}
        $activeScope = $scope?->selected($category);
        $fallbackLocale = $context === null ? $this->config->contentFallbackLocale() : $context->definition->contentFallbackLocale;
        $events = $this->readOccurrences($window->fromUtc(), $window->toUtc(), $locale, $category, $activeScope, $fallbackLocale);
        if(count($events)>2000)throw new RuntimeException('calendar.public.result_limit');
        $days=[];foreach($events as $event){$projected=$this->project($event,$locale,$labels);if($projected===null)continue;if($context!==null)$projected=$context->event($projected,$window->view,$window->anchor()->format('Y-m-d'),$category);[$start,$end]=$this->dateBounds($event,$window->timezone);
            $from=$start>$window->from()?$start:$window->from();$to=$end<$window->to()?$end:$window->to();
            for($day=$from->setTime(0,0);$day<$to;$day=$day->modify('+1 day'))$days[$day->format('Y-m-d')][]=$projected;
        }
        $today=$now->setTimezone(new DateTimeZone($window->timezone))->format('Y-m-d');$periods=[];
        foreach($window->periods() as $period){$rows=[];for($day=$period['from'];$day<$period['to'];$day=$day->modify('+1 day')){
                $key=$day->format('Y-m-d');$all=$days[$key]??[];$limit=$window->view==='year'?2:($window->view==='month'?8:2000);
                $rows[]=['date'=>$key,'number'=>$day->format('j'),'label'=>$day->format('d/m/Y'),'outside'=>$window->view!=='week'&&$day->format('m')!==$period['anchor']->format('m'),'today'=>$key===$today,'events'=>array_slice($all,0,$limit),'more_count'=>max(0,count($all)-$limit),'more_url'=>count($all)>$limit?$this->queryUrl($index,$window->view==='year'?'month':'week',$key,$category,$context):null];
            }
            $periods[]=['label'=>$window->view==='week'?$period['from']->format('d/m/Y').' – '.$period['to']->modify('-1 day')->format('d/m/Y'):$labels['months'][(int)$period['anchor']->format('n')-1].' '.$period['anchor']->format('Y'),'days'=>$rows];
        }
        $anchor=$window->anchor()->format('Y-m-d');$viewPaths=[];foreach(['year','month','week'] as $view)$viewPaths[$view]=$this->queryUrl($index,$view,$anchor,$category,$context);
        $heading=$context?->copyText('heading',$labels['title'])??($labels['title'].($selected?' · '.$selected['name']:''));
        if($context!==null){$labels['empty']=$context->copyText('empty',$labels['empty']);$labels['all']=$context->copyText('all',$heading);}
        $data=['labels'=>$labels,'heading'=>$heading,'view'=>$window->view,'date'=>$anchor,'category'=>$category,'categories'=>$categories,'index_url'=>$index,'periods'=>$periods,'views'=>$viewPaths,'navigation'=>['previous'=>$this->queryUrl($index,$window->view,$window->previous(),$category,$context),'next'=>$this->queryUrl($index,$window->view,$window->next(),$category,$context),'today'=>$this->queryUrl($index,$window->view,$today,$category,$context)]];
        if($context!==null){$data['collection']=$context->publicData();$data['intro']=$context->copyText('intro','');}
        $dayPlan = $this->visibleDayPlan($context, $locale, $periods);
        if ($dayPlan !== null) $data['day_plan'] = $dayPlan;
        $alternates=[];foreach($this->config->locales() as $language){$path=$context!==null?$context->definition->path($language):($categoryRoute===null?$this->config->indexPath($language):$this->categoryEquivalent($selected,$language));if($path!==null)$alternates[$language]=$path;}
        $canonical=$categoryRoute===null?$index:($this->config->categoryPath($locale,$categoryRoute)??$index);$alternates[$locale]=$canonical;
        $upcoming = $this->upcomingItems($locale, $context?->definition->upcomingLimit ?? 6, $category, $activeScope, $fallbackLocale);
        if($context!==null)$upcoming=array_map(fn(array $event):array=>$context->event($event,$window->view,$anchor,$category),$upcoming);
        $data['metadata']=$this->config->metadata($locale,$canonical);
        return new CalendarPublicPage('index',$locale,$canonical,$heading,$heading,$data,$alternates,$upcoming);
    }

    /** Only the registered collection chooses the plan. A category filter never changes it. */
    private function visibleDayPlan(?CalendarPublicCollectionContext $context, string $locale, array $periods): ?array
    {
        if ($this->dayPlanResolver === null) return null;
        $scope = $context?->definition->key ?? '';
        try {
            $plan = ($this->dayPlanResolver)($scope);
            if ($plan === null) return null;
            if (($plan['scope'] ?? null) !== $scope) return [];
            $dates = [];
            foreach ($periods as $period) {
                foreach ($period['days'] as $day) {
                    if (!$day['outside']) $dates[] = $day['date'];
                }
            }
            $fallback = $context === null ? $this->config->contentFallbackLocale() : $context->definition->contentFallbackLocale;
            return CalendarDayPlan::project($plan, $locale, $dates, $fallback);
        } catch (Throwable) {
            // Preserve event access, but do not fall back to another or an older plan.
            return [];
        }
    }

    public function event(string $locale,string $slug,?string $occurrence=null,?CalendarPublicCollectionContext $context=null,array $returnQuery=[]):CalendarPublicPage
    {
        $event=$this->repository->findPublished($locale,$slug);if($event===null)throw new RuntimeException('calendar.public.not_found');
        if ($context !== null) {
            if (!$context->scope->containsEvent($event)) throw new RuntimeException('calendar.public.not_found');
            $event['categories'] = $context->scope->visibleCategories($event);
        }
        $labels=CalendarPublicText::labels($locale);$selected=$event;
        if($occurrence!==null){if(!preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}\z/',$occurrence))throw new RuntimeException('calendar.public.not_found');try{$selected=(new CalendarRecurrenceExpander())->occurrence($event,$occurrence);}catch(\Throwable){throw new RuntimeException('calendar.public.not_found');}if($selected===null)throw new RuntimeException('calendar.public.not_found');}
        elseif(($event['recurrence']['frequency']??'none')!=='none'){
            $now=$this->clock->now();$next=(new CalendarRecurrenceExpander())->occurrences($event,$now,$now->modify('+377 days'),2000);
            if($next!==[])$selected=$next[0];
            else $selected['series_notice']=$labels['series_finished'];
        }
        $local=$event['localizations'][$locale]??null;if(!is_array($local)||!is_string($local['title']??null)||!is_string($local['slug']??null))throw new RuntimeException('calendar.public.not_found');
        $selected=array_replace($event,$selected,['title'=>$local['title'],'slug'=>$local['slug'],'description'=>$local['description']??'','locale'=>$locale]);
        $projected=$this->project($selected,$locale,$labels,$event);if($projected===null)throw new RuntimeException('calendar.public.not_found');
        $alternates=[];foreach($event['localizations']??[] as $language=>$translation){if(!is_array($translation)||!is_string($translation['slug']??null))continue;$path=$this->config->eventPath($language,$translation['slug']);if($path!==null&&$this->repository->findPublished($language,$translation['slug'])!==null)$alternates[$language]=$path;}
        $canonical=$this->config->eventPath($locale,$slug);if($canonical===null)throw new RuntimeException('calendar.public.not_found');
        $schema=['@context'=>'https://schema.org','@type'=>'Event','name'=>$projected['title'],'description'=>trim(strip_tags(CalendarPublicText::description($projected['description']))),'startDate'=>$projected['starts_at'],'eventStatus'=>'https://schema.org/'.($projected['cancelled_label']!==''?'EventCancelled':'EventScheduled'),'eventAttendanceMode'=>'https://schema.org/OfflineEventAttendanceMode','url'=>$canonical,'additionalProperty'=>[['@type'=>'PropertyValue','name'=>'Time zone','value'=>$projected['timezone']]]];
        if($projected['ends_at']!==null)$schema['endDate']=$projected['ends_at'];
        if($projected['venue_label']!=='')$schema['location']=['@type'=>'Place','name'=>$projected['venue_label']];
        if($projected['organizer_label']!==''){$schema['organizer']=['@type'=>'Organization','name'=>$projected['organizer_label']];if($projected['organizer_phone']!=='')$schema['organizer']['telephone']=$projected['organizer_phone'];if($projected['organizer_website']!=='')$schema['organizer']['url']=$projected['organizer_website'];}
        if($projected['media']!==null)$schema['image']=$projected['media']['src'];
        $back=$this->config->indexPath($locale);
        if ($context !== null) {
            $returnWindow = CalendarPublicWindow::fromQuery($returnQuery, $this->config->timezone(), $this->clock->now());
            $returnCategory = self::queryCategory($returnQuery);
            $context->scope->selected($returnCategory);
            $back = $context->pageUrl($returnWindow->view, $returnWindow->anchor()->format('Y-m-d'), $returnCategory);
        }
        return new CalendarPublicPage('event',$locale,$canonical,$projected['title'],CalendarPublicText::excerpt($projected['description']),['labels'=>$labels,'categories'=>$projected['categories'],'index_url'=>$back,'metadata'=>$this->config->metadata($locale,$canonical)],$alternates,[], $projected,$schema);
    }

    public function upcoming(string $locale,int $limit=6,?string $category=null,?CalendarPublicCategoryScope $scope=null,?string $fallbackLocale=null):array
    {
        $path = $this->config->indexPath($locale);
        if ($path === null) return [];
        $limitScope = $this->displayScope($path, $locale);
        if ($limitScope !== null) {
            if ($limitScope->isClosed()) return [];
            if ($scope === null) $fallbackLocale ??= $this->config->contentFallbackLocale();
            $scope = ($scope?->intersect($limitScope) ?? $limitScope)->selected($category);
        }
        return $this->upcomingItems($locale, $limit, $category, $scope, $fallbackLocale);
    }

    /** Standalone slider. Supply the trusted host path and instance ID, never visitor parameters.
     * null hides the entire block. An empty array indicates a visible block without upcoming events. */
    public function upcomingFor(string $path, string $id, string $locale, int $limit = 6): ?array
    {
        $scope = $this->displayScope($path, $locale, $id);
        if ($scope?->isClosed()) return null;
        return $this->upcomingItems($locale, $limit, null, $scope, $this->config->contentFallbackLocale());
    }

    private function upcomingItems(string $locale,int $limit,?string $category,?CalendarPublicCategoryScope $scope,?string $fallbackLocale): array
    {
        if($limit<0||$limit>26)throw new InvalidArgumentException('calendar.public.limit_invalid');if($limit===0||$this->config->indexPath($locale)===null)return [];
        $now=$this->clock->now();$labels=CalendarPublicText::labels($locale);$rows=$this->readOccurrences($now,$now->modify('+377 days'),$locale,$category,$scope,$fallbackLocale);$items=[];
        foreach($rows as $row){if(($row['status']??null)==='cancelled')continue;$item=$this->project($row,$locale,$labels);if($item!==null)$items[]=$item;if(count($items)>=$limit)break;}return $items;
    }
    private function project(array $event,string $locale,array $labels,?array $sourceEvent=null):?array
    {
        if(!in_array($event['status']??null,['published','cancelled'],true))return null;
        $contentLocale=$event['locale']??$locale;if(!is_string($contentLocale)||!in_array($contentLocale,$this->config->locales(),true))return null;
        $local=$event['localizations'][$contentLocale]??[];$title=$event['title']??$local['title']??null;$slug=$event['slug']??$local['slug']??null;
        if(!is_string($title)||trim($title)===''||!is_string($slug)||($url=$this->config->eventPath($contentLocale,$slug))===null)return null;
        $start=$this->timestamp($event['starts_at']??null);$end=($event['ends_at']??null)===null?null:$this->timestamp($event['ends_at']);if($end!==null&&$end<$start)throw new RuntimeException('calendar.public.range_invalid');
        $zone=new DateTimeZone(is_string($event['timezone']??null)?$event['timezone']:$this->config->timezone());$localStart=$start->setTimezone($zone);$localEnd=$end?->setTimezone($zone);$allDay=($event['all_day']??false)===true||($event['all_day']??null)===1;
        if($allDay&&($localEnd===null||$localEnd<=$localStart))throw new RuntimeException('calendar.public.range_invalid');
        $key=$event['occurrence_key']??null;if(is_string($key)&&preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}\z/',$key))$url.='?'.http_build_query(['occurrence'=>$key],'','&',PHP_QUERY_RFC3986);
        $last=$allDay?$localEnd->modify('-1 day'):($localEnd??$localStart);$date=$localStart->format('d/m/Y').($last->format('Y-m-d')!==$localStart->format('Y-m-d')?' – '.$last->format('d/m/Y'):'');
        $time=$allDay?$labels['all_day']:$localStart->format('H:i').($localEnd!==null?' – '.$localEnd->format('H:i'):' · '.$labels['end_unknown']);$date.=' · '.$time;
        $categories=[];foreach($event['categories']??[] as $category){if(!is_array($category))continue;$translation=$category['localizations'][$locale]??[];$name=$translation['name']??$category['name']??'';$categorySlug=$translation['slug']??$category['slug']??'';if(!is_string($name)||!is_string($categorySlug)||$name==='')continue;$categories[]=['name'=>$name,'slug'=>$categorySlug,'color'=>CalendarPublicText::color($category['color']??null),'url'=>$this->config->categoryPath($locale,$categorySlug)];}
        $venue=is_array($event['venue']??null)?$event['venue']:[];$organizer=is_array($event['organizer']??null)?$event['organizer']:[];$venueLabel=implode(' · ',array_filter([$venue['name']??null,$venue['address']??null], 'is_string'));
        $image=null;if($this->imageResolver!==null&&is_string($event['featured_media_id']??null))$image=($this->imageResolver)($event['featured_media_id'],is_string($event['featured_alt']??null)?$event['featured_alt']:'');
        $mapUrl='';$latitude=$venue['latitude']??null;$longitude=$venue['longitude']??null;
        if((is_float($latitude)||is_int($latitude))&&(is_float($longitude)||is_int($longitude))&&is_finite((float)$latitude)&&is_finite((float)$longitude)&&abs($latitude)<=90&&abs($longitude)<=180)$mapUrl='https://www.google.com/maps/search/?api=1&'.http_build_query(['query'=>$latitude.','.$longitude],'','&',PHP_QUERY_RFC3986);
        $projected=['title'=>$title,'slug'=>$slug,'url'=>$url,'content_locale'=>$contentLocale,'description'=>(string)($event['description']??$local['description']??''),'starts_at'=>$localStart->format('Y-m-d\TH:i:sP'),'ends_at'=>$localEnd?->format('Y-m-d\TH:i:sP'),'date_label'=>$date,'time_label'=>$time,'all_day'=>$allDay,'timezone'=>$zone->getName(),'categories'=>$categories,'venue_label'=>$venueLabel,'organizer_label'=>(string)($organizer['name']??''),'phone'=>(string)($event['phone']??''),'organizer_phone'=>(string)($organizer['phone']??''),'organizer_website'=>CalendarPublicText::url($organizer['website']??null),'website'=>CalendarPublicText::url($event['website']??null),'map_url'=>$mapUrl,'media'=>$image,'series_notice'=>(string)($event['series_notice']??''),'cancelled_label'=>($event['status']??'')==='cancelled'?$labels['cancelled']:''];
        $inline=$this->inlineContext?->metadata($sourceEvent??$event,$contentLocale);if($inline!==null)$projected['inline']=$inline;return $projected;
    }
    private function dateBounds(array $event,string $timezone):array
    {
        $zone=new DateTimeZone($timezone);$start=$this->timestamp($event['starts_at']??null)->setTimezone($zone);$end=($event['ends_at']??null)===null?$start:$this->timestamp($event['ends_at'])->setTimezone($zone);
        if(!empty($event['all_day'])){$sourceZone=new DateTimeZone($event['timezone']??$timezone);$start=new DateTimeImmutable($this->timestamp($event['starts_at'])->setTimezone($sourceZone)->format('Y-m-d'),$zone);$end=new DateTimeImmutable($this->timestamp($event['ends_at'])->setTimezone($sourceZone)->format('Y-m-d'),$zone);}
        if($end<=$start)$end=$start->modify('+1 microsecond');return [$start,$end];
    }
    private function categories(string $locale):array
    {
        $items=[];foreach($this->repository->directories('categories') as $category){if(!is_array($category))continue;$translation=$category['localizations'][$locale]??[];$name=$translation['name']??$category['name']??'';$slug=$translation['slug']??$category['slug']??'';if(is_string($name)&&is_string($slug)&&$name!==''&&CalendarPublicConfig::validSlug($slug))$items[]=['name'=>$name,'slug'=>$slug,'color'=>CalendarPublicText::color($category['color']??null),'localizations'=>$category['localizations']??[]];}return $items;
    }
    private function categoryEquivalent(?array $category,string $locale):?string
    {
        if($category===null)return null;$slug=$category['slug']??null;return is_string($slug)?$this->config->categoryPath($locale,$slug):null;
    }
    private function timestamp(mixed $value):DateTimeImmutable
    {
        if(!is_string($value)||!preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})\z/',$value))throw new RuntimeException('calendar.public.datetime_invalid');return new DateTimeImmutable($value);
    }
    /** After window validation, only the empty option means all categories. */
    private static function queryCategory(array $query): ?string
    {
        $slug = $query['category'] ?? '';
        return $slug === '' ? null : $slug;
    }

    private function queryUrl(string $path,string $view,string $date,?string $category,?CalendarPublicCollectionContext $context=null):string
    {
        if($context!==null)return $context->pageUrl($view,$date,$category);
        $query=['view'=>$view,'date'=>$date];if($category!==null)$query['category']=$category;return $path.'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);
    }
    private function readOccurrences(DateTimeImmutable $from,DateTimeImmutable $to,string $locale,?string $category,?CalendarPublicCategoryScope $scope,?string $fallbackLocale=null):array
    {
        if($scope===null)return $this->repository->occurrences($from,$to,$locale,$category,2000);
        if ($scope->isClosed()) return [];
        if(!$this->repository instanceof CalendarPublicScopedReadRepositoryInterface)throw new RuntimeException('calendar.public.scoped_reader_required');
        $rows=$this->repository->occurrencesInCategories($from,$to,$locale,$scope->ids,2000,$fallbackLocale);
        foreach ($rows as $i => $row) {
            if (!is_array($row) || !$scope->containsEvent($row)) throw new RuntimeException('calendar.public.scope_violation');
            $rows[$i]['categories'] = $scope->visibleCategories($row);
        }
        return $rows;
    }
}
