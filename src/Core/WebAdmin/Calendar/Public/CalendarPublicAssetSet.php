<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Public;

use App\Core\Environment\ProjectRuntimeProfile;
use RuntimeException;

/** Exact Vite entry plus imported CSS; no filename guessing or optional-module dependencies. */
final class CalendarPublicAssetSet
{
    private function __construct(private readonly array $css,private readonly ?string $js){}
    public function stylesheets():array{return $this->css;}
    public function script():?string{return $this->js;}
    public static function forProject(string $projectRoot,#[\SensitiveParameter] array $environment):self
    {
        $profile=ProjectRuntimeProfile::fromEnvironment($environment);$dev=$environment['DEV_MODE']??false;
        if($profile->isDevelopmentLoopbackHttp()||$dev===true||(is_string($dev)&&in_array(strtolower($dev),['1','true','on','yes'],true)))return new self([],null);
        $root=realpath(rtrim($projectRoot,'/\\').'/public');if($root===false)throw self::unavailable();$root=str_replace('\\','/',$root);
        $file=$root.'/.vite/manifest.json';if(!is_file($file)||is_link($file)||!is_readable($file)||filesize($file)>2_097_152)throw self::unavailable();
        try{$manifest=json_decode((string)file_get_contents($file),true,64,JSON_THROW_ON_ERROR);}catch(\Throwable){throw self::unavailable();}
        $entry='src/js/calendar.js';if(!is_array($manifest)||!is_array($manifest[$entry]??null))throw self::unavailable();
        $css=[];$visited=[];$visiting=[];
        $visit=static function(string $key)use(&$visit,&$css,&$visited,&$visiting,$manifest,$root):void{
            if(isset($visited[$key]))return;if(isset($visiting[$key])||count($visited)+count($visiting)>=128)throw self::unavailable();
            $node=$manifest[$key]??null;if(!is_array($node))throw self::unavailable();$visiting[$key]=true;
            $asset=$node['file']??null;$type=is_string($asset)&&str_ends_with($asset,'.css')?'css':'js';self::asset($root,$asset,$type);
            $imports=$node['imports']??[];if(!is_array($imports)||!array_is_list($imports)||count($imports)>64)throw self::unavailable();
            foreach($imports as $import){if(!is_string($import)||strlen($import)>256)throw self::unavailable();$visit($import);}
            $styles=$node['css']??[];if(!is_array($styles)||!array_is_list($styles)||count($styles)>64)throw self::unavailable();
            if($type==='css')$styles[]=$asset;
            foreach($styles as $style){$validated=self::asset($root,$style,'css');$css[$validated]=true;}
            unset($visiting[$key]);$visited[$key]=true;
        };
        $visit($entry);$script=self::asset($root,$manifest[$entry]['file']??null,'js');if($css===[])throw self::unavailable();$origin=$profile->origin();
        return new self(array_map(static fn(string $path):string=>$origin.'/'.$path,array_keys($css)),$origin.'/'.$script);
    }
    private static function asset(string $root,mixed $path,string $type):string
    {
        if(!is_string($path)||!preg_match('~\Aassets/'.$type.'/[a-zA-Z0-9._-]+\.'. $type .'\z~D',$path)||str_contains($path,'..'))throw self::unavailable();
        $file=$root.'/'.$path;$resolved=realpath($file);
        if(!is_file($file)||is_link($file)||!is_readable($file)||$resolved===false||!str_starts_with(str_replace('\\','/',$resolved),$root.'/'))throw self::unavailable();
        return $path;
    }
    private static function unavailable():RuntimeException{return new RuntimeException('calendar.public.assets_unavailable');}
}
