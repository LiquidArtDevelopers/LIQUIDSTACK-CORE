<?php
declare(strict_types=1);
use App\Core\Routing\PublicUrlPolicy;
use App\Core\WebAdmin\Calendar\Public\{CalendarPublicConfig,CalendarPublicConfigLoader,CalendarPublicPageBuilder};
use PHPUnit\Framework\TestCase;
require_once __DIR__.'/CalendarPublicFixtures.php';

final class CalendarPublicMetadataTest extends TestCase
{
    private function config(array $metadata=[],bool $slash=true):CalendarPublicConfig
    {
        $paths=[];foreach(['es','eu','en','fr'] as $locale)$paths[$locale]=['index'=>'/'.$locale.'/events/','event'=>'/'.$locale.'/event/{slug}/','category'=>'/'.$locale.'/events/category/{slug}/'];
        return new CalendarPublicConfig(true,$paths,'Europe/Madrid',urlPolicy:new PublicUrlPolicy(['URL_TRAILING_SLASH'=>$slash?'1':'0']),defaultLocale:'es',pageMetadata:$metadata);
    }
    public function testFourLocaleMetadataIsExplicitAndNeverReplacesEventFactsOrCreatesRoutes():void
    {
        $metadata=[];$locals=[];foreach(['es','eu','en','fr'] as $locale){$metadata[$locale]['/'.$locale.'/event/evento-1/']=['title'=>'SEO '.$locale,'description'=>'Descripción SEO '.$locale];$locals[$locale]=['slug'=>'evento-1','title'=>'Nombre '.$locale,'description'=>'<p>Contenido '.$locale.'</p>'];}
        $config=$this->config($metadata);$event=calendarPublicNativeFixtureEvent(1,['localizations'=>$locals]);
        $builder=new CalendarPublicPageBuilder(new CalendarPublicNativeFixtureReader([$event]),$config,new CalendarPublicNativeFixtureClock());
        foreach(['es','eu','en','fr'] as $locale){$page=$builder->event($locale,'evento-1');self::assertSame($metadata[$locale][$page->canonicalPath],$page->data['metadata']);self::assertSame('Nombre '.$locale,$page->title);self::assertSame('Nombre '.$locale,$page->event['title']);self::assertSame('Nombre '.$locale,$page->structuredData['name']);self::assertSame('evento-1',$page->event['slug']);self::assertSame('/'.$locale.'/event/evento-1/',$page->canonicalPath);}
        self::assertSame([],$config->metadata('es','/es/event/missing/'));self::assertNull($config->match('/arbitrary/'));
        $this->expectExceptionMessage('calendar.public.not_found');$builder->event('es','missing');
    }
    public function testIndexCategoryAndCanonicalSlashPoliciesUseOnlyTheirOwnOverrides():void
    {
        $metadata=['es'=>['/es/events/'=>['title'=>'Calendario'],'/es/events/category/deporte/'=>['description'=>'Agenda del deporte']]];
        $reader=new CalendarPublicNativeFixtureReader([],calendarPublicNativeFixtureEvent()['categories']);$builder=new CalendarPublicPageBuilder($reader,$this->config($metadata),new CalendarPublicNativeFixtureClock());
        self::assertSame(['title'=>'Calendario'],$builder->index('es')->data['metadata']);self::assertSame(['description'=>'Agenda del deporte'],$builder->index('es',[],'deporte')->data['metadata']);self::assertSame([],$builder->index('eu')->data['metadata']);
        $noSlash=$this->config(['es'=>['/es/event/evento-1'=>['title'=>'SEO sin barra']]],false);self::assertSame(['title'=>'SEO sin barra'],$noSlash->metadata('es','/es/event/evento-1'));
        $noPrefix=new CalendarPublicConfig(true,['es'=>['index'=>'/es/events/','event'=>'/es/event/{slug}/']],urlPolicy:new PublicUrlPolicy(['LANG_DEFAULT_PREFIX'=>'0','URL_TRAILING_SLASH'=>'1']),defaultLocale:'es',pageMetadata:['es'=>['/event/example/'=>['title'=>'Título canónico']]]);self::assertSame(['title'=>'Título canónico'],$noPrefix->metadata('es','/event/example/'));
    }
    public function testInvalidMetadataCannotOverrideRoutesPoliciesOrMarkup():void
    {
        foreach([
            ['de'=>[]],['es'=>['/eu/event/evento-1/'=>['title'=>'Wrong locale']]],['es'=>['/admin/'=>['title'=>'Admin']]],
            ['es'=>['/es/event/evento-1/?secret=x'=>['title'=>'Query']]],['es'=>['https://evil.invalid/'=>['title'=>'External']]],
            ['es'=>['/es/event/evento-1/'=>['canonical'=>'/other/']]],['es'=>['/es/event/evento-1/'=>['robots'=>'index,follow']]],
            ['es'=>['/es/event/evento-1/'=>['title'=>['nested']]]],['es'=>['/es/event/evento-1/'=>['title'=>' ']]],
            ['es'=>['/es/event/evento-1/'=>['description'=>'<script>alert(1)</script>']]],['es'=>['/es/event/evento-1/'=>['title'=>"bad\0title"]]],
        ] as $invalid){try{$this->config($invalid);self::fail('Invalid metadata was accepted');}catch(InvalidArgumentException){self::assertTrue(true);}}
    }
    public function testLoaderAcceptsTheOptInWithoutBootingViewsOrDatabaseAndDefaultRemainsEmpty():void
    {
        $root=sys_get_temp_dir().'/calendar-metadata-'.bin2hex(random_bytes(6));mkdir($root.'/App/config/modules',0777,true);$file=$root.'/App/config/modules/calendar.php';
        $raw=['public_enabled'=>false,'public_paths'=>['es'=>['index'=>'/events/','event'=>'/event/{slug}/']],'page_metadata'=>['es'=>['/event/example/'=>['title'=>'Título & descripción']]]];
        try{file_put_contents($file,'<?php return '.var_export($raw,true).';');$config=(new CalendarPublicConfigLoader())->load($root,['es'],['URL_TRAILING_SLASH'=>'1']);self::assertSame(['title'=>'Título & descripción'],$config->metadata('es','/event/example/'));self::assertSame([],(new CalendarPublicConfig())->metadata('es','/event/example/'));}
        finally{(new Symfony\Component\Filesystem\Filesystem())->remove($root);}
    }
}
