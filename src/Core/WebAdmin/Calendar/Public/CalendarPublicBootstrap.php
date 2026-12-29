<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Public;

use App\Core\Database\ConfiguredPdoConnectionFactoryResolver;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\Migrations\ConfiguredMigrationScopeFactory;
use App\Core\Modules\Migrations\MigrationScopeCollection;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ConfiguredModuleDatabaseConnectionResolver;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\WebAdmin\WebAdminCalendarSchemaGate;
use App\Core\WebAdmin\Calendar\PdoCalendarDayPlans;
use App\Core\WebAdmin\Calendar\PdoCalendarRepository;
use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;
use App\Core\WebAdmin\Media\PrivateMediaStorage;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use RuntimeException;

final class CalendarPublicBootstrap
{
    private readonly CalendarPublicPageBuilder $builder;

    public function __construct(
        private readonly CalendarPublicConfig $config,
        CalendarPublicPageBuilder $builder,
        private readonly CalendarPublicMediaDelivery $media,
        private readonly ModuleRuntimeContext $context,
        private readonly ?CalendarPublicCollectionRegistry $collections = null,
    ) {
        $this->builder = $builder->withDisplayContext($context);
    }
    public static function current(ModuleRuntimeContext $context,?CalendarPublicConfig $config=null):self
    {
        $config??=(new CalendarPublicConfigLoader())->load($context->projectRoot(),$context->languages(),$context->environment());
        [$pdo, $tables, $registry, $scopes] = self::storage($context, $config);
        $reader=new CalendarPublicPdoReader(new PdoCalendarRepository($pdo,$tables),$config->contentFallbackLocale());$media=new CalendarPublicMediaDelivery($pdo,$tables,static fn()=>PrivateMediaStorage::forProject($context->projectRoot(),$context->environment()),$config);
        // The extra migration is optional. Event detail, media and upcoming cards
        // never need to probe its schema or load the plan.
        $builder = new CalendarPublicPageBuilder(
            $reader, $config, imageResolver: $media->image(...),
            inlineContext: CalendarPublicInlineContext::forProject($context),
            dayPlanResolver: static function (string $scope) use ($pdo, $tables, $registry, $scopes): ?array {
                if (!(new WebAdminCalendarSchemaGate())->dayPlansReady($pdo, $registry, $scopes)) return null;
                return (new PdoCalendarDayPlans($pdo, $tables))->find($scope);
            },
        );
        return new self($config,$builder,$media,$context,CalendarPublicCollectionRegistry::forProject($context->projectRoot()));
    }
    /** Same schema, connection and visibility as the HTML endpoints. No media or view bootstrap. */
    public static function reader(ModuleRuntimeContext $context, CalendarPublicConfig $config): CalendarPublicPdoReader
    {
        [$pdo, $tables] = self::storage($context, $config);
        return new CalendarPublicPdoReader(new PdoCalendarRepository($pdo, $tables), $config->contentFallbackLocale());
    }

    /** @return array{0:\PDO,1:WebAdminTableNames,2:ModuleRegistry,3:MigrationScopeCollection} */
    private static function storage(ModuleRuntimeContext $context, CalendarPublicConfig $config): array
    {
        if(!$config->enabled()||!$context->environmentIsUsable())throw new RuntimeException('calendar.public.unavailable');
        $registry=ModuleRegistry::forProject($context->projectRoot(),dirname(__DIR__,5));if(!$registry->isEnabled('webadmin'))throw new RuntimeException('calendar.public.unavailable');
        $admin=(new WebAdminConfigLoader())->load($context->projectRoot(),$context->environment());
        $databaseConnection=(new ConfiguredModuleDatabaseConnectionResolver())->resolve($registry,$context->projectRoot());
        if($databaseConnection!==$admin->databaseConnection())throw new RuntimeException('calendar.public.database_connection_mismatch');
        $pdo=(new ConfiguredPdoConnectionFactoryResolver())->resolve($databaseConnection,$context->environment())->connect();$scopes=(new ConfiguredMigrationScopeFactory())->create($registry,$context->projectRoot());
        if(!(new WebAdminCalendarSchemaGate())->isReady($pdo,$registry,$scopes))throw new RuntimeException('calendar.public.schema_not_ready');
        return [$pdo, WebAdminTableNames::fromPdo($pdo, $admin->tablePrefix()), $registry, $scopes];
    }

    public function builder():CalendarPublicPageBuilder{return $this->builder;}
    public function collection(string $key,string $locale,array $query=[]):CalendarPublicPage
    {
        $registry=$this->collections??new CalendarPublicCollectionRegistry();$definition=$registry->get($key);
        if($definition===null)throw new RuntimeException('calendar.public.not_found');
        return $this->builder->collection($definition,$locale,$query,$registry->copy($this->context->projectRoot(),$definition,$locale));
    }
    public function handle(Request $request):?Response
    {
        if(!$this->config->enabled())return null;
        if(str_starts_with($request->path(),$this->config->mediaPrefix().'/'))return $this->media->response($request);
        $match=$this->config->match($request->path());if($match===null)return null;
        if(!in_array($request->method(),['GET','HEAD'],true))return new Response(405,'Method not allowed',['Allow'=>'GET, HEAD','Cache-Control'=>'no-store']);
        try{
            $query=$request->queryParams();
            if($match['kind']==='event'){
                foreach(['occurrence','return_collection','return_locale','return_view','return_date','return_category'] as $key)if(array_key_exists($key,$query)&&!is_string($query[$key]))throw new RuntimeException('calendar.public.not_found');
                if(isset($query['return_locale'])&&!isset($query['return_collection']))throw new RuntimeException('calendar.public.not_found');
                $returnContext=null;$returnQuery=[];
                if(isset($query['return_collection'])){
                    $definition=$this->collections?->get($query['return_collection']);if($definition===null)throw new RuntimeException('calendar.public.not_found');
                    $returnLocale=$query['return_locale']??$match['locale'];
                    if(!in_array($returnLocale,$this->config->locales(),true))throw new RuntimeException('calendar.public.not_found');
                    $returnContext=$this->builder->collectionContext($definition,$returnLocale);
                    foreach(['view','date','category'] as $key)if(isset($query['return_'.$key]))$returnQuery[$key]=$query['return_'.$key];
                }
                $page=$this->builder->event($match['locale'],$match['slug'],$query['occurrence']??null,$returnContext,$returnQuery);
            }elseif($match['kind']==='collection')$page=$this->collection($match['slug'],$match['locale'],$query);
            else $page=$this->builder->index($match['locale'],$query,$match['kind']==='category'?$match['slug']:null);
            $canonical=$page->canonicalPath;if(rtrim($request->path(),'/')===rtrim($canonical,'/')&&$request->path()!==$canonical)return new Response(301,'',['Location'=>$canonical.($query?'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986):''),'Cache-Control'=>'no-store']);
            $security=new CalendarPublicSecurity($this->context->environment(),$this->config);$headers=$security->headers+['Content-Language'=>$page->locale];
            if($match['kind']==='collection')$headers['X-Robots-Tag']='noindex, nofollow';
            if (($page->data['visible'] ?? true) === false) $headers['X-Calendar-Visible'] = '0';
            // HEAD must never run consumer wrappers (which may prepare a contact session).
            if($request->method()==='HEAD')return new Response(200,'',$headers);
            return new Response(200,$this->render($page,$security),$headers);
        }catch(\InvalidArgumentException){return new Response(400,'Bad request',['Content-Type'=>'text/plain; charset=utf-8','Cache-Control'=>'no-store']);}
        catch(RuntimeException $error){return new Response($error->getMessage()==='calendar.public.not_found'?404:503,$error->getMessage()==='calendar.public.not_found'?'Not found':'Service unavailable',['Content-Type'=>'text/plain; charset=utf-8','Cache-Control'=>'no-store']);}
        catch(\Throwable){return new Response(503,'Service unavailable',['Content-Type'=>'text/plain; charset=utf-8','Cache-Control'=>'no-store']);}
    }
    private function render(CalendarPublicPage $calendarPage,CalendarPublicSecurity $calendarSecurity):string
    {
        $file=$this->config->view($calendarPage->kind);if($file===null||!is_file($file)||is_link($file))throw new RuntimeException('calendar.public.view_unavailable');
        $calendarContext=$this->context;$level=ob_get_level();ob_start();try{(static function(string $file,CalendarPublicPage $calendarPage,CalendarPublicSecurity $calendarSecurity,ModuleRuntimeContext $calendarContext):void{require $file;})($file,$calendarPage,$calendarSecurity,$calendarContext);return (string)ob_get_clean();}catch(\Throwable $error){while(ob_get_level()>$level)ob_end_clean();throw $error;}
    }
}
