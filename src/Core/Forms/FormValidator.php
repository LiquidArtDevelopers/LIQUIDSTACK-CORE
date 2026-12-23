<?php
declare(strict_types=1);
namespace App\Core\Forms;
use DateTimeImmutable;

final class FormValidator
{
    /** Canonical values and authoritative server rules; no unregistered data survives. */
    public static function validate(FormDefinition $definition,#[\SensitiveParameter] array $raw,string $locale,DateTimeImmutable $clock):array
    {
        $data=$definition->project($clock);$values=[];$errors=[];$fields=array_column($data['fields'],null,'id');
        if(array_diff(array_keys($raw),array_keys($fields))!==[])throw new FormDefinitionException('forms.fields_unknown');
        foreach($fields as $id=>$field){$type=$field['type'];$value=$raw[$id]??(in_array($type,['checkboxes','multiselect'],true)?[]:($type==='checkbox'?false:''));
            if($type==='checkbox'){
                if(!in_array($value,['1','',true,false,1,0],true)){$errors[$id]=FormsText::get('field',$locale);$value=false;}else$value=in_array($value,['1',true,1],true);
            }elseif(in_array($type,['checkboxes','multiselect'],true)){
                if(!is_array($value)||!array_is_list($value)||count($value)>100||count(array_filter($value,'is_string'))!==count($value)||count(array_unique($value,SORT_REGULAR))!==count($value)){$errors[$id]=FormsText::get('field',$locale);$value=[];}
            }else{
                if(!is_string($value)&&!($type==='number'&&(is_int($value)||is_float($value)))){$errors[$id]=FormsText::get('field',$locale);$value='';}
                else{$value=trim((string)$value);$multiline=$type==='textarea';if(strlen($value)>32768||preg_match('//u',$value)!==1||preg_match_all('/./us',$value)>$field['max_length']||preg_match($multiline?'/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/':'/[\x00-\x1F\x7F]/',$value)){$errors[$id]=FormsText::get('field',$locale);$value='';}}
                if($value!==''&&$type==='number'){if(!is_numeric($value)||!is_finite((float)$value)){$errors[$id]=FormsText::get('field',$locale);$value='';}else$value=str_contains($value,'.')||stripos($value,'e')!==false?(float)$value:(int)$value;}
            }
            $values[$id]=$value;
        }
        // Invalid condition inputs become unknown, never a trustworthy trigger.
        $conditionValues=$values;foreach($errors as $id=>$_)unset($conditionValues[$id]);
        $evaluation=FormRuleEvaluator::evaluate($definition,$conditionValues,$clock);
        foreach($fields as $id=>$field){$value=$values[$id];$present=!($value===''||$value===false||$value===[]);$type=$field['type'];
            if(!$evaluation['fields'][$id]){if($present)$errors[$id]=FormsText::get('group',$locale);unset($values[$id]);continue;}
            if(isset($evaluation['derived'][$id])){if($present&&$value!==$evaluation['derived'][$id])$errors[$id]=FormsText::get('group',$locale);else{$value=$evaluation['derived'][$id];$values[$id]=$value;$present=true;}}
            if(!$present){if(in_array($id,$evaluation['required'],true))$errors[$id]=FormsText::get('field',$locale);continue;}
            if($field['options']!==[]){$selected=is_array($value)?$value:[$value];if(array_diff($selected,$evaluation['options'][$id])!==[]||(isset($field['max_selections'])&&count($selected)>$field['max_selections']))$errors[$id]=FormsText::get('group',$locale);continue;}
            if($type==='email'&&filter_var($value,FILTER_VALIDATE_EMAIL)===false)$errors[$id]=FormsText::get('email',$locale);
            if(isset($field['digits_length'])){$digits=preg_replace('/\s+/u','',$value);if(!is_string($digits)||strlen($digits)!==$field['digits_length']||preg_match('/\A[0-9]+\z/',$digits)!==1)$errors[$id]=FormsText::get('field',$locale);}
            if($type==='tel'&&(preg_match('/\A\+?[0-9 ().-]{6,30}\z/',$value)!==1||strlen(preg_replace('/[^0-9]/','',$value))<6||strlen(preg_replace('/[^0-9]/','',$value))>15))$errors[$id]=FormsText::get('phone',$locale);
            if($type==='date'&&(!FormDefinition::date($value)||(isset($field['min'])&&$value<$field['min'])||(isset($field['max'])&&$value>$field['max'])))$errors[$id]=FormsText::get('date',$locale);
            if($type==='number'&&((isset($field['min'])&&$value<$field['min'])||(isset($field['max'])&&$value>$field['max'])))$errors[$id]=FormsText::get('field',$locale);
        }
        return ['values'=>$values,'errors'=>$errors,'evaluation'=>$evaluation];
    }
    /** Bounded redisplay only; never use this instead of validate(). */
    public static function redisplay(FormDefinition $definition,#[\SensitiveParameter] array $raw):array
    {
        $values=[];foreach($definition->toArray()['fields'] as $field){$id=$field['id'];$value=$raw[$id]??null;if($value===null)continue;
            if($field['type']==='checkbox')$values[$id]=in_array($value,['1',true,1],true);
            elseif(in_array($field['type'],['checkboxes','multiselect'],true))$values[$id]=is_array($value)?array_values(array_filter(array_slice($value,0,100),static fn($v)=>is_string($v)&&in_array($v,array_column($field['options'],'id'),true))):[];
            elseif((is_string($value)||is_int($value)||is_float($value))&&strlen((string)$value)<=32768&&preg_match('//u',(string)$value)===1&&preg_match_all('/./us',(string)$value)<=$field['max_length']&&!preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',(string)$value))$values[$id]=trim((string)$value);
        }return $values;
    }
}
