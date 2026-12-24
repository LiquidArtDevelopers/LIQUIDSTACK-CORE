<?php
declare(strict_types=1);
require_once __DIR__.'/_calendarResources.php';
/** Section/H2: event information. Title 2–8 words; sanitized description, 0/N metadata rows. */
function controller_sectionCalendarEvent01(int $i=0,array $params=[]):string
{
    $event=$params['event']??null;$labels=$params['labels']??null;if(!is_array($event)||!is_array($labels))return '';$e='liquidstack_calendar_escape';$rows='';$levels=resolve_header_levels($params,'{header-primary}',2);$level=max(2,$levels['base']);
    foreach(['when'=>'date_label','timezone'=>'timezone','venue'=>'venue_label','organizer'=>'organizer_label'] as $label=>$key){$field=match($label){'when'=>'schedule','venue'=>'venue_id','organizer'=>'organizer_id',default=>null};if(is_string($event[$key]??null)&&$event[$key]!=='')$rows.='<div><dt>'.$e($labels[$label]??$label).'</dt><dd'.($field!==null?liquidstack_calendar_inline_field($event['inline']??null,$field):'').'>'.$e($event[$key]).'</dd></div>';}
    foreach(['phone','organizer_phone'] as $phoneKey){$phone=$event[$phoneKey]??'';$digits=is_string($phone)?preg_replace('/[ ()\.-]/','',$phone):'';if(is_string($digits)&&preg_match('/\A\+?[0-9]{6,15}\z/',$digits))$rows.='<div><dt>'.$e($labels[$phoneKey]??'').'</dt><dd><a href="tel:'.$e($digits).'"'.($phoneKey==='phone'?liquidstack_calendar_inline_field($event['inline']??null,'phone'):'').'>'.$e($phone).'</a></dd></div>';}
    $website=liquidstack_calendar_url($event['website']??null);if($website!=='')$rows.='<div><dt>'.$e($labels['website']??'').'</dt><dd><a href="'.$e($website).'"'.liquidstack_calendar_inline_field($event['inline']??null,'website').'>'.$e($website).'</a></dd></div>';
    $organizerWebsite=liquidstack_calendar_url($event['organizer_website']??null);if($organizerWebsite!=='')$rows.='<div><dt>'.$e($labels['organizer_website']??'').'</dt><dd><a href="'.$e($organizerWebsite).'">'.$e($organizerWebsite).'</a></dd></div>';
    $description=\App\Core\WebAdmin\Calendar\Public\CalendarPublicText::description(is_string($event['description']??null)?$event['description']:'',$level,(string)($labels['event_table']??'Event data table'));
    $map='';$mapUrl=liquidstack_calendar_url($event['map_url']??null);if($mapUrl!==''&&str_starts_with($mapUrl,'https://'))$map='<p><a href="'.$e($mapUrl).'">'.$e($event['venue_label']??$labels['venue']??'').'</a></p>';
    $back=liquidstack_calendar_url($params['index_url']??null);if($back!=='')$map.='<p class="calendarBack"><a href="'.$e($back).'">'.$e($labels['back']??'').'</a></p>';
    $id='sectionCalendarEvent01-'.sprintf('%02d',max(0,$i));
    $inline = $event['inline'] ?? null;
    $details = (string) ($labels['details'] ?? '');
    $heading = $e($details);
    $title = $event['title'] ?? '';
    // A catalogue heading may include a non-editable resource prefix.
    if (($inline['owner'] ?? '') === 'catalog' && is_string($title)
        && $title !== '' && str_ends_with($details, $title)) {
        $heading = $e(substr($details, 0, -strlen($title)))
            . '<span' . liquidstack_calendar_inline_field($inline, 'title') . '>' . $e($title) . '</span>';
    }
    return render('App/templates/_sectionCalendarEvent01.html', [
        '{id}' => $id,
        '{inline}' => liquidstack_calendar_inline_root($inline),
        '{description-inline}' => liquidstack_calendar_inline_field($inline, 'description'),
        '{series-notice}' => !empty($event['series_notice']) ? '<p>' . $e($event['series_notice']) . '</p>' : '',
        '{heading}' => '<h' . $level . ' id="' . $id . '-heading"' . liquidstack_calendar_inline_field($inline, 'properties')
            . '>' . $heading . '</h' . $level . '>',
        '{cancelled}' => !empty($event['cancelled_label']) ? '<p class="calendarCancelled">' . $e($event['cancelled_label']) . '</p>' : '',
        '{categories}' => liquidstack_calendar_badges($event['categories'] ?? [], true),
        '{description}' => $description,
        '{details}' => $rows,
        '{map}' => $map,
    ]);
}
