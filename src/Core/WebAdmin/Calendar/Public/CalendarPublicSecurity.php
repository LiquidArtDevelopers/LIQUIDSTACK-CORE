<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Public;
use App\Core\Environment\DevelopmentServerOrigin;
use App\Core\Environment\ProjectRuntimeProfile;
use App\Core\Http\PublicHeadTags;

/** Same native public-shell nonce model, with no dependency on an optional module. */
final class CalendarPublicSecurity
{
    public readonly string $nonce;
    public readonly array $headers;
    public readonly bool $noindex;
    public readonly string $origin;
    public function __construct(array $environment,CalendarPublicConfig $config)
    {
        $profile=ProjectRuntimeProfile::fromEnvironment($environment);$this->origin=$profile->origin();$dev=$environment['DEV_MODE']??false;$this->noindex=$profile->isDevelopmentLoopbackHttp()||$dev===true||(is_string($dev)&&in_array(strtolower($dev),['1','true','on','yes'],true));$this->nonce=rtrim(strtr(base64_encode(random_bytes(24)),'+/','-_'),'=');
        $sources = $config->sources();
        foreach (PublicHeadTags::sources($environment) as $family => $origins) {
            $sources[$family] = array_values(array_unique(array_merge($sources[$family] ?? [], $origins)));
        }
        $scripts=$sources['script']??[];$styles=$sources['style']??[];$images=$sources['image']??[];$connect=$sources['connect']??[];$frames=$sources['frame']??[];$fonts=[];
        if($profile->isDevelopmentLoopbackHttp()){try{$vite=DevelopmentServerOrigin::viteFromEnvironment($environment);$scripts[]=$vite->httpOrigin();$styles[]=$vite->httpOrigin();$images[]=$vite->httpOrigin();$fonts[]=$vite->httpOrigin();$connect[]=$vite->httpOrigin();$connect[]=$vite->webSocketOrigin();}catch(\Throwable){}}
        $csp=["default-src 'self'","base-uri 'self'","object-src 'none'","frame-ancestors 'none'","form-action 'self'","script-src 'nonce-{$this->nonce}' 'strict-dynamic' 'self' ".implode(' ',$scripts),"script-src-attr 'none'","style-src 'self' 'unsafe-inline' ".implode(' ',$styles),"style-src-attr 'unsafe-inline'","img-src 'self' data: blob: ".implode(' ',$images),"font-src 'self' data: ".implode(' ',$fonts),"connect-src 'self' ".implode(' ',$connect),"media-src 'self'","frame-src ".($frames?implode(' ',$frames):"'none'"),"worker-src 'self' blob:","manifest-src 'self'"];
        $headers=['Content-Type'=>'text/html; charset=utf-8','Cache-Control'=>'no-store, private','Content-Security-Policy'=>implode('; ',$csp),'X-Content-Type-Options'=>'nosniff','Referrer-Policy'=>'strict-origin-when-cross-origin','X-Frame-Options'=>'DENY','Permissions-Policy'=>'camera=(), microphone=(), geolocation=()','Cross-Origin-Opener-Policy'=>'same-origin','Cross-Origin-Resource-Policy'=>'same-origin'];
        if($this->noindex)$headers['X-Robots-Tag']='noindex, nofollow';$this->headers=$headers;
    }
    public function __debugInfo():array{return ['nonce'=>'[redacted]','noindex'=>$this->noindex];}
}
