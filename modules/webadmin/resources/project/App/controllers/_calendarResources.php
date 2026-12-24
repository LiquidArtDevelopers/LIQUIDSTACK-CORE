<?php
declare(strict_types=1);

function liquidstack_calendar_escape(mixed $value): string { return htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function liquidstack_calendar_inline_root(mixed $value): string
{
    if(!is_array($value)||($value['provider']??null)!=='calendar'||($value['owner']??null)!=='admin'
        ||!is_string($value['event_id']??null)||preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i',$value['event_id'])!==1
        ||!is_string($value['locale']??null)||preg_match('/\A[a-z]{2}(?:-[a-z0-9]{2,8})?\z/',$value['locale'])!==1
        ||!is_int($value['revision']??null)||$value['revision']<1
        ||!is_string($value['hash']??null)||preg_match('/\A[a-f0-9]{64}\z/',$value['hash'])!==1)return '';
    foreach(['context'=>'/context','save'=>''] as $key=>$suffix)if(!is_string($value[$key]??null)||preg_match('~\A/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+/calendar/inline'.preg_quote($suffix,'~').'\z~',$value[$key])!==1)return '';
    $metadata=array_intersect_key($value,array_flip(['provider','owner','event_id','locale','revision','hash','context','save']));
    return ' data-calendar-inline="'.liquidstack_calendar_escape(json_encode($metadata,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)).'"';
}
function liquidstack_calendar_inline_field(mixed $inline,string $field): string
{
    // Opt in explicitly. A malformed native event must never fall back to editable JSON.
    if (is_array($inline) && ($inline['owner'] ?? '') === 'catalog' && !isset($inline['provider'])
        && in_array($field, ['title', 'description', 'venue_id', 'organizer_id'], true)
        && is_array($inline['keys'] ?? null)) {
        return liquidstack_calendar_copy_binding(['key' => $inline['keys'][$field] ?? null]);
    }
    if(!in_array($field,\App\Core\WebAdmin\Calendar\CalendarInlineCopyInput::FIELDS,true)||liquidstack_calendar_inline_root($inline)==='')return '';
    return ' data-inline-provider="calendar" data-calendar-copy-field="'.$field.'" data-lang="calendar_native_'.$field.'" data-lang-format="ssr"';
}
function liquidstack_calendar_copy_binding(mixed $entry): string
{
    $key=is_array($entry)?($entry['key']??null):null;
    return is_string($key)&&preg_match('/\A[a-zA-Z][a-zA-Z0-9_]{0,179}\z/',$key)===1?' data-lang="'.liquidstack_calendar_escape($key).'" data-lang-format="text"':'';
}
function liquidstack_calendar_url(mixed $value): string
{
    if (!is_string($value) || $value === '' || preg_match('/[\x00-\x20\x7f\\\\<>"\x27`]/', $value)) return '';
    if (str_starts_with($value,'/') && !str_starts_with($value,'//')) return $value;
    $url=parse_url($value);return is_array($url) && in_array($url['scheme']??'', ['http','https'],true) && filter_var($value,FILTER_VALIDATE_URL) && !isset($url['user']) && !isset($url['pass']) ? $value : '';
}
function liquidstack_calendar_category_class(mixed $color): string
{
    $hex=is_string($color)&&preg_match('/\A#[0-9a-fA-F]{6}\z/',$color)?strtolower($color):'#4b5563';
    return 'calendarCategory--'.substr(hash('sha256',$hex),0,12);
}
function liquidstack_calendar_badges(mixed $categories,bool $links=false): string
{
    if (!is_array($categories)) return '';
    $html = '';
    foreach (array_slice($categories, 0, 20) as $category) {
        if (!is_array($category) || !is_string($category['name'] ?? null) || trim($category['name']) === '') continue;
        $url = $links ? liquidstack_calendar_url($category['url'] ?? null) : '';
        $tag = $url === '' ? 'span' : 'a';
        $html .= '<' . $tag . ' class="calendarCategory ' . liquidstack_calendar_category_class($category['color'] ?? null) . '"'
            . ($url !== '' ? ' href="' . liquidstack_calendar_escape($url) . '"' : '')
            . liquidstack_calendar_copy_binding($category['name_copy'] ?? null)
            . '>' . liquidstack_calendar_escape($category['name']) . '</' . $tag . '>';
    }
    return $html;
}
function liquidstack_calendar_media(mixed $media,mixed $inline=null): string
{
    if(!is_array($media)||($src=liquidstack_calendar_url($media['src']??null))==='')return '';
    $width=is_int($media['width']??null)&&$media['width']>0?$media['width']:960;$height=is_int($media['height']??null)&&$media['height']>0?$media['height']:640;
    $srcset=[];foreach($media['variants']??[] as $variant){if(!is_array($variant)||!is_int($variant['width']??null)||$variant['width']<1||$variant['width']>2560)continue;$url=liquidstack_calendar_url($variant['url']??null);if($url!=='')$srcset[$variant['width']]=$url.' '.$variant['width'].'w';}ksort($srcset);
    return '<img src="'.liquidstack_calendar_escape($src).'" alt="'.liquidstack_calendar_escape($media['alt']??'').'" width="'.$width.'" height="'.$height.'" loading="lazy" decoding="async" draggable="false"'.liquidstack_calendar_inline_field($inline,'featured_alt').($srcset?' srcset="'.liquidstack_calendar_escape(implode(', ',$srcset)).'" sizes="(min-width:1400px) 30vw, (min-width:800px) 45vw, 85vw"':'').'>';
}
function liquidstack_calendar_card(array $event,int $heading=3):string
{
    $title=is_string($event['title']??null)?trim($event['title']):'';$href=liquidstack_calendar_url($event['url']??null);if($title===''||$href==='')return '';
    $level=max(2,min(6,$heading));$time=liquidstack_calendar_escape($event['date_label']??'');$datetime=is_string($event['starts_at']??null)&&preg_match('/\A\d{4}-\d{2}-\d{2}T[0-9:+.Z-]+\z/',$event['starts_at'])?' datetime="'.liquidstack_calendar_escape($event['starts_at']).'"':'';
    return '<article class="sectionCalendarSlider01-card" data-calendar-card'.liquidstack_calendar_inline_root($event['inline']??null).'>'.liquidstack_calendar_media($event['media']??null,$event['inline']??null).'<div class="sectionCalendarSlider01-body"><div class="calendarCategories">'.liquidstack_calendar_badges($event['categories']??[]).'</div><time'.$datetime.liquidstack_calendar_inline_field($event['inline']??null,'schedule').'>'.$time.'</time><h'.$level.'><a href="'.liquidstack_calendar_escape($href).'"'.liquidstack_calendar_inline_field($event['inline']??null,'title').'>'.liquidstack_calendar_escape($title).'</a></h'.$level.'>'.(!empty($event['cancelled_label'])?'<p class="calendarCancelled">'.liquidstack_calendar_escape($event['cancelled_label']).'</p>':'').'<p'.liquidstack_calendar_inline_field($event['inline']??null,'venue_id').'>'.liquidstack_calendar_escape($event['venue_label']??'').'</p></div></article>';
}
