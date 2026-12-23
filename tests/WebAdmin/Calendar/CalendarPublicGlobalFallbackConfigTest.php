<?php
declare(strict_types=1);
use App\Core\WebAdmin\Calendar\Public\{CalendarPublicConfig,CalendarPublicConfigLoader};
use PHPUnit\Framework\TestCase;

final class CalendarPublicGlobalFallbackConfigTest extends TestCase
{
    public function testDefaultOffAndExplicitFallbackAreValidatedAgainstRealPublicLocales():void
    {
        self::assertNull((new CalendarPublicConfig())->contentFallbackLocale());
        $root=sys_get_temp_dir().'/calendar-global-fallback-'.bin2hex(random_bytes(6));mkdir($root.'/App/config/modules',0777,true);$file=$root.'/App/config/modules/calendar.php';
        $base=['public_enabled'=>false,'public_paths'=>['es'=>['index'=>'/eventos/','event'=>'/evento/{slug}/'],'eu'=>['index'=>'/eu/ekitaldiak/','event'=>'/eu/ekitaldia/{slug}/']]];
        try{
            $loader=new CalendarPublicConfigLoader();
            foreach([null,'es'] as $locale){file_put_contents($file,'<?php return '.var_export($base+['content_fallback_locale'=>$locale],true).';');self::assertSame($locale,$loader->load($root,['es','eu'])->contentFallbackLocale());}
            foreach([true,1,[],['es'],'fr','//evil.invalid'] as $invalid){file_put_contents($file,'<?php return '.var_export($base+['content_fallback_locale'=>$invalid],true).';');try{$loader->load($root,['es','eu']);self::fail('Invalid fallback locale accepted');}catch(RuntimeException $error){self::assertSame('calendar.public.config_invalid',$error->getMessage());}}
            $this->expectExceptionMessage('calendar.public.fallback_locale_invalid');new CalendarPublicConfig(publicPaths:$base['public_paths'],contentFallbackLocale:'fr');
        }finally{(new Symfony\Component\Filesystem\Filesystem())->remove($root);}
    }
}
