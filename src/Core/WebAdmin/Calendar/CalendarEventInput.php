<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;

/** Typed editorial input shared by native HTTP and application ports. */
final class CalendarEventInput
{
    public static function event(array $input): array
    {
        self::keys($input, ['public_id','lock_version','status','timezone','starts_local','ends_local','all_day','category_ids','organizer_id','venue_id','phone','website','featured_media_id','featured_alt','localizations','recurrence']);
        $out = self::identity($input);
        $out['status'] = $input['status'] ?? 'draft';
        if (!in_array($out['status'], ['draft','published','cancelled','archived'], true)) self::fail('status');
        $out['timezone'] = $input['timezone'] ?? 'UTC';
        if (!is_string($out['timezone']) || !in_array($out['timezone'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) self::fail('timezone');
        $start = self::date($input['starts_local'] ?? null, $out['timezone'], 'starts_local');
        $endValue=$input['ends_local']??null;
        $end = $endValue===null||$endValue===''?null:self::date($endValue, $out['timezone'], 'ends_local');
        if ($end!==null && ($end < $start || $end->getTimestamp() - $start->getTimestamp() > 367 * 86400)) self::fail('ends_local', 'invalid_interval');
        $out['starts_local'] = $start->format('Y-m-d\TH:i');
        $out['ends_local'] = $end?->format('Y-m-d\TH:i');
        $out['starts_at'] = self::utc($start); $out['ends_at'] = $end===null?null:self::utc($end);
        $out['all_day'] = $input['all_day'] ?? false;
        if (!is_bool($out['all_day'])) self::fail('all_day');
        if ($out['all_day'] && $end===null) self::fail('ends_local','required_end');
        if ($out['all_day'] && $end==$start) self::fail('ends_local','all_day_zero_interval');
        if ($out['all_day'] && ($start->format('H:i') !== '00:00' || $end?->format('H:i') !== '00:00')) self::fail('all_day', 'midnight_required');
        $ids = $input['category_ids'] ?? [];
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > 20) self::fail('category_ids');
        $out['category_ids'] = [];
        foreach ($ids as $id) { self::uuid($id, 'category_ids'); $out['category_ids'][] = $id; }
        $out['category_ids'] = array_values(array_unique($out['category_ids'])); sort($out['category_ids']);
        foreach (['organizer_id','venue_id','featured_media_id'] as $field) {
            $out[$field] = $input[$field] ?? null;
            if ($out[$field] !== null) self::uuid($out[$field], $field);
        }
        $out['phone'] = self::text($input['phone'] ?? null, 'phone', 80, true);
        $out['website'] = self::url($input['website'] ?? null, 'website');
        $out['featured_alt'] = self::text($input['featured_alt'] ?? null, 'featured_alt', 300, true);
        $locales = $input['localizations'] ?? null;
        if (!is_array($locales) || $locales === [] || count($locales) > 8) self::fail('localizations');
        $out['localizations'] = [];
        foreach ($locales as $locale => $entry) {
            if (!is_string($locale) || preg_match('/\A[a-z]{2}(?:-[a-z0-9]{2,8})?\z/D', $locale) !== 1 || !is_array($entry)) self::fail('localizations');
            self::keys($entry, ['title','slug','description']);
            $title=self::text($entry['title'] ?? null, 'localizations.'.$locale.'.title', 200);
            $out['localizations'][$locale] = [
                'title' => $title,
                'slug' => self::slugOrTitle($entry['slug']??null,$title, 'localizations.'.$locale.'.slug'),
                'description' => self::html($entry['description'] ?? '', 'localizations.'.$locale.'.description'),
            ];
        }
        ksort($out['localizations']);
        $out['recurrence'] = self::recurrence($input['recurrence'] ?? ['frequency'=>'none']);
        if ($out['recurrence']['until'] !== null && $out['recurrence']['until'] < $start->format('Y-m-d')) self::fail('recurrence.until');
        return $out;
    }

    public static function recurrence(array $input): array
    {
        self::keys($input, ['frequency','interval','weekdays','until','count']);
        $frequency = $input['frequency'] ?? 'none';
        if (!in_array($frequency, ['none','daily','weekly','monthly','yearly'], true)) self::fail('recurrence.frequency');
        $interval = $input['interval'] ?? 1;
        if (!is_int($interval) || $interval < 1 || $interval > 52) self::fail('recurrence.interval');
        $days = $input['weekdays'] ?? [];
        if (!is_array($days) || !array_is_list($days) || count($days) > 7) self::fail('recurrence.weekdays');
        foreach ($days as $day) if (!is_int($day) || $day < 1 || $day > 7) self::fail('recurrence.weekdays');
        $days = array_values(array_unique($days)); sort($days);
        if ($frequency !== 'weekly' && $days !== []) self::fail('recurrence.weekdays');
        $count = $input['count'] ?? null;
        if ($count !== null && (!is_int($count) || $count < 1 || $count > 500)) self::fail('recurrence.count');
        $until = $input['until'] ?? null;
        if ($until !== null) {
            if (!is_string($until) || preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $until) !== 1 || substr($until,0,4)<'1900' || substr($until,0,4)>'2199') self::fail('recurrence.until','beyond_supported_range');
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $until, new DateTimeZone('UTC'));
            if (!$date || $date->format('Y-m-d') !== $until) self::fail('recurrence.until');
        }
        if ($until !== null && $count !== null) self::fail('recurrence', 'exclusive_end_conditions');
        if ($frequency === 'none') return ['frequency'=>'none','interval'=>1,'weekdays'=>[],'until'=>null,'count'=>null];
        return ['frequency'=>$frequency,'interval'=>$interval,'weekdays'=>$days,'until'=>$until,'count'=>$count];
    }

    public static function directory(string $kind, array $input): array
    {
        self::kind($kind);
        $extra = match ($kind) { 'categories' => ['slug','color'], 'organizers' => ['phone','email','website'], 'venues' => ['address','city','country','latitude','longitude'] };
        self::keys($input, array_merge(['public_id','lock_version','name','localizations'], $extra));
        $out = self::identity($input);
        $out['name'] = self::text($input['name'] ?? null, 'name', 180);
        $out['localizations'] = $input['localizations'] ?? [];
        if (!is_array($out['localizations']) || count($out['localizations']) > 8) self::fail('localizations');
        foreach ($out['localizations'] as $locale => $entry) {
            if (!is_string($locale) || preg_match('/\A[a-z]{2}(?:-[a-z0-9]{2,8})?\z/D', $locale) !== 1 || !is_array($entry)) self::fail('localizations');
            self::keys($entry, ['name']);
            $out['localizations'][$locale] = ['name'=>self::text($entry['name'] ?? null, 'localizations.'.$locale.'.name', 180)];
        }
        ksort($out['localizations']);
        foreach ($extra as $field) {
            $value = $input[$field] ?? null;
            $out[$field] = match ($field) {
                'slug' => self::slugOrTitle($value,$out['name'],$field),
                'color' => self::color($value),
                'website' => self::url($value, $field),
                'email' => self::email($value),
                'latitude','longitude' => self::coordinate($value, $field),
                default => self::text($value, $field, 300, true),
            };
        }
        return $out;
    }

    public static function identity(array $input): array
    {
        $id = $input['public_id'] ?? null;
        if ($id !== null) self::uuid($id, 'public_id');
        $version = $input['lock_version'] ?? 0;
        if (!is_int($version) || $version < 0 || $version > 2147483646) self::fail('lock_version');
        return ['public_id'=>$id, 'lock_version'=>$version];
    }
    public static function date(mixed $value, string $zone, string $field): DateTimeImmutable
    {
        if (!is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}\z/D', $value) !== 1 || substr($value,0,4) < '1900' || substr($value,0,4) > '2199') self::fail($field);
        $naive = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone('UTC'));
        if (!$naive || $naive->format('Y-m-d\TH:i') !== $value) self::fail($field, 'invalid_local_time');
        $timezone = new DateTimeZone($zone);
        $candidates = [];
        foreach ($timezone->getTransitions($naive->getTimestamp()-172800,$naive->getTimestamp()+172800) ?: [] as $transition) {
            $instant = (new DateTimeImmutable('@'.($naive->getTimestamp()-(int)$transition['offset'])))->setTimezone($timezone);
            if ($instant->format('Y-m-d\TH:i') === $value) $candidates[$instant->getTimestamp()] = $instant;
        }
        if ($candidates === []) self::fail($field, 'invalid_local_time');
        ksort($candidates, SORT_NUMERIC);
        // A repeated wall time always means its earlier instant/offset. Gaps
        // have no candidate and are rejected instead of silently rolling on.
        return reset($candidates);
    }
    public static function utc(DateTimeImmutable $date): string { return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'); }
    public static function uuid(mixed $value, string $field = 'public_id'): string
    {
        if (!is_string($value) || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $value) !== 1) self::fail($field);
        return $value;
    }
    public static function kind(string $kind): void { if (!in_array($kind, ['categories','organizers','venues'], true)) self::fail('kind'); }
    public static function keys(array $input, array $allowed): void { if (array_diff(array_keys($input), $allowed) !== []) self::fail('input', 'unknown_field'); }
    public static function fail(string $field, string $reason = 'invalid'): never { throw new CalendarException('calendar.validation', [$field=>$reason]); }
    private static function slug(mixed $value, string $field): string
    {
        if (!is_string($value) || strlen($value) > 180 || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $value) !== 1) self::fail($field);
        return $value;
    }
    private static function slugOrTitle(mixed $value,string $title,string $field): string
    {
        if($value===null||$value==='') {
            $normalized=\Normalizer::normalize($title,\Normalizer::FORM_D);
            $plain=preg_replace('/\p{M}+/u','',is_string($normalized)?$normalized:$title);
            $ascii=function_exists('iconv')?iconv('UTF-8','ASCII//TRANSLIT',(string)$plain):$plain;
            $value=trim((string)preg_replace('/[^a-z0-9]+/','-',strtolower(is_string($ascii)?$ascii:'')),'-');
            $value=rtrim(substr($value,0,180),'-');
        }
        return self::slug($value,$field);
    }
    private static function text(mixed $value, string $field, int $max, bool $nullable = false): ?string
    {
        if ($nullable && ($value === null || $value === '')) return null;
        if (!is_string($value) || trim($value) === '' || preg_match('//u',$value) !== 1 || preg_match_all('/./us',$value) > $max || preg_match('/[\x00-\x1F\x7F]/',$value)) self::fail($field);
        return trim($value);
    }
    private static function url(mixed $value, string $field): ?string
    {
        $value = self::text($value, $field, 2048, true);
        if ($value === null) return null;
        $parts = parse_url($value);
        if (!filter_var($value,FILTER_VALIDATE_URL) || !$parts || !in_array($parts['scheme'] ?? '',['http','https'],true) || isset($parts['user']) || isset($parts['pass'])) self::fail($field);
        return $value;
    }
    private static function email(mixed $value): ?string
    {
        $value = self::text($value,'email',254,true);
        if ($value !== null && !filter_var($value,FILTER_VALIDATE_EMAIL)) self::fail('email');
        return $value;
    }
    private static function color(mixed $value): string
    {
        if (!is_string($value) || preg_match('/\A#[0-9a-fA-F]{6}\z/D',$value)!==1) self::fail('color');
        return strtolower($value);
    }
    private static function coordinate(mixed $value,string $field): ?float
    {
        if ($value === null || $value === '') return null;
        if ((!is_float($value)&&!is_int($value)) || !is_finite((float)$value) || abs($value)>($field==='latitude'?90:180)) self::fail($field);
        return (float)$value;
    }
    private static function html(mixed $value,string $field): string
    {
        if (!is_string($value) || strlen($value)>100000 || preg_match('//u',$value)!==1 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$value)) self::fail($field);
        if(!class_exists(DOMDocument::class)) throw new CalendarException('calendar.configuration');
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument();
            $dom->loadHTML('<?xml encoding="UTF-8"><div id="calendar-body">'.$value.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
            $root = $dom->getElementById('calendar-body');
            if (!$root) self::fail($field,'unsafe_html');
            foreach ($dom->getElementsByTagName('*') as $element) {
                if ($element === $root) continue;
                $ancestor=$element->parentNode;while($ancestor!==null&&$ancestor!==$root)$ancestor=$ancestor->parentNode;
                if($ancestor!==$root)self::fail($field,'unsafe_html');
                $tag=strtolower($element->tagName);
                if (!in_array($tag,['p','br','strong','b','em','i','u','s','ul','ol','li','h2','h3','h4','h5','h6','blockquote','a','span','code','pre','table','caption','thead','tbody','tfoot','tr','th','td'],true)) self::fail($field,'unsafe_html');
                foreach ($element->attributes as $attribute) {
                    if (in_array($tag,['th','td'],true) && in_array($attribute->name,['colspan','rowspan'],true)) {
                        if (preg_match('/\A[1-9][0-9]{0,2}\z/D',$attribute->value)!==1 || (int)$attribute->value>100) self::fail($field,'unsafe_html');
                        continue;
                    }
                    if ($tag==='th' && $attribute->name==='scope') {
                        if (!in_array($attribute->value,['row','col','rowgroup','colgroup'],true)) self::fail($field,'unsafe_html');
                        continue;
                    }
                    if ($tag!=='a' || !in_array($attribute->name,['href','title'],true)) self::fail($field,'unsafe_html');
                    if ($attribute->name==='href') {
                        $href = $attribute->value;
                        if (preg_match('/[\x00-\x20\x7F\\\\]/',$href) || !(preg_match('~\Ahttps?://~i',$href) || preg_match('~\Amailto:[^\s@]+@[^\s@]+\z~',$href) || preg_match('~\Atel:[+0-9(). -]+\z~',$href) || preg_match('~\A/(?!/)[a-zA-Z0-9/_-]*\z~',$href))) self::fail($field,'unsafe_html');
                    }
                }
            }
            $html = '';
            foreach ($root->childNodes as $child) $html .= $dom->saveHTML($child);
            return $html;
        } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
    }
}
