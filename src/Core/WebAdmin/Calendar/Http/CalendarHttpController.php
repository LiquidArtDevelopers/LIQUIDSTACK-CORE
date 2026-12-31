<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Http;

use App\Core\WebAdmin\Http\WebAdminUi;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\WebAdmin\Calendar\CalendarDayPlan;
use App\Core\WebAdmin\Calendar\CalendarDayPlanTemplate;
use App\Core\WebAdmin\Calendar\CalendarException;
use App\Core\WebAdmin\Calendar\CalendarInlineCopyInput;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicText;
use App\Core\WebAdmin\Http\WebAdminPageAssets;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellContextFactory;
use App\Core\WebAdmin\Media\Http\WebAdminMediaPickerHtmlRenderer;
use App\Core\WebAdmin\Security\ConstantTime;
use Throwable;

final class CalendarHttpController
{
    private readonly CalendarHttpResponseFactory $responses;
    public function __construct(private readonly CalendarHttpRuntime $runtime, private readonly CalendarRequestPolicy $policy = new CalendarRequestPolicy(), private readonly CalendarHtmlRenderer $renderer = new CalendarHtmlRenderer(), ?CalendarHttpResponseFactory $responses = null)
    { $this->responses = $responses ?? new CalendarHttpResponseFactory(); }

    public function index(Request $request): Response
    {
        if (!$this->policy->accepts('index',$request)) return $this->responses->plain(400,'Bad request');
        $context = $this->context($request);
        if ($context instanceof Response) return $context;
        if ($request->method()==='HEAD') return $this->responses->html(200,'');
        try {
            $tab = (string)($request->query('tab') ?? 'events');
            $q = (string)($request->query('q') ?? ''); $page=(int)($request->query('page') ?? '1');
            $events = $tab==='events' ? $this->runtime->repository()->listEvents($q,51,($page-1)*50) : [];
            $hasNext = count($events) > 50;
            $events = array_slice($events, 0, 50);
            $mediaIds = array_values(array_filter(array_column($events, 'featured_media_id'), 'is_string'));
            $covers = $mediaIds && $this->runtime->authorization()->hasCapability($context['session'], 'webadmin.media.view')
                ? $this->runtime->featuredMediaReferences($mediaIds) : [];
            $directories=$this->directories(); $directory=null;
            if ($tab!=='events' && is_string($request->query('id'))) {
                foreach ($directories[$tab] as $candidate) if ($candidate['public_id']===$request->query('id')) $directory=$candidate;
                if ($directory===null) return $this->responses->plain(404,'Not found');
            }
            return $this->responses->html(200,$this->renderer->index($this->base(),$context['csrf'],$events,$directories,$tab,$q,$page,$hasNext,$this->can($context,'manage'),$this->shell($context),$directory,[], $request->query('saved')==='1'?WebAdminUi::text('Cambios guardados.', 'Aldaketak gorde dira.'):'',$this->runtime->languages(),$request->query('saved')==='1', daysReady: $this->runtime->daysReady, covers: $covers));
        } catch (Throwable) { return $this->responses->plain(503,WebAdminUi::text('El calendario no está disponible temporalmente.', 'Egutegia ez dago erabilgarri une honetan.')); }
    }
    public function days(Request $request): Response
    {
        if (!$this->policy->accepts('days', $request)) return $this->responses->plain(400, 'Bad request');
        $context = $this->context($request);
        if ($context instanceof Response) return $context;
        $scope = (string) $request->query('scope');
        $scopes = $this->runtime->service()->dayScopes($this->runtime->projectRoot);
        if (!$this->runtime->daysReady || !isset($scopes[$scope])) return $this->responses->plain(404, 'Not found');
        if ($request->method() === 'HEAD') return $this->responses->html(200, '');
        try {
            $canEdit = $this->can($context, 'manage') && $this->can($context, 'publish');
            $plan = $this->runtime->repository()->dayPlans()->find($scope);
            $template = null;
            if ($plan === null && $canEdit && $this->runtime->projectRoot !== null) {
                $template = CalendarDayPlanTemplate::read($this->runtime->projectRoot, $scope, $this->runtime->languages());
            }
            $workspace = [
                'scopes' => $scopes,
                'fallback' => $this->runtime->dayFallback($scope),
                'plan' => $plan ?? $template ?? CalendarDayPlan::blank($scope),
                'template' => $template !== null,
                'can_edit' => $canEdit,
            ];
            return $this->responses->html(200, $this->renderer->days(
                $this->base(), $context['csrf'], $workspace, $this->runtime->languages(), $this->shell($context)
            ));
        } catch (CalendarException $error) {
            return $this->responses->plain(503, $error->errorCode() === 'calendar.invalid_template'
                ? WebAdminUi::text('Revisa la plantilla inicial de jornadas de esta agenda en App/config/calendar-days.', 'Berrikusi agenda honen hasierako jardunaldi-txantiloia App/config/calendar-days karpetan.')
                : WebAdminUi::text('No se han podido leer las jornadas guardadas.', 'Ezin izan dira gordetako jardunaldiak irakurri.'));
        } catch (Throwable) {
            return $this->responses->plain(503, WebAdminUi::text('No se han podido cargar las jornadas del calendario.', 'Ezin izan dira egutegiko jardunaldiak kargatu.'));
        }
    }

    public function saveDays(Request $request): Response
    {
        if (!$this->policy->accepts('saveDays', $request)) {
            return $this->responses->json(400, ['ok' => false, 'message' => WebAdminUi::text('Solicitud no válida.', 'Eskaera baliogabea.')]);
        }
        $context = $this->publicationGate($request, true);
        if ($context instanceof Response) return $context;
        if (!$this->runtime->daysReady) return $this->responses->json(404, ['ok' => false, 'message' => WebAdminUi::text('Jornadas no disponibles.', 'Jardunaldiak ez daude erabilgarri.')]);
        try {
            $input = json_decode($request->form('plan'), true, 12, JSON_THROW_ON_ERROR);
            if (!is_array($input) || array_is_list($input)) throw new \JsonException();
            $plan = $this->runtime->service()->saveDayPlan($input, $context['session'], $context['csrf']);
            return $this->responses->json(200, ['ok' => true, 'plan' => $plan, 'message' => WebAdminUi::text('Jornadas guardadas.', 'Jardunaldiak gorde dira.')]);
        } catch (\JsonException) {
            return $this->responses->json(400, ['ok' => false, 'message' => WebAdminUi::text('Formato de jornadas no válido.', 'Jardunaldien formatua baliogabea da.')]);
        } catch (CalendarException $error) {
            [$status, $message] = $this->failure($error);
            return $this->responses->json($status, ['ok' => false, 'message' => $message, 'field_errors' => $error->fieldErrors()]);
        } catch (Throwable) {
            return $this->responses->json(503, ['ok' => false, 'message' => WebAdminUi::text('No se ha podido confirmar el guardado de las jornadas.', 'Ezin izan da baieztatu jardunaldiak gorde direnik.')]);
        }
    }

    public function newEvent(Request $request): Response { return $this->editScreen($request,true); }
    public function edit(Request $request): Response { return $this->editScreen($request,false); }
    public function inlineContext(Request $request): Response
    {
        if(!$this->policy->accepts('inlineContext',$request))return $this->responses->json(400,['ok'=>false,'message'=>WebAdminUi::text('Solicitud no válida.', 'Eskaera baliogabea.')]);
        $context=$this->publicationGate($request);if($context instanceof Response)return $context;
        if($request->method()==='HEAD')return $this->responses->json(200,[]);
        try{
            $id=(string)$request->query('id');$locale=(string)$request->query('locale');
            $event=$this->runtime->repository()->event($id);if($event===null)throw new CalendarException('calendar.not_found');
            if(!in_array($locale,$this->runtime->languages(),true)||!isset($event['localizations'][$locale]))throw new CalendarException('calendar.validation',['locale'=>'unsupported_locale']);
            $editable=in_array($event['status'],['published','cancelled'],true);
            return $this->responses->json(200,['ok'=>true,'owner'=>'admin','event_id'=>$id,'locale'=>$locale,'editable'=>$editable,'revision'=>$event['lock_version'],'hash'=>CalendarInlineCopyInput::fingerprint($event),'csrf'=>$context['csrf'],
                'copy'=>$editable?CalendarInlineCopyInput::copy($event,$locale):null,'properties'=>$editable?$this->inlineProperties($context,$event,$locale):null,
                'notice'=>$editable?'':WebAdminUi::text('El evento ya no está publicado. Revísalo en Administración antes de editar en línea.', 'Ekitaldia ez dago jada argitaratuta. Berrikusi administrazio-panelean sarean editatu aurretik.')]);
        }catch(CalendarException $error){[$status,$message]=$this->failure($error);return $this->responses->json($status,['ok'=>false,'message'=>$message]);}
        catch(Throwable){return $this->responses->json(503,['ok'=>false,'message'=>WebAdminUi::text('No se pudo cargar el contenido del evento.', 'Ezin izan da ekitaldiaren edukia kargatu.')]);}
    }
    public function inline(Request $request): Response
    {
        if(!$this->policy->accepts('inline',$request))return $this->responses->json(400,['ok'=>false,'message'=>WebAdminUi::text('Solicitud no válida.', 'Eskaera baliogabea.')]);
        $context=$this->publicationGate($request,true);if($context instanceof Response)return $context;
        try{
            $locale=(string)$request->form('locale');if(!in_array($locale,$this->runtime->languages(),true))throw new CalendarException('calendar.validation',['locale'=>'unsupported_locale']);
            $field=(string)$request->form('field');
            $saved=$this->runtime->service()->patchCopy((string)$request->form('id'),$locale,$field,(string)$request->form('value'),(int)$request->form('expected_revision'),(string)$request->form('expected_hash'),$context['session'],$context['csrf']);
            $value=CalendarInlineCopyInput::copy($saved,$locale)[$field];
            $result=['ok'=>true,'owner'=>'admin','event_id'=>$saved['public_id'],'locale'=>$locale,'field'=>$field,'revision'=>$saved['lock_version'],'hash'=>CalendarInlineCopyInput::fingerprint($saved),'value'=>$value];
            if($field==='description')$result['rendered_html']=CalendarPublicText::description($value,2,CalendarPublicText::labels($locale)['event_table']??'Event data table');
            return $this->responses->json(200,$result);
        }catch(CalendarException $error){[$status,$message]=$this->failure($error);return $this->responses->json($status,['ok'=>false,'message'=>$message,'field_errors'=>$error->fieldErrors()]);}
        catch(Throwable){return $this->responses->json(503,['ok'=>false,'message'=>WebAdminUi::text('No se han confirmado los cambios. Conserva el contenido y revisa la conexión.', 'Aldaketak ez dira berretsi. Gorde edukia eta egiaztatu konexioa.')]);}
    }
    private function publicationGate(Request $request,bool $mutation=false): array|Response
    {
        $context=$this->context($request,true,$mutation);
        if ($context instanceof Response) {
            if ($context->status() === 303) {
                return $this->responses->anonymousInlineContext($request, WebAdminUi::text('Inicia sesión en Administración.', 'Hasi saioa administrazio-panelean.'));
            }
            return $this->responses->json($context->status(), ['ok' => false, 'message' => WebAdminUi::text('No tienes permiso o la sesión del formulario ha caducado.', 'Ez duzu baimenik edo inprimakiaren saioa iraungi da.')]);
        }
        if(!$this->can($context,'publish'))return $this->responses->json(403,['ok'=>false,'message'=>WebAdminUi::text('Necesitas permiso de publicación para esta acción.', 'Ekintza honetarako argitaratzeko baimena behar duzu.')]);
        return $context;
    }
    /** Private field metadata; references always remain owned by Calendar/Media. */
    private function inlineProperties(array $context,array $event,string $locale):array
    {
        $properties=['timezone'=>$event['timezone'],'recurring'=>($event['recurrence']['frequency']??'none')!=='none',
            'media_picker'=>$this->runtime->authorization()->hasCapability($context['session'],'webadmin.media.view')?$this->base().'/media/catalog':null,
            'event_url'=>$this->runtime->previewUrl($event,$locale),'directories'=>[]];
        $reference=$properties['media_picker']!==null&&is_string($event['featured_media_id']??null)?$this->runtime->featuredMediaReference($event['featured_media_id']):null;
        $properties['media_preview']=$reference===null?null:['public_id'=>$reference->publicId(),'label'=>$reference->label(),'thumbnail_url'=>$reference->thumbnailUrl()];
        foreach(['venues','organizers'] as $kind){
            $options=[['value'=>'','label'=>$locale==='eu'?'Zehaztu gabe':'Sin especificar']];
            foreach($this->runtime->repository()->directories($kind) as $item)$options[]=['value'=>$item['public_id'],'label'=>$item['localizations'][$locale]['name']??$item['name']];
            $properties['directories'][$kind]=$options;
        }
        return $properties;
    }
    private function editScreen(Request $request, bool $new): Response
    {
        if (!$this->policy->accepts($new?'new':'edit',$request) || !$new && !is_string($request->query('id'))) return $this->responses->plain(400,'Bad request');
        $context=$this->context($request,$new);
        if ($context instanceof Response) return $context;
        if ($request->method()==='HEAD' && $new) return $this->responses->html(200,'');
        try {
            $event=$new?[]:$this->runtime->repository()->event((string)$request->query('id'));
            if ($event===null) return $this->responses->plain(404,'Not found');
            if ($request->method()==='HEAD') return $this->responses->html(200,'');
            return $this->eventResponse(200,$context,$event,[], $request->query('saved')==='1'?WebAdminUi::text('Cambios guardados.', 'Aldaketak gorde dira.'):'');
        } catch (Throwable) { return $this->responses->plain(503,WebAdminUi::text('El calendario no está disponible temporalmente.', 'Egutegia ez dago erabilgarri une honetan.')); }
    }
    public function saveEvent(Request $request): Response
    {
        if (!$this->policy->accepts('saveEvent',$request)) return $this->responses->plain(400,'Bad request');
        $context=$this->context($request,true,true);
        if ($context instanceof Response) return $context;
        $input=$this->policy->input('saveEvent',$request);
        $stored=null;
        try {
            if ($request->form('end_mode')==='known' && ($input['ends_local']??'')==='') throw new CalendarException('calendar.validation',['ends_local'=>'required_end']);
            if (array_diff(array_keys($input['localizations']??[]),$this->runtime->languages())!==[]) throw new CalendarException('calendar.validation',['localizations'=>'unsupported_locale']);
            // Textarea editing is deliberately simple. An unchanged plain
            // projection must not flatten existing links/lists/formatting.
            // The service still enforces the same expected version at commit.
            if (($input['lock_version']??0)>0 && is_string($input['public_id']??null)) {
                $stored=$this->runtime->repository()->event($input['public_id']);
                if ($stored!==null && $stored['lock_version']===$input['lock_version']) {
                    $submitted=$request->form('localizations');
                    foreach ($input['localizations'] as $locale=>&$copy) {
                        $raw=is_array($submitted)?($submitted[$locale]??[]):[];
                        $original=$stored['localizations'][$locale]['description']??null;
                        if (($raw['description_format']??null)==='plain' && is_string($original)
                            && str_replace(["\r\n","\r"],"\n",(string)($raw['description']??''))===CalendarHtmlRenderer::plainDescription($original)) $copy['description']=$original;
                    }
                    unset($copy);
                }
            }
            $event=$this->runtime->service()->saveEvent($input,$context['session'],$context['csrf']);
            $redirect=$this->base().'/calendar/events/edit?'.http_build_query(['id'=>$event['public_id'],'saved'=>'1']);
            return $this->async($request) ? $this->responses->json(200,['ok'=>true,'redirect_url'=>$redirect]) : $this->responses->redirect($redirect);
        } catch (CalendarException $error) {
            [$status,$message]=$this->failure($error);
            if ($this->async($request) && in_array($status,[422,409],true)) return $this->responses->json($status,['ok'=>false,'message'=>$message,'field_errors'=>$error->fieldErrors()]);
            if ($status===403 || $status===503) return $this->responses->plain($status,$message);
            $viewInput=$input;
            if (is_string($request->form('end_mode'))) $viewInput['end_mode']=$request->form('end_mode');
            // Failed SSR saves must show the exact editing format and source,
            // not a normalized projection that flattens or double-escapes it.
            foreach ($request->form('localizations')??[] as $locale=>$raw) {
                if (!isset($viewInput['localizations'][$locale]) || !is_array($raw)) continue;
                $viewInput['localizations'][$locale]['description']=(string)($raw['description']??'');
                $viewInput['localizations'][$locale]['description_format']=$raw['description_format']??'html';
            }
            if ($stored!==null) { $viewInput['first_published_at']=$stored['first_published_at']; $viewInput['exceptions']=$stored['exceptions']; }
            return $this->eventResponse($status,$context,$viewInput,$error->fieldErrors(),$message);
        } catch (Throwable) { return $this->responses->plain(503,WebAdminUi::text('No se pudieron guardar los cambios. Inténtalo de nuevo.', 'Ezin izan dira aldaketak gorde. Saiatu berriro.')); }
    }
    public function saveDirectory(Request $request): Response
    {
        if (!$this->policy->accepts('saveDirectory',$request) || !in_array($request->form('kind'),['categories','organizers','venues'],true)) return $this->responses->plain(400,'Bad request');
        $context=$this->context($request,true,true);
        if ($context instanceof Response) return $context;
        $kind=(string)$request->form('kind'); $input=$this->policy->input('saveDirectory',$request);
        try {
            if (array_diff(array_keys($input['localizations']??[]),$this->runtime->languages())!==[]) throw new CalendarException('calendar.validation',['localizations'=>'unsupported_locale']);
            $item=$this->runtime->service()->saveDirectory($kind,$input,$context['session'],$context['csrf']);
            if ($this->async($request)) return $this->responses->json(200,['ok'=>true,'kind'=>$kind,'directory'=>$item]);
            return $this->responses->redirect($this->base().'/calendar?'.http_build_query(['tab'=>$kind,'id'=>$item['public_id'],'saved'=>'1']));
        } catch (CalendarException $error) {
            [$status,$message]=$this->failure($error);
            if ($this->async($request)) return $this->responses->json($status,['ok'=>false,'message'=>$message,'field_errors'=>$error->fieldErrors()]);
            if ($status===403 || $status===503) return $this->responses->plain($status,$message);
            return $this->responses->html($status,$this->renderer->index($this->base(),$context['csrf'],[],$this->directories(),$kind,'',1,false,true,$this->shell($context),$input,$error->fieldErrors(),$message,$this->runtime->languages(), daysReady: $this->runtime->daysReady));
        } catch (Throwable) { return $this->responses->plain(503,WebAdminUi::text('No se pudieron guardar los cambios.', 'Ezin izan dira aldaketak gorde.')); }
    }
    public function saveException(Request $request): Response
    {
        if (!$this->policy->accepts('saveException',$request)) return $this->responses->plain(400,'Bad request');
        $context=$this->context($request,true,true);
        if ($context instanceof Response) return $context;
        $input=$this->policy->input('saveException',$request);
        try {
            if (($input['action']??null)==='move' && $request->form('end_mode')==='known' && ($input['ends_local']??'')==='') throw new CalendarException('calendar.validation',['ends_local'=>'required_end']);
            $this->runtime->service()->saveException($input,$context['session'],$context['csrf']);
            return $this->responses->redirect($this->base().'/calendar/events/edit?'.http_build_query(['id'=>$input['event_public_id'],'saved'=>'1']));
        } catch (CalendarException $error) {
            [$status,$message]=$this->failure($error);
            if ($status===403 || $status===503) return $this->responses->plain($status,$message);
            $event=$this->runtime->repository()->event((string)($input['event_public_id']??''));
            if (is_string($request->form('end_mode'))) $input['end_mode']=$request->form('end_mode');
            return $event===null ? $this->responses->plain(404,'Not found') : $this->eventResponse($status,$context,$event,$error->fieldErrors(),$message,$input);
        } catch (Throwable) { return $this->responses->plain(503,WebAdminUi::text('No se pudo guardar la excepción.', 'Ezin izan da salbuespena gorde.')); }
    }
    private function context(Request $request, bool $manage=false, bool $mutation=false): array|Response
    {
        $sid=$request->cookie($this->runtime->config()->cookieName());
        if (!is_string($sid)) return $this->responses->redirect($this->base().'/login');
        $auth=$this->runtime->authorization();
        if (!$auth->mayAccessWebAdmin($sid)) return $this->responses->redirect($this->base().'/login');
        if (!$auth->hasCapability($sid,'webadmin.calendar.view') || $manage && !$auth->hasCapability($sid,'webadmin.calendar.manage')) return $this->responses->plain(403,WebAdminUi::text('No tienes permiso para esta acción.', 'Ez duzu ekintza hau egiteko baimenik.'));
        // HEAD is a read gate: no session refresh, CSRF creation or content mutation.
        if ($request->method()==='HEAD') return ['session'=>$sid,'csrf'=>''];
        if ($this->runtime->authentication()->resolveAuthenticatedSession($sid)===null) return $this->responses->redirect($this->base().'/login');
        $csrf=$this->runtime->authentication()->authenticatedCsrfToken($sid)?->csrfToken();
        if (!is_string($csrf)) return $this->responses->redirect($this->base().'/login');
        if ($mutation && !ConstantTime::equals($csrf,(string)$request->form('csrf'))) return $this->responses->plain(403,WebAdminUi::text('La sesión del formulario ha caducado. Recarga la página.', 'Inprimakiaren saioa iraungi da. Kargatu orria berriro.'));
        return ['session'=>$sid,'csrf'=>$csrf];
    }
    private function eventResponse(int $status, array $context, array $event, array $errors=[], string $message='', array $exceptionInput=[]): Response
    {
        $previews=[];
        foreach ($this->runtime->languages() as $locale) $previews[$locale]=$this->runtime->previewUrl($event,$locale);
        $mediaView=$this->runtime->authorization()->hasCapability($context['session'],'webadmin.media.view');
        $featuredMedia=$mediaView && is_string($event['featured_media_id']??null)
            ? $this->runtime->featuredMediaReference($event['featured_media_id']) : null;
        return $this->responses->html($status,$this->renderer->event($this->base(),$context['csrf'],$event,$this->directories(),$this->runtime->languages(),$this->runtime->timezone(),$this->can($context,'manage'),$this->can($context,'publish'),$mediaView,$this->runtime->authorization()->hasCapability($context['session'],'webadmin.media.upload'),$this->shell($context),$errors,$message,$previews,$exceptionInput,$featuredMedia,$status<400 && $message!=='' && $errors===[], daysReady: $this->runtime->daysReady));
    }
    private function directories(): array { $result=[]; foreach (['categories','organizers','venues'] as $kind) $result[$kind]=$this->runtime->repository()->directories($kind); return $result; }
    private function shell(array $context): WebAdminShellContext
    {
        return (new WebAdminShellContextFactory($this->base(),$this->runtime->authorization(),$this->runtime->navigation()))->create($context['session'],$context['csrf'],$this->base().'/calendar',assets:new WebAdminPageAssets(
            ['/assets/modules/webadmin/webadmin-calendar.css',WebAdminMediaPickerHtmlRenderer::STYLESHEET_PATH],
            [WebAdminMediaPickerHtmlRenderer::SCRIPT_PATH,'/assets/modules/webadmin/webadmin-calendar.js'], revision: 4));
    }
    private function failure(CalendarException $error): array
    {
        if ($error->errorCode()==='calendar.validation' && ($error->fieldErrors()['all_day']??null)==='incompatible_exception') {
            return [422,WebAdminUi::text('Revisa las excepciones movidas antes de convertir la serie en un evento de día completo: necesitan final conocido, posterior al inicio y fechas a medianoche. Los datos introducidos se han conservado.', 'Berrikusi lekuz aldatutako salbuespenak ekitaldia egun osokoa bihurtu aurretik. Hasieraren ondorengo amaiera ezaguna behar dute, gauerdian. Sartutako datuak mantendu dira.')];
        }
        if ($error->errorCode()==='calendar.validation' && ($error->fieldErrors()['ends_local']??null)==='required_end') {
            return [422,WebAdminUi::text('Indica el final conocido o selecciona que no se conoce. Los eventos de día completo necesitan una fecha final. Los datos introducidos se han conservado.', 'Adierazi amaiera edo aukeratu ezezaguna dela. Egun osoko ekitaldiek amaiera-data behar dute. Sartutako datuak mantendu dira.')];
        }
        if ($error->errorCode()==='calendar.validation' && ($error->fieldErrors()['ends_local']??null)==='invalid_interval') {
            return [422,WebAdminUi::text('El final no puede ser anterior al inicio y la duración máxima es de 367 días. Los datos introducidos se han conservado.', 'Amaiera ezin da hasiera baino lehenagokoa izan. Gehieneko iraupena 367 egunekoa da. Sartutako datuak mantendu dira.')];
        }
        if ($error->errorCode()==='calendar.validation' && ($error->fieldErrors()['ends_local']??null)==='all_day_zero_interval') {
            return [422,WebAdminUi::text('Un evento de día completo debe terminar como mínimo al día siguiente. Los datos introducidos se han conservado.', 'Egun osoko ekitaldia gutxienez hurrengo egunean amaitu behar da. Sartutako datuak mantendu dira.')];
        }
        return match ($error->errorCode()) {
            'calendar.validation'=>[422,WebAdminUi::text('Revisa los campos indicados. Los datos introducidos se han conservado.', 'Berrikusi adierazitako eremuak. Sartutako datuak mantendu dira.')],
            'calendar.conflict'=>[409,WebAdminUi::text('Otro guardado ha cambiado este registro. Conserva tus cambios y recarga la versión guardada antes de volver a guardar.', 'Erregistro hau beste saio batean aldatu da. Gorde zure aldaketak eta kargatu gordetako bertsioa berriro gorde aurretik.')],
            'calendar.unauthorized'=>[403,WebAdminUi::text('No tienes permiso para guardar estos cambios.', 'Ez duzu aldaketa hauek gordetzeko baimenik.')],
            'calendar.not_found'=>[404,WebAdminUi::text('El registro ya no está disponible.', 'Erregistroa ez dago jada erabilgarri.')],
            'calendar.inline_unpublished'=>[409,WebAdminUi::text('El evento ya no está publicado. Revísalo en Administración antes de editar en línea.', 'Ekitaldia ez dago jada argitaratuta. Berrikusi administrazio-panelean sarean editatu aurretik.')],
            default=>[503,WebAdminUi::text('El calendario no está disponible temporalmente. No se han confirmado los cambios.', 'Egutegia ez dago erabilgarri une honetan. Aldaketak ez dira berretsi.')],
        };
    }
    private function can(array $context,string $suffix): bool { return $this->runtime->authorization()->hasCapability($context['session'],'webadmin.calendar.'.$suffix); }
    private function base(): string { return $this->runtime->config()->basePath(); }
    private function async(Request $request): bool { return $request->header('X-LiquidStack-Calendar')==='async' && str_contains(strtolower((string)$request->header('Accept')),'application/json'); }
}
