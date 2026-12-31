<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled;

use App\Core\Accounts\Http\AccountsRequestPolicy;
use App\Core\Environment\{ProjectEnvironmentLoader,ProjectRuntimeProfile};
use App\Core\Http\Request;
use App\Core\Support\Paths;
use DomainException;
use App\Core\Commerce\Scheduled\Payments\PlatformProtocol;
use App\Core\Commerce\Scheduled\Simulation\{Practice,PublicAccess,Workspace};
use Throwable;

/** Standalone storefront and backoffice under the project's existing identities. */
final class Endpoint
{
    public static function matches(array $config,string $path): bool {
        return StripeTestPortal::matches($config,$path) || self::isPractice($config,$path) || $path===($config['admin']??null) || (is_array($config['paths']??null)&&in_array($path,$config['paths'],true))
            || $path===PlatformProtocol::EVENT_PATH;
    }

    private static function isPractice(array $config,string $path): bool {
        $practice=$config['simulation']??[];
        return $path===($practice['admin']??null) || in_array($path,$practice['paths']??[],true)
            || in_array($path,$practice['public_paths']??[],true);
    }

    /** Use one ordered list for both the manager and the public schedule. */
    public static function channels(array $config,string $locale): array {
        $channels=$config['channels']??[];
        if (!is_array($channels)||!$channels) throw new \RuntimeException('scheduled_channels');
        $labels=$locale==='es'?[]:($config['labels'][$locale]??[]);
        foreach ($channels as $id=>$label) {
            if (!is_string($id)||!preg_match('/^[a-z0-9-]{1,40}$/D',$id)
                || in_array($id,['mine','chat','plan','roster','stripe','content'],true)||str_starts_with($id,'auth-')
                || !is_string($label)||trim($label)==='') throw new \RuntimeException('scheduled_channel');
            $translated=$labels[$id]??$label;
            if (!is_string($translated)||trim($translated)==='') throw new \RuntimeException('scheduled_label');
            $channels[$id]=$translated;
        }
        return $channels;
    }

    public static function validatePortal(array $config): void {
        $paths=$config['paths']??[];
        if (!is_array($paths)||!isset($paths['es'])||array_diff(array_keys($paths),['es','eu'])) throw new \RuntimeException('scheduled_languages');
        $routes=[...array_values($paths),$config['admin']??null,PlatformProtocol::EVENT_PATH];
        $links=[$config['admin_home']??null,$config['admin_login']??null];
        foreach (array_keys($paths) as $locale) {
            $links[]=$config['home'][$locale]??null;
            $links[]=$config['privacy'][$locale]??null;
            self::channels($config,$locale);
        }
        foreach (['logo','favicon'] as $image) if (!empty($config[$image])) $links[]=$config[$image];
        foreach ([...$routes,...$links] as $path) {
            if (!is_string($path)||!preg_match('~^/(?!/)[\pL\pN._/-]*$~uD',$path)
                || preg_match('~/(?:\.{1,2})(?:/|$)~',$path)) throw new \RuntimeException('scheduled_path');
        }
        if (count($routes)!==count(array_unique($routes))||array_intersect($routes,$links)) {
            throw new \RuntimeException('scheduled_route_collision');
        }
    }

    public static function run(string $root): void {
        // Composer invokes us for every request. Unrelated pages must not load
        // a second environment, open a database or start a session.
        $config=require $root.'/App/config/scheduled.php';
        $path=explode('?',$_SERVER['REQUEST_URI']??'',2)[0];
        if (!self::matches($config,$path)) return;
        $loaded=(new ProjectEnvironmentLoader())->load($root);
        $env=$loaded->values();
        if (!$loaded->isUsable()) return;
        $test=StripeTestPortal::available($config,$env);
        if (StripeTestPortal::matches($config,$path)) {
            if (!$test) return;
        } elseif (self::isPractice($config,$path)) {
            if (($env['SCHEDULED_ADMIN_ENABLED']??'')!=='1'||empty($env['SCHEDULED_SIMULATION_DIR'])) return;
        } elseif (($env['SCHEDULED_ENABLED']??'')!=='1' && !($test && $path===PlatformProtocol::EVENT_PATH)) {
            // Staged rollout. Course management is accessible only through native
            // WebAdmin authentication. Pre-existing public routes remain untouched.
            if (($env['SCHEDULED_ADMIN_ENABLED']??'')!=='1' || $path!==$config['admin']) return;
        }
        self::handle($root,$env,fn()=>Kernel::connect($root,$env),$config);
    }

    public static function handle(string $root,#[\SensitiveParameter] array $env,\Closure $connection,?array $config=null): never {
        Paths::setProjectRoot($root);
        header('Cache-Control: private, no-store');
        header('X-Robots-Tag: noindex, nofollow');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('X-Frame-Options: DENY');
        $post=($_SERVER['REQUEST_METHOD']??'')==='POST';
        $path=explode('?',$_SERVER['REQUEST_URI']??'',2)[0];
        $webhook=$path===PlatformProtocol::EVENT_PATH;
        try {
            $runtime=ProjectRuntimeProfile::fromEnvironment($env);
            $local=$runtime->isDevelopmentLoopbackHttp();
            $origin=$runtime->origin();
            $host=$runtime->authority();
            if (($_SERVER['HTTP_HOST']??'')!==$host || (!$local && ($_SERVER['HTTPS']??'')!=='on')
                || ($local && ($env['LIQUIDSTACK_SHARED_PRODUCTION']??'')==='1')) self::error('origin',403);
            $config??=require $root.'/App/config/scheduled.php';
            // The simulation flag is internal. It cannot be set by a request or a production dotenv.
            unset($env['SCHEDULED_SIMULATION'],$env['SCHEDULED_STRIPE_TEST'],$config['public_practice'],$config['stripe_test_admin']);
            $trialEnabled=StripeTestPortal::available($config,$env);
            $stripeTest=StripeTestPortal::matches($config,$path) || ($webhook && $trialEnabled);
            if ($stripeTest) {
                if (!$trialEnabled) self::error('disabled',404);
                $config=StripeTestPortal::routes($config);
            }
            $practice=self::isPractice($config,$path);
            // Staging with an installed simulator must not create even draft courses
            // in the site's ordinary Commerce inventory. Validate WebAdmin first.
            $labOnly=($env['SCHEDULED_ENABLED']??'')!=='1'
                && ($env['SCHEDULED_ADMIN_ENABLED']??'')==='1';
            if (!$stripeTest && $labOnly && $path===$config['admin']) {
                (new AdminGate($connection(),$root,$env,'shell'))->verify();
                if ($post) self::error('disabled',403);
                if (empty($env['SCHEDULED_SIMULATION_DIR'])) self::error('disabled',404);
                $target=$config['simulation']['admin']??'';
                if ($target===$path||!preg_match('~^/(?!/)[a-zA-Z0-9_/-]+$~D',$target)) self::error('path',404);
                header('Location: '.$target,true,303);
                exit;
            }
            $public=false;
            if ($practice) {
                if (empty($env['SCHEDULED_SIMULATION_DIR'])) self::error('path',404);
                $live=[$config['admin'],...array_values($config['paths']),PlatformProtocol::EVENT_PATH];
                $routes=$config['simulation'];
                $publicRoutes=$routes['public_paths']??[];
                $all=[$routes['admin'],...array_values($routes['paths']),...array_values($publicRoutes)];
                if (array_intersect($live,$all) || count($all)!==count(array_unique($all))) self::error('path',404);
                $public=in_array($path,$publicRoutes,true);
                $config['public_practice']=$public;
                if (!$labOnly) $config['admin_home']=$config['admin'];
                $config['paths']=$public?$publicRoutes:$routes['paths'];
                $config['admin']=$routes['admin'];
                if ($publicRoutes && !$public) self::validatePortal(['paths'=>$publicRoutes]+$config);
                if ($trialEnabled && !$public) $config['stripe_test_admin']=$config['stripe_test']['admin'];
            }
            if (!$webhook) self::validatePortal($config);
            $staff=$path===$config['admin'];
            $locale=array_search($path,$config['paths'],true);
            if ($locale===false && !$staff && !$webhook) self::error('path',404);
            $locale=$locale?:'es';
            $head=($public || ($stripeTest && !$staff)) && ($_SERVER['REQUEST_METHOD']??'')==='HEAD';
            if (!$post && !$head && ($_SERVER['REQUEST_METHOD']!=='GET'||$webhook)) self::error('method',405);
            if ((int)($_SERVER['CONTENT_LENGTH']??0)>($webhook?1048576:65536)) self::error('size',413);
            $action='shell';
            if ($post) {
                $request=Request::fromGlobals();
                if (!$request->isValid() || !str_starts_with(strtolower($request->header('content-type')??''),'application/json')) self::error('json',400);
                if ($webhook) {
                    if ($local) self::error('disabled',404);
                    if ($stripeTest) {
                        $env=StripeTest::environment($env);
                        $db=StripeTest::open($root,$env);
                    }
                    $kernel=new Kernel($db??$connection(),$root,$env);
                    if (!$kernel->acceptsPayments()) self::error('disabled',404);
                    $header=$kernel->remote()?'x-scheduled-signature':'stripe-signature';
                    $kernel->billing()->webhook($request->body(),$request->header($header)??'');
                    http_response_code(204);
                    exit;
                }
                if (!(new AccountsRequestPolicy())->sameOrigin($request,$origin,$host) || strlen($request->body())>65536) self::error('origin',403);
                $data=json_decode($request->body(),true,12,JSON_THROW_ON_ERROR);
                if (!is_array($data)||!is_string($data['action']??null)) self::error('json',400);
                $action=$data['action'];
                unset($data['action']);
            }
            $access=null;
            if ($stripeTest) {
                if ($staff) {
                    $access=new AdminGate($connection(),$root,$env,$action);
                    $access->verify();
                } elseif (!StripeTestPortal::allows($action)) {
                    self::error('disabled',403);
                }
                $config['actor_scope']=substr(hash('sha256',$origin.'-stripe-test'),0,16);
                $config['public_practice']=!$staff;
                $env=StripeTest::environment($env);
                $db=StripeTest::open($root,$env);
                if (!$staff && !StripeTestPortal::isOpen($db,$config)) self::error('stripe_test_closed',404);
            } elseif ($practice) {
                if ($public) {
                    if (!PublicAccess::allows($action)) self::error('disabled',403);
                } else {
                    // Private rehearsal retains its original WebAdmin checks, including the student view.
                    $access=new AdminGate($connection(),$root,$env,$action);
                    $access->verify();
                }
                if (str_starts_with($action,'connect-') || $action==='chat.subscribe') self::error('disabled',403);
                $config['actor_scope']=substr(hash('sha256',$origin.'-practice-'.($public?'public':$access->id)),0,16);
                $directory=$env['SCHEDULED_SIMULATION_DIR'];
                $env=Practice::environment($env);
                $db=Workspace::open($root,$env,$directory);
                if ($public && !PublicAccess::isOpen($db,$routes)) {
                    if ($post) self::error('practice_closed',404);
                    http_response_code(404);
                    header('Content-Type: text/plain; charset=utf-8');
                    exit($locale==='eu'?'Izen-emateen simulazioa itxita dago.':'La simulación de inscripciones está cerrada.');
                }
            }
            $cookie=($local?'':'__Host-').'scheduled_'.(($practice||$stripeTest)?$config['actor_scope']:substr(hash('sha256',$origin),0,10));
            $token=$_COOKIE[$cookie]??'';
            if (!is_string($token)||!preg_match('/\A[a-f0-9]{64}\z/',$token)) {
                if ($post) self::error('csrf',403);
                $token=bin2hex(random_bytes(32));
                setcookie($cookie,$token,['expires'=>time()+86400,'path'=>'/','samesite'=>'Lax','secure'=>!$local,'httponly'=>true]);
            }
            $owner=hash('sha256',$token);
            $db??=$connection();
            $admin=$staff?($access??new AdminGate($db,$root,$env,$action)):null;
            $auth=$staff?null:new Accounts($db,$root,$env,$config,$origin,$locale,$local);
            $requestToken=static function() use ($auth,$admin,$path,$token,$access):string {
                $value=($admin??$auth)->requestToken($path,$token);
                return $access?$access->requestToken($path,$value):$value;
            };
            $csrf=$requestToken();
            if ($post && !hash_equals($csrf, $_SERVER['HTTP_X_SCHEDULED_CSRF']??'')) self::error('csrf',403);
            if ($admin && !$access) $admin->verify();
            if (!$post) {
                self::shell($root,$config,$staff,$locale,$csrf,$env,$local);
                exit;
            }
            $k=new Kernel($db,$root,$env,static function() use ($admin,$auth,$access,$public,$db,$config,$stripeTest):void {
                if ($stripeTest && !$admin && !StripeTestPortal::isOpen($db,$config)) throw new DomainException('stripe_test_closed');
                if ($public && !PublicAccess::isOpen($db,$config['simulation'])) throw new DomainException('practice_closed');
                ($admin??$auth)->verify();
                if ($access && !$admin) $access->verify();
            });
            $result=(new Portal($k,$auth,$admin,$owner,$origin,$env,$public))->action($action,$data);
            if ($auth && in_array($action,['login','verify','logout','practice-login'],true)) {
                $result['csrf']=$requestToken();
            }
            self::json(['ok'=>true,'result'=>$result]);
        } catch (\JsonException|\TypeError|\InvalidArgumentException $e) {
            self::error('invalid',400);
        } catch (DomainException $e) {
            $code=$e->getMessage();
            if ($code==='practice_closed' || $code==='stripe_test_closed') self::error($code,404);
            if ($code==='admin'&&!$post) {
                header('Location: '.$config['admin_login'],true,303);
                exit;
            }
            self::error(!$webhook && preg_match('/\A(?:chat\.)?[a-z_]{1,48}\z/',$code)?$code:'invalid',in_array($code,['admin','csrf'],true)?403:409);
        } catch (Throwable $e) {
            $kind=(new \ReflectionClass($e))->getShortName();
            if (str_starts_with(get_class($e),'App\Core\Accounts\\')) self::error($kind,422);
            error_log('scheduled.request.'.$kind.' '.basename($e->getFile()).' '.$e->getLine());
            self::error('service',503);
        }
    }

    private static function json(array $data): never {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        exit;
    }
    private static function error(string $code,int $status): never {
        http_response_code($status);
        self::json(['ok'=>false,'error'=>$code]);
    }

    private static function shell(string $root,array $config,bool $admin,string $locale,string $csrf,#[\SensitiveParameter] array $env,bool $local): void {
        $ws=parse_url($env['SCHEDULED_WS_URL']??'')?:[];
        $socket='';
        if (isset($ws['host'],$ws['scheme']) && preg_match('/^[a-z0-9.-]+$/Di',$ws['host'])
            && ($ws['scheme']==='wss'||($local && $ws['scheme']==='ws'))) {
            $socket=$ws['scheme'].'://'.$ws['host'].(isset($ws['port'])?':'.$ws['port']:'');
        }
        $vite=$local?($env['LIQUIDSTACK_DEV_VITE_ORIGIN']??''):'';
        $hmr='';
        if ($vite && preg_match('~^http://(localhost|127\.0\.0\.1):[0-9]{1,5}$~D',$vite)) {
            $src=$vite.'/src/js/scheduled.js';
            $hmr=str_replace('http:','ws:',$vite);
            $css=[];
        } else {
            $vite='';
            $manifest=json_decode(file_get_contents($root.'/public/.vite/manifest.json'),true,32,JSON_THROW_ON_ERROR);
            $entry=$manifest['src/js/scheduled.js']??throw new \RuntimeException('assets');
            $src='/'.$entry['file'];
            $css=$entry['css']??[];
        }
        $practice=($env['SCHEDULED_SIMULATION']??'')==='1';
        $script=$admin?'https://connect-js.stripe.com https://js.stripe.com':'https://js.stripe.com https://*.js.stripe.com';
        $frames=$admin?$script:$script.' https://hooks.stripe.com';
        $images=$admin?'https://*.stripe.com':'';
        $api='https://api.stripe.com';
        if ($practice) { $script=$images=$api=''; $frames="'none'"; }
        header("Content-Security-Policy: default-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'; object-src 'none'; script-src 'self' $vite $script; style-src 'self' 'unsafe-inline' $vite; img-src 'self' data: $images; connect-src 'self' $socket $vite $hmr $api; frame-src $frames");
        header('Content-Type: text/html; charset=utf-8');
        $client=['paths'=>$config['paths'],'channels'=>self::channels($config,$locale),'privacy'=>$config['privacy'][$locale],
            'timeZone'=>$config['timezone'],'locale'=>$locale,'admin'=>$admin,'csrf'=>$csrf,'simulation'=>$practice,
            'stripeTest'=>($env['SCHEDULED_STRIPE_TEST']??'')==='1',
            'catalogView'=>($config['catalog_view']??'week')==='cards'?'cards':'week',
            'publicPractice'=>$practice && !empty($config['public_practice'])];
        if (!$admin && !$practice && !$client['stripeTest'] && ($_SERVER['HTTP_X_SCHEDULED_CATALOG']??'')==='1') {
            // CSRF and session information belong only to this private, no-store response.
            self::json(['ok'=>true,'result'=>$client]);
        }
        require $root.'/App/views/scheduled/portal.php';
    }
}
