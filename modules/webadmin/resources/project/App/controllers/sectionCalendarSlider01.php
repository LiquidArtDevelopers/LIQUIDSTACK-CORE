<?php
declare(strict_types=1);
require_once __DIR__.'/_calendarResources.php';
/** Section/H2 + event article/H3. Heading 2–8 words; items 0–26, real runtime data only. */
function controller_sectionCalendarSlider01(int $i=0,array $params=[]):string
{
    if (($params['collection']['visible'] ?? true) !== true) return '';
    $data=is_array($params['items_data']??null)?$params['items_data']:[];$labels=is_array($params['labels']??null)?$params['labels']:[];$levels=resolve_header_levels($params,'{header-primary}',2);$heading=max(2,$levels['base']);$cards='';$count=0;
    foreach(array_slice($data,0,26) as $event){if(!is_array($event))continue;$card=liquidstack_calendar_card($event,min(6,$heading+1));if($card!==''){$cards.=$card;++$count;}}
    $id='sectionCalendarSlider01-'.sprintf('%02d',max(0,$i));$e='liquidstack_calendar_escape';
    $collection=is_array($params['collection']??null)?$params['collection']:[];$key=$collection['key']??'';$binding='';$attribute='';
    if(is_string($key)&&preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/',$key)===1){$id='sectionCalendarSlider01-'.$key.'-'.sprintf('%02d',max(0,$i));$binding=liquidstack_calendar_copy_binding($collection['copy']['upcoming']??null);$attribute=' data-calendar-collection="'.$e($key).'"';}
    return render('App/templates/_sectionCalendarSlider01.html',['{id}'=>$id,'{collection-attributes}'=>$attribute,'{empty-attribute}'=>$count===0?' hidden':'','{heading}'=>'<h'.$heading.' id="'.$id.'-heading"'.$binding.'>'.$e($params['title']??$collection['copy']['upcoming']['text']??$labels['upcoming']??'').'</h'.$heading.'>','{cards}'=>$cards,'{previous}'=>$e($labels['previous']??'Previous'),'{next}'=>$e($labels['next']??'Next'),'{tabindex}'=>$count>1?' tabindex="0"':'']);
}
