<?php
declare(strict_types=1);
require_once __DIR__.'/_calendarResources.php';
/** Header/H1: 3–14 word title supplied through the native H1 module; optional fallback=arc only when there is no usable photo. */
function controller_heroCalendar01(int $i=0,array $params=[]):string
{
    $content=is_string($params['{content}']??null)?$params['{content}']:'';if(preg_match_all('/<h1\b/i',$content)!==1)return '';
    $media=is_array($params['media']??null)?$params['media']:null;$image=liquidstack_calendar_media($media,$params['inline']??null);
    $fit=in_array($params['media_fit']??'auto',['auto','cover','contain'],true)?($params['media_fit']??'auto'):'auto';
    $width=is_int($media['width']??null)?$media['width']:0;$height=is_int($media['height']??null)?$media['height']:0;$largest=$width;
    foreach($media['variants']??[] as $variant)if(is_array($variant)&&is_int($variant['width']??null))$largest=max($largest,$variant['width']);
    $contained=$image!==''&&($fit==='contain'||($fit==='auto'&&($largest<1600||$height<1||$width/$height<1.2)));
    // A srcset/sizes pair can change the image's density-corrected intrinsic
    // width. Cap the layout from trusted source metadata as well as the slot.
    $nativeWidth=$contained&&$width>0?min($width,576):576;
    $size=$contained?'(min-width:800px) '.$nativeWidth.'px, min(90vw, '.$nativeWidth.'px)':'100vw';
    $image=str_replace(['loading="lazy"','sizes="(min-width:1400px) 30vw, (min-width:800px) 45vw, 85vw"'],['fetchpriority="high"','sizes="'.$size.'"'],$image);
    $fallback = ($params['fallback'] ?? null) === 'arc' ? 'heroCalendar01--text heroCalendar01--arc' : 'heroCalendar01--text';
    return render('App/templates/_heroCalendar01.html',['{id}'=>'heroCalendar01-'.sprintf('%02d',max(0,$i)),'{inline}'=>liquidstack_calendar_inline_root($params['inline']??null),'{media-size}'=>$contained?' style="--calendar-media-native-width:'.$nativeWidth.'px"':'','{class}'=>$image===''?$fallback:($contained?'heroCalendar01--contained':'heroCalendar01--image'),'{media}'=>$image,'{content}'=>$content]);
}
