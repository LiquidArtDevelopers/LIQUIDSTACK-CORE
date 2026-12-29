<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Http;

use App\Core\WebAdmin\Http\WebAdminUi;
use App\Core\WebAdmin\Http\WebAdminContextHelp;

use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;
use App\Core\WebAdmin\Media\Http\WebAdminMediaPickerHtmlRenderer;
use App\Core\WebAdmin\Media\MediaPickerReference;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;

/** Project-independent Calendar screens composed inside the native admin shell. */
final class CalendarHtmlRenderer
{
    private static function labels(): array
    {
        return ['events'=>WebAdminUi::text('Eventos', 'Ekitaldiak'),'categories'=>WebAdminUi::text('Categorías', 'Kategoriak'),'organizers'=>WebAdminUi::text('Organizadores', 'Antolatzaileak'),'venues'=>WebAdminUi::text('Lugares', 'Lekuak')];
    }
    private static function newItem(): array
    {
        return ['categories'=>WebAdminUi::text('Nueva categoría', 'Kategoria berria'),'organizers'=>WebAdminUi::text('Nuevo organizador', 'Antolatzaile berria'),'venues'=>WebAdminUi::text('Nuevo lugar', 'Leku berria')];
    }
    private array $fieldErrors=[];
    public function __construct(private readonly WebAdminShellRenderer $shell = new WebAdminShellRenderer()) {}

    /** @param array<string,MediaPickerReference> $covers */
    public function index(string $base, string $csrf, array $events, array $directories, string $tab, string $search, int $page, bool $hasNext, bool $manage, WebAdminShellContext $shell, ?array $directory = null, array $errors = [], string $message = '', array $languages = ['es'], bool $saved = false, bool $daysReady = false, array $covers = []): string
    {
        $this->fieldErrors = $errors;
        $html = $this->start($base, WebAdminUi::text('Calendario', 'Egutegia'), $tab, $daysReady) . $this->message($message, $errors, $saved);
        if ($tab === 'events') {
            $html .= '<section class="calendarAdmin-panel calendarAdmin-events" aria-labelledby="calendar-events-title">'
                . '<div class="calendarAdmin-sectionHeading"><div><h2 id="calendar-events-title">' . WebAdminUi::text('Eventos', 'Ekitaldiak') . '</h2>'
                . '</div>'
                . '<span class="calendarAdmin-count">'.count($events).WebAdminUi::text(' en esta página', ' orri honetan') . '</span></div>'
                . '<form class="calendarAdmin-toolbar calendarAdmin-search" method="get" action="'.$this->e($base.'/calendar').'">'
                . '<label for="calendar-event-search">' . WebAdminUi::text('Buscar eventos', 'Ekitaldiak bilatu') . '<input id="calendar-event-search" type="search" name="q" maxlength="200" placeholder="' . WebAdminUi::text('Busca por título', 'Bilatu izenburuaren arabera') . '" value="'.$this->e($search).'"></label>'
                . '<button class="webadminAction webadminAction--secondary" type="submit">' . WebAdminUi::text('Buscar', 'Bilatu') . '</button>'
                . ($search !== '' ? '<a class="webadminAction webadminAction--compact" href="'.$this->e($base.'/calendar').'">' . WebAdminUi::text('Limpiar búsqueda', 'Bilaketa garbitu') . '</a>' : '')
                . ($manage ? '<a class="webadminAction webadminAction--primary" href="'.$this->e($base.'/calendar/events/new').'">' . WebAdminUi::text('Nuevo evento', 'Ekitaldi berria') . '</a>' : '')
                . '</form>';
            if ($events === []) {
                $html .= '<p class="calendarAdmin-empty">'
                    . ($search !== '' ? WebAdminUi::text('No hay eventos que coincidan con tu búsqueda.', 'Ez dago bilaketarekin bat datorren ekitaldirik.')
                        : ($page > 1 ? WebAdminUi::text('No hay eventos en esta página.', 'Ez dago ekitaldirik orri honetan.') : WebAdminUi::text('Todavía no hay eventos.', 'Oraindik ez dago ekitaldirik.')))
                    . '</p>';
            } else {
                $html .= '<div class="calendarAdmin-list"><table><caption class="calendarAdmin-visuallyHidden">' . WebAdminUi::text('Eventos del calendario, hora local y estado editorial', 'Egutegiko ekitaldiak, tokiko ordua eta argitalpenaren egoera') . '</caption>'
                    . '<thead><tr><th scope="col">' . WebAdminUi::text('Evento', 'Ekitaldia') . '</th><th scope="col">' . WebAdminUi::text('Cuándo', 'Noiz') . '</th><th scope="col">' . WebAdminUi::text('Estado', 'Egoera') . '</th><th scope="col">' . WebAdminUi::text('Acciones', 'Ekintzak') . '</th></tr></thead><tbody>';
                foreach ($events as $event) {
                    $copies = $event['localizations'] ?? [];
                    $copy = $copies[WebAdminUi::language()] ?? null;
                    if (trim((string) ($copy['title'] ?? '')) === '') {
                        foreach ($copies as $alternative) {
                            if (trim((string) ($alternative['title'] ?? '')) !== '') {
                                $copy = $alternative;
                                break;
                            }
                        }
                    }
                    $href = $this->e($base.'/calendar/events/edit?id='.($event['public_id'] ?? ''));
                    $status = in_array($event['status'] ?? '', ['draft','published','cancelled','archived'], true) ? $event['status'] : 'draft';
                    $mediaId = $event['featured_media_id'] ?? '';
                    $cover = $covers[$mediaId] ?? null;
                    $thumbnail = $cover instanceof MediaPickerReference && $cover->publicId() === $mediaId
                        ? $cover->thumbnailUrl() : null;
                    $html .= '<tr><td><div class="calendarAdmin-eventIdentity">'
                        . $this->thumbnail($thumbnail, $shell->brand?->logo)
                        . '<div><a class="calendarAdmin-eventTitle" href="'.$href.'">'.$this->e($copy['title'] ?? WebAdminUi::text('Evento sin título', 'Izenbururik gabeko ekitaldia')).'</a>'
                        . '<span class="calendarAdmin-eventMeta">'.(!empty($event['all_day']) ? WebAdminUi::text('Todo el día', 'Egun osoa') : WebAdminUi::text('Con horario', 'Ordutegiarekin'))
                        . (($event['recurrence']['frequency'] ?? 'none') !== 'none' ? WebAdminUi::text(' &middot; Serie recurrente', ' &middot; Errepikatzen den ekitaldia') : '').'</span></div></div></td>'
                        . '<td><span class="calendarAdmin-date">'.$this->e($this->dateLabel((string)($event['starts_local'] ?? ''), !empty($event['all_day']))).'</span>'
                        . '<span class="calendarAdmin-eventMeta">'.$this->e($event['timezone'] ?? '').'</span></td>'
                        . '<td><span class="calendarAdmin-badge calendarAdmin-badge--'.$status.'">'.$this->e($this->statusLabel($status)).'</span></td>'
                        . '<td><a class="webadminAction webadminAction--compact" href="'.$href.'">'
                        . ($manage ? WebAdminUi::text('Editar evento', 'Ekitaldia editatu') : WebAdminUi::text('Ver evento', 'Ekitaldia ikusi'))
                        . '<span class="calendarAdmin-visuallyHidden"> '.$this->e($copy['title'] ?? WebAdminUi::text('Evento sin título', 'Izenbururik gabeko ekitaldia')).'</span></a></td></tr>';
                }
                $html .= '</tbody></table></div>';
            }
            if ($page > 1 || $hasNext) {
                $html .= '<nav class="calendarAdmin-pagination" aria-label="' . WebAdminUi::text('Paginación de eventos', 'Ekitaldien orriak') . '">';
                if ($page > 1) $html .= '<a class="webadminAction" href="'.$this->e($base.'/calendar?'.http_build_query(['q'=>$search,'page'=>$page-1])).'">' . WebAdminUi::text('&larr; Anterior', '&larr; Aurrekoa') . '</a>';
                $html .= '<span aria-current="page">' . WebAdminUi::text('Página ' . $page, $page . '. orria').'</span>';
                if ($hasNext) $html .= '<a class="webadminAction" href="'.$this->e($base.'/calendar?'.http_build_query(['q'=>$search,'page'=>$page+1])).'">' . WebAdminUi::text('Siguiente &rarr;', 'Hurrengoa &rarr;') . '</a>';
                $html .= '</nav>';
            }
            $html .= '</section>';
        } else {
            $editing = !empty($directory['lock_version']);
            $inline = $manage && ($editing || $errors !== []);
            $title = $editing ? self::editItem($tab) : self::newItem()[$tab];
            $editor = $manage ? $this->directoryForm($base, $csrf, $tab, $directory ?? [], $errors, $languages) : '';
            $html .= '<div class="calendarAdmin-directories'.($inline ? ' calendarAdmin-directories--editing' : '').'">'
                . '<section class="calendarAdmin-panel" aria-labelledby="calendar-directory-title">'
                . '<div class="calendarAdmin-sectionHeading"><h2 id="calendar-directory-title">'.$this->e(self::labels()[$tab]).'</h2>';
            if ($manage && !$inline) {
                $html .= '<details data-webadmin-dialog><summary class="webadminAction webadminAction--primary">'
                    . $title.'</summary><div data-webadmin-dialog-body><h2>'.$title.'</h2>'.$editor.'</div></details>';
            }
            $html .= '</div>';
            if (($directories[$tab] ?? []) === []) {
                $html .= '<p class="calendarAdmin-empty">'.self::emptyDirectory($tab).'</p>';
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
                            . '#calendar-directory-editor" aria-label="' . WebAdminUi::text('Editar ', 'Editatu ').$name.'">' . WebAdminUi::text('Editar', 'Editatu') . '</a>';
                    }
                    $html .= '</li>';
                }
                $html .= '</ul>';
            }
            $html .= '</section>';
            if ($inline) {
                $html .= '<section class="calendarAdmin-panel calendarAdmin-directoryEditor" id="calendar-directory-editor" tabindex="-1">'
                    . '<div class="calendarAdmin-sectionHeading"><h2>'.$title.'</h2>'
                    . '<a class="webadminAction webadminAction--compact" href="'.$this->e($base.'/calendar?tab='.$tab).'">' . WebAdminUi::text('Cancelar', 'Utzi') . '</a></div>'
                    . $editor.'</section>';
            }
            $html .= '</div>';
        }
        return $this->shell->render(WebAdminUi::text('Calendario', 'Egutegia'), $html.'</div>', $shell);
    }

    /** The site mark is decorative. It is never stored as an event attachment. */
    private function thumbnail(?string $photo, ?string $logo): string
    {
        $src = $photo ?? $logo;
        $variant = $photo !== null ? 'photo' : ($logo !== null ? 'brand' : 'icon');
        return '<span class="calendarAdmin-thumbnail calendarAdmin-thumbnail--'.$variant.'" aria-hidden="true">'
            . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round">'
            . '<rect x="3" y="5" width="18" height="16" rx="3"/><path d="M8 3v4m8-4v4M3 10h18M8 14h2m4 0h2m-8 3h2"/></svg>'
            . ($src === null ? '' : '<img src="'.$this->e($src).'" alt="" width="72" height="54" loading="lazy" decoding="async">')
            . '</span>';
    }

    public function days(string $base, string $csrf, array $workspace, array $languages, WebAdminShellContext $shell): string
    {
        $html = $this->start($base, WebAdminUi::text('Calendario', 'Egutegia'), 'days', true)
            . (new CalendarDaysHtmlRenderer())->render($base, $csrf, $workspace, $languages);
        return $this->shell->render(WebAdminUi::text('Jornadas del calendario', 'Egutegiko jardunaldiak'), $html.'</div>', $shell);
    }

    public function event(string $base, string $csrf, array $event, array $directories, array $languages, string $timezone, bool $manage, bool $publish, bool $mediaView, bool $mediaUpload, WebAdminShellContext $shell, array $errors = [], string $message = '', array $previews = [], array $exceptionInput = [], ?MediaPickerReference $featuredMedia = null, bool $saved = false, bool $daysReady = false): string
    {
        $this->fieldErrors = $exceptionInput === [] ? $errors : [];
        $event = array_replace(['public_id'=>(new RandomUuidV4Generator())->generateV4(),'lock_version'=>0,'status'=>'draft','timezone'=>$timezone,'starts_local'=>'','ends_local'=>'','all_day'=>false,'category_ids'=>[],'localizations'=>[],'recurrence'=>['frequency'=>'none','interval'=>1,'weekdays'=>[],'until'=>null,'count'=>null]], $event);
        $publicationReadOnly = $manage && in_array($event['status'], ['published','cancelled'], true) && !$publish;
        if ($publicationReadOnly) $manage = false;
        $html = $this->start($base, $event['lock_version'] ? ($manage?WebAdminUi::text('Editar evento', 'Ekitaldia editatu'):WebAdminUi::text('Consultar evento', 'Ekitaldia kontsultatu')) : WebAdminUi::text('Nuevo evento', 'Ekitaldi berria'), 'events', $daysReady) . $this->message($message, $errors, $saved);
        if ($publicationReadOnly) $html .= '<p class="calendarAdmin-readOnly" role="status">' . WebAdminUi::text('Este evento está publicado o cancelado. Necesitas permiso de publicación para modificarlo; puedes consultar sus datos.', 'Ekitaldia argitaratuta edo bertan behera utzita dago. Aldatzeko argitaratzeko baimena behar duzu. Datuak kontsulta ditzakezu.') . '</p>';
        $status = in_array($event['status'], ['draft','published','cancelled','archived'], true) ? $event['status'] : 'draft';
        $html .= '<div class="calendarAdmin-editorContext"><a class="webadminAction webadminAction--compact" href="'.$this->e($base.'/calendar').'">' . WebAdminUi::text('&larr; Volver a eventos', '&larr; Ekitaldietara itzuli') . '</a>'
            . '<span class="calendarAdmin-badge calendarAdmin-badge--'.$status.'">'
            . ($errors !== [] || (!$saved && $message !== '')
                ? WebAdminUi::text('Sin guardar · ', 'Gorde gabe · ')
                : ($event['lock_version'] ? WebAdminUi::text('Guardado: ', 'Gordeta · ') : ''))
            . $this->e($this->statusLabel($status)).'</span></div>'
            . '<form id="calendar-event-form" method="post" action="'.$this->e($base.'/calendar/events/save').'" data-calendar-event-form>'
            . $this->hidden('csrf',$csrf).$this->hidden('public_id',$event['public_id']).$this->hidden('lock_version',$event['lock_version'])
            . '<p class="calendarAdmin-eventStatus" id="calendar-event-form-status" role="status" aria-live="polite" tabindex="-1" data-calendar-event-status></p>'
            . '<fieldset'.($manage?'':' disabled').'><legend class="calendarAdmin-visuallyHidden">' . WebAdminUi::text('Datos del evento', 'Ekitaldiaren datuak') . '</legend>'
            . '<div class="calendarAdmin-editorLayout"><div class="calendarAdmin-editorMain">'
            . '<section class="calendarAdmin-panel calendarAdmin-copyPanel" aria-labelledby="calendar-content-title"><div class="calendarAdmin-sectionHeading"><div>'
            . '<p class="calendarAdmin-step">' . WebAdminUi::text('01 &middot; Contenido', '01 &middot; Edukia') . '</p><h2 id="calendar-content-title">' . WebAdminUi::text('Cuenta qué va a pasar', 'Azaldu zer gertatuko den') . '</h2>'
            . '<p class="calendarAdmin-help">' . WebAdminUi::text('Añade el título y la descripción. Puedes preparar cada idioma por separado.', 'Gehitu izenburua eta deskribapena. Hizkuntza bakoitza bereiz presta dezakezu.') . '</p></div></div>';
        foreach ($languages as $position => $locale) $html .= $this->localePanel($locale, $event['localizations'][$locale] ?? [], $position === 0, !empty($event['first_published_at']));
        $html .= '</section><fieldset class="calendarAdmin-panel calendarAdmin-schedule"><legend>' . WebAdminUi::text('Fecha y horario', 'Data eta ordutegia') . '</legend>'
            . '<p class="calendarAdmin-step">' . WebAdminUi::text('02 &middot; Cuándo', '02 &middot; Noiz') . '</p><p class="calendarAdmin-help">' . WebAdminUi::text('Las horas se interpretan en la zona horaria indicada para este evento.', 'Orduak ekitaldirako hautatutako ordu-eremuan adierazten dira.') . '</p>'
            . '<div class="calendarAdmin-editorGrid">'.$this->field('starts_local',WebAdminUi::text('Inicio (hora local)', 'Hasiera (tokiko ordua)'),$event['starts_local'],'datetime-local',' required')
            . '<label class="calendarAdmin-check"><input type="checkbox" name="all_day" value="1"'.$this->errorAttributes('all_day').(!empty($event['all_day'])?' checked':'').'><span>' . WebAdminUi::text('Todo el día', 'Egun osoa') . '<small>' . WebAdminUi::text('Sin horas en el calendario público', 'Egutegi publikoan ordurik gabe') . '</small></span></label>'
            . $this->endControl($event).'</div>'
            . '<p class="calendarAdmin-help">' . WebAdminUi::text('El final puede coincidir con el inicio en un evento puntual. Si no se conoce, selecciona &laquo;No se conoce el final&raquo;. Para un evento de día completo, indica el final del último día a las 00:00 del día siguiente.', 'Une jakin bateko ekitaldian hasiera eta amaiera ordu berean izan daitezke. Amaiera ez badakizu, aukeratu &laquo;Amaiera ezezaguna&raquo;. Egun osoko ekitaldietan jarri amaiera azken egunaren biharamuneko 00:00etan.') . '</p>'
            . '<details class="calendarAdmin-timezone"'.($this->hasErrors('timezone')?' open':'').'><summary>' . WebAdminUi::text('Zona horaria ', 'Ordu-eremua ') . '<span>'.$this->e($event['timezone'] ?: WebAdminUi::text('Se propondrá la del navegador', 'Nabigatzailearena proposatuko da')).'</span></summary>'
            . $this->field('timezone',WebAdminUi::text('Zona horaria IANA', 'IANA ordu-eremua'),$event['timezone'],'text',' required maxlength="100" list="calendar-timezones"').'</details></fieldset>';
        $recurrence = is_array($event['recurrence']) ? $event['recurrence'] : [];
        $repeated = ($recurrence['frequency'] ?? 'none') !== 'none';
        $html .= '<details class="calendarAdmin-recurrencePanel"'.($repeated || $this->hasErrors('recurrence')?' open':'').'>'
            . '<summary><span><strong>' . WebAdminUi::text('Repetición de la serie', 'Ekitaldiaren errepikapena') . '</strong><small>'.($repeated?WebAdminUi::text('Este evento se repite en varias fechas', 'Ekitaldia hainbat egunetan errepikatzen da'):WebAdminUi::text('Evento puntual. Abre esta opción si se repite.', 'Ekitaldi bakarra. Ireki aukera hau errepikatzen bada.')).'</small></span><span aria-hidden="true">&plus;</span></summary>'
            . '<fieldset class="calendarAdmin-recurrence"'.$this->errorAttributes('recurrence').'><legend>' . WebAdminUi::text('Configurar repetición', 'Errepikapena konfiguratu') . '</legend><label>' . WebAdminUi::text('Frecuencia', 'Maiztasuna') . '<select name="recurrence[frequency]"'.$this->errorAttributes('recurrence[frequency]').'>';
        foreach (['none'=>WebAdminUi::text('No se repite', 'Ez da errepikatzen'),'daily'=>WebAdminUi::text('Diaria', 'Egunero'),'weekly'=>WebAdminUi::text('Semanal', 'Astero'),'monthly'=>WebAdminUi::text('Mensual', 'Hilero'),'yearly'=>WebAdminUi::text('Anual', 'Urtero')] as $frequency=>$label) $html .= '<option value="'.$frequency.'"'.(($recurrence['frequency']??'none')===$frequency?' selected':'').'>'.$label.'</option>';
        $html .= '</select></label><div data-calendar-recurrence-options>'.$this->field('recurrence[interval]',WebAdminUi::text('Cada (intervalo)', 'Tartea'),$recurrence['interval']??1,'number',' min="1" max="52"').'<div data-calendar-weekdays><span>' . WebAdminUi::text('Días de la semana', 'Asteko egunak') . '</span>';
        foreach ([1=>WebAdminUi::text('Lunes', 'Astelehena'),2=>WebAdminUi::text('Martes', 'Asteartea'),3=>WebAdminUi::text('Miércoles', 'Asteazkena'),4=>WebAdminUi::text('Jueves', 'Osteguna'),5=>WebAdminUi::text('Viernes', 'Ostirala'),6=>WebAdminUi::text('Sábado', 'Larunbata'),7=>WebAdminUi::text('Domingo', 'Igandea')] as $day=>$label) $html .= '<label><input type="checkbox" name="recurrence[weekdays][]" value="'.$day.'"'.(in_array($day,$recurrence['weekdays']??[],true)?' checked':'').'>'.$label.'</label>';
        $html .= '</div><div class="calendarAdmin-editorGrid">'.$this->field('recurrence[until]',WebAdminUi::text('Hasta (fecha)', 'Noiz arte (data)'),$recurrence['until']??'','date').$this->field('recurrence[count]',WebAdminUi::text('Número de ocurrencias', 'Errepikapen kopurua'),$recurrence['count']??'','number',' min="1" max="500"').'</div><p class="calendarAdmin-help">' . WebAdminUi::text('Utiliza fecha de fin o número de ocurrencias, según la repetición deseada.', 'Zehaztu amaiera-data edo errepikapen kopurua.') . '</p></div></fieldset></details></div>'
            . '<div class="calendarAdmin-editorSide"><fieldset class="calendarAdmin-panel calendarAdmin-publication"><legend>' . WebAdminUi::text('Publicación', 'Argitalpena') . '</legend><p class="calendarAdmin-help">' . WebAdminUi::text('Prepara el evento como borrador y publícalo cuando esté listo.', 'Prestatu ekitaldia zirriborro gisa eta argitaratu prest dagoenean.') . '</p>'
            . '<div class="calendarAdmin-field"><label for="calendar-status">' . WebAdminUi::text('Estado al guardar', 'Gordetzean izango duen egoera') . '</label><select id="calendar-status" name="status"'.$this->errorAttributes('status').'>';
        foreach (['draft','published','cancelled','archived'] as $entryStatus) $html .= '<option value="'.$entryStatus.'"'.($event['status']===$entryStatus?' selected':'').(in_array($entryStatus,['published','cancelled'],true)&&!$publish?' disabled':'').'>'.$this->statusLabel($entryStatus).'</option>';
        $html .= '</select></div>';
        foreach ($previews as $locale=>$url) if (is_string($url)) $html .= '<a class="webadminAction webadminAction--compact" href="'.$this->e($url).'" target="_blank" rel="noopener">' . WebAdminUi::text('Ver evento público ', 'Ekitaldi publikoa ikusi ').$this->e(strtoupper($locale)).' <span aria-hidden="true">&nearr;</span></a>';
        $html .= '</fieldset>';
        $selectedMedia = is_string($event['featured_media_id'] ?? null) && $event['featured_media_id'] !== '';
        if (!$mediaView || !$selectedMedia || $featuredMedia?->publicId() !== $event['featured_media_id']) $featuredMedia = null;
        $thumbnail = $featuredMedia?->thumbnailUrl();
        $html .= '<fieldset class="calendarAdmin-panel calendarAdmin-cover"><legend>' . WebAdminUi::text('Imagen destacada', 'Irudi nagusia') . '</legend>'.$this->hidden('featured_media_id',$event['featured_media_id']??'')
            . '<div class="calendarAdmin-coverPreview" data-calendar-media-empty'.($selectedMedia?' hidden':'').'>'
            . $this->thumbnail(null, $shell->brand?->logo)
            . '<p>'.WebAdminUi::text('Sin imagen destacada. Se mostrará la cabecera predeterminada.', 'Irudi nagusirik gabe, goiburu lehenetsia agertuko da.').'</p></div>'
            . '<div class="calendarAdmin-coverPreview" data-calendar-media-preview'.($selectedMedia?'':' hidden').'>'
            . ($thumbnail!==null?'<img src="'.$this->e($thumbnail).'" alt="'.$this->e($event['featured_alt']??'').'"><p>' . WebAdminUi::text('Imagen seleccionada', 'Hautatutako irudia') . '</p>'
                :'<p>' . WebAdminUi::text('Imagen seleccionada. Vista previa no disponible.', 'Irudia hautatu da. Aurrebista ez dago erabilgarri.') . '</p>').'</div>'
            . '<div class="calendarAdmin-mediaActions">'.($mediaView?'<button type="button" class="webadminAction" data-calendar-media-open>'.($selectedMedia?WebAdminUi::text('Cambiar imagen', 'Irudia aldatu'):WebAdminUi::text('Elegir imagen de la biblioteca', 'Liburutegiko irudia aukeratu')).'</button>':'<p class="calendarAdmin-help">' . WebAdminUi::text('Solicita permiso para acceder a la biblioteca de medios.', 'Eskatu multimedia-liburutegian sartzeko baimena.') . '</p>')
            . ($manage && $mediaView ? '<button type="button" class="webadminAction webadminAction--danger" data-calendar-media-clear'.($selectedMedia?'':' hidden').'>' . WebAdminUi::text('Quitar imagen', 'Irudia kendu') . '</button>' : '').'</div>'
            . $this->field('featured_alt',WebAdminUi::text('Descripción de la imagen', 'Irudiaren deskribapena'),$event['featured_alt']??'','text',' maxlength="300"')
            . '<p class="calendarAdmin-help">' . WebAdminUi::text('Describe lo que aparece en la foto para que sea accesible.', 'Deskribatu argazkian ikusten dena, irudia irisgarria izan dadin.') . '</p></fieldset>'
            . '<fieldset class="calendarAdmin-panel calendarAdmin-classification"><legend>' . WebAdminUi::text('Categorías', 'Kategoriak') . '</legend>'
            . '<p class="calendarAdmin-help">' . WebAdminUi::text('Permiten mostrar este evento en los calendarios de cada sección.', 'Ekitaldia atal bakoitzaren egutegian erakusteko balio dute.') . '</p>'
            . $this->select('category_ids[]',WebAdminUi::text('Categorías del evento', 'Ekitaldiaren kategoriak'),$directories['categories']??[],$event['category_ids']??[],true)
            . '<button type="button" class="webadminAction webadminAction--compact" data-calendar-directory-open="categories">' . WebAdminUi::text('Añadir categoría', 'Kategoria gehitu') . '</button></fieldset>'
            . '<fieldset class="calendarAdmin-panel calendarAdmin-location"><legend>' . WebAdminUi::text('Lugar y organización', 'Lekua eta antolaketa') . '</legend>'
            . $this->select('venue_id',WebAdminUi::text('Lugar', 'Lekua'),$directories['venues']??[],$event['venue_id']??null)
            . '<button type="button" class="webadminAction webadminAction--compact" data-calendar-directory-open="venues">' . WebAdminUi::text('Añadir lugar', 'Lekua gehitu') . '</button>'
            . $this->select('organizer_id',WebAdminUi::text('Organizador', 'Antolatzailea'),$directories['organizers']??[],$event['organizer_id']??null)
            . '<button type="button" class="webadminAction webadminAction--compact" data-calendar-directory-open="organizers">' . WebAdminUi::text('Añadir organizador', 'Antolatzailea gehitu') . '</button>'
            . '<p class="calendarAdmin-help">' . WebAdminUi::text('Los lugares y organizadores guardados se reutilizan en otros eventos.', 'Gordetako lekuak eta antolatzaileak beste ekitaldi batzuetan erabil ditzakezu.') . '</p>'
            . '<details class="calendarAdmin-contact"'.($this->hasErrors('phone') || $this->hasErrors('website')?' open':'').'><summary>' . WebAdminUi::text('Contacto del evento ', 'Ekitaldiaren kontaktua ') . '<span>' . WebAdminUi::text('Opcional', 'Aukerakoa') . '</span></summary>'
            . $this->field('phone',WebAdminUi::text('Teléfono del evento', 'Ekitaldiaren telefonoa'),$event['phone']??'','tel',' maxlength="80"')
            . $this->field('website',WebAdminUi::text('Web del evento', 'Ekitaldiaren webgunea'),$event['website']??'','url',' maxlength="2048"').'</details></fieldset></div></div>';
        if ($manage) $html .= '<div class="calendarAdmin-saveBar"><div><strong data-calendar-dirty-status>'.($event['lock_version']?WebAdminUi::text('Sin cambios pendientes', 'Ez dago gorde gabeko aldaketarik'):WebAdminUi::text('Evento nuevo &middot; aún no guardado', 'Ekitaldi berria &middot; oraindik gorde gabe')).'</strong><p class="calendarAdmin-help">' . WebAdminUi::text('El estado seleccionado se aplica al guardar.', 'Hautatutako egoera gordetzean aplikatuko da.') . '</p></div><button class="webadminAction webadminAction--primary" type="submit">' . WebAdminUi::text('Guardar evento', 'Ekitaldia gorde') . '</button></div>';
        $html .= '</fieldset></form><datalist id="calendar-timezones">';
        foreach (\DateTimeZone::listIdentifiers() as $zone) $html .= '<option value="'.$this->e($zone).'"></option>';
        $html .= '</datalist>';
        if ($event['lock_version'] && $manage) $html .= $this->exceptions($base, $csrf, $event, $exceptionInput, $errors);
        if ($manage) foreach (['categories','organizers','venues'] as $kind) $html .= '<dialog aria-labelledby="calendar-directory-title-'.$kind.'" data-calendar-directory-dialog="'.$kind.'"><h2 id="calendar-directory-title-'.$kind.'">'.$this->e(self::newItem()[$kind]).'</h2>'.$this->directoryForm($base,$csrf,$kind,[],[],$languages).'<button type="button" class="webadminAction" data-calendar-directory-close>' . WebAdminUi::text('Cerrar', 'Itxi') . '</button></dialog>';
        if ($manage && $mediaView) $html .= (new WebAdminMediaPickerHtmlRenderer())->dialog($base,$csrf,'calendar-event-form',$featuredMedia===null?[]:[$featuredMedia],$mediaUpload);
        return $this->shell->render(WebAdminUi::text('Calendario', 'Egutegia'), $html.'</div>', $shell);
    }

    private function localePanel(string $locale, array $copy, bool $primary, bool $published): string
    {
        $language = ['es'=>WebAdminUi::text('Castellano', 'Gaztelania'),'eu'=>WebAdminUi::text('Euskera', 'Euskara'),'en'=>WebAdminUi::text('English', 'Ingelesa')][$locale] ?? strtoupper($locale);
        $description = (string)($copy['description'] ?? '');
        $format = $copy['description_format'] ?? (
            $description === strip_tags($description)
            || CalendarRequestPolicy::encodePlainText(self::plainDescription($description)) === $description
                ? 'plain' : 'html'
        );
        $htmlFormat = $format === 'html';
        $html = '<details class="calendarAdmin-locale" data-calendar-locale-panel="'.$this->e($locale).'"'.($primary || $this->hasErrors('localizations.'.$locale)?' open':'').'>'
            . '<summary><span><strong>'.$this->e($language).'</strong><small>'.(!empty($copy['title'])?WebAdminUi::text('Contenido preparado', 'Edukia prest'):WebAdminUi::text('Sin contenido todavía', 'Oraindik edukirik gabe')).'</small></span><span class="calendarAdmin-localeCode">'.$this->e(strtoupper($locale)).'</span></summary>'
            . '<div class="calendarAdmin-localeBody"><p class="calendarAdmin-help">' . WebAdminUi::text('Un idioma vacío no crea una traducción.', 'Hizkuntza bat hutsik uzten baduzu, ez da itzulpenik sortuko.') . '</p>'
            . $this->field('localizations['.$locale.'][title]',WebAdminUi::text('Título', 'Izenburua'),$copy['title']??'','text',' maxlength="200"')
            . $this->textarea('localizations['.$locale.'][description]',WebAdminUi::text('Descripción', 'Deskribapena'),$htmlFormat || isset($copy['description_format']) ? $description : self::plainDescription($description))
            . '<details class="calendarAdmin-advanced"'.($this->hasErrors('localizations.'.$locale.'.slug') || $this->hasErrors('localizations.'.$locale.'.description_format')?' open':'').'><summary>' . WebAdminUi::text('Dirección y formato ', 'Helbidea eta formatua ') . '<span>' . WebAdminUi::text('Opciones avanzadas', 'Aukera aurreratuak') . '</span></summary>'
            . $this->field('localizations['.$locale.'][slug]',WebAdminUi::text('Dirección amigable', 'Helbide irakurterraza'),$copy['slug']??'','text',' maxlength="180"'.($published && $copy!==[]?' readonly':''))
            . '<p class="calendarAdmin-help">' . WebAdminUi::text('Se propone desde el título al crear el evento. Una dirección publicada se conserva.', 'Ekitaldia sortzean izenburutik abiatuta proposatzen da. Argitaratutako helbidea mantendu egiten da.') . '</p>'
            . '<div class="calendarAdmin-field"><label>' . WebAdminUi::text('Formato de la descripción', 'Deskribapenaren formatua') . '<select name="'.$this->e('localizations['.$locale.'][description_format]').'"'.$this->errorAttributes('localizations['.$locale.'][description_format]').'><option value="plain"'.(!$htmlFormat?' selected':'').'>' . WebAdminUi::text('Texto sencillo', 'Testu arrunta') . '</option><option value="html"'.($htmlFormat?' selected':'').'>HTML</option></select></label></div>'
            . '<p class="calendarAdmin-help">' . WebAdminUi::text('Texto sencillo convierte los saltos de línea en párrafos. HTML permite editar código de párrafos, enlaces, listas y tablas. El selector interpreta el contenido escrito; no lo convierte. Sólo se acepta un fragmento sin estilos, scripts, imágenes ni iframes. La imagen destacada se elige en la biblioteca.', 'Testu arruntean lerro-jauziek paragrafoak sortzen dituzte. HTML formatuan paragrafoak, estekak, zerrendak eta taulak edita ditzakezu kode bidez. Aukeratzaileak idatzitakoa interpretatzen du, aldatu gabe. Erabili estilorik, scriptik, irudirik eta iframe elementurik gabeko zati bat. Aukeratu irudi nagusia liburutegian.') . '</p>'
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
        return WebAdminUi::text($parts[3].'/'.$parts[2].'/'.$parts[1], $parts[1].'/'.$parts[2].'/'.$parts[3]).($allDay?'':' · '.$parts[4].':'.$parts[5]);
    }

    private function exceptions(string $base, string $csrf, array $event, array $input, array $errors): string
    {
        $html = '<section class="calendarAdmin-exception"><h2>' . WebAdminUi::text('Excepciones de la serie', 'Errepikapenen salbuespenak') . '</h2><p>' . WebAdminUi::text('Cancela o mueve una sola fecha sin modificar el resto de la serie.', 'Aldatu edo bertan behera utzi data bakarra, gainerakoak aldatu gabe.') . '</p>';
        $matched = false;
        foreach ($event['exceptions'] ?? [] as $position=>$exception) {
            $editing = ($input['occurrence_key'] ?? null) === $exception['occurrence_key'];
            $values = $editing ? array_replace($exception, $input) : $exception;
            $matched = $matched || $editing;
            $this->fieldErrors = $editing ? $errors : [];
            $allDay = !empty($event['all_day']);
            $change = match ($exception['action']) {
                'move' => WebAdminUi::text('Traslado al ', 'Data berria ').$this->dateLabel($exception['starts_local'], $allDay),
                'restore' => WebAdminUi::text('Fecha original restaurada', 'Jatorrizko data berrezarri da'),
                default => WebAdminUi::text('Cancelación', 'Bertan behera utzita'),
            };
            $html .= '<details'.($editing?' open':'').'><summary><span>'
                .$this->e($this->dateLabel($exception['occurrence_key'], $allDay))
                .' <strong>'.$this->e($change).'</strong></span><span>' . WebAdminUi::text('Editar excepción', 'Salbuespena editatu') . '</span></summary>'
                .$this->exceptionForm($base, $csrf, $event, $values, 'exception-'.$position.'-', true).'</details>';
        }
        $this->fieldErrors=$matched?[]:$errors;
        return $html.'<h3>' . WebAdminUi::text('Nueva excepción', 'Salbuespen berria') . '</h3>'.$this->exceptionForm($base,$csrf,$event,$matched?[]:$input,'new-exception-',false).'</section>';
    }
    private function exceptionForm(string $base,string $csrf,array $event,array $input,string $prefix,bool $existing): string
    {
        return '<form method="post"'.(!empty($event['all_day'])?' data-calendar-all-day':'').' action="'.$this->e($base.'/calendar/exceptions/save').'">'.$this->hidden('csrf',$csrf).$this->hidden('event_public_id',$event['public_id']).$this->hidden('lock_version',$input['lock_version']??0)
            .$this->field('occurrence_key',WebAdminUi::text('Inicio original de la ocurrencia (hora local)', 'Errepikapenaren jatorrizko hasiera (tokiko ordua)'),$input['occurrence_key']??'','datetime-local',' required'.($existing?' readonly':''),$prefix)
            .'<label>' . WebAdminUi::text('Acción', 'Ekintza') . '<select name="action"><option value="cancel">' . WebAdminUi::text('Cancelar esta ocurrencia', 'Errepikapen hau bertan behera utzi') . '</option><option value="move"'.(($input['action']??'')==='move'?' selected':'').'>' . WebAdminUi::text('Mover esta ocurrencia', 'Errepikapen honen data aldatu') . '</option>'
            .($existing ? '<option value="restore"'.(($input['action']??'')==='restore'?' selected':'').'>' . WebAdminUi::text('Restaurar la fecha original', 'Jatorrizko data berrezarri') . '</option>' : '')
            .'</select></label>'
            .$this->field('starts_local',WebAdminUi::text('Nuevo inicio si se mueve', 'Hasiera berria, data aldatuz gero'),$input['starts_local']??'','datetime-local','',$prefix).$this->endControl($input,WebAdminUi::text('Nuevo final si se mueve', 'Amaiera berria, data aldatuz gero'),$prefix).'<button type="submit">' . WebAdminUi::text('Guardar excepción', 'Salbuespena gorde') . '</button></form>';
    }
    private function endControl(array $input,?string $label=null,string $prefix=''): string
    {
        $label ??= WebAdminUi::text('Final (hora local)', 'Amaiera (tokiko ordua)');
        $mode=$input['end_mode']??(array_key_exists('ends_local',$input)&&$input['ends_local']===null?'unknown':'known');
        $id='calendar-'.$prefix.'end-mode';
        return '<div class="calendarAdmin-field"><label for="'.$this->e($id).'">' . WebAdminUi::text('Final del evento', 'Ekitaldiaren amaiera') . '</label><select id="'.$this->e($id).'" name="end_mode" data-calendar-end-mode><option value="known"'.($mode==='known'?' selected':'').'>' . WebAdminUi::text('Se conoce el final', 'Amaiera ezaguna') . '</option><option value="unknown"'.($mode==='unknown'?' selected':'').'>' . WebAdminUi::text('No se conoce el final', 'Amaiera ezezaguna') . '</option></select></div>'
            .$this->field('ends_local',$label,$input['ends_local']??'','datetime-local','',$prefix);
    }
    private function directoryForm(string $base, string $csrf, string $kind, array $item, array $errors = [], array $languages = ['es']): string
    {
        $item = array_replace(['public_id'=>(new RandomUuidV4Generator())->generateV4(),'lock_version'=>0,'name'=>''], $item);
        $html = '<form method="post" action="'.$this->e($base.'/calendar/directories/save').'" data-calendar-directory-form data-calendar-directory-mode="'.($item['lock_version']?'edit':'create').'">'.$this->hidden('csrf',$csrf).$this->hidden('kind',$kind).$this->hidden('public_id',$item['public_id']).$this->hidden('lock_version',$item['lock_version']).$this->field('name',WebAdminUi::text('Nombre', 'Izena'),$item['name'],'text',' required maxlength="180"',$kind.'-');
        $fields = match ($kind) { 'categories'=>['slug'=>WebAdminUi::text('Slug', 'Sluga'),'color'=>WebAdminUi::text('Color', 'Kolorea')], 'organizers'=>['phone'=>WebAdminUi::text('Teléfono', 'Telefonoa'),'email'=>WebAdminUi::text('Correo electrónico', 'Helbide elektronikoa'),'website'=>WebAdminUi::text('Web', 'Webgunea')], default=>['address'=>WebAdminUi::text('Dirección', 'Helbidea'),'city'=>WebAdminUi::text('Ciudad', 'Hiria'),'country'=>WebAdminUi::text('País', 'Herrialdea'),'latitude'=>WebAdminUi::text('Latitud', 'Latitudea'),'longitude'=>WebAdminUi::text('Longitud', 'Longitudea')] };
        foreach ($languages as $locale) $html .= $this->field('localizations['.$locale.'][name]',WebAdminUi::text('Nombre en ', 'Izena ').(['es'=>WebAdminUi::text('castellano', 'gaztelaniaz'),'eu'=>WebAdminUi::text('euskera', 'euskaraz'),'en'=>WebAdminUi::text('inglés', 'ingelesez'),'fr'=>WebAdminUi::text('francés', 'frantsesez')][$locale] ?? strtoupper($locale)).WebAdminUi::text(' (opcional)', ' (aukerakoa)'),$item['localizations'][$locale]['name']??'','text',' maxlength="180"',$kind.'-');
        foreach ($fields as $key=>$label) {
            $type = match ($key) { 'color'=>'color','email'=>'email','phone'=>'tel','website'=>'url','latitude','longitude'=>'number',default=>'text' };
            $attributes = match ($key) { 'slug'=>' maxlength="180"','color'=>'','phone'=>' maxlength="80"','email'=>' maxlength="254"','latitude'=>' step="any" min="-90" max="90"','longitude'=>' step="any" min="-180" max="180"', 'address','city','country'=>' maxlength="500"',default=>' maxlength="2048"' };
            $html .= $this->field($key,$key==='slug'?WebAdminUi::text('Dirección amigable', 'Helbide irakurterraza'):$label,$item[$key]??($key==='color'?'#246a93':''),$type,$attributes,$kind.'-');
        }
        return $html.'<p data-calendar-directory-status role="status" aria-live="polite"></p><button type="submit" class="webadminAction webadminAction--primary">'.self::saveItem($kind).'</button></form>';
    }
    private static function editItem(string $kind): string
    {
        return match ($kind) {
            'categories' => WebAdminUi::text('Editar categoría', 'Kategoria editatu'),
            'organizers' => WebAdminUi::text('Editar organizador', 'Antolatzailea editatu'),
            'venues' => WebAdminUi::text('Editar lugar', 'Lekua editatu'),
        };
    }

    private static function saveItem(string $kind): string
    {
        return match ($kind) {
            'categories' => WebAdminUi::text('Guardar categoría', 'Kategoria gorde'),
            'organizers' => WebAdminUi::text('Guardar organizador', 'Antolatzailea gorde'),
            'venues' => WebAdminUi::text('Guardar lugar', 'Lekua gorde'),
        };
    }

    private static function emptyDirectory(string $kind): string
    {
        return match ($kind) {
            'categories' => WebAdminUi::text('Todavía no hay categorías.', 'Oraindik ez dago kategoriarik.'),
            'organizers' => WebAdminUi::text('Todavía no hay organizadores.', 'Oraindik ez dago antolatzailerik.'),
            'venues' => WebAdminUi::text('Todavía no hay lugares.', 'Oraindik ez dago lekurik.'),
        };
    }

    private function start(string $base, string $title, string $activeTab, bool $daysReady): string
    {
        $html = '<div class="calendarAdmin" data-calendar-admin><header class="calendarAdmin-header">'
            . '<p class="calendarAdmin-eyebrow">' . WebAdminUi::text('Contenido &middot; Calendario', 'Edukia &middot; Egutegia') . '</p>'
            . '<div class="webadminHelpHeading"><h1>' . $this->e($title) . '</h1>' . $this->help($activeTab) . '</div>'
            . '<p class="calendarAdmin-intro">' . WebAdminUi::text(
                'Organiza las fechas, los lugares y los contenidos que compartirás en la web.',
                'Antolatu webgunean partekatuko dituzun datak, lekuak eta edukiak.'
            ) . '</p></header><nav class="calendarAdmin-tabs" aria-label="'
            . WebAdminUi::text('Gestión del calendario', 'Egutegiaren kudeaketa') . '">';
        foreach (self::labels() as $tab=>$label) $html .= '<a href="'.$this->e($base.'/calendar?tab='.$tab).'"'.($activeTab===$tab?' aria-current="page"':'').'>'.$label.'</a>';
        if ($daysReady) $html .= '<a href="'.$this->e($base.'/calendar/days').'"'.($activeTab==='days'?' aria-current="page"':'').'>' . WebAdminUi::text('Jornadas', 'Jardunaldiak') . '</a>';
        return $html.'</nav>';
    }

    private function help(string $tab): string
    {
        $steps = match ($tab) {
            'days' => [
                WebAdminUi::text('Abre la agenda que quieras modificar y crea los tipos de jornada con su color y símbolo.',
                    'Ireki aldatu nahi duzun agenda eta sortu jardunaldi motak, bakoitzari kolorea eta ikurra emanez.'),
                WebAdminUi::text('Asigna las fechas y comprueba el orden de las reglas. Cuando coincidan, se aplicará la última.',
                    'Esleitu datak eta begiratu arauen ordena. Bat baino gehiago egokitzen badira, azkena aplikatuko da.'),
                WebAdminUi::text('Guardar jornadas publica esos cambios en la agenda seleccionada.',
                    'Jardunaldiak gordetzean, aldaketak hautatutako agendan argitaratuko dira.'),
            ],
            'categories' => [
                WebAdminUi::text('Usa categorías para distinguir los temas de los eventos y elegir en qué calendarios se muestran.',
                    'Erabili kategoriak ekitaldien gaiak bereizteko eta zein egutegitan agertuko diren aukeratzeko.'),
                WebAdminUi::text('Elige un nombre y un color. Asigna después la categoría desde la ficha del evento.',
                    'Aukeratu izena eta kolorea. Ondoren, esleitu kategoria ekitaldiaren fitxan.'),
            ],
            'venues', 'organizers' => [
                WebAdminUi::text('Guarda aquí los datos que vayas a utilizar en más de un evento.',
                    'Gorde hemen hainbat ekitalditan erabiliko dituzun datuak.'),
                WebAdminUi::text('En la ficha del evento, elige el lugar o la persona organizadora en la lista correspondiente.',
                    'Ekitaldiaren fitxan, hautatu lekua edo antolatzailea dagokion zerrendan.'),
            ],
            default => [
                WebAdminUi::text('Busca un título o crea un evento. Completa la fecha, el horario y el contenido de cada idioma.',
                    'Bilatu izenburua edo sortu ekitaldia. Bete data, ordutegia eta hizkuntza bakoitzeko edukia.'),
                WebAdminUi::text('Para cambiar una única fecha de una serie, añade una excepción.',
                    'Errepikatzen den ekitaldi baten data bakarra aldatzeko, gehitu salbuespena.'),
                WebAdminUi::text('Guarda un borrador para seguir trabajando. Al elegir Publicado y guardar, el evento se muestra en la web.',
                    'Gorde zirriborroa gero lanean jarraitzeko. Hautatu Argitaratuta eta gorde ekitaldia webgunean erakusteko.'),
            ],
        };
        return WebAdminContextHelp::steps(WebAdminUi::text('Cómo usar el calendario', 'Egutegia nola erabili'), $steps);
    }
    private function message(string $message, array $errors, bool $saved = false): string
    {
        if ($message === '' && $errors === []) return '';
        if ($saved && $errors === []) return '<div class="calendarAdmin-status" role="status" data-calendar-saved-notice><p>'.$this->e($message).'</p></div>';
        $html = '<div class="calendarAdmin-errors" role="alert"><p>'.$this->e($message).'</p><ul>';
        foreach ($errors as $field=>$reason) {
            $label = ['starts_local'=>WebAdminUi::text('Inicio', 'Hasiera'),'ends_local'=>WebAdminUi::text('Final', 'Amaiera'),'timezone'=>WebAdminUi::text('Zona horaria', 'Ordu-eremua'),'name'=>WebAdminUi::text('Nombre', 'Izena'),'color'=>WebAdminUi::text('Color', 'Kolorea'),'phone'=>WebAdminUi::text('Teléfono', 'Telefonoa'),'email'=>WebAdminUi::text('Correo electrónico', 'Helbide elektronikoa'),'website'=>WebAdminUi::text('Web', 'Webgunea'),'featured_media_id'=>WebAdminUi::text('Imagen destacada', 'Irudi nagusia'),'featured_alt'=>WebAdminUi::text('Descripción de la imagen', 'Irudiaren deskribapena'),'organizer_id'=>WebAdminUi::text('Organizador', 'Antolatzailea'),'venue_id'=>WebAdminUi::text('Lugar', 'Lekua'),'category_ids'=>WebAdminUi::text('Categorías', 'Kategoriak'),'occurrence_key'=>WebAdminUi::text('Fecha original de la ocurrencia', 'Errepikapenaren jatorrizko data'),'lock_version'=>WebAdminUi::text('Versión guardada', 'Gordetako bertsioa'),'action'=>WebAdminUi::text('Acción', 'Ekintza'),'localizations'=>WebAdminUi::text('Contenido por idioma', 'Edukia hizkuntzaren arabera'),'input'=>WebAdminUi::text('Datos del formulario', 'Inprimakiaren datuak')][$field] ?? WebAdminUi::text('Datos del evento', 'Ekitaldiaren datuak');
            if (preg_match('/^localizations\.([a-z-]+)\.(title|slug|description|name)$/',$field,$parts)) $label = ['title'=>WebAdminUi::text('Título', 'Izenburua'),'slug'=>WebAdminUi::text('Dirección amigable', 'Helbide irakurterraza'),'description'=>WebAdminUi::text('Descripción', 'Deskribapena'),'name'=>WebAdminUi::text('Nombre', 'Izena')][$parts[2]].' '.strtoupper($parts[1]);
            if (str_starts_with($field,'recurrence')) $label=WebAdminUi::text('Repetición', 'Errepikapena');
            $explanation = match ($reason) { 'incompatible_exception'=>WebAdminUi::text('Revisa las excepciones movidas: un evento de día completo necesita fechas de final conocidas, posteriores al inicio y a medianoche.', 'Berrikusi lekuz aldatutako salbuespenak. Egun osoko ekitaldiek hasieraren ondorengo amaiera ezaguna izan behar dute, gauerdian.'),'required_end'=>WebAdminUi::text('Indica el final conocido o selecciona que no se conoce; un evento de día completo necesita final.', 'Adierazi amaiera edo aukeratu ezezaguna dela. Egun osoko ekitaldiek amaiera behar dute.'),'invalid_interval'=>WebAdminUi::text('El final no puede ser anterior al inicio y la duración máxima es de 367 días.', 'Amaiera ezin da hasiera baino lehenagokoa izan. Gehieneko iraupena 367 egunekoa da.'),'all_day_zero_interval'=>WebAdminUi::text('Un evento de día completo debe terminar como mínimo al día siguiente.', 'Egun osoko ekitaldia gutxienez hurrengo egunean amaitu behar da.'),'published_slug_immutable'=>WebAdminUi::text('La dirección de un evento publicado se conserva.', 'Argitaratutako ekitaldiaren helbidea mantendu egiten da.'),'not_ready'=>WebAdminUi::text('Selecciona una imagen disponible en la biblioteca.', 'Hautatu liburutegian erabilgarri dagoen irudi bat.'),'not_in_series'=>WebAdminUi::text('Selecciona una fecha que pertenezca a esta serie.', 'Hautatu errepikapen honetako data bat.'),'unsupported_locale'=>WebAdminUi::text('Utiliza uno de los idiomas disponibles.', 'Erabili aukeran dagoen hizkuntza bat.'),default=>WebAdminUi::text('Revisa este campo.', 'Egiaztatu eremu hau.') };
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
        $html = '<div class="calendarAdmin-field"><label id="'.$this->e($id).'-label" for="'.$this->e($id).'">'.$this->e($label).'</label><select id="'.$this->e($id).'" name="'.$this->e($name).'"'.($multiple?' multiple':'').($categories?' data-calendar-category-select':'').$this->errorAttributes($name).'><option value="">' . WebAdminUi::text('Sin seleccionar', 'Hautatu gabe') . '</option>';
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
    private function statusLabel(string $status): string { return ['draft'=>WebAdminUi::text('Borrador', 'Zirriborroa'),'published'=>WebAdminUi::text('Publicado', 'Argitaratuta'),'cancelled'=>WebAdminUi::text('Cancelado', 'Bertan behera utzita'),'archived'=>WebAdminUi::text('Archivado', 'Artxibatuta')][$status] ?? WebAdminUi::text('Borrador', 'Zirriborroa'); }
    public static function plainDescription(string $html): string
    {
        $html = str_replace(["</p><p>", "<br>\n"], ["\n\n", "\n"], $html);
        $breaks = preg_replace('~<(?:br\s*/?|/(?:p|div|h[2-6]|blockquote|li))>~i',"\n",$html);
        return trim(html_entity_decode(strip_tags((string)$breaks),ENT_QUOTES|ENT_HTML5,'UTF-8'));
    }
    private function e(mixed $value): string { return htmlspecialchars(is_scalar($value)?(string)$value:'',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
}
