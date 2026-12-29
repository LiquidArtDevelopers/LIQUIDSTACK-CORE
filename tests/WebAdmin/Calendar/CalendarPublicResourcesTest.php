<?php
declare(strict_types=1);
use App\Core\Support\Paths;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicPageBuilder;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicText;
use PHPUnit\Framework\TestCase;
use function App\Core\Support\controller;
require_once __DIR__.'/CalendarPublicFixtures.php';

#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
final class CalendarPublicResourcesTest extends TestCase
{
    private string $cwd;
    private string $project;
    protected function setUp():void
    {
        $this->cwd=(string)getcwd();$this->project=sys_get_temp_dir().'/calendar-resources-'.bin2hex(random_bytes(8));
        $source=dirname(__DIR__,3);$fs=new \Symfony\Component\Filesystem\Filesystem();
        $fs->mkdir($this->project.'/public');
        foreach(['controllers','templates'] as $directory)$fs->mirror($source.'/modules/webadmin/resources/project/App/'.$directory,$this->project.'/App/'.$directory);
        foreach(['controllers/moduleH1Type04.php','templates/_moduleH1Type04.html'] as $relative)$fs->copy($source.'/stubs/App/'.$relative,$this->project.'/App/'.$relative);
        Paths::setProjectRoot($this->project);chdir(Paths::publicPath());
    }
    protected function tearDown():void{chdir($this->cwd);(new \Symfony\Component\Filesystem\Filesystem())->remove($this->project);}
    private function page():\App\Core\WebAdmin\Calendar\Public\CalendarPublicPage
    {
        return(new CalendarPublicPageBuilder(new CalendarPublicNativeFixtureReader([calendarPublicNativeFixtureEvent(),calendarPublicNativeFixtureEvent(2)]),calendarPublicNativeFixtureConfig(),new CalendarPublicNativeFixtureClock()))->index('es',['view'=>'month','date'=>'2026-11-11']);
    }
    private function xpath(string $html):DOMXPath{$dom=new DOMDocument();$previous=libxml_use_internal_errors(true);$dom->loadHTML('<?xml encoding="UTF-8">'.$html,LIBXML_NONET);libxml_clear_errors();libxml_use_internal_errors($previous);return new DOMXPath($dom);}
    public function testHeroUsesExactlyOneNativeH1AndOptionalRealPhotoWithoutDummy():void
    {
        $title=controller('moduleH1Type04',90,['{header-primary}'=>'<h1>Una cita deportiva</h1>','{eyebrow}'=>'','{intro}'=>'']);
        $plain=controller('heroCalendar01',90,['{content}'=>$title]);self::assertSame(1,$this->xpath($plain)->query('//header//h1')->length);self::assertStringNotContainsString('<img',$plain);self::assertStringContainsString('heroCalendar01--text',$plain);
        $photo=controller('heroCalendar01',90,['{content}'=>$title,'media_fit'=>'cover','media'=>['src'=>'/calendar/media/real.avif','alt'=>'Foto real','width'=>1200,'height'=>800,'variants'=>[['url'=>'/calendar/media/real.avif','width'=>1200]]]]);self::assertStringContainsString('fetchpriority="high"',$photo);self::assertStringContainsString('sizes="100vw"',$photo);self::assertStringContainsString('alt="Foto real"',$photo);
        self::assertSame('',controller('heroCalendar01',91,['{content}'=>'<p>Sin H1</p>']));
        self::assertStringNotContainsString('heroCalendar01--arc', $plain);
        $withPhoto = controller('heroCalendar01',90,['{content}'=>$title,'fallback'=>'arc',
            'media'=>['src'=>'/calendar/media/real.avif','alt'=>'Foto real','width'=>1200,'height'=>800]]);
        self::assertStringContainsString('heroCalendar01--contained', $withPhoto);
        self::assertStringNotContainsString('heroCalendar01--arc', $withPhoto);
    }
    public function testCalendarPostersAndSmallPhotosRemainFullFrameWithAnExplicitCoverOverride():void
    {
        $title=controller('moduleH1Type04',90,['{header-primary}'=>'<h1>Cartel del evento</h1>','{eyebrow}'=>'','{intro}'=>'']);
        $poster=['src'=>'/calendar/media/poster.avif','alt'=>'Cartel íntegro','width'=>500,'height'=>1000,'variants'=>[['url'=>'/calendar/media/poster.avif','width'=>500]]];
        $auto=controller('heroCalendar01',90,['{content}'=>$title,'media'=>$poster]);
        self::assertStringContainsString('heroCalendar01--contained',$auto);
        self::assertStringContainsString('width="500" height="1000"',$auto);
        self::assertStringContainsString('sizes="(min-width:800px) 500px, min(90vw, 500px)"',$auto);
        self::assertStringContainsString('style="--calendar-media-native-width:500px"',$auto);
        self::assertSame(1,$this->xpath($auto)->query('//header//h1')->length);
        $small=array_replace($poster,['width'=>900,'height'=>600,'variants'=>[['url'=>'/calendar/media/poster.avif','width'=>900]]]);
        $smallHtml=controller('heroCalendar01',90,['{content}'=>$title,'media'=>$small]);
        self::assertStringContainsString('heroCalendar01--contained',$smallHtml);
        self::assertStringContainsString('--calendar-media-native-width:576px',$smallHtml);
        $large=array_replace($poster,['width'=>1920,'height'=>1080,'variants'=>[['url'=>'/calendar/media/poster.avif','width'=>1920]]]);
        self::assertStringContainsString('heroCalendar01--image',controller('heroCalendar01',90,['{content}'=>$title,'media'=>$large]));
        self::assertStringContainsString('heroCalendar01--image',controller('heroCalendar01',90,['{content}'=>$title,'media'=>$poster,'media_fit'=>'cover']));
        self::assertStringContainsString('heroCalendar01--contained',controller('heroCalendar01',90,['{content}'=>$title,'media'=>$large,'media_fit'=>'contain']));
    }
    public function testSliderZeroOneAndManyRetainStableSsrRootAndSectionArticleHeadings():void
    {
        $page=$this->page();$zero=controller('sectionCalendarSlider01',0,['items_data'=>[],'labels'=>$page->data['labels']]);self::assertSame(1,$this->xpath($zero)->query('//section[@hidden][@data-language-ssr-region]')->length);
        $one=controller('sectionCalendarSlider01',0,['items_data'=>[$page->upcoming[0]],'labels'=>$page->data['labels']]);$xp=$this->xpath($one);self::assertSame(1,$xp->query('//section//h2')->length);self::assertSame(1,$xp->query('//article//h3/a')->length);self::assertSame(0,$xp->query('//section[@hidden]')->length);
        $many=controller('sectionCalendarSlider01',0,['items_data'=>array_fill(0,30,$page->upcoming[0]),'labels'=>$page->data['labels']]);self::assertSame(26,$this->xpath($many)->query('//article')->length);self::assertStringNotContainsString('Blog',$many);self::assertStringNotContainsString('Pause',$many);
    }
    public function testHiddenLocationOmitsAllCalendarMarkupEvenIfAPreviousPageSuppliesItems(): void
    {
        $page = $this->page();
        $hidden = ['visible' => false] + $page->data;
        self::assertSame('', controller('moduleCalendarGrid01', 0, ['calendar' => $hidden]));
        self::assertSame('', controller('sectionCalendar01', 0, ['calendar' => $hidden, '{grid}' => 'old content']));
        self::assertSame('', controller('sectionCalendarSlider01', 0, [
            'items_data' => $page->upcoming, 'collection' => ['visible' => false], 'labels' => $page->data['labels'],
        ]));
    }
    public function testGridKeepsMultipleEventsNamedCategoriesAccessibleOverflowAndProgressiveGetControls():void
    {
        $page=$this->page();$grid=controller('moduleCalendarGrid01',0,['calendar'=>$page->data]);
        self::assertStringContainsString('moduleCalendarGrid01-hint', $grid);
        $yearData = array_replace($page->data, ['view'=>'year']);
        self::assertStringNotContainsString('moduleCalendarGrid01-hint', controller('moduleCalendarGrid01', 0, ['calendar'=>$yearData]));
        $html=controller('sectionCalendar01',0,['calendar'=>$page->data,'{grid}'=>$grid]);$xp=$this->xpath($html);
        self::assertSame(1,$xp->query('//section//h2')->length);self::assertSame(7,$xp->query('//th[@scope="col"]')->length);self::assertSame(1,$xp->query('//div[@role="region"][@tabindex="0"][@aria-labelledby]')->length);
        self::assertGreaterThanOrEqual(2,$xp->query('//td[time[@datetime="2026-11-11"]]//a[contains(@class,"moduleCalendarGrid01-event")]')->length);self::assertStringContainsString('Deporte',$html);self::assertStringNotContainsString('style=',$html);self::assertStringNotContainsString('{grid}',$html);
        self::assertSame(1,$xp->query('//form[@method="get"][@data-calendar-form]')->length);self::assertSame(6,$xp->query('//a[@data-calendar-nav]')->length);self::assertSame(1,$xp->query('//select[@name="category"]')->length);
    }
    public function testYearKeepsTheGridCompactAndGivesEachEventOneReadableEditableLink(): void
    {
        $data = $this->page()->data;
        $data['view'] = 'year';
        $html = controller('moduleCalendarGrid01', 0, ['calendar'=>$data]);
        $xp = $this->xpath($html);
        $jump = $xp->query('//td//a[@class="moduleCalendarGrid01-jump"][time/@datetime="2026-11-11"]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $jump);
        $id = $jump->getAttribute('aria-describedby');
        self::assertSame('#' . $id, $jump->getAttribute('href'));
        self::assertSame(1, $xp->query('//*[@id="'.$id.'"]')->length);
        self::assertSame(0, $xp->query('//td//a[@class="moduleCalendarGrid01-event"]')->length);
        self::assertSame(2, $xp->query('//*[@id="'.$id.'"]//a[@class="moduleCalendarGrid01-event"]')->length);
        self::assertSame(2, $xp->query('//*[@id="'.$id.'"]//span[@class="moduleCalendarGrid01-event-title"]')->length);
        self::assertSame(0, $xp->query('//a//a')->length);
    }

    public function testDayLegendDescribesOnlyMarkedDatesWithoutDuplicatingOrReplacingEvents(): void
    {
        $data = $this->page()->data;
        $data['collection']['key'] = 'registered';
        $mark = [
            'id' => 'short', 'label' => 'Mañana <prueba>', 'symbol' => 'triangle',
            'color' => '#246A93', 'hours' => '08:00–13:00', 'note' => 'A & B',
        ];
        $data['day_plan'] = [
            '2026-11-10' => $mark, '2026-11-11' => $mark,
            '2026-10-31' => array_replace($mark, ['id' => 'outside']),
            '2026-11-12' => array_replace($mark, ['id' => 'invalid', 'symbol' => 'bad" tabindex="1']),
        ];
        foreach (['month', 'week', 'year'] as $view) {
            $data['view'] = $view;
            $html = controller('moduleCalendarGrid01', 80, ['calendar' => $data]);
            $xp = $this->xpath($html);
            self::assertSame(1, $xp->query('//ul[@data-calendar-day-legend]/li')->length);
            self::assertSame(2, $xp->query('//td[@data-calendar-day-kind="short" and @data-calendar-day-symbol="triangle"]')->length);
            self::assertSame(2, $xp->query('//a[@class="moduleCalendarGrid01-event"]')->length);
            self::assertStringNotContainsString('style=', $html);
            self::assertStringNotContainsString('<prueba>', $html);
            self::assertStringNotContainsString('data-calendar-day-kind="invalid"', $html);
            self::assertStringNotContainsString('data-calendar-day-kind="outside"', $html);
            $legendId = 'moduleCalendarGrid01-registered-80-type-short';
            self::assertSame('Mañana <prueba> 08:00–13:00 A & B', $xp->evaluate('string(//*[@id="'.$legendId.'"])'));
            self::assertSame(1, $xp->query('//td[@aria-current="date"]/time[@aria-describedby="'.$legendId.'"]')->length);
            $target = $xp->query('//td[@data-calendar-day-kind]/*[self::time[@datetime="2026-11-11"] or time[@datetime="2026-11-11"]]')->item(0);
            self::assertInstanceOf(DOMElement::class, $target);
            self::assertStringContainsString('A & B', $target->getAttribute('title'));
            $describedBy = $view === 'year' ? substr($target->getAttribute('href'), 1) . ' ' . $legendId : $legendId;
            self::assertSame($describedBy, $target->getAttribute('aria-describedby'));
        }
        $data['day_plan'] = [];
        self::assertStringNotContainsString('data-calendar-day-', controller('moduleCalendarGrid01', 80, ['calendar' => $data]));
    }

    public function testDetailPreservesSafeDescriptionAndReusesOrganizerContactsWithExplicitLabels():void
    {
        $page=(new CalendarPublicPageBuilder(new CalendarPublicNativeFixtureReader([calendarPublicNativeFixtureEvent()]),calendarPublicNativeFixtureConfig(),new CalendarPublicNativeFixtureClock()))->event('es','evento-1');$html=controller('sectionCalendarEvent01',0,['event'=>$page->event,'labels'=>CalendarPublicText::labels('es'),'index_url'=>'/eventos/']);$xp=$this->xpath($html);
        self::assertSame(1,$xp->query('//section/h2')->length);self::assertStringContainsString('tel:+34943000000',$html);self::assertStringContainsString('https://example.test/club',$html);self::assertStringContainsString('Teléfono de la organización',$html);self::assertStringContainsString('href="/eventos/"',$html);self::assertStringContainsString('href="/eventos/categoria/deporte/"',$html);self::assertSame(0,$xp->query('//a//a')->length);
    }
    public function testNestedDescriptionHeadingsFollowRequestedSectionLevelAndClampAtSix():void
    {
        $event=['description'=>'<h2>Programa</h2><h3>Participación</h3><h6>Detalle</h6>'];$labels=CalendarPublicText::labels('es');
        $default=controller('sectionCalendarEvent01',1,['event'=>$event,'labels'=>$labels]);$xp=$this->xpath($default);self::assertSame(1,$xp->query('//section/h2')->length);self::assertSame(1,$xp->query('//div[contains(@class,"description")]/h3')->length);self::assertSame(1,$xp->query('//div[contains(@class,"description")]/h4')->length);
        $nested=controller('sectionCalendarEvent01',2,['event'=>$event,'labels'=>$labels,'header_level'=>3]);$xp=$this->xpath($nested);self::assertSame(1,$xp->query('//section/h3')->length);self::assertSame(1,$xp->query('//div[contains(@class,"description")]/h4')->length);self::assertSame(1,$xp->query('//div[contains(@class,"description")]/h5')->length);self::assertSame(1,$xp->query('//div[contains(@class,"description")]/h6')->length);
    }
    public function testInlinePropertiesRemainReachableWhenTheEventHasNoPhotoOrOptionalContactData():void
    {
        $inline=['provider'=>'calendar','owner'=>'admin','event_id'=>'30000000-0000-4000-8000-000000000003','locale'=>'es','revision'=>1,'hash'=>str_repeat('a',64),'context'=>'/admin/calendar/inline/context','save'=>'/admin/calendar/inline'];
        $event=['title'=>'Evento','url'=>'/evento/evento/','date_label'=>'05/02/2030 · 17:00','description'=>'<p>Contenido</p>','inline'=>$inline];
        $html=controller('sectionCalendarEvent01',0,['event'=>$event,'labels'=>CalendarPublicText::labels('es')]);$xpath=$this->xpath($html);
        self::assertSame(1,$xpath->query('//h2[@data-inline-provider="calendar"][@data-calendar-copy-field="properties"]')->length);
        self::assertSame(1,$xpath->query('//dd[@data-calendar-copy-field="schedule"]')->length);self::assertSame(0,$xpath->query('//img')->length);
        $slider=controller('sectionCalendarSlider01',0,['items_data'=>[$event],'labels'=>CalendarPublicText::labels('es')]);$xpath=$this->xpath($slider);
        self::assertSame(1,$xpath->query('//article/time[@data-calendar-copy-field="schedule"]|//article/div/time[@data-calendar-copy-field="schedule"]')->length);
        self::assertSame(1,$xpath->query('//p[@data-calendar-copy-field="venue_id"]')->length);
        self::assertStringNotContainsString('data-lang="calendar_native_featured_media_id"',$html);
    }
    public function testCategoryOptionCopyCanBeOpenedFromItsLabelOnlyInDevelopment(): void
    {
        $data = $this->page()->data;
        $data['collection'] = [
            'key' => 'sports',
            'endpoint' => '/calendar/collection/sports/',
            'show_category_filter' => true,
            'copy' => ['all' => ['key' => 'sectionCalendar01_80_all']],
        ];
        $had = array_key_exists('DEV_MODE', $_ENV);
        $before = $_ENV['DEV_MODE'] ?? null;
        try {
            foreach ([false, true] as $dev) {
                $_ENV['DEV_MODE'] = $dev ? '1' : '0';
                $html = controller('sectionCalendar01', 80, ['calendar' => $data]);
                $xpath = $this->xpath($html);
                self::assertSame($dev ? 1 : 0, $xpath->query(
                    '//form[@data-inline-group][label][select/option[@data-lang="sectionCalendar01_80_all"]]'
                )->length);
                self::assertSame(1, $xpath->query('//option[@data-lang]')->length);
            }
            $data['collection']['show_category_filter'] = false;
            self::assertSame(0, $this->xpath(controller('sectionCalendar01', 80, ['calendar' => $data]))
                ->query('//form[@data-inline-group]')->length);
        } finally {
            if ($had) $_ENV['DEV_MODE'] = $before;
            else unset($_ENV['DEV_MODE']);
        }
    }

    public function testCalendarCatalogueCannotEditDerivedFieldsOrFallbackFromAdmin(): void
    {
        require_once $this->project . '/App/controllers/_calendarResources.php';
        $copy = ['owner' => 'catalog', 'keys' => [
            'title' => 'sectionCalendarEvent01_86_a_title',
            'description' => 'invalid key',
            'schedule' => 'do_not_bind',
            'url' => 'do_not_bind',
            'featured_media_id' => 'do_not_bind',
        ]];
        self::assertStringContainsString('data-lang="sectionCalendarEvent01_86_a_title"', liquidstack_calendar_inline_field($copy, 'title'));
        foreach (['description', 'schedule', 'url', 'featured_media_id'] as $field) {
            self::assertSame('', liquidstack_calendar_inline_field($copy, $field));
        }
        self::assertSame('', liquidstack_calendar_inline_field($copy + ['provider' => 'calendar'], 'title'));
        self::assertSame('', liquidstack_calendar_inline_field(['owner' => 'admin'] + $copy, 'title'));
    }

    public function testCollectionHeadingCanReachAnEmptyEditorialIntroductionOnlyInDeveloperMode():void
    {
        $data=$this->page()->data;$data['intro']='';
        $data['collection']=['key'=>'sports','endpoint'=>'/calendar/collection/sports/','copy'=>['heading'=>['key'=>'sectionCalendar01_80_title'],'intro'=>['key'=>'sectionCalendar01_80_intro']]];
        $had=array_key_exists('DEV_MODE',$_ENV);$before=$_ENV['DEV_MODE']??null;
        try{foreach([false,true] as $dev){
            $_ENV['DEV_MODE']=$dev?'1':'0';$html=controller('sectionCalendar01',80,['calendar'=>$data]);$xpath=$this->xpath($html);
            self::assertSame(1,$xpath->query('//p[@data-lang="sectionCalendar01_80_intro"]')->length);
            self::assertSame($dev?1:0,$xpath->query('//div[contains(@class,"sectionCalendar01-heading")][@data-inline-group]')->length);
            self::assertStringNotContainsString('{inline-group}',$html);
        }}finally{if($had)$_ENV['DEV_MODE']=$before;else unset($_ENV['DEV_MODE']);}
    }
    public function testNativeInlineMetadataBindsDatabaseCopyWithoutMixingSeriesNoticeAndRejectsExternalEndpoints():void
    {
        $raw=calendarPublicNativeFixtureEvent(1,['lock_version'=>4,'featured_media_id'=>'50000000-0000-4000-8000-000000000001','featured_alt'=>'Foto de la prueba','localizations'=>['es'=>['title'=>'Título nativo','slug'=>'evento-1','description'=>'<h2>Programa</h2><p>Contenido del evento.</p>']]]);
        $builder=new CalendarPublicPageBuilder(new CalendarPublicNativeFixtureReader([$raw]),calendarPublicNativeFixtureConfig(),new CalendarPublicNativeFixtureClock(),static fn():array=>['src'=>'/calendar/media/real.avif','alt'=>'Foto de la prueba'],new \App\Core\WebAdmin\Calendar\Public\CalendarPublicInlineContext('/backoffice'));
        $page=$builder->event('es','evento-1');$event=array_replace($page->event,['series_notice'=>'Aviso de recurrencia independiente']);
        $html=controller('sectionCalendarEvent01',0,['event'=>$event,'labels'=>$page->data['labels']]);$xp=$this->xpath($html);
        self::assertSame(1,$xp->query('//section[@data-calendar-inline]')->length);$desc=$xp->query('//*[@data-inline-provider="calendar"][@data-calendar-copy-field="description"]')->item(0);self::assertNotNull($desc);self::assertStringContainsString('Contenido del evento.',$desc->textContent);self::assertStringNotContainsString('Aviso de recurrencia',$desc->textContent);self::assertSame(1,$xp->query('//section/p[text()="Aviso de recurrencia independiente"]')->length);
        $slider=controller('sectionCalendarSlider01',0,['items_data'=>[$event],'labels'=>$page->data['labels']]);$xp=$this->xpath($slider);self::assertSame(1,$xp->query('//article[@data-calendar-inline]//a[@data-calendar-copy-field="title"][@data-lang-format="ssr"]')->length);self::assertSame(1,$xp->query('//img[@data-calendar-copy-field="featured_alt"][@data-lang-format="ssr"]')->length);
        $inline=json_decode($xp->query('//article')->item(0)->getAttribute('data-calendar-inline'),true,64,JSON_THROW_ON_ERROR);self::assertSame('/backoffice/calendar/inline',$inline['save']);self::assertArrayNotHasKey('csrf',$inline);
        $index=$builder->index('es',['date'=>'2026-11-11']);$grid=controller('moduleCalendarGrid01',0,['calendar'=>$index->data]);self::assertSame(1,$this->xpath($grid)->query('//li[@data-calendar-inline]//span[@data-calendar-copy-field="title"]')->length);
        $event['inline']['save']='//evil.invalid/calendar/inline';$bad=controller('sectionCalendarEvent01',0,['event'=>$event,'labels'=>$page->data['labels']]);self::assertStringNotContainsString('data-calendar-inline',$bad);self::assertStringNotContainsString('data-inline-provider',$bad);self::assertStringNotContainsString('evil.invalid',$bad);
    }
    public function testHeadMetadataOverridesKeepNativeHeroAndPreviewBarrier():void
    {
        $fs=new \Symfony\Component\Filesystem\Filesystem();$fs->mkdir([$this->project.'/public/.vite',$this->project.'/public/assets/js',$this->project.'/public/assets/css']);
        file_put_contents($this->project.'/public/assets/js/calendar-test.js','/* fixture */');file_put_contents($this->project.'/public/assets/css/calendar-test.css','/* fixture */');
        file_put_contents($this->project.'/public/.vite/manifest.json',json_encode(['src/js/calendar.js'=>['file'=>'assets/js/calendar-test.js','css'=>['assets/css/calendar-test.css']]],JSON_THROW_ON_ERROR));
        $base=$this->page();$calendarPage=new \App\Core\WebAdmin\Calendar\Public\CalendarPublicPage($base->kind,$base->locale,$base->canonicalPath,$base->title,$base->description,array_replace($base->data,['metadata'=>['title'=>'Título SEO propio','description'=>'Descripción propia del head']]),$base->alternates,$base->upcoming,$base->event,$base->structuredData);
        $calendarContext=new \App\Core\Modules\ModuleRuntimeContext($this->project,['RAIZ'=>'https://example.test','DEV_MODE'=>true]);
        $calendarSecurity=new \App\Core\WebAdmin\Calendar\Public\CalendarPublicSecurity($calendarContext->environment(),calendarPublicNativeFixtureConfig());
        ob_start();require dirname(__DIR__,3).'/modules/webadmin/resources/project/App/app/_moduleCalendarPublicShell.php';$output=ob_get_clean();
        self::assertSame('',$output);self::assertSame('Título SEO propio',$title->text);self::assertSame('Título SEO propio',$pageMeta['title']);self::assertSame('Descripción propia del head',$pageMeta['description']);self::assertSame($base->title,$pageMeta['headline']);self::assertSame($base->title,$this->xpath($calendarHero)->evaluate('string(//h1)'));self::assertSame('https://example.test'.$base->canonicalPath,$pageMeta['canonical']);self::assertSame('noindex,nofollow',$robots->content);self::assertStringNotContainsString('Título SEO propio',$calendarHero);
    }
    public function testProductionBackendSupportPreparesExactAssetsAndLegacyHeadVariablesWithoutOutput():void
    {
        $fs=new \Symfony\Component\Filesystem\Filesystem();$fs->mkdir([$this->project.'/public/.vite',$this->project.'/public/assets/js',$this->project.'/public/assets/css']);
        file_put_contents($this->project.'/public/assets/js/calendar-test.js','/* fixture */');file_put_contents($this->project.'/public/assets/css/calendar-test.css','/* fixture */');
        file_put_contents($this->project.'/public/.vite/manifest.json',json_encode(['src/js/calendar.js'=>['file'=>'assets/js/calendar-test.js','css'=>['assets/css/calendar-test.css']]],JSON_THROW_ON_ERROR));
        $calendarContext=new \App\Core\Modules\ModuleRuntimeContext($this->project,['RAIZ'=>'https://example.test','DEV_MODE'=>false]);
        $calendarSecurity=new \App\Core\WebAdmin\Calendar\Public\CalendarPublicSecurity($calendarContext->environment(),calendarPublicNativeFixtureConfig());$calendarPage=$this->page();
        ob_start();require dirname(__DIR__,3).'/modules/webadmin/resources/project/App/app/_moduleCalendarPublicShell.php';$output=ob_get_clean();
        self::assertSame('',$output);self::assertSame(['https://example.test/assets/css/calendar-test.css'],$css);self::assertSame('https://example.test/assets/js/calendar-test.js',$js);
        self::assertSame($calendarPage->title,$title->text);self::assertSame($calendarPage->title,$GLOBALS['title']->text);self::assertSame($calendarPage->description,$description->content);self::assertSame($calendarPage->description,$GLOBALS['description']->content);
        self::assertStringContainsString('<h1',$calendarHero);self::assertStringNotContainsString('Matrix ipsum',$calendarHero);
        self::assertStringNotContainsString('heroCalendar01--arc', $calendarHero);
        $calendarPage = (new CalendarPublicPageBuilder(new CalendarPublicNativeFixtureReader([calendarPublicNativeFixtureEvent()]),
            calendarPublicNativeFixtureConfig(), new CalendarPublicNativeFixtureClock()))->event('es','evento-1');
        require dirname(__DIR__,3).'/modules/webadmin/resources/project/App/app/_moduleCalendarPublicEvent.php';
        self::assertStringContainsString('heroCalendar01--arc', $calendarHero);
        self::assertStringNotContainsString('<img', $calendarHero);
        self::assertSame('Evento 1', $this->xpath($calendarHero)->evaluate('string(//header//h1)'));
        self::assertNull($pageMeta['image']);
        self::assertArrayNotHasKey('image', $calendarSchema);
    }
}
