<?php
declare(strict_types=1);

use App\Core\Http\Request;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\WebAdmin\WebAdminMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarDayMigrationProvider;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicCollectionRegistry;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicConfig;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicPageBuilder;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicPdoReader;
use App\Core\Modules\WebAdmin\WebAdminCalendarEndMigrationProvider;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationRepository;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationService;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Authorization\WebAdminMutationActorGate;
use App\Core\WebAdmin\Calendar\CalendarService;
use App\Core\WebAdmin\Calendar\CalendarDayPlan;
use App\Core\WebAdmin\Calendar\CalendarInlineCopyInput;
use App\Core\WebAdmin\Calendar\PdoCalendarRepository;
use App\Core\WebAdmin\Calendar\Http\CalendarHttpController;
use App\Core\WebAdmin\Calendar\Http\CalendarHttpRuntime;
use App\Core\WebAdmin\Calendar\Http\CalendarHtmlRenderer;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalog;
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;
use App\Core\WebAdmin\Media\MediaCatalogRepositoryInterface;
use App\Core\WebAdmin\Media\MediaCatalogAsset;
use App\Core\WebAdmin\Media\PdoMediaRepository;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Security\PasswordHasher;
use App\Core\WebAdmin\Security\SecurityKey;
use App\Core\WebAdmin\Support\ClockInterface;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;
use PHPUnit\Framework\TestCase;

final class CalendarAdminHttpTest extends TestCase
{
    private PDO $pdo;
    private CalendarHttpController $controller;
    private PdoCalendarRepository $repository;
    private CalendarService $service;
    private CalendarHttpRuntime $runtime;
    private string $sid;
    private string $csrf;
    private const EVENT='30000000-0000-4000-8000-000000000003';
    protected function setUp(): void
    {
        $this->pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $this->pdo->exec('PRAGMA foreign_keys=ON');
        $scope=MigrationScope::forTablePrefix('webadmin','wa_'); $migrations=[];
        foreach ([WebAdminMigrationProvider::migrations(),WebAdminCalendarMigrationProvider::migrations(),WebAdminCalendarDayMigrationProvider::migrations()] as $group) foreach ($group as $migration) $migrations[$migration->id()]=$migration;
        ksort($migrations); foreach ($migrations as $migration) foreach ($migration->statementsFor('sqlite',$scope) as $sql) $this->pdo->exec($sql);
        $this->configureCalendar(['es', 'eu']);
        $this->pdo->exec("INSERT INTO wa_users(public_id,email_canonical,status,auth_version,activated_at) VALUES('10000000-0000-4000-8000-000000000001','calendar@example.test','active',1,'2030-01-01 00:00:00.000000')");
        $this->pdo->prepare("INSERT INTO wa_credentials(user_id,password_hash,password_set_at) VALUES(1,?,'2030-01-01 00:00:00.000000')")->execute([PasswordHasher::productive()->verificationDummyHash()]);
        $this->pdo->exec("INSERT INTO wa_user_roles(user_id,role_id,source) SELECT 1,id,'manual' FROM wa_roles WHERE code='site_admin'");
        $this->pdo->prepare("INSERT INTO wa_sessions(public_id,user_id,session_type,token_hash,csrf_token_hash,auth_version,created_at,last_seen_at,idle_expires_at,absolute_expires_at) VALUES('20000000-0000-4000-8000-000000000002',1,'authenticated',?,?,1,'2030-01-01 00:00:00.000000','2030-01-01 00:05:00.000000','2030-01-01 00:20:00.000000','2030-01-01 01:00:00.000000')")->execute([hash('sha256',$this->sid),hash('sha256',$this->csrf)]);
    }

    private function configureCalendar(array $languages): void
    {
        $key=SecurityKey::fromRawBytes(str_repeat('K',32));
        $this->sid=rtrim(strtr(base64_encode(str_repeat('A',32)),'+/','-_'),'='); $this->csrf=$key->deriveToken('csrf.session',$this->sid);
        $clock=new class implements ClockInterface { public function now():DateTimeImmutable{return new DateTimeImmutable('2030-01-01T00:10:00Z');} };
        $tables=WebAdminTableNames::fromPdo($this->pdo,'wa_'); $config=WebAdminConfig::defaults();
        $this->repository=new PdoCalendarRepository($this->pdo,$tables);
        $collections = new CalendarPublicCollectionRegistry(['section-a' => [
            'paths' => ['es' => '/section/'], 'content' => ['es' => 'section'],
            'category_slugs' => ['example'],
            'copy_keys' => ['heading'=>'heading', 'intro'=>'intro', 'upcoming'=>'upcoming', 'empty'=>'empty'],
        ]]);
        $this->service=new CalendarService($this->repository,new WebAdminMutationActorGate($this->pdo,$tables,$config,$key,$clock),$clock,collections: $collections, dayLocales: $languages);
        $this->runtime=new CalendarHttpRuntime($config,new WebAdminAuthenticationService(new WebAdminAuthenticationRepository($this->pdo,$tables),$config,$key,$clock,new RandomUuidV4Generator()),new WebAdminAuthorizationService($this->pdo,$tables,$clock),$this->repository,$this->service,new WebAdminNavigationCatalog([new WebAdminNavigationItem('webadmin','Calendario','/calendar','webadmin.calendar.view')]),$languages,mediaCatalog:new PdoMediaRepository($this->pdo,$tables,true),daysReady: true);
        $this->controller=new CalendarHttpController($this->runtime);
    }
    private function request(string $method,string $uri,array $form=[],array $query=[],array $headers=[]):Request
    {
        return Request::fromInput(['REQUEST_METHOD'=>$method,'REQUEST_URI'=>$uri,'HTTPS'=>'on','REMOTE_ADDR'=>'127.0.0.1'],$query,$form,['LS_WEBADMIN_SID'=>$this->sid],array_replace(['Host'=>'example.test','Origin'=>'https://example.test','Content-Type'=>'application/x-www-form-urlencoded'],$headers));
    }
    public function testDayPlansRoundTripIsolationAndAuthorization(): void
    {
        $path = '/admin/calendar/days';
        $post = fn(array $plan) => $this->controller->saveDays($this->request('POST', $path, [
            'csrf' => $this->csrf, 'plan' => json_encode($plan, JSON_THROW_ON_ERROR),
        ]));
        $plan = [
            'scope' => 'section-a', 'lock_version' => 0,
            'types' => [[
                'id' => 'short', 'labels' => ['eu'=>'Goiza','es'=>'Mañana'], 'color' => '#087654',
                'notes' => ['es'=>'Entrada <norte>'], 'symbol'=>'star', 'hours'=>[['08:30','13:30']],
            ]],
            'ranges' => [['start'=>'2030-01-03','end'=>'2030-03-04','type'=>'short','weekdays'=>[1,2,3]]],
        ];
        self::assertSame(404, $this->controller->days($this->request('GET', $path, [], ['scope'=>'wrong']))->status());
        self::assertSame(404, $post(['scope'=>'wrong'] + $plan)->status());
        self::assertSame(400, $this->controller->saveDays($this->request('POST', $path, ['csrf'=>$this->csrf, 'plan'=>'{']))->status());
        self::assertSame(403, $this->controller->saveDays($this->request('POST', $path, [
            'csrf'=>str_repeat('f', 43), 'plan'=>json_encode($plan),
        ]))->status());
        $bad = $plan;
        $bad['types'][0]['labels']['fr'] = 'Test';
        self::assertSame(422, $post($bad)->status());
        self::assertNull($this->repository->dayPlans()->find('section-a'));
        $saved = $post($plan);
        self::assertSame(200, $saved->status(), $saved->body());
        $row = json_decode($saved->body(), true, 12, JSON_THROW_ON_ERROR)['plan'];
        self::assertSame(1, $row['lock_version']);
        self::assertSame($row, $this->repository->dayPlans()->find('section-a'));
        self::assertNull($this->repository->dayPlans()->find(''));
        $read = fn(string $scope) => $this->controller->days($this->request('GET', $path, [], ['scope'=>$scope]));
        self::assertStringNotContainsString('Goiza', $read('')->body());
        $view = $read('section-a');
        self::assertSame(200, $view->status());
        self::assertStringContainsString('Goiza', $view->body());
        self::assertStringContainsString('Entrada &lt;norte&gt;', $view->body());
        self::assertStringContainsString('data-days-save', $view->body());
        self::assertStringNotContainsString('<norte>', $view->body());
        $edit = $row;
        $edit['types'][0]['labels']['eu'] = 'Eguerdia';
        self::assertSame(200, $post($edit)->status());
        self::assertSame(409, $post($row)->status());
        self::assertStringContainsString('Eguerdia', $read('section-a')->body());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM wa_calendar_events')->fetchColumn());
        $this->pdo->exec("DELETE FROM wa_role_capabilities WHERE capability_id=(SELECT id FROM wa_capabilities WHERE code='webadmin.calendar.publish')");
        self::assertSame(403, $post($plan)->status());
        self::assertStringNotContainsString('data-days-save', $read('section-a')->body());
        self::assertSame(2, $this->repository->dayPlans()->find('section-a')['lock_version']);
        $this->pdo->exec("DELETE FROM wa_role_capabilities WHERE capability_id=(SELECT id FROM wa_capabilities WHERE code='webadmin.calendar.view')");
        self::assertSame(403, $read('section-a')->status());
    }

    public function testThirdDayPlanLocaleAndOverlappingRulesRoundTripFromEditorToPublicAgenda(): void
    {
        $languages = ['es', 'eu', 'fr'];
        $this->configureCalendar($languages);
        $path = '/admin/calendar/days';
        $post = fn(array $plan) => $this->controller->saveDays($this->request('POST', $path, [
            'csrf' => $this->csrf, 'plan' => json_encode($plan, JSON_THROW_ON_ERROR),
        ]));
        $plan = CalendarDayPlan::blank('');
        $plan['types'] = [
            ['id'=>'regular', 'color'=>'#087654', 'symbol'=>'circle', 'hours'=>[['09:30','13:00']],
                'labels'=>['es'=>'Ordinaria', 'eu'=>'Ohikoa', 'fr'=>'Journée ordinaire'],
                'notes'=>['es'=>'Entrada principal', 'eu'=>'Sarrera nagusia', 'fr'=>'Entrée principale']],
            ['id'=>'break', 'color'=>'#684F85', 'symbol'=>'bar',
                'labels'=>['eu'=>'Oporrak', 'es'=>'Vacaciones'], 'notes'=>['es'=>'Centro cerrado']],
            ['id'=>'holiday', 'color'=>'#AB2233', 'symbol'=>'star',
                'labels'=>['es'=>'Festivo', 'eu'=>'Jaieguna', 'fr'=>'Jour férié']],
        ];
        $plan['ranges'] = [
            ['start'=>'2030-01-01', 'end'=>'2030-01-31', 'weekdays'=>[1,2,3,4,5], 'type'=>'regular'],
            ['start'=>'2030-01-08', 'end'=>'2030-01-10', 'weekdays'=>[2,3,4], 'type'=>'break'],
            ['start'=>'2030-01-09', 'end'=>'2030-01-09', 'weekdays'=>[3], 'type'=>'holiday'],
        ];
        $saved = $post($plan);
        self::assertSame(200, $saved->status(), $saved->body());
        $view = $this->controller->days($this->request('GET', $path));
        self::assertSame(200, $view->status());
        $dom = new DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8">'.$view->body(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);
        $paths = [];
        foreach ($languages as $locale) {
            $paths[$locale] = ['index'=>"/$locale/agenda/", 'event'=>"/$locale/event/{slug}/"];
            foreach (['labels', 'notes'] as $field) {
                self::assertSame(1, $xpath->query('//*[@name="'.$field.'['.$locale.']"]')->length);
            }
        }
        $edit = json_decode($xpath->evaluate('string(//*[@name="plan"]/@value)'), true, 12, JSON_THROW_ON_ERROR);
        self::assertSame($plan['types'][0]['notes'], $edit['types'][0]['notes']);

        $config = new CalendarPublicConfig(true, $paths, defaultLocale:'es', contentFallbackLocale:'es');
        $builder = new CalendarPublicPageBuilder(
            new CalendarPublicPdoReader($this->repository, $config->contentFallbackLocale()), $config,
            dayPlanResolver: $this->repository->dayPlans()->find(...),
        );
        $days = fn(string $locale) => $builder->index($locale, ['view'=>'month', 'date'=>'2030-01-01'])->data['day_plan'];
        foreach ($languages as $locale) {
            $agenda = $days($locale);
            self::assertSame($plan['types'][0]['labels'][$locale], $agenda['2030-01-07']['label']);
            self::assertSame($plan['types'][0]['notes'][$locale], $agenda['2030-01-07']['note']);
            self::assertSame('09:30–13:00', $agenda['2030-01-07']['hours']);
            self::assertSame('break', $agenda['2030-01-08']['id']);
            self::assertSame($plan['types'][2]['labels'][$locale], $agenda['2030-01-09']['label']);
            self::assertSame('break', $agenda['2030-01-10']['id']);
            self::assertSame('regular', $agenda['2030-01-11']['id']);
        }
        self::assertSame('Vacaciones', $days('fr')['2030-01-08']['label']);
        self::assertSame('Centro cerrado', $days('fr')['2030-01-08']['note']);

        // A later matching range wins even when the previous rule is more specific.
        [$regular, $break, $holiday] = $edit['ranges'];
        $edit['ranges'] = [$regular, $holiday, $break];
        $edit['types'][1]['labels']['fr'] = 'Vacances';
        self::assertSame(200, $post($edit)->status());
        self::assertSame('Vacances', $days('fr')['2030-01-09']['label']);
        self::assertSame('Oporrak', $days('eu')['2030-01-09']['label']);
        self::assertSame('Vacaciones', $days('es')['2030-01-09']['label']);
    }

    public function testInitialPlanRequiresExplicitPublicationAndDoesNotReappearAfterClear(): void
    {
        $fs = new Symfony\Component\Filesystem\Filesystem();
        $root = sys_get_temp_dir() . '/days-editor-' . bin2hex(random_bytes(8));
        $path = '/admin/calendar/days';
        $file = $root . '/App/config/calendar-days/collection-section-a.json';
        $template = CalendarDayPlan::blank('section-a');
        $template['types'][] = ['id'=>'early', 'color'=>'#217146', 'symbol'=>'star', 'labels'=>['es'=>'Mañana']];
        $runtime = $this->runtime;
        $controller = new CalendarHttpController(new CalendarHttpRuntime(
            $runtime->config(), $runtime->authentication(), $runtime->authorization(), $this->repository,
            $this->service, $runtime->navigation(), $runtime->languages(), daysReady: true, projectRoot: $root
        ));
        $read = fn() => $controller->days($this->request('GET', $path, [], ['scope'=>'section-a']));
        $save = fn(array $plan) => $controller->saveDays($this->request('POST', $path, [
            'csrf'=>$this->csrf, 'plan'=>json_encode($plan, JSON_THROW_ON_ERROR),
        ]));
        try {
            $fs->dumpFile($root . '/App/config/languages/section/es.json', '{"heading":{"text":"Agenda del equipo"}}');
            $fs->dumpFile($file, json_encode($template, JSON_THROW_ON_ERROR));
            $first = $read();
            self::assertSame(200, $first->status());
            self::assertStringContainsString('Agenda del equipo', $first->body());
            self::assertStringContainsString('data-days-template', $first->body());
            self::assertNull($this->repository->dayPlans()->find('section-a'));
            self::assertSame(200, $save($template)->status());
            self::assertStringNotContainsString('data-days-template', $read()->body());
            self::assertStringContainsString('Mañana', $read()->body());
            $fs->dumpFile($file, '{');
            self::assertSame(200, $save(['lock_version'=>1] + CalendarDayPlan::blank('section-a'))->status());
            $empty = $read();
            self::assertSame(200, $empty->status());
            self::assertStringNotContainsString('Mañana', $empty->body());
            self::assertStringNotContainsString('data-days-template', $empty->body());
        } finally {
            $fs->remove($root);
        }
    }

    private function form(array $replace=[]):array
    {
        return array_replace(['csrf'=>$this->csrf,'public_id'=>self::EVENT,'lock_version'=>'0','status'=>'draft','timezone'=>'UTC','starts_local'=>'2030-02-05T17:00','ends_local'=>'2030-02-05T18:00','localizations'=>['es'=>['title'=>'Jornada deportiva','slug'=>'jornada','description'=>'Descripción inicial','description_format'=>'plain'],'eu'=>['title'=>'','slug'=>'','description'=>'','description_format'=>'plain']],'recurrence'=>['frequency'=>'none','interval'=>'1','weekdays'=>['2'],'until'=>'','count'=>'']],$replace);
    }
    public function testSsrCreateReplayAndBlankLocaleAreNativeAndIdempotent():void
    {
        $response=$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$this->form()));
        self::assertSame(303,$response->status()); self::assertStringContainsString('id='.self::EVENT,$response->headers()['Location']);
        self::assertSame(303,$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$this->form()))->status());
        self::assertSame(1,(int)$this->pdo->query('SELECT COUNT(*) FROM wa_calendar_events')->fetchColumn());
        self::assertSame(1,(int)$this->pdo->query("SELECT COUNT(*) FROM wa_audit_log WHERE event_code='webadmin.calendar.event.saved'")->fetchColumn());
        $event=$this->repository->event(self::EVENT);self::assertSame(['es'],array_keys($event['localizations']));self::assertSame('<p>Descripción inicial</p>',$event['localizations']['es']['description']);
    }
    public function testValidationAndConflictKeepSubmittedValuesInEscapedSsr():void
    {
        $bad=$this->form(['ends_local'=>'2030-02-05T16:00']);$bad['localizations']['es']['title']='Texto conservado';
        $response=$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$bad));
        self::assertSame(422,$response->status());self::assertStringContainsString('Texto conservado',$response->body());self::assertStringContainsString('role="alert"',$response->body());
        $ending=$this->xpath($response->body())->query('//input[@name="ends_local"]')->item(0);
        self::assertSame('2030-02-05T16:00',$ending?->getAttribute('value'));self::assertSame('true',$ending?->getAttribute('aria-invalid'));self::assertSame('calendar-error-ends-local',$ending?->getAttribute('aria-describedby'));
        self::assertFalse($ending?->hasAttribute('required'),'No-JS unknown-end selection must not be blocked by an unconditional required input.');
        $this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$this->form()));
        $update=$this->form(['lock_version'=>'1']);$update['localizations']['es']['title']='Primera edición';
        self::assertSame(303,$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$update))->status());
        $update['localizations']['es']['title']='Mi borrador conservado';
        $conflict=$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$update));
        self::assertSame(409,$conflict->status());self::assertStringContainsString('Mi borrador conservado',$conflict->body());self::assertStringContainsString('Otro guardado',$conflict->body());
        self::assertSame('Primera edición',$this->repository->event(self::EVENT)['localizations']['es']['title']);
    }
    public function testNoopPlainEditorPreservesRichDescriptionAndRealEditRecomposesParagraphs():void
    {
        $rich='<p><strong>Deporte</strong> con <a href="https://example.test/">enlace</a>.</p><ul><li>Primero</li><li>Segundo</li></ul>';
        $this->service->saveEvent(['public_id'=>self::EVENT,'lock_version'=>0,'status'=>'draft','timezone'=>'UTC','starts_local'=>'2030-02-05T17:00','ends_local'=>'2030-02-05T18:00','all_day'=>false,'localizations'=>['es'=>['title'=>'Jornada deportiva','slug'=>'jornada','description'=>$rich]],'recurrence'=>['frequency'=>'none']],$this->sid,$this->csrf);
        $original=$this->repository->event(self::EVENT)['localizations']['es']['description'];
        $input=$this->form(['lock_version'=>'1']);$input['localizations']['es']['description']=CalendarHtmlRenderer::plainDescription($original);
        self::assertSame(303,$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$input))->status());
        self::assertSame($original,$this->repository->event(self::EVENT)['localizations']['es']['description']);
        $input['lock_version']='2';$input['localizations']['es']['description']="Nuevo párrafo\n\nSegundo párrafo";
        self::assertSame(303,$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$input))->status());
        self::assertSame('<p>Nuevo párrafo</p><p>Segundo párrafo</p>',$this->repository->event(self::EVENT)['localizations']['es']['description']);
    }
    public function testCsrfAndCapabilityDenialsNeverCreateEvents():void
    {
        self::assertSame(403,$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$this->form(['csrf'=>str_repeat('f',43)])))->status());
        $this->pdo->exec("DELETE FROM wa_role_capabilities WHERE capability_id=(SELECT id FROM wa_capabilities WHERE code='webadmin.calendar.manage')");
        self::assertSame(403,$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$this->form()))->status());
        self::assertSame(0,(int)$this->pdo->query('SELECT COUNT(*) FROM wa_calendar_events')->fetchColumn());
    }
    public function testDescriptionFormatIsVisibleAndHtmlSurvivesReopenPublicationAndNoopSave():void
    {
        $initial=$this->controller->newEvent($this->request('GET','/admin/calendar/events/new'));
        $initialXpath=$this->xpath($initial->body());
        self::assertSame(1,$initialXpath->query('//select[@name="localizations[es][description_format]"]/option[@selected][@value="plain"]')->length);
        self::assertSame(0,$initialXpath->query('//input[@name="localizations[es][description_format]"]')->length);
        $source='<p>Resultados <strong>del club</strong> &amp; horarios.</p><table><thead><tr><th scope="col" colspan="3">Encuentro</th></tr></thead><tbody><tr><td>TEAM</td><td>vs</td><td>Visitante</td></tr></tbody></table>';
        $form=$this->form();$form['localizations']['es']['description_format']='html';$form['localizations']['es']['description']=$source;
        self::assertSame(303,$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$form))->status());
        foreach(['draft','published','archived'] as $index=>$status){
            $stored=$this->repository->event(self::EVENT);self::assertSame($source,$stored['localizations']['es']['description']);self::assertArrayNotHasKey('description_format',$stored['localizations']['es']);
            $edit=$this->controller->edit($this->request('GET','/admin/calendar/events/edit',[],['id'=>self::EVENT]));$xpath=$this->xpath($edit->body());
            self::assertSame($source,$xpath->query('//textarea[@name="localizations[es][description]"]')->item(0)?->textContent);
            self::assertSame(1,$xpath->query('//select[@name="localizations[es][description_format]"]/option[@selected][@value="html"]')->length);
            self::assertSame(0,$xpath->query('//*[@data-calendar-locale-panel]//table')->length,'Source belongs in an escaped textarea, never an executable preview.');
            $form['lock_version']=(string)$stored['lock_version'];$form['status']=$status;
            self::assertSame(303,$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$form))->status());
        }
        self::assertSame($source,$this->repository->event(self::EVENT)['localizations']['es']['description']);
    }
    public function testInvalidHtmlSsrKeepsExactSourceAndFormatWithoutRenderingIt():void
    {
        $source='<table><tr><td>TEAM</td></tr></table><script>alert("x")</script>';
        $form=$this->form();$form['localizations']['es']['description_format']='html';$form['localizations']['es']['description']=$source;
        $response=$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$form));
        self::assertSame(422,$response->status());$xpath=$this->xpath($response->body());
        self::assertSame($source,$xpath->query('//textarea[@name="localizations[es][description]"]')->item(0)?->textContent);
        self::assertSame(1,$xpath->query('//select[@name="localizations[es][description_format]"]/option[@selected][@value="html"]')->length);
        self::assertSame(0,$xpath->query('//script[not(@src)]')->length);self::assertNull($this->repository->event(self::EVENT));
        $form['localizations']['es']['description_format']='plain';$form['localizations']['es']['description']="<literal> & texto\n\nSegundo";$form['ends_local']='2030-02-05T16:00';
        $response=$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$form));$xpath=$this->xpath($response->body());
        self::assertSame(422,$response->status());self::assertSame($form['localizations']['es']['description'],$xpath->query('//textarea[@name="localizations[es][description]"]')->item(0)?->textContent);
        self::assertSame(1,$xpath->query('//select[@name="localizations[es][description_format]"]/option[@selected][@value="plain"]')->length);
    }
    public function testHtmlConflictKeepsSourceWhileStoredVersionAndAuthGatesRemainIntact():void
    {
        $form=$this->form();$form['localizations']['es']['description_format']='html';$form['localizations']['es']['description']='<table><tr><td>Original</td></tr></table>';
        self::assertSame(403,$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',array_replace($form,['csrf'=>str_repeat('f',43)])))->status());
        self::assertNull($this->repository->event(self::EVENT));
        self::assertSame(303,$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$form))->status());
        $form['lock_version']='1';$form['localizations']['es']['title']='Edición guardada';
        self::assertSame(303,$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$form))->status());
        $form['localizations']['es']['description']='<table><tr><td>Mi tabla sin guardar &amp; notas</td></tr></table>';
        $response=$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$form));$xpath=$this->xpath($response->body());
        self::assertSame(409,$response->status());self::assertSame($form['localizations']['es']['description'],$xpath->query('//textarea[@name="localizations[es][description]"]')->item(0)?->textContent);
        self::assertSame(1,$xpath->query('//select[@name="localizations[es][description_format]"]/option[@selected][@value="html"]')->length);
        self::assertSame('<table><tr><td>Original</td></tr></table>',$this->repository->event(self::EVENT)['localizations']['es']['description']);
    }
    public function testNoJsKnownEndNeedsAValueAndRetainsTheExplicitChoiceOnError():void
    {
        $form=$this->form(['end_mode'=>'known','ends_local'=>'']);
        $response=$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$form));
        self::assertSame(422,$response->status());$xpath=$this->xpath($response->body());
        self::assertSame(1,$xpath->query('//select[@name="end_mode"]/option[@selected][@value="known"]')->length);
        self::assertFalse($xpath->query('//input[@name="ends_local"]')->item(0)?->hasAttribute('required'));
        self::assertNull($this->repository->event(self::EVENT));self::assertStringContainsString('Indica el final conocido',$response->body());
    }
    public function testAllDayUnknownAndInstantEndsFailClearlyWithoutCreatingAnEvent():void
    {
        foreach([['unknown','2030-02-06T00:00','required_end'],['known','2030-02-05T00:00','all_day_zero_interval']] as [$mode,$end,$reason]){
            $form=$this->form(['all_day'=>'1','starts_local'=>'2030-02-05T00:00','ends_local'=>$end,'end_mode'=>$mode]);
            $response=$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$form,[],['X-LiquidStack-Calendar'=>'async','Accept'=>'application/json']));
            self::assertSame(422,$response->status());$payload=json_decode($response->body(),true,512,JSON_THROW_ON_ERROR);self::assertSame(['ends_local'=>$reason],$payload['field_errors']);self::assertStringContainsString('día completo',$payload['message']);
            self::assertNull($this->repository->event(self::EVENT));
        }
    }
    public function testNoJsUnknownEndDiscardsStaleInputAndReopensAsUnknownWhileKnownInstantStaysKnown():void
    {
        $scope=MigrationScope::forTablePrefix('webadmin','wa_');$this->pdo->beginTransaction();
        try{foreach(WebAdminCalendarEndMigrationProvider::migrations() as $migration)foreach($migration->statementsFor('sqlite',$scope) as $sql)$this->pdo->exec($sql);$this->pdo->commit();}
        catch(Throwable $error){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $error;}
        $form=$this->form(['end_mode'=>'unknown','ends_local'=>'2030-02-05T18:00']);
        self::assertSame(303,$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$form))->status());
        self::assertNull($this->repository->event(self::EVENT)['ends_local']);self::assertNull($this->repository->event(self::EVENT)['ends_at']);
        $response=$this->controller->edit($this->request('GET','/admin/calendar/events/edit',[],['id'=>self::EVENT]));$xpath=$this->xpath($response->body());
        self::assertSame(1,$xpath->query('//select[@name="end_mode"]/option[@selected][@value="unknown"]')->length);self::assertSame('',$xpath->query('//input[@name="ends_local"]')->item(0)?->getAttribute('value'));
        $form['end_mode']='known';$form['ends_local']=$form['starts_local'];$form['lock_version']='1';
        self::assertSame(303,$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$form))->status());
        $stored=$this->repository->event(self::EVENT);self::assertSame($stored['starts_at'],$stored['ends_at']);
    }
    private function inlineForm(string $field,string $value):array
    {
        $event=$this->repository->event(self::EVENT);
        return ['csrf'=>$this->csrf,'id'=>self::EVENT,'locale'=>'es','field'=>$field,'value'=>$value,'expected_revision'=>(string)$event['lock_version'],'expected_hash'=>CalendarInlineCopyInput::fingerprint($event)];
    }
    public function testNativeInlineContextLoadsPublicSourceAndCopySavePreservesAllStructuralFields():void
    {
        self::assertSame(303,$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$this->form(['status'=>'published'])))->status());
        $before=$this->repository->event(self::EVENT);
        $context=$this->controller->inlineContext($this->request('GET','/admin/calendar/inline/context',[],['id'=>self::EVENT,'locale'=>'es']));
        self::assertSame(200,$context->status());$data=json_decode($context->body(),true,512,JSON_THROW_ON_ERROR);
        self::assertTrue($data['editable']);self::assertSame('admin',$data['owner']);self::assertSame('<p>Descripción inicial</p>',$data['copy']['description']);self::assertSame(CalendarInlineCopyInput::fingerprint($before),$data['hash']);
        self::assertStringContainsString('no-store',$context->headers()['Cache-Control']);
        $probe = $this->controller->inlineContext($this->request('GET', '/admin/calendar/inline/context', [],
            ['id' => self::EVENT, 'locale' => 'es'], ['X-LiquidStack-Calendar-Probe' => '1']));
        self::assertSame(200, $probe->status());
        self::assertSame($data, json_decode($probe->body(), true, 512, JSON_THROW_ON_ERROR));
        $response=$this->controller->inline($this->request('POST','/admin/calendar/inline',$this->inlineForm('title','Título editado')));
        self::assertSame(200,$response->status());$result=json_decode($response->body(),true,512,JSON_THROW_ON_ERROR);self::assertSame(2,$result['revision']);self::assertSame('Título editado',$result['value']);
        $after=$this->repository->event(self::EVENT);
        foreach(['public_id','status','timezone','starts_local','ends_local','starts_at','ends_at','all_day','category_ids','organizer_id','venue_id','featured_media_id','recurrence','exceptions','first_published_at'] as $field)self::assertSame($before[$field],$after[$field],$field);
        self::assertSame($before['localizations']['es']['slug'],$after['localizations']['es']['slug']);
    }
    public function testInlineHtmlUsesRawCanonicalSourceAndSafeRelationalProjectionWhileAltIsShared():void
    {
        $this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$this->form(['status'=>'published'])));
        $source='<h2>Programa</h2><table><tr><th scope="col">Club</th><td>TEAM</td></tr></table>';
        $response=$this->controller->inline($this->request('POST','/admin/calendar/inline',$this->inlineForm('description',$source)));
        self::assertSame(200,$response->status());$result=json_decode($response->body(),true,512,JSON_THROW_ON_ERROR);
        self::assertSame($source,$result['value']);self::assertSame($source,$this->repository->event(self::EVENT)['localizations']['es']['description']);
        self::assertStringContainsString('<h3>Programa</h3>',$result['rendered_html']);self::assertStringContainsString('role="region" tabindex="0"',$result['rendered_html']);self::assertStringNotContainsString('<script',$result['rendered_html']);
        $response=$this->controller->inline($this->request('POST','/admin/calendar/inline',$this->inlineForm('featured_alt','Equipo del club')));
        self::assertSame(200,$response->status());self::assertSame('Equipo del club',$this->repository->event(self::EVENT)['featured_alt']);
    }
    public function testInlineConflictsUnknownFieldsUnsafeHtmlAndBadCsrfNeverOverwrite():void
    {
        $this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$this->form(['status'=>'published'])));
        $stale=$this->inlineForm('title','Obsoleto');
        self::assertSame(200,$this->controller->inline($this->request('POST','/admin/calendar/inline',$this->inlineForm('title','Vigente')))->status());
        self::assertSame(409,$this->controller->inline($this->request('POST','/admin/calendar/inline',$stale))->status());
        $bad=$this->inlineForm('title','No autorizado');$bad['csrf']=str_repeat('f',43);self::assertSame(403,$this->controller->inline($this->request('POST','/admin/calendar/inline',$bad))->status());
        $bad=$this->inlineForm('title','Sin cambio');$bad['field']='slug';self::assertSame(400,$this->controller->inline($this->request('POST','/admin/calendar/inline',$bad))->status());
        self::assertSame(422,$this->controller->inline($this->request('POST','/admin/calendar/inline',$this->inlineForm('description','<p style="color:red">No permitido</p>')))->status());
        self::assertSame('Vigente',$this->repository->event(self::EVENT)['localizations']['es']['title']);self::assertSame(2,$this->repository->event(self::EVENT)['lock_version']);
    }
    public function testInlineDoesNotPublishDraftsOrCreateAbsentLocalesAndRevalidatesPublicationCapability():void
    {
        $this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$this->form()));
        $context=$this->controller->inlineContext($this->request('GET','/admin/calendar/inline/context',[],['id'=>self::EVENT,'locale'=>'es']));$data=json_decode($context->body(),true,512,JSON_THROW_ON_ERROR);
        self::assertFalse($data['editable']);self::assertNull($data['copy']);self::assertNotSame('',$data['notice']);
        self::assertSame(409,$this->controller->inline($this->request('POST','/admin/calendar/inline',$this->inlineForm('title','No publicar')))->status());
        $publish=$this->form(['lock_version'=>'1','status'=>'published']);$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$publish));
        $bad=$this->inlineForm('title','No crear locale');$bad['locale']='eu';self::assertSame(422,$this->controller->inline($this->request('POST','/admin/calendar/inline',$bad))->status());
        $this->pdo->exec("DELETE FROM wa_role_capabilities WHERE capability_id=(SELECT id FROM wa_capabilities WHERE code='webadmin.calendar.publish')");
        self::assertSame(403,$this->controller->inlineContext($this->request('GET','/admin/calendar/inline/context',[],['id'=>self::EVENT,'locale'=>'es']))->status());
        self::assertSame(403, $this->controller->inlineContext($this->request('GET', '/admin/calendar/inline/context', [],
            ['id' => self::EVENT, 'locale' => 'es'], ['X-LiquidStack-Calendar-Probe' => '1']))->status());
        self::assertSame(403,$this->controller->inline($this->request('POST','/admin/calendar/inline',$this->inlineForm('title','No permitido')))->status());
        self::assertSame(2,$this->repository->event(self::EVENT)['lock_version']);
    }
    public function testInlineContextDeniesGuestsAndHeadDoesNotCreateTokensOrTouchSession():void
    {
        $anonymous=Request::fromInput(['REQUEST_METHOD'=>'GET','REQUEST_URI'=>'/admin/calendar/inline/context'],['id'=>self::EVENT,'locale'=>'es']);
        self::assertSame(401,$this->controller->inlineContext($anonymous)->status());
        $probe = Request::fromInput(['REQUEST_METHOD'=>'GET','REQUEST_URI'=>'/admin/calendar/inline/context'],
            ['id'=>self::EVENT,'locale'=>'es'], [], ['LS_WEBADMIN_SID'=>str_repeat('a',43)], ['X-LiquidStack-Calendar-Probe'=>'1']);
        $unavailable = $this->controller->inlineContext($probe);
        self::assertSame(200, $unavailable->status());
        self::assertSame(['ok'=>false,'editable'=>false], json_decode($unavailable->body(), true, 512, JSON_THROW_ON_ERROR));
        $before=(int)$this->pdo->query('SELECT total_changes()')->fetchColumn();
        $response=$this->controller->inlineContext($this->request('HEAD','/admin/calendar/inline/context',[],['id'=>self::EVENT,'locale'=>'es']));
        self::assertSame(200,$response->status());self::assertSame('[]',$response->body());self::assertSame($before,(int)$this->pdo->query('SELECT total_changes()')->fetchColumn());
    }
    public function testInlineScheduleIsAtomicSupportsUnknownEndAndPreservesThePublishedUrl():void
    {
        $scope=MigrationScope::forTablePrefix('webadmin','wa_');
        foreach(WebAdminCalendarEndMigrationProvider::migrations() as $migration)foreach($migration->statementsFor('sqlite',$scope) as $sql)$this->pdo->exec($sql);
        $this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$this->form(['status'=>'published'])));
        $before=$this->repository->event(self::EVENT);
        $group=['starts_local'=>'2030-02-06T00:00','ends_local'=>'2030-02-07T00:00','all_day'=>true];
        $request=$this->inlineForm('schedule',json_encode($group,JSON_THROW_ON_ERROR));
        self::assertSame(200,$this->controller->inline($this->request('POST','/admin/calendar/inline',$request))->status());
        $saved=$this->repository->event(self::EVENT);self::assertTrue($saved['all_day']);self::assertSame($group['starts_local'],$saved['starts_local']);
        self::assertSame($before['localizations'],$saved['localizations']);self::assertSame($before['recurrence'],$saved['recurrence']);
        self::assertSame(409,$this->controller->inline($this->request('POST','/admin/calendar/inline',$request))->status());
        $group['all_day']=false;$group['ends_local']=null;
        self::assertSame(200,$this->controller->inline($this->request('POST','/admin/calendar/inline',$this->inlineForm('schedule',json_encode($group,JSON_THROW_ON_ERROR))))->status());
        self::assertNull($this->repository->event(self::EVENT)['ends_at']);
        $group['all_day']=true;$current=$this->repository->event(self::EVENT);
        self::assertSame(422,$this->controller->inline($this->request('POST','/admin/calendar/inline',$this->inlineForm('schedule',json_encode($group,JSON_THROW_ON_ERROR))))->status());
        self::assertSame($current,$this->repository->event(self::EVENT));
    }
    public function testInlineCanReplaceOrClearAReadyImageButRechecksMediaPermissionAndQuarantine():void
    {
        $media=$this->createFeaturedEvent();$event=$this->repository->event(self::EVENT);
        $input=$this->form(['lock_version'=>(string)$event['lock_version'],'status'=>'published','featured_media_id'=>$media]);
        self::assertSame(303,$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$input))->status());
        $context=$this->controller->inlineContext($this->request('GET','/admin/calendar/inline/context',[],['id'=>self::EVENT,'locale'=>'es']));$data=json_decode($context->body(),true,512,JSON_THROW_ON_ERROR);
        self::assertSame('/admin/media/catalog',$data['properties']['media_picker']);self::assertSame($media,$data['properties']['media_preview']['public_id']);
        $clear=json_encode(['featured_media_id'=>null,'featured_alt'=>'Cartel pendiente'],JSON_THROW_ON_ERROR);
        self::assertSame(200,$this->controller->inline($this->request('POST','/admin/calendar/inline',$this->inlineForm('featured',$clear)))->status());
        self::assertNull($this->repository->event(self::EVENT)['featured_media_id']);
        $select=json_encode(['featured_media_id'=>$media,'featured_alt'=>'Cartel íntegro'],JSON_THROW_ON_ERROR);
        self::assertSame(200,$this->controller->inline($this->request('POST','/admin/calendar/inline',$this->inlineForm('featured',$select)))->status());
        self::assertSame('Cartel íntegro',$this->repository->event(self::EVENT)['featured_alt']);
        $this->pdo->exec("DELETE FROM wa_role_capabilities WHERE capability_id=(SELECT id FROM wa_capabilities WHERE code='webadmin.media.view')");
        self::assertSame(403,$this->controller->inline($this->request('POST','/admin/calendar/inline',$this->inlineForm('featured',$clear)))->status());
        self::assertSame(200,$this->controller->inline($this->request('POST','/admin/calendar/inline',$this->inlineForm('featured_alt','ALT sin cambiar la imagen')))->status());
        $context=json_decode($this->controller->inlineContext($this->request('GET','/admin/calendar/inline/context',[],['id'=>self::EVENT,'locale'=>'es']))->body(),true,512,JSON_THROW_ON_ERROR);
        self::assertNull($context['properties']['media_picker']);self::assertNull($context['properties']['media_preview']);
    }
    public function testInlineReferencesAndOptionalDataUseNativeValidationAndCannotPatchOtherEventFields():void
    {
        $this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$this->form(['status'=>'published'])));
        foreach(['phone'=>'+34 943 000 000','website'=>'https://example.test/new-event','venue_id'=>'','organizer_id'=>''] as $field=>$value){
            self::assertSame(200,$this->controller->inline($this->request('POST','/admin/calendar/inline',$this->inlineForm($field,$value)))->status());
            self::assertSame($value===''?null:$value,$this->repository->event(self::EVENT)[$field]);
        }
        foreach(['venue_id'=>'40000000-0000-4000-8000-000000000044','organizer_id'=>'not-a-uuid','website'=>'javascript:alert(1)'] as $field=>$value)self::assertSame(422,$this->controller->inline($this->request('POST','/admin/calendar/inline',$this->inlineForm($field,$value)))->status());
        $event=$this->repository->event(self::EVENT);$copy=json_decode(CalendarInlineCopyInput::copy($event,'es')['properties'],true,8,JSON_THROW_ON_ERROR);
        $copy['phone']='943111222';self::assertSame(200,$this->controller->inline($this->request('POST','/admin/calendar/inline',$this->inlineForm('properties',json_encode($copy,JSON_THROW_ON_ERROR))))->status());
        $copy['status']='draft';self::assertSame(422,$this->controller->inline($this->request('POST','/admin/calendar/inline',$this->inlineForm('properties',json_encode($copy,JSON_THROW_ON_ERROR))))->status());
        self::assertSame('published',$this->repository->event(self::EVENT)['status']);
    }
    public function testHeadHasNoSessionContentOrAuditEffects():void
    {
        $before=(int)$this->pdo->query('SELECT total_changes()')->fetchColumn();
        $response=$this->controller->index($this->request('HEAD','/admin/calendar'));
        self::assertSame(200,$response->status());self::assertSame('',$response->body());self::assertSame($before,(int)$this->pdo->query('SELECT total_changes()')->fetchColumn());
        self::assertStringContainsString('no-store',$response->headers()['Cache-Control']);self::assertStringContainsString("script-src 'self'",$response->headers()['Content-Security-Policy']);
        self::assertSame('same-origin',$response->headers()['Referrer-Policy']);
        $missing=$this->controller->edit($this->request('HEAD','/admin/calendar/events/edit',[],['id'=>self::EVENT]));self::assertSame(404,$missing->status());self::assertSame($before,(int)$this->pdo->query('SELECT total_changes()')->fetchColumn());
    }
    public function testDirectoryAsyncReturnsReusableSavedOptionAndValidationKeepsErrors():void
    {
        $form=['csrf'=>$this->csrf,'kind'=>'organizers','public_id'=>'40000000-0000-4000-8000-000000000004','lock_version'=>'0','name'=>'Organizador local','phone'=>'123456789'];
        $headers=['X-LiquidStack-Calendar'=>'async','Accept'=>'application/json'];
        $response=$this->controller->saveDirectory($this->request('POST','/admin/calendar/directories/save',$form,[],$headers));
        self::assertSame(200,$response->status());$payload=json_decode($response->body(),true,512,JSON_THROW_ON_ERROR);self::assertTrue($payload['ok']);self::assertSame('organizers',$payload['kind']);self::assertSame($form['public_id'],$payload['directory']['public_id']);
        $form['public_id']='50000000-0000-4000-8000-000000000005';$form['name']='';
        $response=$this->controller->saveDirectory($this->request('POST','/admin/calendar/directories/save',$form,[],$headers));
        self::assertSame(422,$response->status());self::assertArrayHasKey('name',json_decode($response->body(),true)['field_errors']);self::assertCount(1,$this->repository->directories('organizers'));
        $form['name']='Traducción no configurada';$form['localizations']=['fr'=>['name'=>'Nom']];
        self::assertSame(422,$this->controller->saveDirectory($this->request('POST','/admin/calendar/directories/save',$form,[],$headers))->status());
    }
    public function testNativeShellAndMediaPickerHaveNoNestedFormsDuplicateIdsOrInlineScripts():void
    {
        $response=$this->controller->newEvent($this->request('GET','/admin/calendar/events/new'));
        self::assertSame(200,$response->status());self::assertSame('same-origin',$response->headers()['Referrer-Policy']);$html=$response->body();self::assertStringContainsString('data-webadmin-shell',$html);self::assertStringContainsString('webadmin-calendar.js',$html);self::assertStringContainsString('data-webadmin-media-picker',$html);
        $document=new DOMDocument();$previous=libxml_use_internal_errors(true);try{$document->loadHTML($html);}finally{libxml_clear_errors();libxml_use_internal_errors($previous);}$xpath=new DOMXPath($document);
        self::assertSame(1,$xpath->query('//h1')->length);self::assertSame(0,$xpath->query('//form//form')->length);self::assertSame(0,$xpath->query('//script[not(@src)]')->length);
        $ids=[];foreach($xpath->query('//*[@id]') as $node)$ids[]=$node->getAttribute('id');self::assertSame(count($ids),count(array_unique($ids)));
        self::assertSame(1,$xpath->query('//input[@name="featured_media_id"][@type="hidden"]')->length);self::assertStringNotContainsString('UUID',$html);self::assertStringNotContainsString('HTML seguro',$html);
    }
    public function testSelectedMediaUsesExistingNativeThumbnailForPreviewAndPickerFallback():void
    {
        $media=$this->createFeaturedEvent();
        $response=$this->controller->edit($this->request('GET','/admin/calendar/events/edit',[],['id'=>self::EVENT]));
        self::assertSame(200,$response->status());
        $xpath=$this->xpath($response->body());
        $expected='/admin/media/file?asset='.$media.'&width=480';
        self::assertSame($expected,$xpath->query('//*[@data-calendar-media-preview]/img')->item(0)?->getAttribute('src'));
        self::assertSame($expected,$xpath->query('//*[@data-webadmin-media-picker-select]/option[@value="'.$media.'"]')->item(0)?->getAttribute('data-media-thumbnail'));
        self::assertStringNotContainsString('width=320',$response->body());
        self::assertSame(1,$xpath->query('//*[@data-calendar-media-empty and @hidden]')->length);
        $listing = $this->controller->index($this->request('GET', '/admin/calendar'));
        self::assertSame(200, $listing->status());
        $thumb = $this->xpath($listing->body())->query('//tbody//img[@loading="lazy" and @alt=""]')->item(0);
        self::assertSame($expected, $thumb?->getAttribute('src'));
    }

    public function testIndexResolvesRepeatedCoversOnceAndKeepsUnillustratedEvents(): void
    {
        $media = $this->createFeaturedEvent();
        foreach (['40000000-0000-4000-8000-000000000001' => $media, '40000000-0000-4000-8000-000000000002' => ''] as $id => $image) {
            $form = $this->form(['public_id' => $id, 'featured_media_id' => $image]);
            $form['localizations']['es']['slug'] = 'evento-' . substr($id, -1);
            self::assertSame(303, $this->controller->saveEvent($this->request('POST', '/admin/calendar/events/save', $form))->status());
        }
        $catalog = $this->createMock(MediaCatalogRepositoryInterface::class);
        $catalog->expects(self::once())->method('catalogAssetsByPublicIds')->with([$media])
            ->willReturn([new MediaCatalogAsset($media, 'Private label', 480)]);
        $runtime = new CalendarHttpRuntime($this->runtime->config(), $this->runtime->authentication(),
            $this->runtime->authorization(), $this->repository, $this->service, $this->runtime->navigation(),
            $this->runtime->languages(), mediaCatalog: $catalog);
        $response = (new CalendarHttpController($runtime))->index($this->request('GET', '/admin/calendar'));
        self::assertSame(200, $response->status());
        self::assertStringNotContainsString('Private label', $response->body());
        $xpath = $this->xpath($response->body());
        self::assertSame(3, $xpath->query('//tbody/tr')->length);
        self::assertSame(2, $xpath->query('//tbody//img[starts-with(@src,"/admin/media/file?")]')->length);
        self::assertSame(1, $xpath->query('//tbody//*[contains(@class,"calendarAdmin-thumbnail--icon")]')->length);
    }
    public function testUnavailableAndUnpermittedMediaKeepSelectionWithoutEmittingBrokenImages():void
    {
        $media=$this->createFeaturedEvent();$hash=str_repeat('a',64);
        $this->pdo->prepare("INSERT INTO wa_media_quarantines(asset_id,public_id,state,asset_version,original_storage_prefix,quarantine_storage_prefix,manifest_storage_key,manifest_json,manifest_sha256,request_id,quarantined_by_user_id) VALUES(1,'50000000-0000-4000-8000-000000000005','quarantined',?,'assets/40000000-0000-4000-8000-000000000004','quarantine/fixture','quarantine/fixture/manifest.json','{}',?,'60000000-0000-4000-8000-000000000006',1)")->execute([$hash,$hash]);
        $unavailable=$this->controller->edit($this->request('GET','/admin/calendar/events/edit',[],['id'=>self::EVENT]));
        self::assertSame(200,$unavailable->status());$xpath=$this->xpath($unavailable->body());
        self::assertSame(0,$xpath->query('//*[@data-calendar-media-preview]/img')->length);
        self::assertSame(0,$xpath->query('//*[@data-webadmin-media-picker-select]/option[@value="'.$media.'"]')->length);
        $listing = $this->controller->index($this->request('GET', '/admin/calendar'));
        self::assertSame(200, $listing->status());
        self::assertStringNotContainsString($media, $listing->body());
        self::assertSame($media,$xpath->query('//input[@name="featured_media_id"]')->item(0)?->getAttribute('value'));
        $this->pdo->exec("DELETE FROM wa_role_capabilities WHERE capability_id=(SELECT id FROM wa_capabilities WHERE code='webadmin.media.view')");
        $catalog=$this->createMock(MediaCatalogRepositoryInterface::class);
        $catalog->expects(self::never())->method('catalogAssetsByPublicIds');
        $runtime=new CalendarHttpRuntime($this->runtime->config(),$this->runtime->authentication(),$this->runtime->authorization(),$this->repository,$this->service,$this->runtime->navigation(),$this->runtime->languages(),mediaCatalog:$catalog);
        $denied=(new CalendarHttpController($runtime))->edit($this->request('GET','/admin/calendar/events/edit',[],['id'=>self::EVENT]));
        $listing = (new CalendarHttpController($runtime))->index($this->request('GET', '/admin/calendar'));
        self::assertSame(200, $listing->status());
        self::assertStringNotContainsString($media, $listing->body());
        self::assertSame(200,$denied->status());$xpath=$this->xpath($denied->body());
        self::assertSame(0,$xpath->query('//*[@data-calendar-media-preview]/img')->length);
        self::assertSame(0,$xpath->query('//*[@data-webadmin-media-picker]')->length);
        self::assertSame(0,$xpath->query('//*[@data-calendar-media-open or @data-calendar-media-clear]')->length);
        self::assertSame($media,$xpath->query('//input[@name="featured_media_id"]')->item(0)?->getAttribute('value'));
    }

    public function testFormCanEditTextButCannotAddReplaceOrRemovePhotosWithoutMediaPermission(): void
    {
        $media = $this->createFeaturedEvent();
        $this->pdo->exec("DELETE FROM wa_role_capabilities WHERE capability_id=(SELECT id FROM wa_capabilities WHERE code='webadmin.media.view')");
        $save = fn(array $form) => $this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$form));
        $otherId = '70000000-0000-4000-8000-000000000007';
        $new = $this->form(['public_id'=>$otherId, 'featured_media_id'=>$media]);
        $new['localizations']['es']['slug'] = 'otra-cita';
        self::assertSame(403, $save($new)->status());
        self::assertNull($this->repository->event($otherId));
        $before = $this->repository->event(self::EVENT);
        foreach (['', $otherId] as $change) {
            self::assertSame(403, $save($this->form(['lock_version'=>'1','featured_media_id'=>$change]))->status());
            self::assertSame($before, $this->repository->event(self::EVENT));
        }
        $textOnly = $this->form(['lock_version'=>'1']);
        $textOnly['localizations']['es']['title'] = 'Título nuevo';
        self::assertSame(303, $save($textOnly)->status());
        $updated = $this->repository->event(self::EVENT);
        self::assertSame('Título nuevo', $updated['localizations']['es']['title']);
        self::assertSame($media, $updated['featured_media_id']);
        self::assertSame($before['featured_alt'], $updated['featured_alt']);
        $withExisting = $this->form(['lock_version'=>'2', 'featured_media_id'=>$media, 'featured_alt'=>'Otra descripción']);
        self::assertSame(303, $save($withExisting)->status());
        self::assertSame($media, $this->repository->event(self::EVENT)['featured_media_id']);
        self::assertSame('Otra descripción', $this->repository->event(self::EVENT)['featured_alt']);
    }
    public function testSavedEventAndDirectoryNoticesAreStatusInsteadOfErrorAlerts():void
    {
        self::assertSame(303,$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$this->form()))->status());
        foreach ([
            $this->controller->edit($this->request('GET','/admin/calendar/events/edit',[],['id'=>self::EVENT,'saved'=>'1'])),
            $this->controller->index($this->request('GET','/admin/calendar',[],['tab'=>'organizers','saved'=>'1'])),
        ] as $response) {
            self::assertSame(200,$response->status());
            self::assertStringContainsString('<div class="calendarAdmin-status" role="status" data-calendar-saved-notice><p>Cambios guardados.</p></div>',$response->body());
            self::assertStringNotContainsString('calendarAdmin-errors',$response->body());
            self::assertStringNotContainsString('role="alert"',$response->body());
        }
        $invalid=$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$this->form(['ends_local'=>'2030-02-05T16:00'])));
        self::assertSame(422,$invalid->status());self::assertStringContainsString('class="calendarAdmin-errors" role="alert"',$invalid->body());
        self::assertStringContainsString('El final no puede ser anterior al inicio',$invalid->body());
        self::assertStringNotContainsString('data-calendar-saved-notice',$invalid->body());
        $async=$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$this->form(['ends_local'=>'2030-02-05T16:00']),[],['X-LiquidStack-Calendar'=>'async','Accept'=>'application/json']));
        self::assertSame(422,$async->status());self::assertStringContainsString('El final no puede ser anterior al inicio',json_decode($async->body(),true,512,JSON_THROW_ON_ERROR)['message']);
    }
    private function createFeaturedEvent():string
    {
        $id='40000000-0000-4000-8000-000000000004';$hash=str_repeat('a',64);
        $this->pdo->prepare("INSERT INTO wa_media_assets(public_id,label,source_mime,source_width,source_height,source_bytes,source_sha256,created_by_user_id) VALUES (?,'Imagen de prueba','image/avif',960,720,100,?,1)")->execute([$id,$hash]);
        $this->pdo->prepare("INSERT INTO wa_media_variants(asset_id,width,height,bytes,sha256,storage_key,mime) VALUES(1,480,360,100,?,'fixture/480.avif','image/avif')")->execute([$hash]);
        self::assertSame(303,$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$this->form(['featured_media_id'=>$id,'featured_alt'=>'Fotografía del evento'])))->status());
        return $id;
    }
    private function xpath(string $html):DOMXPath
    {
        $document=new DOMDocument();$previous=libxml_use_internal_errors(true);
        try{$document->loadHTML($html);}finally{libxml_clear_errors();libxml_use_internal_errors($previous);}
        return new DOMXPath($document);
    }
    public function testListSearchEditAndIndependentExceptionVersionsThroughHttp():void
    {
        $form=$this->form(['status'=>'published','recurrence'=>['frequency'=>'weekly','interval'=>'1','weekdays'=>['2'],'count'=>'3','until'=>'']]);
        self::assertSame(303,$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$form))->status());
        $listing=$this->controller->index($this->request('GET','/admin/calendar',[],['q'=>'Jornada']));self::assertSame(200,$listing->status());self::assertStringContainsString('Jornada deportiva',$listing->body());
        $edit=$this->controller->edit($this->request('GET','/admin/calendar/events/edit',[],['id'=>self::EVENT]));self::assertSame(200,$edit->status());
        $exception=['csrf'=>$this->csrf,'event_public_id'=>self::EVENT,'lock_version'=>'0','occurrence_key'=>'2030-02-05T17:00','action'=>'move','starts_local'=>'2030-02-06T10:00','ends_local'=>'2030-02-06T11:00'];
        self::assertSame(303,$this->controller->saveException($this->request('POST','/admin/calendar/exceptions/save',$exception))->status());
        $edit=$this->controller->edit($this->request('GET','/admin/calendar/events/edit',[],['id'=>self::EVENT]));
        $document=new DOMDocument();$previous=libxml_use_internal_errors(true);try{$document->loadHTML($edit->body());}finally{libxml_clear_errors();libxml_use_internal_errors($previous);}$xpath=new DOMXPath($document);
        $versions=[];foreach($xpath->query('//form[contains(@action,"exceptions/save")]//input[@name="lock_version"]') as $input)$versions[]=$input->getAttribute('value');self::assertSame(['1','0'],$versions);
        self::assertSame(1,$xpath->query('//input[@name="localizations[es][slug]"][@readonly]')->length);
        self::assertStringContainsString('Restaurar la fecha original',$edit->body());
        $changed=$form;$changed['lock_version']='1';$changed['localizations']['es']['slug']='cambio-no-permitido';
        $immutable=$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$changed));self::assertSame(422,$immutable->status());self::assertStringContainsString('La dirección de un evento publicado se conserva.',$immutable->body());
        $exception['lock_version']='1';$exception['action']='restore';
        self::assertSame(303,$this->controller->saveException($this->request('POST','/admin/calendar/exceptions/save',$exception))->status());
        self::assertSame('restore',$this->repository->event(self::EVENT)['exceptions'][0]['action']);
    }
    public function testPublishedEditorWithoutPublicationCapabilityIsReadOnlyWithReason():void
    {
        $this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$this->form(['status'=>'published'])));
        $this->pdo->exec("DELETE FROM wa_role_capabilities WHERE capability_id=(SELECT id FROM wa_capabilities WHERE code='webadmin.calendar.publish')");
        $response=$this->controller->edit($this->request('GET','/admin/calendar/events/edit',[],['id'=>self::EVENT]));
        self::assertSame(200,$response->status());self::assertStringContainsString('Necesitas permiso de publicación',$response->body());self::assertStringContainsString('Consultar evento',$response->body());
        self::assertStringContainsString('<fieldset disabled>',$response->body());self::assertStringNotContainsString('>Guardar evento</button>',$response->body());
    }
    public function testProgressiveEventSaveUsesSameGatesAndReturnsOnlySafeRedirectOrFieldErrors():void
    {
        $headers=['X-LiquidStack-Calendar'=>'async','Accept'=>'application/json'];
        $saved=$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$this->form(),[],$headers));
        self::assertSame(200,$saved->status());$payload=json_decode($saved->body(),true,512,JSON_THROW_ON_ERROR);
        self::assertTrue($payload['ok']);self::assertSame('/admin/calendar/events/edit?id='.self::EVENT.'&saved=1',$payload['redirect_url']);
        $invalid=$this->form(['lock_version'=>'1','ends_local'=>'2030-02-05T16:00']);
        $response=$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$invalid,[],$headers));
        self::assertSame(422,$response->status());$payload=json_decode($response->body(),true);self::assertFalse($payload['ok']);self::assertArrayHasKey('ends_local',$payload['field_errors']);
        $update=$this->form(['lock_version'=>'1']);$update['localizations']['es']['title']='Edición guardada';
        self::assertSame(200,$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$update,[],$headers))->status());
        $update['localizations']['es']['title']='No confirmado';
        $conflict=$this->controller->saveEvent($this->request('POST','/admin/calendar/events/save',$update,[],$headers));
        self::assertSame(409,$conflict->status());self::assertFalse(json_decode($conflict->body(),true)['ok']);
        self::assertSame('Edición guardada',$this->repository->event(self::EVENT)['localizations']['es']['title']);
    }
}
