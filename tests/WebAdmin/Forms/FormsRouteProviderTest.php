<?php
declare(strict_types=1);
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\WebAdmin\WebAdminFormsRouteProvider;
use App\Core\Routing\ModuleRouteCollection;
use App\Core\WebAdmin\Forms\Http\FormsHttpRuntimeFactoryInterface;
use PHPUnit\Framework\TestCase;

final class FormsRouteProviderTest extends TestCase
{
    public function testMalformedCrossOriginAnonymousAndWrongMethodNeverConnect():void
    {
        $root=sys_get_temp_dir().'/forms-routes-'.bin2hex(random_bytes(8));mkdir($root.'/App/config',0700,true);file_put_contents($root.'/App/config/langs.php',"<?php return ['es','eu'];");
        try{
            $factory=$this->createMock(FormsHttpRuntimeFactoryInterface::class);$factory->expects(self::never())->method('create');$routes=new ModuleRouteCollection();$routes->claimPrefix('webadmin','/admin',static fn()=>new Response(404),static fn()=>new Response(405));
            (new WebAdminFormsRouteProvider($factory))->registerRoutes($routes,new ModuleRuntimeContext($root,['RAIZ'=>'https://example.test','DEV_MODE'=>'0']));$sid=rtrim(strtr(base64_encode(str_repeat('A',32)),'+/','-_'),'=');
            $request=static fn(string $method,string $path,array $form=[],array $headers=[],bool $auth=true):Request=>Request::fromInput(['REQUEST_METHOD'=>$method,'REQUEST_URI'=>'/admin/forms'.$path,'HTTPS'=>'on','REMOTE_ADDR'=>'127.0.0.1'],[],$form,$auth?['LS_WEBADMIN_SID'=>$sid]:[],array_replace(['Host'=>'example.test','Origin'=>'https://example.test','Content-Type'=>'application/x-www-form-urlencoded'],$headers));
            self::assertSame(400,$routes->dispatch($request('POST','/save',['csrf'=>str_repeat('a',43),'actor_user_id'=>'1']))?->status());
            foreach(['https://foreign.test','null']as$origin)self::assertSame(400,$routes->dispatch($request('POST','/save',['csrf'=>str_repeat('a',43)],['Origin'=>$origin]))?->status());
            self::assertSame(401,$routes->dispatch($request('POST','/save',['csrf'=>str_repeat('a',43)],[],false))?->status());self::assertSame(303,$routes->dispatch($request('GET','',[],[],false))?->status());self::assertSame(405,$routes->dispatch($request('GET','/save'))?->status());self::assertSame(404,$routes->dispatch($request('GET','/unknown'))?->status());
        }finally{unlink($root.'/App/config/langs.php');rmdir($root.'/App/config');rmdir($root.'/App');rmdir($root);}
    }
}
