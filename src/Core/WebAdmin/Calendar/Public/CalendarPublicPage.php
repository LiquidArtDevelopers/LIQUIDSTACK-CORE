<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Public;

final class CalendarPublicPage
{
    public function __construct(
        public readonly string $kind,
        public readonly string $locale,
        public readonly string $canonicalPath,
        public readonly string $title,
        public readonly string $description,
        public readonly array $data,
        public readonly array $alternates,
        public readonly array $upcoming = [],
        public readonly ?array $event = null,
        public readonly ?array $structuredData = null,
    ) {}
    /** Validated hex produces only scoped rules; no style attributes or free CSS. */
    public function categoryCss(): string
    {
        $colors=[];$walk=static function(mixed $value)use(&$walk,&$colors):void{if(!is_array($value))return;if(isset($value['color'])&&is_string($value['color'])&&preg_match('/\A#[0-9a-fA-F]{6}\z/',$value['color']))$colors[strtolower($value['color'])]=true;foreach($value as $child)if(is_array($child))$walk($child);};
        $walk($this->data);$walk($this->upcoming);$walk($this->event);$css='';
        foreach(array_keys($colors) as $color){$rgb=sscanf($color,'#%02x%02x%02x');$linear=static fn(int $c):float=>($c/255<=.04045)?$c/255/12.92:(($c/255+.055)/1.055)**2.4;$lum=.2126*$linear($rgb[0])+.7152*$linear($rgb[1])+.0722*$linear($rgb[2]);$text=($lum+.05)/.05 >= 1.05/($lum+.05)?'#000000':'#ffffff';$css.='.calendarCategory.calendarCategory--'.substr(hash('sha256',$color),0,12).'{background-color:'.$color.';color:'.$text.';--calendar-category-ink:'.$text.';}';}
        return $css;
    }
}
