<?php
declare(strict_types=1);
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\WebAdmin\WebAdminCalendarRouteProvider;
use App\Core\Routing\ModuleRouteCollection;
use App\Core\WebAdmin\Calendar\Http\CalendarHttpRuntimeFactoryInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CalendarAdminRouteProviderTest extends TestCase
{
    public function testInvalidShapeCrossOriginAndAnonymousNeverOpenRuntime():void
    {
        $fs=new Filesystem();$root=sys_get_temp_dir().'/calendar-admin-routes-'.bin2hex(random_bytes(8));$fs->mkdir($root.'/App/config');$fs->dumpFile($root.'/App/config/langs.php',"<?php return ['es','eu'];");
        try {
            $factory=$this->createMock(CalendarHttpRuntimeFactoryInterface::class);$factory->expects(self::never())->method('create');
            $routes=new ModuleRouteCollection();$routes->claimPrefix('webadmin','/admin',static fn()=>new Response(404),static fn()=>new Response(405));
            (new WebAdminCalendarRouteProvider($factory))->registerRoutes($routes,new ModuleRuntimeContext($root,['RAIZ'=>'https://example.test','DEV_MODE'=>'0']));
            $sid=rtrim(strtr(base64_encode(str_repeat('A',32)),'+/','-_'),'=');
            $request=static fn(string $method,array $form=[],array $headers=[],array $cookies=[]):Request=>Request::fromInput(['REQUEST_METHOD'=>$method,'REQUEST_URI'=>'/admin/calendar/events/save','HTTPS'=>'on'],[],$form,$cookies,array_replace(['Host'=>'example.test','Content-Type'=>'application/x-www-form-urlencoded','Origin'=>'https://example.test'],$headers));
            self::assertSame(400,$routes->dispatch($request('POST',['csrf'=>str_repeat('a',43),'actor_user_id'=>'1'],[],['LS_WEBADMIN_SID'=>$sid]))?->status());
            self::assertSame(400,$routes->dispatch($request('POST',['csrf'=>str_repeat('a',43)],['Origin'=>'https://foreign.test'],['LS_WEBADMIN_SID'=>$sid]))?->status());
            foreach (['/events/save'=>[], '/directories/save'=>['kind'=>'organizers'], '/exceptions/save'=>[]] as $path=>$fields) {
                $opaque=Request::fromInput(['REQUEST_METHOD'=>'POST','REQUEST_URI'=>'/admin/calendar'.$path,'HTTPS'=>'on'],[],array_merge(['csrf'=>str_repeat('a',43)],$fields),['LS_WEBADMIN_SID'=>$sid],['Host'=>'example.test','Content-Type'=>'application/x-www-form-urlencoded','Origin'=>'null']);
                self::assertSame(400,$routes->dispatch($opaque)?->status());
            }
            self::assertSame(303,$routes->dispatch($request('POST',['csrf'=>str_repeat('a',43)]))?->status());
            self::assertSame(405,$routes->dispatch($request('GET'))?->status());
            $copy=['csrf'=>str_repeat('a',43),'id'=>'30000000-0000-4000-8000-000000000003','locale'=>'es','field'=>'title','value'=>'Título','expected_revision'=>'1','expected_hash'=>str_repeat('b',64)];
            $inline=static fn(array $headers=[],array $cookies=[]):Request=>Request::fromInput(['REQUEST_METHOD'=>'POST','REQUEST_URI'=>'/admin/calendar/inline','HTTPS'=>'on'],[],$copy,$cookies,array_replace(['Host'=>'example.test','Content-Type'=>'application/x-www-form-urlencoded','Origin'=>'https://example.test'],$headers));
            self::assertSame(400,$routes->dispatch($inline(['Origin'=>'https://foreign.test'],['LS_WEBADMIN_SID'=>$sid]))?->status());
            self::assertSame(400,$routes->dispatch($inline(['Origin'=>'null'],['LS_WEBADMIN_SID'=>$sid]))?->status());
            $guest=$routes->dispatch($inline());self::assertSame(401,$guest?->status());self::assertStringStartsWith('application/json',$guest->headers()['Content-Type']);
            $guestRead=Request::fromInput(['REQUEST_METHOD'=>'GET','REQUEST_URI'=>'/admin/calendar/inline/context','HTTPS'=>'on'],['id'=>$copy['id'],'locale'=>'es'],[],[],['Host'=>'example.test']);
            $days = static fn(array $form, array $headers = [], array $query = []) => Request::fromInput(
                ['REQUEST_METHOD'=>'POST','REQUEST_URI'=>'/admin/calendar/days','HTTPS'=>'on'], $query,
                $form + ['csrf'=>str_repeat('a',43),'plan'=>'{}'], [],
                $headers + ['Host'=>'example.test','Content-Type'=>'application/x-www-form-urlencoded','Origin'=>'https://example.test']
            );
            self::assertSame(401, $routes->dispatch($days([]))?->status());
            self::assertSame(400, $routes->dispatch($days([], ['Origin'=>'https://foreign.test']))?->status());
            self::assertSame(400, $routes->dispatch($days([], ['Sec-Fetch-Site'=>'cross-site']))?->status());
            self::assertSame(400, $routes->dispatch($days([], [], ['scope'=>'other']))?->status());
            self::assertSame(400, $routes->dispatch($days(['plan'=>str_repeat('x', 262145)]))?->status());
            self::assertSame(400, $routes->dispatch($days(['user_id'=>'1']))?->status());
            self::assertSame(401,$routes->dispatch($guestRead)?->status());
            // Same request and no session. The public editor probe is optional
            // and must return before even constructing the database runtime.
            $probeHeader = ['X-LiquidStack-Calendar-Probe' => '1'];
            $read = static fn(array $query, array $headers, array $cookies = []): Request => Request::fromInput(
                ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/calendar/inline/context', 'HTTPS' => 'on'],
                $query, [], $cookies, $headers + ['Host' => 'example.test']
            );
            $query = ['id' => $copy['id'], 'locale' => 'es'];
            foreach ([[], ['LS_WEBADMIN_SID' => 'malformed']] as $cookies) {
                $probe = $routes->dispatch($read($query, $probeHeader, $cookies));
                self::assertSame(200, $probe?->status());
                self::assertSame(['ok' => false, 'editable' => false], json_decode($probe->body(), true, 512, JSON_THROW_ON_ERROR));
                self::assertStringContainsString('no-store', $probe->headers()['Cache-Control']);
                self::assertArrayNotHasKey('Set-Cookie', $probe->headers());
            }
            self::assertSame(400, $routes->dispatch($read($query + ['extra' => 'bad'], $probeHeader))?->status());
            self::assertSame(401, $routes->dispatch($read($query, ['X-LiquidStack-Calendar-Probe' => '0']))?->status());
            self::assertSame(401, $routes->dispatch($inline($probeHeader))?->status());
        } finally {$fs->remove($root);}
    }
}
