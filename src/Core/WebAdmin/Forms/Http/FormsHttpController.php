<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Forms\Http;
use App\Core\Forms\FormDefinition;
use App\Core\Forms\FormValidator;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\WebAdmin\Forms\FormsException;
use App\Core\WebAdmin\Http\WebAdminPageAssets;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellContextFactory;
use App\Core\WebAdmin\Security\ConstantTime;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class FormsHttpController
{
    public function __construct(private readonly FormsHttpRuntime $runtime,private readonly FormsHtmlRenderer $renderer=new FormsHtmlRenderer(),private readonly FormsHttpResponseFactory $responses=new FormsHttpResponseFactory()) {}
    public function index(Request $request): Response
    {
        $c=$this->context($request);if($c instanceof Response)return $c;if($request->method()==='HEAD')return $this->responses->html(200,'');
        try{$records=[];foreach($this->runtime->repository->records() as $r)$records[$r['key']]=$r;foreach($this->runtime->files->all() as $d)if(!isset($records[$d->key()]))$records[$d->key()]=$this->codeRecord($d);ksort($records);return $this->responses->html(200,$this->renderer->index($this->base(),$c['csrf'],array_values($records),$this->can($c,'manage'),$this->shell($c),$this->runtime->actions!==[]));}catch(Throwable){return $this->unavailable();}
    }
    public function newForm(Request $request): Response { return $this->editor($request,true); }
    public function edit(Request $request): Response { return $this->editor($request,false); }
    private function editor(Request $request,bool $new): Response
    {
        $c=$this->context($request,$new);if($c instanceof Response)return $c;if($request->method()==='HEAD')return $this->responses->html(200,'');
        try{$r=$new?null:$this->record($this->key($request));if(!$new&&$r===null)return $this->responses->plain(404,'Formulario no encontrado.');return $this->responses->html(200,$this->renderer->editor($this->base(),$c['csrf'],$r,$this->runtime->locales,$this->runtime->actions,$this->can($c,'manage'),$this->can($c,'publish'),$r!==null&&$r['owner']==='admin'?$this->runtime->repository->history($r['key']):[],$this->shell($c)));}catch(Throwable){return $this->unavailable();}
    }
    public function save(Request $request): Response
    {
        return $this->mutation($request,function(array $c)use($request):array{
            $key=$this->key($request);if($this->runtime->files->owns($key)&&!$this->runtime->repository->owns($key))throw new FormsException('forms.adopt_required');
            $definition=$this->decode($request->form('definition'));$r=$this->runtime->service->save($key,$this->version($request),$definition,$c['session'],$c['csrf']);return $this->result($r,'Borrador guardado. La web conserva la versión publicada.');
        });
    }
    public function publish(Request $request): Response { return $this->mutation($request,fn(array $c):array=>$this->result($this->runtime->service->publish($this->key($request),$this->version($request),$c['session'],$c['csrf']),'Formulario publicado.')); }
    public function adopt(Request $request): Response
    {
        return $this->mutation($request,function(array $c)use($request):array{
            if($request->form('confirm')!=='adopt')throw new FormsException('forms.validation',['confirm'=>'required']);
            $source=$this->runtime->files->get($this->key($request))??throw new FormsException('forms.not_found');if(!hash_equals($source->hash(),(string)$request->form('expected_hash')))throw new FormsException('forms.conflict');
            return $this->result($this->runtime->service->adopt($source,$c['session'],$c['csrf']),'Gestión trasladada a Administración. Se ha conservado el contenido público.');
        },true);
    }
    public function preview(Request $request): Response
    {
        $c=$this->context($request,true,true);if($c instanceof Response)return $c;
        try{$data=$this->runtime->service->validate($this->key($request),$this->decode($request->form('definition')));$today=(string)$request->form('today');$clock=DateTimeImmutable::createFromFormat('!Y-m-d',$today,new DateTimeZone($data['timezone']));if($clock===false||$clock->format('Y-m-d')!==$today)throw new FormsException('forms.validation',['today'=>'invalid']);$values=$this->decode($request->form('values'));$definition=$this->runtime->service->effective(FormDefinition::fromArray($data));$locale=(string)($request->form('locale')??$this->runtime->locales[0]);$validation=FormValidator::validate($definition,$values,$locale,$clock);return $this->responses->json(200,['ok'=>true,'state'=>$validation['evaluation'],'input_errors'=>$validation['errors'],'definition'=>$definition->project($clock)]);}catch(FormsException $e){return $this->failure($e);}catch(Throwable){return $this->responses->json(422,['ok'=>false,'message'=>'La definición o los datos de simulación no son válidos.']);}
    }
    public function export(Request $request): Response
    {
        $c=$this->context($request);if($c instanceof Response)return $c;if($request->method()==='HEAD')return $this->responses->json(200,[]);
        try{$key=$this->key($request);$revision=$request->query('revision');$r=$this->record($key);$data=$revision!==null?$this->runtime->repository->revision($key,(int)$revision):($r['draft']??null);if($data===null)throw new FormsException('forms.not_found');return $this->responses->download($key,$data);}catch(FormsException $e){return $this->failure($e);}catch(Throwable){return $this->unavailable();}
    }
    public function inlineContext(Request $request): Response
    {
        $c=$this->context($request,true);if($c instanceof Response)return $c;
        if(!$this->can($c,'publish'))return $this->responses->json(403,['ok'=>false,'message'=>'Necesitas permiso de publicación.']);
        if($request->method()==='HEAD')return $this->responses->html(200,'');
        try{$r=$this->record($this->key($request))??throw new FormsException('forms.not_found');$d=$r['published']??$r['draft'];$locale=(string)$request->query('locale');if(!in_array($locale,$d['locales'],true))throw new FormsException('forms.validation');$editable=!$r['dirty']&&($r['owner']==='admin'||$this->runtime->allowFileWrites&&in_array($request->clientIp(),['127.0.0.1','::1'],true));return $this->responses->json(200,['ok'=>true,'csrf'=>$c['csrf'],'owner'=>$r['owner'],'editable'=>$editable,'revision'=>$d['revision'],'hash'=>$this->runtime->service->effective(FormDefinition::fromArray($d))->hash(),'published'=>$r['published']!==null,'pending_draft'=>$r['dirty']]);}catch(FormsException $e){return $this->failure($e);}catch(Throwable){return $this->unavailable();}
    }
    public function inline(Request $request): Response
    {
        return $this->mutation($request,function(array $c)use($request):array{
            $key=$this->key($request);$r=$this->record($key)??throw new FormsException('forms.not_found');$locale=(string)$request->form('locale');$path=(string)$request->form('path');$value=(string)$request->form('value');
            if($r['owner']==='admin'){$revision=$request->form('expected_revision');if(!is_string($revision)||preg_match('/\A[1-9][0-9]{0,8}\z/',$revision)!==1)throw new FormsException('forms.validation');$saved=$this->runtime->service->inline($key,$locale,$path,$value,(int)$revision,$c['session'],$c['csrf']);return ['ok'=>true,'owner'=>'admin','revision'=>$saved['published_revision'],'hash'=>$this->runtime->service->effective(FormDefinition::fromArray($saved['published']))->hash(),'value'=>$value];}
            if(!$this->runtime->allowFileWrites||!in_array($request->clientIp(),['127.0.0.1','::1'],true))throw new FormsException('forms.unauthorized');
            $hash=(string)$request->form('expected_hash');if(preg_match('/\A[0-9a-f]{64}\z/',$hash)!==1)throw new FormsException('forms.validation');$d=$this->runtime->service->fileInline(fn():FormDefinition=>$this->runtime->service->inlineSource($this->runtime->files)->saveCopy($key,$locale,$path,$value,$hash),$c['session'],$c['csrf']);return ['ok'=>true,'owner'=>'code','revision'=>$d->revision(),'hash'=>$d->hash(),'value'=>$value];
        });
    }
    private function mutation(Request $request,callable $operation,bool $redirect=false): Response
    {
        $c=$this->context($request,true,true);if($c instanceof Response)return $c;
        try{$data=$operation($c);return $redirect&&$request->header('X-LiquidStack-Forms')!=='async'?$this->responses->redirect($data['edit_url']):$this->responses->json(200,$data);}catch(FormsException $e){return $this->failure($e);}catch(\App\Core\Forms\FormDefinitionException $e){return $this->failure(new FormsException($e->issueCode()==='forms.rates_conflict'?'forms.rates_conflict':(str_contains($e->issueCode(),'conflict')?'forms.conflict':'forms.validation')));}catch(Throwable){return $this->unavailable();}
    }
    private function context(Request $request,bool $manage=false,bool $mutation=false): array|Response
    {
        $sid=$request->cookie($this->runtime->config->cookieName());$auth=$this->runtime->authorization;
        if(!is_string($sid)||!$auth->mayAccessWebAdmin($sid))return $this->responses->json(401,['ok'=>false,'message'=>'Inicia sesión en Administración para continuar.']);
        if(!$auth->hasCapability($sid,'webadmin.forms.view')||$manage&&!$auth->hasCapability($sid,'webadmin.forms.manage'))return $this->responses->json(403,['ok'=>false,'message'=>'No tienes permiso para esta acción.']);
        if($request->method()==='HEAD')return ['session'=>$sid,'csrf'=>''];
        if($this->runtime->authentication->resolveAuthenticatedSession($sid)===null)return $this->responses->json(401,['ok'=>false,'message'=>'La sesión ha caducado.']);
        $csrf=$this->runtime->authentication->authenticatedCsrfToken($sid)?->csrfToken();if(!is_string($csrf))return $this->responses->json(401,['ok'=>false,'message'=>'La sesión ha caducado.']);
        if($mutation&&!ConstantTime::equals($csrf,(string)$request->form('csrf')))return $this->responses->json(403,['ok'=>false,'message'=>'La sesión del formulario ha caducado. Recarga antes de guardar.']);return ['session'=>$sid,'csrf'=>$csrf];
    }
    private function record(string $key): ?array { $r=$this->runtime->repository->record($key);if($r!==null)return $r;$d=$this->runtime->files->get($key);return $d===null?null:$this->codeRecord($d); }
    private function codeRecord(FormDefinition $d): array { return ['key'=>$d->key(),'owner'=>'code','draft'=>$d->toArray(),'published'=>$d->toArray(),'published_revision'=>$d->revision(),'lock_version'=>0,'fingerprint'=>$d->hash(),'dirty'=>false]; }
    private function result(array $r,string $message): array { return ['ok'=>true,'message'=>$message,'key'=>$r['key'],'lock_version'=>$r['lock_version'],'revision'=>$r['published_revision'],'dirty'=>$r['dirty'],'definition'=>$r['draft'],'history'=>$this->runtime->repository->history($r['key']),'edit_url'=>$this->base().'/forms/edit?'.http_build_query(['key'=>$r['key']])]; }
    private function shell(array $c): WebAdminShellContext { return (new WebAdminShellContextFactory($this->base(),$this->runtime->authorization,$this->runtime->navigation))->create($c['session'],$c['csrf'],$this->base().'/forms',assets:new WebAdminPageAssets(['/assets/modules/webadmin/forms-admin.css'],['/assets/modules/webadmin/forms-admin.js'])); }
    private function can(array $c,string $cap): bool { return $this->runtime->authorization->hasCapability($c['session'],'webadmin.forms.'.$cap); }
    private function base(): string { return $this->runtime->config->basePath(); }
    private function key(Request $request): string { $key=$request->method()==='POST'?$request->form('key'):$request->query('key');if(!is_string($key)||$key==='')throw new FormsException('forms.validation',['key'=>'required']);return $key; }
    private function version(Request $request): int { $v=$request->form('lock_version');if(!is_string($v)||preg_match('/\A[0-9]{1,9}\z/',$v)!==1)throw new FormsException('forms.validation',['lock_version'=>'invalid']);return (int)$v; }
    private function decode(mixed $value): array { if(!is_string($value))throw new FormsException('forms.validation');try{$data=json_decode($value,true,32,JSON_THROW_ON_ERROR);if(!is_array($data))throw new \RuntimeException();return $data;}catch(Throwable){throw new FormsException('forms.validation',['definition'=>'invalid_json']);} }
    private function unavailable(): Response { return $this->responses->json(503,['ok'=>false,'message'=>'El gestor de formularios no está disponible temporalmente.']); }
    private function failure(FormsException $error): Response
    {
        if ($error->errorCode() === 'forms.rates_conflict') {
            return $this->responses->json(409, [
                'ok' => false,
                'message' => 'Hay importes vinculados a Tarifas. Conserva los importes originales o revisa la tarifa antes de publicar.',
            ]);
        }
        [$status,$message]=match($error->errorCode()){'forms.validation'=>[422,'Revisa la definición y los campos indicados. Tus cambios se conservan.'],'forms.conflict'=>[409,'La versión ha cambiado. Conserva tus cambios y recarga antes de guardar.'],'forms.pending_draft'=>[409,'Hay un borrador pendiente. Publícalo o revísalo en Administración antes de editar en línea.'],'forms.adopt_required'=>[409,'Adopta explícitamente este formulario de archivo antes de gestionar su estructura desde Administración.'],'forms.unauthorized'=>[403,'No tienes permiso para guardar estos cambios.'],'forms.not_found'=>[404,'El formulario ya no está disponible.'],default=>[503,'No se han confirmado los cambios. Inténtalo de nuevo.']};return $this->responses->json($status,['ok'=>false,'message'=>$message,'field_errors'=>$error->fieldErrors()]);
    }
}
