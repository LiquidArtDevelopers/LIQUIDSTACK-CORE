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
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;
use App\Core\WebAdmin\Forms\Http\FormsHttpController;
use App\Core\WebAdmin\Forms\Http\FormsHttpResponseFactory;
use App\Core\WebAdmin\Forms\Http\FormsHttpRuntimeFactory;
use App\Core\WebAdmin\Forms\Http\FormsHttpRuntimeFactoryInterface;
use App\Core\WebAdmin\Forms\Http\FormsRequestPolicy;
use App\Core\WebAdmin\Routing\WebAdminRoutePolicy;
use App\Core\WebAdmin\Security\SecureTokenGenerator;
use Throwable;
final class WebAdminFormsRouteProvider implements ModuleRouteProviderInterface
{
    private ?ModuleRuntimeContext $context=null;private ?WebAdminConfig $config=null;private ?FormsHttpController $controller=null;
    public function __construct(private readonly FormsHttpRuntimeFactoryInterface $runtimeFactory=new FormsHttpRuntimeFactory(),private readonly FormsRequestPolicy $policy=new FormsRequestPolicy(),private readonly PrivateRouteTransportPolicy $transport=new PrivateRouteTransportPolicy()) {}
    public static function moduleId(): string { return 'webadmin'; }
    public function registerRoutes(ModuleRouteCollection $routes,ModuleRuntimeContext $context): void
    {
        try{$config=(new WebAdminConfigLoader())->load($context->projectRoot(),$context->environment());$base=(new WebAdminRoutePolicy())->resolve($context->projectRoot(),$config->basePath(),$context->languages())->registeredPath();if($base===null)return;if($base!==$config->basePath())$config=$config->withBasePath($base);$prefix=$base.'/forms';$routes->claimChildPrefix('webadmin','webadmin',$base,$prefix,[$this,'notFound'],[$this,'methodNotAllowed']);foreach([['GET','','index'],['GET','/new','newForm'],['GET','/edit','edit'],['GET','/export','export'],['GET','/inline/context','inlineContext'],['POST','/save','save'],['POST','/publish','publish'],['POST','/adopt','adopt'],['POST','/preview','preview'],['POST','/inline','inline']] as [$method,$suffix,$op])$routes->add('webadmin',$method,$prefix.$suffix,fn(Request $request):Response=>$this->handle($op,$request));$this->context=$context;$this->config=$config;}catch(Throwable){/* Never replace another private route. */}
    }
    public function notFound(Request $request): Response { return (new FormsHttpResponseFactory())->plain(404,'Not found'); }
    public function methodNotAllowed(Request $request,array $allowed=[]): Response { return (new FormsHttpResponseFactory())->plain(405,'Method not allowed')->withAddedHeader('Allow',implode(', ',$allowed)); }
    private function handle(string $op,Request $request): Response
    {
        $responses=new FormsHttpResponseFactory();if($this->context===null||$this->config===null)return $responses->plain(503,'Forms unavailable');
        if(!$this->policy->accepts($op,$request)||!$this->transport->accepts($request,$this->context->environment()))return $responses->json(400,['ok'=>false,'message'=>'Solicitud no válida.']);
        if($request->method()==='POST'){try{$origin=ProjectRuntimeProfile::fromEnvironment($this->context->environment())->origin();}catch(Throwable){return $responses->plain(400,'Bad request');}if(!$this->policy->sameOrigin($request,$origin))return $responses->plain(400,'Bad request');}
        $sid=$request->cookie($this->config->cookieName());if(!is_string($sid)||!(new SecureTokenGenerator())->hasValidFormat($sid))return in_array($op,['index','edit','newForm'],true)?$responses->redirect($this->config->basePath().'/login'):$responses->json(401,['ok'=>false,'message'=>'Inicia sesión en Administración.']);
        try{$this->controller??=new FormsHttpController($this->runtimeFactory->create($this->context,$this->config));return $this->controller->{$op}($request);}catch(Throwable){return $responses->json(503,['ok'=>false,'message'=>'El gestor de formularios no está disponible. Comprueba configuración y migraciones.']);}
    }
}
