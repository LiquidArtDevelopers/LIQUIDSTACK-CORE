<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Http;

use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;
use App\Core\WebAdmin\Media\Http\WebAdminMediaPickerHtmlRenderer;
use App\Core\WebAdmin\Media\MediaPickerReference;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;

/** Project-independent Calendar screens composed inside the native admin shell. */
final class CalendarHtmlRenderer
{
    private const LABELS = ['events'=>'Eventos','categories'=>'Categorías','organizers'=>'Organizadores','venues'=>'Lugares'];
    private const NEW_ITEM = ['categories'=>'Nueva categoría','organizers'=>'Nuevo organizador','venues'=>'Nuevo lugar'];
    private const ITEM = ['categories'=>'categoría','organizers'=>'organizador','venues'=>'lugar'];
    private array $fieldErrors=[];
    public function __construct(private readonly WebAdminShellRenderer $shell = new WebAdminShellRenderer()) {}

    public function index(string $base, string $csrf, array $events, array $directories, string $tab, string $search, int $page, bool $hasNext, bool $manage, WebAdminShellContext $shell, ?array $directory = null, array $errors = [], string $message = '', array $languages = ['es'], bool $saved = false, bool $daysReady = false): string
    {
        $this->fieldErrors = $errors;
        $html = $this->start($base, 'Calendario', $tab, $daysReady) . $this->message($message, $errors, $saved);
        if ($tab === 'events') {
            $html .= '<section class="calendarAdmin-panel calendarAdmin-events" aria-labelledby="calendar-events-title">'
                . '<div class="calendarAdmin-sectionHeading"><div><h2 id="calendar-events-title">Eventos</h2>'
                . '</div>'
                . '<span class="calendarAdmin-count">'.count($events).' en esta página</span></div>'
                . '<form class="calendarAdmin-toolbar calendarAdmin-search" method="get" action="'.$this->e($base.'/calendar').'">'
                . '<label for="calendar-event-search">Buscar eventos<input id="calendar-event-search" type="search" name="q" maxlength="200" placeholder="Busca por título" value="'.$this->e($search).'"></label>'
                . '<button class="webadminAction webadminAction--secondary" type="submit">Buscar</button>'
                . ($search !== '' ? '<a class="webadminAction webadminAction--compact" href="'.$this->e($base.'/calendar').'">Limpiar búsqueda</a>' : '')
                . ($manage ? '<a class="webadminAction webadminAction--primary" href="'.$this->e($base.'/calendar/events/new').'">Nuevo evento</a>' : '')
                . '</form>';
            if ($events === []) {
                $html .= '<p class="calendarAdmin-empty">'
                    . ($search !== '' ? 'No hay eventos que coincidan con tu búsqueda.'
                        : ($page > 1 ? 'No hay eventos en esta página.' : 'Todavía no hay eventos.'))
                    . '</p>';
            } else {
                $html .= '<div class="calendarAdmin-list"><table><caption class="calendarAdmin-visuallyHidden">Eventos del calendario, hora local y estado editorial</caption>'
                    . '<thead><tr><th scope="col">Evento</th><th scope="col">Cuándo</th><th scope="col">Estado</th><th scope="col">Acciones</th></tr></thead><tbody>';
                foreach ($events as $event) {
                    $copies = $event['localizations'] ?? [];
                    $copy = $copies['es'] ?? reset($copies) ?: [];
                    $href = $this->e($base.'/calendar/events/edit?id='.($event['public_id'] ?? ''));
                    $status = in_array($event['status'] ?? '', ['draft','published','cancelled','archived'], true) ? $event['status'] : 'draft';
                    $html .= '<tr><td><a class="calendarAdmin-eventTitle" href="'.$href.'">'.$this->e($copy['title'] ?? 'Evento sin título').'</a>'
                        . '<span class="calendarAdmin-eventMeta">'.(!empty($event['all_day']) ? 'Todo el día' : 'Con horario')
                        . (($event['recurrence']['frequency'] ?? 'none') !== 'none' ? ' &middot; Serie recurrente' : '').'</span></td>'
                        . '<td><span class="calendarAdmin-date">'.$this->e($this->dateLabel((string)($event['starts_local'] ?? ''), !empty($event['all_day']))).'</span>'
                        . '<span class="calendarAdmin-eventMeta">'.$this->e($event['timezone'] ?? '').'</span></td>'
                        . '<td><span class="calendarAdmin-badge calendarAdmin-badge--'.$status.'">'.$this->e($this->statusLabel($status)).'</span></td>'
                        . '<td><a class="webadminAction webadminAction--compact" href="'.$href.'">'
                        . ($manage ? 'Editar evento' : 'Ver evento')
                        . '<span class="calendarAdmin-visuallyHidden"> '.$this->e($copy['title'] ?? 'Evento sin título').'</span></a></td></tr>';
                }
                $html .= '</tbody></table></div>';
            }
            if ($page > 1 || $hasNext) {
                $html .= '<nav class="calendarAdmin-pagination" aria-label="Paginación de eventos">';
                if ($page > 1) $html .= '<a class="webadminAction" href="'.$this->e($base.'/calendar?'.http_build_query(['q'=>$search,'page'=>$page-1])).'">&larr; Anterior</a>';
                $html .= '<span aria-current="page">Página '.$page.'</span>';
                if ($hasNext) $html .= '<a class="webadminAction" href="'.$this->e($base.'/calendar?'.http_build_query(['q'=>$search,'page'=>$page+1])).'">Siguiente &rarr;</a>';
                $html .= '</nav>';
            }
            $html .= '</section>';
        } else {
            $editing = !empty($directory['lock_version']);
            $inline = $manage && ($editing || $errors !== []);
            $title = $editing ? 'Editar '.self::ITEM[$tab] : self::NEW_ITEM[$tab];
            $editor = $manage ? $this->directoryForm($base, $csrf, $tab, $directory ?? [], $errors, $languages) : '';
            $html .= '<div class="calendarAdmin-directories'.($inline ? ' calendarAdmin-directories--editing' : '').'">'
                . '<section class="calendarAdmin-panel" aria-labelledby="calendar-directory-title">'
                . '<div class="calendarAdmin-sectionHeading"><h2 id="calendar-directory-title">'.$this->e(self::LABELS[$tab]).'</h2>';
            if ($manage && !$inline) {
                $html .= '<details data-webadmin-dialog><summary class="webadminAction webadminAction--primary">'
                    . $title.'</summary><div data-webadmin-dialog-body><h2>'.$title.'</h2>'.$editor.'</div></details>';
            }
            $html .= '</div>';
            if (($directories[$tab] ?? []) === []) {
                $html .= '<p class="calendarAdmin-empty">Todavía no hay '.strtolower(self::LABELS[$tab]).'.</p>';
            } else {
                $html .= '<ul class="calendarAdmin-directoryList" role="list">';
                foreach ($directories[$tab] as $item) {
                    $color = $tab === 'categories' && preg_match('/^#[0-9a-fA-F]{6}$/D', (string)($item['color'] ?? '')) === 1
                        ? '<svg class="calendarAdmin-categoryColor" viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="7" fill="'.$this->e($item['color']).'" /></svg>' : '';
                    $name = $this->e($item['name']);
                    $html .= '<li>'.$color.'<span>'.$name.'</span>';
                    if ($manage) {
                        $html .= '<a class="webadminAction webadminAction--compact" href="'
                            . $this->e($base.'/calendar?'.http_build_query(['tab'=>$tab,'id'=>$item['public_id']]))
                            . '#calendar-directory-editor" aria-label="Editar '.$name.'">Editar</a>';
                    }
                    $html .= '</li>';
                }
                $html .= '</ul>';
            }
            $html .= '</section>';
            if ($inline) {
                $html .= '<section class="calendarAdmin-panel calendarAdmin-directoryEditor" id="calendar-directory-editor" tabindex="-1">'
                    . '<div class="calendarAdmin-sectionHeading"><h2>'.$title.'</h2>'
                    . '<a class="webadminAction webadminAction--compact" href="'.$this->e($base.'/calendar?tab='.$tab).'">Cancelar</a></div>'
                    . $editor.'</section>';
            }
            $html .= '</div>';
        }
        return $this->shell->render('Calendario', $html.'</div>', $shell);
    }

    public function days(string $base, string $csrf, array $workspace, array $languages, WebAdminShellContext $shell): string
    {
        $html = $this->start($base, 'Calendario', 'days', true)
            . (new CalendarDaysHtmlRenderer())->render($base, $csrf, $workspace, $languages);
        return $this->shell->render('Jornadas del calendario', $html.'</div>', $shell);
    }

    public function event(string $base, string $csrf, array $event, array $directories, array $languages, string $timezone, bool $manage, bool $publish, bool $mediaView, bool $mediaUpload, WebAdminShellContext $shell, array $errors = [], string $message = '', array $previews = [], array $exceptionInput = [], ?MediaPickerReference $featuredMedia = null, bool $saved = false, bool $daysReady = false): string
    {
        $this->fieldErrors = $exceptionInput === [] ? $errors : [];
        $event = array_replace(['public_id'=>(new RandomUuidV4Generator())->generateV4(),'lock_version'=>0,'status'=>'draft','timezone'=>$timezone,'starts_local'=>'','ends_local'=>'','all_day'=>false,'category_ids'=>[],'localizations'=>[],'recurrence'=>['frequency'=>'none','interval'=>1,'weekdays'=>[],'until'=>null,'count'=>null]], $event);
        $publicationReadOnly = $manage && in_array($event['status'], ['published','cancelled'], true) && !$publish;
        if ($publicationReadOnly) $manage = false;
        $html = $this->start($base, $event['lock_version'] ? ($manage?'Editar evento':'Consultar evento') : 'Nuevo evento', 'events', $daysReady) . $this->message($message, $errors, $saved);
        if ($publicationReadOnly) $html .= '<p class="calendarAdmin-readOnly" role="status">Este evento está publicado o cancelado. Necesitas permiso de publicación para modificarlo; puedes consultar sus datos.</p>';
        $status = in_array($event['status'], ['draft','published','cancelled','archived'], true) ? $event['status'] : 'draft';
        $html .= '<div class="calendarAdmin-editorContext"><a class="webadminAction webadminAction--compact" href="'.$this->e($base.'/calendar').'">&larr; Volver a eventos</a>'
            . '<span class="calendarAdmin-badge calendarAdmin-badge--'.$status.'">'.($event['lock_version']?'Guardado: ':'').$this->e($this->statusLabel($status)).'</span></div>'
            . '<form id="calendar-event-form" method="post" action="'.$this->e($base.'/calendar/events/save').'" data-calendar-event-form>'
            . $this->hidden('csrf',$csrf).$this->hidden('public_id',$event['public_id']).$this->hidden('lock_version',$event['lock_version'])
            . '<p class="calendarAdmin-eventStatus" id="calendar-event-form-status" role="status" aria-live="polite" tabindex="-1" data-calendar-event-status></p>'
            . '<fieldset'.($manage?'':' disabled').'><legend class="calendarAdmin-visuallyHidden">Datos del evento</legend>'
            . '<div class="calendarAdmin-editorLayout"><div class="calendarAdmin-editorMain">'
            . '<section class="calendarAdmin-panel calendarAdmin-copyPanel" aria-labelledby="calendar-content-title"><div class="calendarAdmin-sectionHeading"><div>'
            . '<p class="calendarAdmin-step">01 &middot; Contenido</p><h2 id="calendar-content-title">Cuenta qué va a pasar</h2>'
            . '<p class="calendarAdmin-help">Añade el título y la descripción. Puedes preparar cada idioma por separado.</p></div></div>';
        foreach ($languages as $position => $locale) $html .= $this->localePanel($locale, $event['localizations'][$locale] ?? [], $position === 0, !empty($event['first_published_at']));
        $html .= '</section><fieldset class="calendarAdmin-panel calendarAdmin-schedule"><legend>Fecha y horario</legend>'
            . '<p class="calendarAdmin-step">02 &middot; Cuándo</p><p class="calendarAdmin-help">Las horas se interpretan en la zona horaria indicada para este evento.</p>'
            . '<div class="calendarAdmin-editorGrid">'.$this->field('starts_local','Inicio (hora local)',$event['starts_local'],'datetime-local',' required')
            . '<label class="calendarAdmin-check"><input type="checkbox" name="all_day" value="1"'.$this->errorAttributes('all_day').(!empty($event['all_day'])?' checked':'').'><span>Todo el día<small>Sin horas en el calendario público</small></span></label>'
            . $this->endControl($event).'</div>'
            . '<p class="calendarAdmin-help">El final puede coincidir con el inicio en un evento puntual. Si no se conoce, selecciona &laquo;No se conoce el final&raquo;. Para un evento de día completo, indica el final del último día a las 00:00 del día siguiente.</p>'
            . '<details class="calendarAdmin-timezone"'.($this->hasErrors('timezone')?' open':'').'><summary>Zona horaria <span>'.$this->e($event['timezone'] ?: 'Se propondrá la del navegador').'</span></summary>'
            . $this->field('timezone','Zona horaria IANA',$event['timezone'],'text',' required maxlength="100" list="calendar-timezones"').'</details></fieldset>';
        $recurrence = is_array($event['recurrence']) ? $event['recurrence'] : [];
        $repeated = ($recurrence['frequency'] ?? 'none') !== 'none';
        $html .= '<details class="calendarAdmin-recurrencePanel"'.($repeated || $this->hasErrors('recurrence')?' open':'').'>'
            . '<summary><span><strong>Repetición de la serie</strong><small>'.($repeated?'Este evento se repite en varias fechas':'Evento puntual. Abre esta opción si se repite.').'</small></span><span aria-hidden="true">&plus;</span></summary>'
            . '<fieldset class="calendarAdmin-recurrence"'.$this->errorAttributes('recurrence').'><legend>Configurar repetición</legend><label>Frecuencia<select name="recurrence[frequency]"'.$this->errorAttributes('recurrence[frequency]').'>';
        foreach (['none'=>'No se repite','daily'=>'Diaria','weekly'=>'Semanal','monthly'=>'Mensual','yearly'=>'Anual'] as $frequency=>$label) $html .= '<option value="'.$frequency.'"'.(($recurrence['frequency']??'none')===$frequency?' selected':'').'>'.$label.'</option>';
        $html .= '</select></label><div data-calendar-recurrence-options>'.$this->field('recurrence[interval]','Cada (intervalo)',$recurrence['interval']??1,'number',' min="1" max="52"').'<div data-calendar-weekdays><span>Días de la semana</span>';
        foreach ([1=>'Lunes',2=>'Martes',3=>'Miércoles',4=>'Jueves',5=>'Viernes',6=>'Sábado',7=>'Domingo'] as $day=>$label) $html .= '<label><input type="checkbox" name="recurrence[weekdays][]" value="'.$day.'"'.(in_array($day,$recurrence['weekdays']??[],true)?' checked':'').'>'.$label.'</label>';
        $html .= '</div><div class="calendarAdmin-editorGrid">'.$this->field('recurrence[until]','Hasta (fecha)',$recurrence['until']??'','date').$this->field('recurrence[count]','Número de ocurrencias',$recurrence['count']??'','number',' min="1" max="500"').'</div><p class="calendarAdmin-help">Utiliza fecha de fin o número de ocurrencias, según la repetición deseada.</p></div></fieldset></details></div>'
            . '<div class="calendarAdmin-editorSide"><fieldset class="calendarAdmin-panel calendarAdmin-publication"><legend>Publicación</legend><p class="calendarAdmin-help">Prepara el evento como borrador y publícalo cuando esté listo.</p>'
            . '<div class="calendarAdmin-field"><label for="calendar-status">Estado al guardar</label><select id="calendar-status" name="status"'.$this->errorAttributes('status').'>';
        foreach (['draft','published','cancelled','archived'] as $entryStatus) $html .= '<option value="'.$entryStatus.'"'.($event['status']===$entryStatus?' selected':'').(in_array($entryStatus,['published','cancelled'],true)&&!$publish?' disabled':'').'>'.$this->statusLabel($entryStatus).'</option>';
        $html .= '</select></div>';
        foreach ($previews as $locale=>$url) if (is_string($url)) $html .= '<a class="webadminAction webadminAction--compact" href="'.$this->e($url).'" target="_blank" rel="noopener">Ver evento público '.$this->e(strtoupper($locale)).' <span aria-hidden="true">&nearr;</span></a>';
        $html .= '</fieldset>';
        $selectedMedia = is_string($event['featured_media_id'] ?? null) && $event['featured_media_id'] !== '';
        if (!$mediaView || !$selectedMedia || $featuredMedia?->publicId() !== $event['featured_media_id']) $featuredMedia = null;
        $thumbnail = $featuredMedia?->thumbnailUrl();
        $html .= '<fieldset class="calendarAdmin-panel calendarAdmin-cover"><legend>Imagen destacada</legend>'.$this->hidden('featured_media_id',$event['featured_media_id']??'')
            . '<div class="calendarAdmin-coverPreview" data-calendar-media-preview>'.($thumbnail!==null?'<img src="'.$this->e($thumbnail).'" alt="'.$this->e($event['featured_alt']??'').'"><p>Imagen seleccionada</p>':($selectedMedia?'<p>Imagen seleccionada. Vista previa no disponible.</p>':'<span aria-hidden="true">&plus;</span><p>Una imagen para presentar el evento</p>')).'</div>'
            . '<div class="calendarAdmin-mediaActions">'.($mediaView?'<button type="button" class="webadminAction" data-calendar-media-open>'.($selectedMedia?'Cambiar imagen':'Elegir imagen de la biblioteca').'</button>':'<p class="calendarAdmin-help">Solicita permiso para acceder a la biblioteca de medios.</p>')
            . '<button type="button" class="webadminAction webadminAction--danger" data-calendar-media-clear>Quitar imagen</button></div>'
            . $this->field('featured_alt','Descripción de la imagen',$event['featured_alt']??'','text',' maxlength="300"')
            . '<p class="calendarAdmin-help">Describe lo que aparece en la foto para que sea accesible.</p></fieldset>'
            . '<fieldset class="calendarAdmin-panel calendarAdmin-classification"><legend>Categorías</legend>'
            . '<p class="calendarAdmin-help">Permiten mostrar este evento en los calendarios de cada sección.</p>'
            . $this->select('category_ids[]','Categorías del evento',$directories['categories']??[],$event['category_ids']??[],true)
            . '<button type="button" class="webadminAction webadminAction--compact" data-calendar-directory-open="categories">Añadir categoría</button></fieldset>'
            . '<fieldset class="calendarAdmin-panel calendarAdmin-location"><legend>Lugar y organización</legend>'
            . $this->select('venue_id','Lugar',$directories['venues']??[],$event['venue_id']??null)
            . '<button type="button" class="webadminAction webadminAction--compact" data-calendar-directory-open="venues">Añadir lugar</button>'
            . $this->select('organizer_id','Organizador',$directories['organizers']??[],$event['organizer_id']??null)
            . '<button type="button" class="webadminAction webadminAction--compact" data-calendar-directory-open="organizers">Añadir organizador</button>'
            . '<p class="calendarAdmin-help">Los lugares y organizadores guardados se reutilizan en otros eventos.</p>'
            . '<details class="calendarAdmin-contact"'.($this->hasErrors('phone') || $this->hasErrors('website')?' open':'').'><summary>Contacto del evento <span>Opcional</span></summary>'
            . $this->field('phone','Teléfono del evento',$event['phone']??'','tel',' maxlength="80"')
            . $this->field('website','Web del evento',$event['website']??'','url',' maxlength="2048"').'</details></fieldset></div></div>';
        if ($manage) $html .= '<div class="calendarAdmin-saveBar"><div><strong data-calendar-dirty-status>'.($event['lock_version']?'Sin cambios pendientes':'Evento nuevo &middot; aún no guardado').'</strong><p class="calendarAdmin-help">El estado seleccionado se aplica al guardar.</p></div><button class="webadminAction webadminAction--primary" type="submit">Guardar evento</button></div>';
        $html .= '</fieldset></form><datalist id="calendar-timezones">';
        foreach (\DateTimeZone::listIdentifiers() as $zone) $html .= '<option value="'.$this->e($zone).'"></option>';
        $html .= '</datalist>';
        if ($event['lock_version'] && $manage) $html .= $this->exceptions($base, $csrf, $event, $exceptionInput, $errors);
        if ($manage) foreach (['categories','organizers','venues'] as $kind) $html .= '<dialog aria-labelledby="calendar-directory-title-'.$kind.'" data-calendar-directory-dialog="'.$kind.'"><h2 id="calendar-directory-title-'.$kind.'">'.$this->e(self::NEW_ITEM[$kind]).'</h2>'.$this->directoryForm($base,$csrf,$kind,[],[],$languages).'<button type="button" class="webadminAction" data-calendar-directory-close>Cerrar</button></dialog>';
        if ($manage && $mediaView) $html .= (new WebAdminMediaPickerHtmlRenderer())->dialog($base,$csrf,'calendar-event-form',$featuredMedia===null?[]:[$featuredMedia],$mediaUpload);
        return $this->shell->render('Calendario', $html.'</div>', $shell);
    }

    private function localePanel(string $locale, array $copy, bool $primary, bool $published): string
    {
        $language = ['es'=>'Castellano','eu'=>'Euskera','en'=>'English'][$locale] ?? strtoupper($locale);
        $description = (string)($copy['description'] ?? '');
        $format = $copy['description_format'] ?? (
            $description === strip_tags($description)
            || CalendarRequestPolicy::encodePlainText(self::plainDescription($description)) === $description
                ? 'plain' : 'html'
        );
        $htmlFormat = $format === 'html';
        $html = '<details class="calendarAdmin-locale" data-calendar-locale-panel="'.$this->e($locale).'"'.($primary || $this->hasErrors('localizations.'.$locale)?' open':'').'>'
            . '<summary><span><strong>'.$this->e($language).'</strong><small>'.(!empty($copy['title'])?'Contenido preparado':'Sin contenido todavía').'</small></span><span class="calendarAdmin-localeCode">'.$this->e(strtoupper($locale)).'</span></summary>'
            . '<div class="calendarAdmin-localeBody"><p class="calendarAdmin-help">Un idioma vacío no crea una traducción.</p>'
            . $this->field('localizations['.$locale.'][title]','Título',$copy['title']??'','text',' maxlength="200"')
            . $this->textarea('localizations['.$locale.'][description]','Descripción',$htmlFormat || isset($copy['description_format']) ? $description : self::plainDescription($description))
            . '<details class="calendarAdmin-advanced"'.($this->hasErrors('localizations.'.$locale.'.slug') || $this->hasErrors('localizations.'.$locale.'.description_format')?' open':'').'><summary>Dirección y formato <span>Opciones avanzadas</span></summary>'
            . $this->field('localizations['.$locale.'][slug]','Dirección amigable',$copy['slug']??'','text',' maxlength="180"'.($published && $copy!==[]?' readonly':''))
            . '<p class="calendarAdmin-help">Se propone desde el título al crear el evento. Una dirección publicada se conserva.</p>'
            . '<div class="calendarAdmin-field"><label>Formato de la descripción<select name="'.$this->e('localizations['.$locale.'][description_format]').'"'.$this->errorAttributes('localizations['.$locale.'][description_format]').'><option value="plain"'.(!$htmlFormat?' selected':'').'>Texto sencillo</option><option value="html"'.($htmlFormat?' selected':'').'>HTML</option></select></label></div>'
            . '<p class="calendarAdmin-help">Texto sencillo convierte los saltos de línea en párrafos. HTML permite editar código de párrafos, enlaces, listas y tablas. El selector interpreta el contenido escrito; no lo convierte. Sólo se acepta un fragmento sin estilos, scripts, imágenes ni iframes. La imagen destacada se elige en la biblioteca.</p>'
            . '</details></div></details>';
        return $html;
    }

    private function hasErrors(string $prefix): bool
    {
        foreach (array_keys($this->fieldErrors) as $field) if ($field === $prefix || str_starts_with((string)$field, $prefix.'.')) return true;
        return false;
    }

    private function dateLabel(string $local, bool $allDay): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/', $local, $parts) !== 1) return $local;
        return $parts[3].'/'.$parts[2].'/'.$parts[1].($allDay?'':' · '.$parts[4].':'.$parts[5]);
    }

    private function exceptions(string $base, string $csrf, array $event, array $input, array $errors): string
    {
        $html = '<section class="calendarAdmin-exception"><h2>Excepciones de la serie</h2><p>Cancela o mueve una sola fecha sin modificar el resto de la serie.</p>';
        $matched = false;
        foreach ($event['exceptions'] ?? [] as $position=>$exception) {
            $editing = ($input['occurrence_key'] ?? null) === $exception['occurrence_key'];
            $values = $editing ? array_replace($exception, $input) : $exception;
            $matched = $matched || $editing;
            $this->fieldErrors = $editing ? $errors : [];
            $allDay = !empty($event['all_day']);
            $change = match ($exception['action']) {
                'move' => 'Traslado al '.$this->dateLabel($exception['starts_local'], $allDay),
                'restore' => 'Fecha original restaurada',
                default => 'Cancelación',
            };
            $html .= '<details'.($editing?' open':'').'><summary><span>'
                .$this->e($this->dateLabel($exception['occurrence_key'], $allDay))
                .' <strong>'.$this->e($change).'</strong></span><span>Editar excepción</span></summary>'
                .$this->exceptionForm($base, $csrf, $event, $values, 'exception-'.$position.'-', true).'</details>';
        }
        $this->fieldErrors=$matched?[]:$errors;
        return $html.'<h3>Nueva excepción</h3>'.$this->exceptionForm($base,$csrf,$event,$matched?[]:$input,'new-exception-',false).'</section>';
    }
    private function exceptionForm(string $base,string $csrf,array $event,array $input,string $prefix,bool $existing): string
    {
        return '<form method="post"'.(!empty($event['all_day'])?' data-calendar-all-day':'').' action="'.$this->e($base.'/calendar/exceptions/save').'">'.$this->hidden('csrf',$csrf).$this->hidden('event_public_id',$event['public_id']).$this->hidden('lock_version',$input['lock_version']??0)
            .$this->field('occurrence_key','Inicio original de la ocurrencia (hora local)',$input['occurrence_key']??'','datetime-local',' required'.($existing?' readonly':''),$prefix)
            .'<label>Acción<select name="action"><option value="cancel">Cancelar esta ocurrencia</option><option value="move"'.(($input['action']??'')==='move'?' selected':'').'>Mover esta ocurrencia</option>'
            .($existing ? '<option value="restore"'.(($input['action']??'')==='restore'?' selected':'').'>Restaurar la fecha original</option>' : '')
            .'</select></label>'
            .$this->field('starts_local','Nuevo inicio si se mueve',$input['starts_local']??'','datetime-local','',$prefix).$this->endControl($input,'Nuevo final si se mueve',$prefix).'<button type="submit">Guardar excepción</button></form>';
    }
    private function endControl(array $input,string $label='Final (hora local)',string $prefix=''): string
    {
        $mode=$input['end_mode']??(array_key_exists('ends_local',$input)&&$input['ends_local']===null?'unknown':'known');
        $id='calendar-'.$prefix.'end-mode';
        return '<div class="calendarAdmin-field"><label for="'.$this->e($id).'">Final del evento</label><select id="'.$this->e($id).'" name="end_mode" data-calendar-end-mode><option value="known"'.($mode==='known'?' selected':'').'>Se conoce el final</option><option value="unknown"'.($mode==='unknown'?' selected':'').'>No se conoce el final</option></select></div>'
            .$this->field('ends_local',$label,$input['ends_local']??'','datetime-local','',$prefix);
    }
    private function directoryForm(string $base, string $csrf, string $kind, array $item, array $errors = [], array $languages = ['es']): string
    {
        $item = array_replace(['public_id'=>(new RandomUuidV4Generator())->generateV4(),'lock_version'=>0,'name'=>''], $item);
        $html = '<form method="post" action="'.$this->e($base.'/calendar/directories/save').'" data-calendar-directory-form data-calendar-directory-mode="'.($item['lock_version']?'edit':'create').'">'.$this->hidden('csrf',$csrf).$this->hidden('kind',$kind).$this->hidden('public_id',$item['public_id']).$this->hidden('lock_version',$item['lock_version']).$this->field('name','Nombre',$item['name'],'text',' required maxlength="180"',$kind.'-');
        $fields = match ($kind) { 'categories'=>['slug'=>'Slug','color'=>'Color'], 'organizers'=>['phone'=>'Teléfono','email'=>'Correo electrónico','website'=>'Web'], default=>['address'=>'Dirección','city'=>'Ciudad','country'=>'País','latitude'=>'Latitud','longitude'=>'Longitud'] };
        foreach ($languages as $locale) $html .= $this->field('localizations['.$locale.'][name]','Nombre en '.(['es'=>'castellano','eu'=>'euskera','en'=>'inglés','fr'=>'francés'][$locale] ?? strtoupper($locale)).' (opcional)',$item['localizations'][$locale]['name']??'','text',' maxlength="180"',$kind.'-');
        foreach ($fields as $key=>$label) {
            $type = match ($key) { 'color'=>'color','email'=>'email','phone'=>'tel','website'=>'url','latitude','longitude'=>'number',default=>'text' };
            $attributes = match ($key) { 'slug'=>' maxlength="180"','color'=>'','phone'=>' maxlength="80"','email'=>' maxlength="254"','latitude'=>' step="any" min="-90" max="90"','longitude'=>' step="any" min="-180" max="180"', 'address','city','country'=>' maxlength="500"',default=>' maxlength="2048"' };
            $html .= $this->field($key,$key==='slug'?'Dirección amigable':$label,$item[$key]??($key==='color'?'#246a93':''),$type,$attributes,$kind.'-');
        }
        return $html.'<p data-calendar-directory-status role="status" aria-live="polite"></p><button type="submit" class="webadminAction webadminAction--primary">Guardar '.self::ITEM[$kind].'</button></form>';
    }
    private function start(string $base, string $title, string $activeTab, bool $daysReady): string
    {
        $html = '<div class="calendarAdmin" data-calendar-admin><header class="calendarAdmin-header"><p class="calendarAdmin-eyebrow">Contenido &middot; Calendario</p><h1>'.$this->e($title).'</h1><p class="calendarAdmin-intro">Organiza las fechas, los lugares y los contenidos que compartirás en la web.</p></header><nav class="calendarAdmin-tabs" aria-label="Gestión del calendario">';
        foreach (self::LABELS as $tab=>$label) $html .= '<a href="'.$this->e($base.'/calendar?tab='.$tab).'"'.($activeTab===$tab?' aria-current="page"':'').'>'.$label.'</a>';
        if ($daysReady) $html .= '<a href="'.$this->e($base.'/calendar/days').'"'.($activeTab==='days'?' aria-current="page"':'').'>Jornadas</a>';
        return $html.'</nav>';
    }
    private function message(string $message, array $errors, bool $saved = false): string
    {
        if ($message === '' && $errors === []) return '';
        if ($saved && $errors === []) return '<div class="calendarAdmin-status" role="status" data-calendar-saved-notice><p>'.$this->e($message).'</p></div>';
        $html = '<div class="calendarAdmin-errors" role="alert"><p>'.$this->e($message).'</p><ul>';
        foreach ($errors as $field=>$reason) {
            $label = ['starts_local'=>'Inicio','ends_local'=>'Final','timezone'=>'Zona horaria','name'=>'Nombre','color'=>'Color','phone'=>'Teléfono','email'=>'Correo electrónico','website'=>'Web','featured_media_id'=>'Imagen destacada','featured_alt'=>'Descripción de la imagen','organizer_id'=>'Organizador','venue_id'=>'Lugar','category_ids'=>'Categorías','occurrence_key'=>'Fecha original de la ocurrencia','lock_version'=>'Versión guardada','action'=>'Acción','localizations'=>'Contenido por idioma','input'=>'Datos del formulario'][$field] ?? 'Datos del evento';
            if (preg_match('/^localizations\.([a-z-]+)\.(title|slug|description|name)$/',$field,$parts)) $label = ['title'=>'Título','slug'=>'Dirección amigable','description'=>'Descripción','name'=>'Nombre'][$parts[2]].' '.strtoupper($parts[1]);
            if (str_starts_with($field,'recurrence')) $label='Repetición';
            $explanation = match ($reason) { 'incompatible_exception'=>'Revisa las excepciones movidas: un evento de día completo necesita fechas de final conocidas, posteriores al inicio y a medianoche.','required_end'=>'Indica el final conocido o selecciona que no se conoce; un evento de día completo necesita final.','invalid_interval'=>'El final no puede ser anterior al inicio y la duración máxima es de 367 días.','all_day_zero_interval'=>'Un evento de día completo debe terminar como mínimo al día siguiente.','published_slug_immutable'=>'La dirección de un evento publicado se conserva.','not_ready'=>'Selecciona una imagen disponible en la biblioteca.','not_in_series'=>'Selecciona una fecha que pertenezca a esta serie.','unsupported_locale'=>'Utiliza uno de los idiomas disponibles.',default=>'Revisa este campo.' };
            $html .= '<li id="'.$this->e($this->errorId((string)$field)).'">'.$this->e($label).': '.$this->e($explanation).'</li>';
        }
        return $html.'</ul></div>';
    }
    private function field(string $name, string $label, mixed $value, string $type = 'text', string $attributes = '', string $prefix = ''): string
    {
        $id = 'calendar-'.$prefix.trim((string)preg_replace('/[^a-zA-Z0-9]+/','-',$name),'-');
        return '<div class="calendarAdmin-field"><label for="'.$this->e($id).'">'.$this->e($label).'</label><input id="'.$this->e($id).'" name="'.$this->e($name).'" type="'.$type.'" value="'.$this->e($value).'"'.$attributes.$this->errorAttributes($name).'></div>';
    }
    private function textarea(string $name, string $label, mixed $value): string
    {
        $id = 'calendar-'.trim((string)preg_replace('/[^a-zA-Z0-9]+/','-',$name),'-');
        return '<div class="calendarAdmin-field"><label for="'.$this->e($id).'">'.$this->e($label).'</label><textarea id="'.$this->e($id).'" name="'.$this->e($name).'" rows="9" maxlength="50000"'.$this->errorAttributes($name).'>'.$this->e($value).'</textarea></div>';
    }
    private function select(string $name, string $label, array $items, mixed $selected, bool $multiple = false): string
    {
        $id = 'calendar-'.trim((string)preg_replace('/[^a-zA-Z0-9]+/','-',$name),'-');
        $categories = $multiple && $name === 'category_ids[]';
        $html = '<div class="calendarAdmin-field"><label id="'.$this->e($id).'-label" for="'.$this->e($id).'">'.$this->e($label).'</label><select id="'.$this->e($id).'" name="'.$this->e($name).'"'.($multiple?' multiple':'').($categories?' data-calendar-category-select':'').$this->errorAttributes($name).'><option value="">Sin seleccionar</option>';
        foreach ($items as $item) {
            $color = $categories && preg_match('/^#[0-9a-fA-F]{6}$/D', (string)($item['color'] ?? '')) === 1 ? ' data-calendar-color="'.$this->e($item['color']).'"' : '';
            $html .= '<option value="'.$this->e($item['public_id']).'"'.$color.(($multiple?in_array($item['public_id'],is_array($selected)?$selected:[],true):$selected===$item['public_id'])?' selected':'').'>'.$this->e($item['name']).'</option>';
        }
        return $html.'</select></div>';
    }
    private function hidden(string $name, mixed $value): string { return '<input type="hidden" name="'.$this->e($name).'" value="'.$this->e($value).'">'; }
    private function errorAttributes(string $name): string
    {
        $field=(string)preg_replace('/\[([^\]]+)\]/', '.$1',str_replace('[]','',$name));
        return isset($this->fieldErrors[$field])?' aria-invalid="true" aria-describedby="'.$this->e($this->errorId($field)).'"':'';
    }
    private function errorId(string $field):string { return 'calendar-error-'.preg_replace('/[^a-zA-Z0-9]+/','-',$field); }
    private function statusLabel(string $status): string { return ['draft'=>'Borrador','published'=>'Publicado','cancelled'=>'Cancelado','archived'=>'Archivado'][$status] ?? 'Borrador'; }
    public static function plainDescription(string $html): string
    {
        $html = str_replace(["</p><p>", "<br>\n"], ["\n\n", "\n"], $html);
        $breaks = preg_replace('~<(?:br\s*/?|/(?:p|div|h[2-6]|blockquote|li))>~i',"\n",$html);
        return trim(html_entity_decode(strip_tags((string)$breaks),ENT_QUOTES|ENT_HTML5,'UTF-8'));
    }
    private function e(mixed $value): string { return htmlspecialchars(is_scalar($value)?(string)$value:'',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
}
