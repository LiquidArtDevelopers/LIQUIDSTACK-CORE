<?php
declare(strict_types=1);
namespace App\Core\Modules\WebAdmin;

use App\Core\Environment\ProjectRuntimeProfile;
use App\Core\Http\PrivateRouteTransportPolicy;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\ModuleRouteProviderInterface;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Routing\ModuleRouteCollection;
use App\Core\WebAdmin\Calendar\Http\CalendarHttpController;
use App\Core\WebAdmin\Calendar\Http\CalendarHttpResponseFactory;
use App\Core\WebAdmin\Calendar\Http\CalendarHttpRuntimeFactory;
use App\Core\WebAdmin\Calendar\Http\CalendarHttpRuntimeFactoryInterface;
use App\Core\WebAdmin\Calendar\Http\CalendarRequestPolicy;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;
use App\Core\WebAdmin\Routing\WebAdminRoutePolicy;
use App\Core\WebAdmin\Security\SecureTokenGenerator;
use Throwable;

final class WebAdminCalendarRouteProvider implements ModuleRouteProviderInterface
{
    private ?ModuleRuntimeContext $context=null;
    private ?WebAdminConfig $config=null;
    private ?CalendarHttpController $controller=null;
    public function __construct(private readonly CalendarHttpRuntimeFactoryInterface $runtimeFactory=new CalendarHttpRuntimeFactory(), private readonly CalendarRequestPolicy $requestPolicy=new CalendarRequestPolicy(), private readonly PrivateRouteTransportPolicy $transportPolicy=new PrivateRouteTransportPolicy()) {}
    public static function moduleId(): string { return 'webadmin'; }
    public function registerRoutes(ModuleRouteCollection $routes, ModuleRuntimeContext $context): void
    {
        try {
            $config=(new WebAdminConfigLoader())->load($context->projectRoot(),$context->environment());
            $base=(new WebAdminRoutePolicy())->resolve($context->projectRoot(),$config->basePath(),$context->languages())->registeredPath();
            if ($base===null) return;
            if ($base!==$config->basePath()) $config=$config->withBasePath($base);
            $prefix=$base.'/calendar';
            $routes->claimChildPrefix('webadmin','webadmin',$base,$prefix,[$this,'notFound'],[$this,'methodNotAllowed']);
            $routes->add('webadmin','GET',$prefix.'/days',fn(Request $request):Response=>$this->handle('days',$request));
            $routes->add('webadmin','POST',$prefix.'/days',fn(Request $request):Response=>$this->handle('saveDays',$request));
            foreach ([['GET',$prefix,'index'],['GET',$prefix.'/events/new','newEvent'],['GET',$prefix.'/events/edit','edit'],['POST',$prefix.'/events/save','saveEvent'],['POST',$prefix.'/directories/save','saveDirectory'],['POST',$prefix.'/exceptions/save','saveException'],['GET',$prefix.'/inline/context','inlineContext'],['POST',$prefix.'/inline','inline']] as [$method,$path,$operation]) $routes->add('webadmin',$method,$path,fn(Request $request):Response=>$this->handle($operation,$request));
            $this->context=$context; $this->config=$config;
        } catch (Throwable) { /* Never replace a colliding native/private route. */ }
    }
    public function notFound(Request $request): Response { return (new CalendarHttpResponseFactory())->plain(404,'Not found'); }
    public function methodNotAllowed(Request $request, array $allowed = []): Response { return (new CalendarHttpResponseFactory())->plain(405,'Method not allowed')->withAddedHeader('Allow',implode(', ',$allowed)); }
    private function handle(string $operation, Request $request): Response
    {
        $responses=new CalendarHttpResponseFactory();
        $json=in_array($operation,['inlineContext','inline','saveDays'],true);
        if ($this->context===null || $this->config===null) return $responses->plain(503,'Calendar unavailable');
        $policyOperation=$operation==='newEvent'?'new':$operation;
        // Shape, origin and transport are checked before any PDO is constructed.
        if (!$this->requestPolicy->accepts($policyOperation,$request) || !$this->transportPolicy->accepts($request,$this->context->environment())) return $json?$responses->json(400,['ok'=>false,'message'=>'Solicitud no válida.']):$responses->plain(400,'Bad request');
        if ($request->method()==='POST') {
            try { $origin=ProjectRuntimeProfile::fromEnvironment($this->context->environment())->origin(); }
            catch (Throwable) { return $responses->plain(400,'Bad request'); }
            if (!$this->requestPolicy->sameOrigin($request,$origin)) return $json?$responses->json(400,['ok'=>false,'message'=>'Solicitud no válida.']):$responses->plain(400,'Bad request');
        }
        $sid=$request->cookie($this->config->cookieName());
        if (!is_string($sid) || !(new SecureTokenGenerator())->hasValidFormat($sid)) {
            if ($operation === 'inlineContext') {
                return $responses->anonymousInlineContext($request, 'Inicia sesión en Administración.');
            }
            return $json?$responses->json(401,['ok'=>false,'message'=>'Inicia sesión en Administración.']):$responses->redirect($this->config->basePath().'/login');
        }
        try {
            $this->controller ??= new CalendarHttpController($this->runtimeFactory->create($this->context,$this->config),$this->requestPolicy);
            return $this->controller->{$operation}($request);
        } catch (Throwable) { return $responses->plain(503,'El calendario no está disponible. Comprueba su configuración y migraciones.'); }
    }
}
