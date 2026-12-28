<?php
declare(strict_types=1);
use App\Core\Forms\FileFormDefinitionProvider;
use App\Core\Forms\FormExamples;
use App\Core\Http\Request;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationRepository;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationService;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Forms\Http\FormsHtmlRenderer;
use App\Core\WebAdmin\Forms\Http\FormsHttpController;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Forms\Http\FormsHttpRuntime;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalog;
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;
use PHPUnit\Framework\TestCase;
require_once __DIR__.'/FormsFixture.php';

final class FormsAdminHttpTest extends TestCase
{
    private FormsFixture $f;
    private FormsHttpController $controller;
    private string $project;
    protected function setUp():void
    {
        $this->f=new FormsFixture();$this->project=sys_get_temp_dir().'/forms-admin-'.bin2hex(random_bytes(8));mkdir($this->project.'/App/config/forms',0700,true);
        $d=FormExamples::contact();file_put_contents($this->project.'/App/config/forms/contact.json',json_encode($d,JSON_THROW_ON_ERROR));
        $this->controller=$this->makeController(['contact']);
    }
    private function makeController(array $actions): FormsHttpController
    {
        $files=new FileFormDefinitionProvider($this->project,['contact_basic'=>'App/config/forms/contact.json']);$config=WebAdminConfig::defaults();$tables=WebAdminTableNames::fromPdo($this->f->pdo,'wa_');
        $runtime=new FormsHttpRuntime($config,new WebAdminAuthenticationService(new WebAdminAuthenticationRepository($this->f->pdo,$tables),$config,$this->f->securityKey,$this->f->clock,new RandomUuidV4Generator()),new WebAdminAuthorizationService($this->f->pdo,$tables,$this->f->clock),$this->f->repository,$this->f->service,new WebAdminNavigationCatalog([new WebAdminNavigationItem('webadmin','Formularios','/forms','webadmin.forms.view')]),['es','eu'],$actions,$files);
        return new FormsHttpController($runtime);
    }
    protected function tearDown():void
    {
        foreach(glob($this->project.'/App/config/forms/*')?:[]as$file)unlink($file);rmdir($this->project.'/App/config/forms');rmdir($this->project.'/App/config');rmdir($this->project.'/App');rmdir($this->project);
    }
    private function request(string $method,array $values=[],array $cookies=[]):Request
    {
        return Request::fromInput(['REQUEST_METHOD'=>$method,'REQUEST_URI'=>'/admin/forms','HTTPS'=>'on','REMOTE_ADDR'=>'127.0.0.1'],$method==='GET'||$method==='HEAD'?$values:[],$method==='POST'?$values:[],['LS_WEBADMIN_SID'=>$this->f->sid]+$cookies,['Host'=>'example.test','Origin'=>'https://example.test','Content-Type'=>'application/x-www-form-urlencoded','X-LiquidStack-Forms'=>'async']);
    }
    private function post(array $extra):Request{return $this->request('POST',['csrf'=>$this->f->csrf]+$extra);}
    private function own(array $d):array{$this->f->service->save($d['key'],0,$d,$this->f->sid,$this->f->csrf);return $this->f->service->publish($d['key'],1,$this->f->sid,$this->f->csrf);}
    public function testEmptyListHasNoHorizontalScrollRegionAndRespectsCreatePermission(): void
    {
        $renderer = new FormsHtmlRenderer();
        $context = new WebAdminShellContext('/manage', null);
        foreach ([false, true] as $canManage) {
            $body = $renderer->index('/manage', 'unused', [], $canManage, $context);
            self::assertStringContainsString('Todavía no hay formularios.', $body);
            self::assertStringNotContainsString('formsAdmin-table', $body);
            self::assertStringNotContainsString('<table', $body);
            self::assertSame($canManage ? 1 : 0, substr_count($body, '/manage/forms/new'));
        }
    }

    public function testWebAdminOnlyShowsSetupHelpWithoutRegisteredSendActions(): void
    {
        $body = $this->makeController([])->index($this->request('GET'))->body();
        self::assertStringContainsString('Cómo activar el alta de formularios', $body);
        self::assertStringContainsString('data-webadmin-dialog-body', $body);
        self::assertStringNotContainsString('/admin/forms/new', $body);
        self::assertStringContainsString('/admin/forms/edit?key=contact_basic', $body);

        $body = $this->controller->index($this->request('GET'))->body();
        self::assertStringContainsString('data-webadmin-dialog-url href="/admin/forms/new"', $body);
        self::assertStringContainsString('forms-admin.js', $body);
        self::assertStringNotContainsString('Cómo activar el alta', $body);

        $renderer = new FormsHtmlRenderer();
        $reader = $renderer->index('/manage', 'unused', [], false, new WebAdminShellContext('/manage', null), false);
        self::assertStringNotContainsString('Cómo activar el alta', $reader);
        self::assertStringNotContainsString('/manage/forms/new', $reader);
    }

    public function testCreateDialogReusesAuthorizedEditorAndKeepsAdoptionSeparate(): void
    {
        $renderer = new FormsHtmlRenderer();
        $context = new WebAdminShellContext('/manage', null);
        $listing = $renderer->index('/manage', 'csrf', [], true, $context);
        self::assertStringContainsString('data-webadmin-dialog-url href="/manage/forms/new"', $listing);
        self::assertStringNotContainsString('data-webadmin-dialog-url', $renderer->index('/manage', 'csrf', [], false, $context));
        $html = $renderer->editor('/manage', 'fixture-token', null, ['es','eu'], ['contact'], true, true, [], $context);
        self::assertStringContainsString('data-webadmin-dialog-content', $html);
        self::assertStringContainsString('action="/manage/forms/save" data-forms-editor', $html);
        self::assertStringContainsString('name="csrf" value="fixture-token"', $html);
        self::assertStringContainsString('data-forms-history hidden', $html);
        self::assertStringContainsString('class="formsAdmin-sticky" hidden', $html);
        self::assertStringNotContainsString('action="/manage/forms/adopt"', $html);

        $record = ['owner'=>'code','fingerprint'=>'fixture-hash','key'=>'contact','draft'=>[]];
        foreach ([false,true] as $canPublish) {
            $code = $renderer->editor('/manage', 'fixture-token', $record, ['es'], ['contact'], true, $canPublish, [], $context);
            self::assertStringNotContainsString('data-webadmin-dialog-content', $code);
            self::assertSame($canPublish, str_contains($code, '<details data-webadmin-dialog>'));
            self::assertSame($canPublish, str_contains($code, 'name="confirm" value="adopt" required'));
            self::assertSame($canPublish, str_contains($code, 'name="expected_hash" value="fixture-hash"'));
        }
        $record = ['owner'=>'admin','key'=>'contact','draft'=>[],'dirty'=>false,'lock_version'=>3];
        $saved = $renderer->editor('/manage', 'fixture-token', $record, ['es'], ['contact'], true, true,
            [['revision'=>2,'published_at'=>'2030-01-01']], $context);
        self::assertStringContainsString('class="webadminAction webadminAction--compact" href="/manage/forms/export?key=contact&amp;revision=2"', $saved);
        self::assertStringNotContainsString('data-forms-history hidden', $saved);
    }

    public function testListNamesEachActionAndKeepsOwnershipAndPublicationState(): void
    {
        $records = [
            ['key' => 'contact', 'draft' => ['copy' => ['eu' => ['title' => 'Kaixo <3>']]], 'owner' => 'code'],
            ['key' => 'pending', 'draft' => ['copy' => ['es' => ['title' => 'Datos "A"']]],
                'owner' => 'admin', 'published' => [], 'published_revision' => 3, 'dirty' => true],
            ['key' => 'new_form', 'draft' => ['copy' => []], 'owner' => 'admin', 'published' => null],
        ];
        $body = (new FormsHtmlRenderer())->index('/manage', 'unused', $records, false, new WebAdminShellContext('/manage', null));
        self::assertStringNotContainsString('<table', $body);
        self::assertStringNotContainsString('/manage/forms/new', $body);
        self::assertStringContainsString('aria-label="Abrir Kaixo &lt;3&gt;"', $body);
        self::assertStringContainsString('aria-label="Exportar Datos &quot;A&quot;"', $body);
        self::assertStringContainsString('Archivo del proyecto', $body);
        self::assertStringContainsString('Administración', $body);
        self::assertStringContainsString('Versión del archivo', $body);
        self::assertStringContainsString('Versión 3 · borrador pendiente', $body);
        self::assertStringContainsString('Sin publicar', $body);
        foreach ($records as $record) {
            self::assertStringContainsString('/manage/forms/edit?key=' . $record['key'], $body);
            self::assertStringContainsString('/manage/forms/export?key=' . $record['key'], $body);
        }
    }

    public function testSsrNativeShellBuilderEscapingAndReadOnlyCodeOwnership():void
    {
        $response=$this->controller->index($this->request('GET'));self::assertSame(200,$response->status());self::assertStringContainsString('data-webadmin-shell',$response->body());self::assertStringContainsString('/admin/forms/edit?key=contact_basic',$response->body());
        $response=$this->controller->edit($this->request('GET',['key'=>'contact_basic']));self::assertSame(200,$response->status());self::assertStringContainsString('data-readonly="1"',$response->body());self::assertStringContainsString('Trasladar explícitamente',$response->body());self::assertStringContainsString('forms-admin.js',$response->body());
        $d=FormExamples::contact();$d['key']='xss_test';$d['copy']['es']['title']='</input><img src=x onerror=alert(1)>';$this->own($d);$response=$this->controller->edit($this->request('GET',['key'=>'xss_test']));self::assertStringNotContainsString('<img src=x',$response->body());self::assertStringContainsString('&lt;img src=x',$response->body());self::assertStringContainsString('data-readonly="0"',$response->body());
        self::assertSame('no-store, no-cache, must-revalidate, max-age=0',$response->headers()['Cache-Control']);self::assertStringContainsString("script-src 'self'",$response->headers()['Content-Security-Policy']);
    }
    public function testSavePublishAndInlineContractPreserveDraftOnConflict():void
    {
        $d=FormExamples::contact();$d['key']='admin_form';$response=$this->controller->save($this->post(['key'=>$d['key'],'lock_version'=>'0','definition'=>json_encode($d,JSON_THROW_ON_ERROR)]));self::assertSame(200,$response->status());$payload=json_decode($response->body(),true);self::assertSame(1,$payload['lock_version']);self::assertTrue($payload['dirty']);
        $response=$this->controller->publish($this->post(['key'=>$d['key'],'lock_version'=>'1']));self::assertSame(200,$response->status());
        $context=$this->controller->inlineContext($this->request('GET',['key'=>$d['key'],'locale'=>'es']));self::assertSame(200,$context->status());$metadata=json_decode($context->body(),true);self::assertSame('admin',$metadata['owner']);self::assertTrue($metadata['editable']);self::assertSame(1,$metadata['revision']);self::assertSame($this->f->csrf,$metadata['csrf']);
        $patch=['key'=>$d['key'],'locale'=>'es','path'=>'fields.name.label','value'=>'Tu nombre','expected_revision'=>'1'];$response=$this->controller->inline($this->post($patch));self::assertSame(200,$response->status());self::assertSame(2,json_decode($response->body(),true)['revision']);self::assertSame(409,$this->controller->inline($this->post($patch))->status());
        $response=$this->controller->save($this->post(['key'=>$d['key'],'lock_version'=>'0','definition'=>json_encode($d,JSON_THROW_ON_ERROR)]));self::assertSame(409,$response->status());self::assertSame('Tu nombre',$this->f->repository->get($d['key'])->copy('es')['fields']['name']['label']);
    }
    public function testCodeCannotBeImplicitlyAdoptedAndRequiresExplicitConfirmation():void
    {
        $d=FormExamples::contact();$response=$this->controller->save($this->post(['key'=>$d['key'],'lock_version'=>'0','definition'=>json_encode($d,JSON_THROW_ON_ERROR)]));self::assertSame(409,$response->status());self::assertFalse($this->f->repository->owns($d['key']));
        $hash=\App\Core\Forms\FormDefinition::fromArray($d)->hash();self::assertSame(422,$this->controller->adopt($this->post(['key'=>$d['key'],'expected_hash'=>$hash]))->status());
        $response=$this->controller->adopt($this->post(['key'=>$d['key'],'expected_hash'=>$hash,'confirm'=>'adopt']));self::assertSame(200,$response->status());self::assertFalse($this->f->repository->record($d['key'])['dirty']);
    }
    public function testPreviewYearChangeMultipleConditionAndExportHaveNoSubmissionSideEffects():void
    {
        $d=FormExamples::conditional();$this->own($d);$post=['key'=>$d['key'],'definition'=>json_encode($d,JSON_THROW_ON_ERROR),'values'=>json_encode(['birth_date'=>'2015-12-31','sex'=>'female','level'=>'experienced'],JSON_THROW_ON_ERROR),'today'=>'2030-01-01'];
        $response=$this->controller->preview($this->post($post));self::assertSame(200,$response->status());$result=json_decode($response->body(),true);self::assertTrue($result['state']['blocks']['junior_info']);self::assertTrue($result['state']['blocks']['experienced_info']);
        $post['today']='2031-01-01';$response=$this->controller->preview($this->post($post));$result=json_decode($response->body(),true);self::assertFalse($result['state']['blocks']['junior_info']);self::assertTrue($result['state']['blocks']['open_info']);
        $d['timezone']='America/Los_Angeles';$post['definition']=json_encode($d,JSON_THROW_ON_ERROR);$post['today']='2027-01-01';$post['values']=json_encode(['birth_date'=>'2011-12-31'],JSON_THROW_ON_ERROR);$response=$this->controller->preview($this->post($post));self::assertSame(200,$response->status());$result=json_decode($response->body(),true);self::assertSame('2027-01-01',$result['state']['facts']['today']);self::assertSame(2027,$result['state']['facts']['year']);self::assertTrue($result['state']['blocks']['open_info']);
        $post['today']='2030-02-30';self::assertSame(422,$this->controller->preview($this->post($post))->status());
        $response=$this->controller->export($this->request('GET',['key'=>$d['key'],'revision'=>'1']));self::assertSame(200,$response->status());self::assertStringContainsString('attachment;',$response->headers()['Content-Disposition']);self::assertSame(1,(int)$this->f->pdo->query('SELECT count(*) FROM wa_forms_revs')->fetchColumn());
    }
    public function testCsrfReadOnlyAndHeadCannotMutate():void
    {
        $d=FormExamples::contact();$d['key']='protected_form';self::assertSame(403,$this->controller->save($this->request('POST',['csrf'=>'invalid','key'=>$d['key'],'lock_version'=>'0','definition'=>json_encode($d,JSON_THROW_ON_ERROR)]))->status());self::assertSame([],$this->f->repository->records());
        $before=$this->f->pdo->query('SELECT last_seen_at FROM wa_sessions')->fetchColumn();$response=$this->controller->index($this->request('HEAD'));self::assertSame(200,$response->status());self::assertSame('',$response->body());self::assertSame($before,$this->f->pdo->query('SELECT last_seen_at FROM wa_sessions')->fetchColumn());
        $this->f->pdo->exec("DELETE FROM wa_role_capabilities WHERE capability_id=(SELECT id FROM wa_capabilities WHERE code='webadmin.forms.manage')");self::assertSame(200,$this->controller->edit($this->request('GET',['key'=>'contact_basic']))->status());self::assertSame(403,$this->controller->save($this->post(['key'=>$d['key'],'lock_version'=>'0','definition'=>json_encode($d,JSON_THROW_ON_ERROR)]))->status());
    }
    public function testProductionAdminCannotWriteCodeOwnedFiles():void
    {
        $d=\App\Core\Forms\FormDefinition::fromArray(FormExamples::contact());$before=file_get_contents($this->project.'/App/config/forms/contact.json');$response=$this->controller->inline($this->post(['key'=>$d->key(),'locale'=>'es','path'=>'title','value'=>'Unexpected code change','expected_hash'=>$d->hash()]));self::assertSame(403,$response->status());self::assertSame($before,file_get_contents($this->project.'/App/config/forms/contact.json'));
    }
    public function testExactDigitConstraintSurvivesAdminSavePublicationAndExport():void
    {
        $d=FormExamples::contact();$d['key']='digits_form';$d['fields'][]=['id'=>'reference_code','type'=>'text','required'=>true,'digits_length'=>6];foreach($d['locales']as$locale)$d['copy'][$locale]['fields']['reference_code']=['label'=>'Referencia'];
        $response=$this->controller->save($this->post(['key'=>$d['key'],'lock_version'=>'0','definition'=>json_encode($d,JSON_THROW_ON_ERROR)]));self::assertSame(200,$response->status());self::assertSame(6,array_column(json_decode($response->body(),true)['definition']['fields'],null,'id')['reference_code']['digits_length']);
        self::assertSame(200,$this->controller->publish($this->post(['key'=>$d['key'],'lock_version'=>'1']))->status());$export=$this->controller->export($this->request('GET',['key'=>$d['key'],'revision'=>'1']));self::assertSame(200,$export->status());self::assertSame(6,array_column(json_decode($export->body(),true)['fields'],null,'id')['reference_code']['digits_length']);
    }
}
