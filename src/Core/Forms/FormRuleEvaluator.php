<?php
declare(strict_types=1);
namespace App\Core\Forms;

use DateTimeImmutable;

/** The sole rule semantics shared by SSR, POST and the Admin simulator. */
final class FormRuleEvaluator
{
    public static function evaluate(FormDefinition $definition, array $values, DateTimeImmutable $clock): array
    {
        // Hidden and unavailable values must not activate dependent branches.
        // Compilation rejects cycles; removing inputs reaches a bounded fixed point.
        $count=count($definition->toArray()['fields']);
        for($pass=0;$pass<=$count;$pass++){
            $result=self::evaluatePass($definition,$values,$clock);$next=$values;
            foreach($result['fields'] as $id=>$visible)if(!$visible)unset($next[$id]);
            foreach($result['options'] as $id=>$allowed)if(isset($next[$id])){$selected=is_array($next[$id])?$next[$id]:[$next[$id]];
                if(count(array_filter($selected,'is_string'))!==count($selected)||array_diff($selected,$allowed)!==[])unset($next[$id]);}
            if($next===$values)return $result;$values=$next;
        }
        throw new FormDefinitionException('forms.rules_cycle');
    }
    private static function evaluatePass(FormDefinition $definition, array $values, DateTimeImmutable $clock): array
    {
        $data=$definition->project($clock); $facts=$definition->facts($clock);
        $fields=[];$blocks=[];$options=[];$required=[];$derived=[];$statuses=[];
        foreach($data['fields'] as $field){$fields[$field['id']]=true;if($field['required'])$required[$field['id']]=true;
            if($field['options']!==[])$options[$field['id']]=array_column(array_filter($field['options'],static fn($o)=>!$o['disabled']),'id');}
        foreach($data['blocks'] as $block)$blocks[$block['id']]=true;
        foreach($data['rule_sets'] as $set){$targetFields=[];$targetBlocks=[];$targetOptions=[];$matched=[];$unknown=false;
            foreach($set['rules'] as $rule){foreach($rule['show_fields'] as $id)$targetFields[$id]=true;foreach($rule['show_blocks'] as $id)$targetBlocks[$id]=true;
                foreach($rule['allow_options'] as $id=>$ids)$targetOptions[$id]=true;
                $condition=self::condition($rule['when'],$values,$data['fields'],$facts);
                if($condition===true)$matched[]=$rule;elseif($condition===null)$unknown=true;}
            $statuses[$set['id']]=$matched!==[]?'matched':($unknown?'unknown':'unmatched');
            $activeFields=[];$activeBlocks=[];$activeOptions=[];
            if($matched!==[]){foreach($matched as $rule){foreach($rule['show_fields'] as $id)$activeFields[$id]=true;foreach($rule['show_blocks'] as $id)$activeBlocks[$id]=true;
                    foreach($rule['allow_options'] as $id=>$ids)$activeOptions[$id]=array_values(array_unique(array_merge($activeOptions[$id]??[],$ids)));
                    foreach($rule['required_fields'] as $id)$required[$id]=true;
                    foreach($rule['set_values'] as $id=>$value){if(isset($derived[$id])&&$derived[$id]!==$value)throw new FormDefinitionException('forms.rules_conflict');$derived[$id]=$value;}}}
            elseif($set['fallback']==='show_all'){$activeFields=$targetFields;$activeBlocks=$targetBlocks;foreach($targetOptions as $id=>$_)$activeOptions[$id]=$options[$id];}
            foreach($targetFields as $id=>$_)$fields[$id]=$fields[$id]&&isset($activeFields[$id]);
            foreach($targetBlocks as $id=>$_)$blocks[$id]=$blocks[$id]&&isset($activeBlocks[$id]);
            foreach($targetOptions as $id=>$_)$options[$id]=array_values(array_intersect($options[$id],$activeOptions[$id]??[]));
        }
        foreach($required as $id=>$_)if(!$fields[$id])unset($required[$id]);
        foreach($derived as $id=>$value)if(!$fields[$id]||!in_array($value,$options[$id]??[],true))throw new FormDefinitionException('forms.rules_conflict');
        return ['fields'=>$fields,'blocks'=>$blocks,'options'=>$options,'required'=>array_keys($required),'derived'=>$derived,'sets'=>$statuses,'facts'=>$facts];
    }

    public static function condition(array $condition,array $values,array $fields,array $facts):?bool
    {
        foreach(['all','any'] as $branch)if(isset($condition[$branch])){$unknown=false;foreach($condition[$branch] as $child){$result=self::condition($child,$values,$fields,$facts);
                if($branch==='all'&&$result===false)return false;if($branch==='any'&&$result===true)return true;if($result===null)$unknown=true;}return $unknown?null:$branch==='all';}
        $id=$condition['field'];$value=$values[$id]??null;$op=$condition['op'];
        $empty=$value===null||$value===''||$value===[];
        if($empty)return $op==='filled'?false:null;
        $field=null;foreach($fields as $candidate)if($candidate['id']===$id){$field=$candidate;break;}
        if($field===null)return null;
        if($field['type']==='date'&&(!FormDefinition::date($value)||(isset($field['min'])&&$value<$field['min'])||(isset($field['max'])&&$value>$field['max'])))return null;
        if($field['type']==='checkbox'&&!is_bool($value))return null;
        if($field['type']==='number'&&(!is_int($value)&&!is_float($value)||!is_finite((float)$value)))return null;
        if($field['options']!==[]){$multiple=in_array($field['type'],['checkboxes','multiselect'],true);if($multiple!==is_array($value))return null;$selected=$multiple?$value:[$value];
            if(!array_is_list($selected)||count($selected)>100||count(array_filter($selected,'is_string'))!==count($selected))return null;
            $allowed=array_column(array_filter($field['options'],static fn($option)=>!$option['disabled']),'id');if(array_diff($selected,$allowed)!==[])return null;}
        elseif(!in_array($field['type'],['checkbox','number'],true)&&!is_string($value))return null;
        if($op==='filled')return $value!==false;
        if($op==='eq')return $value===$condition['value'];
        if($op==='in')return in_array($value,$condition['values'],true);
        if($op==='contains')return is_array($value)?in_array($condition['value'],$value,true):(is_string($value)&&is_string($condition['value'])&&str_contains($value,$condition['value']));
        if($op==='date_between')return FormDefinition::date($value)&&$value>=$condition['min']&&$value<=$condition['max'];
        if($op==='birth_year_age')$value=$facts['year']-(int)substr($value,0,4);
        if(!is_int($value)&&!is_float($value))return null;
        return $value>=$condition['min']&&($condition['max']===null||$value<=$condition['max']);
    }
}
