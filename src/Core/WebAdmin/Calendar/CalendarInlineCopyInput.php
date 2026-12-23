<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar;

/** Bounded native editorial owner; never a language-file or arbitrary event patch. */
final class CalendarInlineCopyInput
{
    public const FIELDS=['title','description','featured_alt','featured','schedule','properties','phone','website','venue_id','organizer_id'];
    private const EVENT_FIELDS=['public_id','lock_version','status','timezone','starts_local','ends_local','all_day','category_ids','organizer_id','venue_id','phone','website','featured_media_id','featured_alt','localizations','recurrence'];
    public static function fingerprint(array $event): string
    {
        $copies=[];
        foreach($event['localizations']??[] as $locale=>$copy)$copies[$locale]=['title'=>(string)($copy['title']??''),'slug'=>(string)($copy['slug']??''),'description'=>(string)($copy['description']??'')];
        ksort($copies);
        return hash('sha256',json_encode(['id'=>$event['public_id']??'','revision'=>$event['lock_version']??0,'status'=>$event['status']??'','copy'=>$copies,
            'editorial'=>self::properties($event)],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    }
    public static function copy(array $event,string $locale): array
    {
        $copy=$event['localizations'][$locale]??null;
        if(!is_array($copy))CalendarEventInput::fail('locale','unsupported_locale');
        return ['title'=>(string)$copy['title'],'description'=>(string)$copy['description'],'featured_alt'=>(string)($event['featured_alt']??''),
            'featured'=>self::json(['featured_media_id'=>$event['featured_media_id']??null,'featured_alt'=>(string)($event['featured_alt']??'')]),
            'schedule'=>self::json(['starts_local'=>(string)($event['starts_local']??''),'ends_local'=>$event['ends_local']??null,'all_day'=>(bool)($event['all_day']??false)]),
            'properties'=>self::json(self::properties($event)),
            'phone'=>(string)($event['phone']??''),'website'=>(string)($event['website']??''),'venue_id'=>(string)($event['venue_id']??''),'organizer_id'=>(string)($event['organizer_id']??'')];
    }
    public static function patch(array $event,string $locale,string $field,string $value): array
    {
        if(!in_array($field,self::FIELDS,true))CalendarEventInput::fail('field','not_editable');
        self::copy($event,$locale);
        $input=array_intersect_key($event,array_flip(self::EVENT_FIELDS));
        if(in_array($field,['featured','schedule','properties'],true)){
            try{$patch=json_decode($value,true,4,JSON_THROW_ON_ERROR);}catch(\JsonException){CalendarEventInput::fail($field,'invalid_editorial_group');}
            $keys=match($field){'featured'=>['featured_media_id','featured_alt'],'schedule'=>['starts_local','ends_local','all_day'],default=>['starts_local','ends_local','all_day','featured_media_id','featured_alt','phone','website','venue_id','organizer_id']};
            if(!is_array($patch)||array_is_list($patch)||count($patch)!==count($keys)||array_diff(array_keys($patch),$keys)!==[])CalendarEventInput::fail($field,'invalid_editorial_group');
            foreach($patch as $key=>$entry)$input[$key]=$entry;
        }elseif(in_array($field,['featured_alt','phone','website','venue_id','organizer_id'],true))$input[$field]=$value===''?null:$value;
        else $input['localizations'][$locale][$field]=$value;
        return CalendarEventInput::event($input);
    }
    private static function properties(array $event):array
    {
        return ['starts_local'=>(string)($event['starts_local']??''),'ends_local'=>$event['ends_local']??null,'all_day'=>(bool)($event['all_day']??false),
            'featured_media_id'=>$event['featured_media_id']??null,'featured_alt'=>(string)($event['featured_alt']??''),'phone'=>$event['phone']??null,
            'website'=>$event['website']??null,'venue_id'=>$event['venue_id']??null,'organizer_id'=>$event['organizer_id']??null];
    }
    private static function json(array $value):string{return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
}
