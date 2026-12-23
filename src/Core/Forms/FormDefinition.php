<?php
declare(strict_types=1);
namespace App\Core\Forms;

use DateTimeImmutable;
use DateTimeZone;

/** Immutable, bounded executable configuration. Copy is plain text, never code. */
final class FormDefinition
{
    public const TYPES = ['text','email','tel','date','textarea','select','radio','checkbox','checkboxes','multiselect','number'];
    private function __construct(private readonly array $data) {}

    public static function fromArray(#[\SensitiveParameter] array $input): self
    {
        self::keys($input, ['schema_version','key','revision','action','locales','timezone','fields','blocks','rule_sets','copy']);
        if (($input['schema_version'] ?? null) !== 1 || !self::id($input['key'] ?? null)
            || !is_int($input['revision'] ?? null) || $input['revision'] < 1
            || !self::id($input['action'] ?? null)) self::fail();
        $locales = $input['locales'] ?? null;
        if (!is_array($locales) || !array_is_list($locales) || count($locales)<1 || count($locales)>12) self::fail();
        foreach ($locales as $locale) if (!is_string($locale) || preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/', $locale)!==1) self::fail();
        if(count(array_unique($locales))!==count($locales))self::fail();
        $zone=$input['timezone']??'UTC';
        if (!is_string($zone) || !in_array($zone,DateTimeZone::listIdentifiers(),true)) self::fail();
        $fields=[];
        foreach (self::list($input['fields']??null,64,1) as $field) {
            if (!is_array($field)) self::fail();
            self::keys($field,['id','type','required','max_length','min','max','options','autocomplete','derived','max_selections','past_only','date_range','digits_length']);
            $id=$field['id']??null; $type=$field['type']??null;
            if (!self::id($id) || isset($fields[$id]) || !in_array($type,self::TYPES,true)) self::fail();
            foreach (['required','derived','past_only'] as $flag) if (isset($field[$flag])&&!is_bool($field[$flag])) self::fail();
            if(isset($field['past_only'])&&$type!=='date'||($field['derived']??false)&&!in_array($type,['select','radio'],true))self::fail();
            if(array_key_exists('digits_length',$field)&&($type!=='text'||!is_int($field['digits_length'])||$field['digits_length']<1||$field['digits_length']>256))self::fail();
            $max=$field['max_length']??($type==='textarea'?2000:500);
            if (!is_int($max)||$max<1||$max>8192) self::fail();
            $options=[];
            foreach (self::list($field['options']??[],100) as $option) {
                if (!is_array($option)) self::fail(); self::keys($option,['id','disabled']);
                if (!self::id($option['id']??null)||isset($options[$option['id']])||(isset($option['disabled'])&&!is_bool($option['disabled']))) self::fail();
                $options[$option['id']]=['id'=>$option['id'],'disabled'=>$option['disabled']??false];
            }
            $hasOptions=in_array($type,['select','radio','checkboxes','multiselect'],true);
            if ($hasOptions===($options===[])) self::fail();
            if (isset($field['max_selections'])&&(!is_int($field['max_selections'])||$field['max_selections']<1||$field['max_selections']>count($options)||!in_array($type,['checkboxes','multiselect'],true))) self::fail();
            $autocomplete=$field['autocomplete']??'off';
            if (!is_string($autocomplete)||preg_match('/\A[a-z][a-z0-9 -]{0,79}\z/',$autocomplete)!==1) self::fail();
            foreach (['min','max'] as $limit) if (isset($field[$limit])) {
                $value=$field[$limit];
                if ($type==='date') { if (!self::date($value)&&$value!=='today') self::fail(); }
                elseif ($type==='number') { if ((!is_int($value)&&!is_float($value))||!is_finite((float)$value)) self::fail(); }
                else self::fail();
            }
            if (isset($field['min'],$field['max'])&&$field['min']!=='today'&&$field['max']!=='today'&&$field['min']>$field['max']) self::fail();
            if (isset($field['date_range'])) {
                $range=$field['date_range'];
                if ($type!=='date'||!is_array($range)) self::fail(); self::keys($range,['mode','min','max']);
                if (($range['mode']??null)!=='calendar_birth_age'||!is_int($range['min']??null)||$range['min']<0||$range['min']>9998
                    ||!array_key_exists('max',$range)||($range['max']!==null&&(!is_int($range['max'])||$range['max']<$range['min']||$range['max']>9998))) self::fail();
            }
            $fields[$id]=['id'=>$id,'type'=>$type,'required'=>$field['required']??false,'derived'=>$field['derived']??false,
                'max_length'=>$max,'autocomplete'=>$autocomplete,'options'=>array_values($options)]
                +array_intersect_key($field,array_flip(['min','max','max_selections','past_only','date_range','digits_length']));
        }
        $blocks=[];
        foreach (self::list($input['blocks']??[],64) as $block) {
            if (!is_array($block)) self::fail(); self::keys($block,['id','type']);
            if (!self::id($block['id']??null)||isset($blocks[$block['id']])||!in_array($block['type']??null,['text','notice','table'],true)) self::fail();
            $blocks[$block['id']]=$block;
        }
        $sets=[];$derived=[];$conditionFields=[];$ruleCount=0;
        foreach (self::list($input['rule_sets']??[],16) as $set) {
            if (!is_array($set)) self::fail(); self::keys($set,['id','fallback','rules']);
            if (!self::id($set['id']??null)||isset($sets[$set['id']])||!in_array($set['fallback']??'show_all',['show_all','hide'],true)) self::fail();
            $rules=[];
            foreach (self::list($set['rules']??null,64,1) as $rule) {
                if (++$ruleCount>128||!is_array($rule)) self::fail();
                self::keys($rule,['id','when','show_fields','show_blocks','allow_options','required_fields','set_values']);
                if (!self::id($rule['id']??null)||isset($rules[$rule['id']])) self::fail();
                $nodes=0; self::condition($rule['when']??null,$fields,$conditionFields,0,$nodes);
                foreach (['show_fields','required_fields'] as $name) self::references($rule[$name]??[],array_keys($fields));
                self::references($rule['show_blocks']??[],array_keys($blocks));
                foreach (['allow_options','set_values'] as $effect) {
                    if (!is_array($rule[$effect]??[])) self::fail();
                    foreach ($rule[$effect]??[] as $name=>$values) {
                        if (!isset($fields[$name])||$fields[$name]['options']===[]) self::fail();
                        $known=array_column($fields[$name]['options'],'id');
                        if ($effect==='allow_options') self::references($values,$known);
                        else { if (!is_string($values)||!in_array($values,$known,true)||!in_array($fields[$name]['type'],['select','radio'],true)) self::fail(); $derived[$name]=true; }
                    }
                }
                $rules[$rule['id']]=['id'=>$rule['id'],'when'=>$rule['when'],'show_fields'=>$rule['show_fields']??[],
                    'show_blocks'=>$rule['show_blocks']??[],'allow_options'=>$rule['allow_options']??[],
                    'required_fields'=>$rule['required_fields']??[],'set_values'=>$rule['set_values']??[]];
            }
            $sets[$set['id']]=['id'=>$set['id'],'fallback'=>$set['fallback']??'show_all','rules'=>array_values($rules)];
        }
        if (array_intersect_key($derived,$conditionFields)!==[]) self::fail('forms.rules_cycle');
        // Visibility/option dependencies may be chained, but never cyclic.
        // Required-only edges do not alter a condition's input and are harmless.
        $graph=[];
        foreach($sets as $set){$sources=[];$targets=[];
            foreach($set['rules'] as $rule){$nodes=0;self::condition($rule['when'],$fields,$sources,0,$nodes);foreach($rule['show_fields'] as $id)$targets[$id]=true;foreach(array_keys($rule['allow_options']+$rule['set_values']) as $id)$targets[$id]=true;}
            foreach($sources as $source=>$_)foreach($targets as $target=>$_)$graph[$source][$target]=true;
        }
        $visiting=[];$visited=[];
        $visit=function(string $id)use(&$visit,&$visiting,&$visited,$graph):void{if(isset($visiting[$id]))self::fail('forms.rules_cycle');if(isset($visited[$id]))return;$visiting[$id]=true;foreach($graph[$id]??[] as $target=>$_)$visit($target);unset($visiting[$id]);$visited[$id]=true;};
        foreach(array_keys($fields) as $id)$visit($id);
        $copy=$input['copy']??null;
        if (!is_array($copy)||array_diff(array_keys($copy),$locales)!==[]) self::fail();
        $normalizedCopy=[];$tableDimensions=[];
        foreach ($locales as $locale) {
            $c=$copy[$locale]??null;if (!is_array($c)) self::fail();self::keys($c,['title','intro','submit','success','fields','blocks']);
            $out=['title'=>self::text($c['title']??null,200,true),'intro'=>self::text($c['intro']??''),
                'submit'=>self::text($c['submit']??null,100,true),'success'=>self::text($c['success']??null,1000,true),'fields'=>[],'blocks'=>[]];
            if (!is_array($c['fields']??null)||array_diff(array_keys($c['fields']),array_keys($fields))!==[]) self::fail();
            foreach ($fields as $id=>$field) {
                $f=$c['fields'][$id]??null;if (!is_array($f))self::fail();self::keys($f,['label','help','placeholder','options']);
                $fc=['label'=>self::text($f['label']??null,300,true),'help'=>self::text($f['help']??''),'placeholder'=>self::text($f['placeholder']??'',300),'options'=>[]];
                if (!is_array($f['options']??[])||array_diff(array_keys($f['options']??[]),array_column($field['options'],'id'))!==[])self::fail();
                foreach ($field['options'] as $option) $fc['options'][$option['id']]=self::text($f['options'][$option['id']]??null,1000,true);
                $out['fields'][$id]=$fc;
            }
            if (!is_array($c['blocks']??[])||array_diff(array_keys($c['blocks']??[]),array_keys($blocks))!==[])self::fail();
            foreach ($blocks as $id=>$block) {
                $b=$c['blocks'][$id]??null;if(!is_array($b))self::fail();self::keys($b,['title','text','columns','rows']);
                $bc=['title'=>self::text($b['title']??'',300),'text'=>self::text($b['text']??''),'columns'=>[],'rows'=>[]];
                if ($block['type']==='table') {
                    if(trim($bc['title'])==='')self::fail('forms.table_title_required');
                    foreach(self::list($b['columns']??null,8,1)as$column)$bc['columns'][]=self::text($column,300,true);
                    foreach(self::list($b['rows']??[],40)as$row){if(!is_array($row)||!array_is_list($row)||count($row)!==count($bc['columns']))self::fail();$bc['rows'][]=array_map(static fn($v)=>self::text($v,2000),$row);}
                    $dimensions=[count($bc['columns']),count($bc['rows'])];if(isset($tableDimensions[$id])&&$tableDimensions[$id]!==$dimensions)self::fail('forms.copy_structure_mismatch');$tableDimensions[$id]=$dimensions;
                }elseif(isset($b['columns'])&&$b['columns']!==[]||isset($b['rows'])&&$b['rows']!==[])self::fail();
                $out['blocks'][$id]=$bc;
            }
            $normalizedCopy[$locale]=$out;
        }
        $data=['schema_version'=>1,'key'=>$input['key'],'revision'=>$input['revision'],'action'=>$input['action'],
            'locales'=>$locales,'timezone'=>$zone,'fields'=>array_values($fields),'blocks'=>array_values($blocks),
            'rule_sets'=>array_values($sets),'copy'=>$normalizedCopy];
        if(strlen(json_encode($data,JSON_THROW_ON_ERROR))>262144)self::fail('forms.definition_too_large');
        return new self($data);
    }

    public function key(): string{return $this->data['key'];}
    public function revision(): int{return $this->data['revision'];}
    public function hash(): string{return hash('sha256',json_encode($this->data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));}
    public function toArray(): array{return $this->data;}
    public function copy(string $locale): array {if(!isset($this->data['copy'][$locale]))self::fail('forms.locale_unknown');return $this->data['copy'][$locale];}
    public function facts(DateTimeImmutable $clock): array
    {
        $today=$clock->setTimezone(new DateTimeZone($this->data['timezone']))->format('Y-m-d');$year=(int)substr($today,0,4);$ranges=[];
        foreach($this->data['fields']as$field)if(isset($field['date_range'])){
            $range=self::birthRange($field['date_range']['min'],$field['date_range']['max'],$year,$today);
            if(isset($field['min']))$range['min']=max($range['min'],$field['min']==='today'?$today:$field['min']);
            if(isset($field['max']))$range['max']=min($range['max'],$field['max']==='today'?$today:$field['max']);
            $ranges[$field['id']]=$range;
        }
        return ['today'=>$today,'year'=>$year,'date_ranges'=>$ranges];
    }
    /** Public projection contains raw editable copy and date limits, never personal input. */
    public function project(DateTimeImmutable $clock): array
    {
        $data=$this->data;$facts=$this->facts($clock);
        foreach($data['fields']as&$field){foreach(['min','max']as$bound)if(($field[$bound]??null)==='today')$field[$bound]=$facts['today'];
            if(($field['past_only']??false)===true)$field['max']=min($field['max']??$facts['today'],$facts['today']);
            if(isset($facts['date_ranges'][$field['id']])){$r=$facts['date_ranges'][$field['id']];$field['min']=$r['min'];$field['max']=$r['max'];}}
        unset($field);
        $project=function(array $condition)use(&$project,$facts):array{
            foreach(['all','any']as$branch)if(isset($condition[$branch]))return[$branch=>array_map($project,$condition[$branch])];
            if($condition['op']==='birth_year_age'){$r=self::birthRange($condition['min'],$condition['max'],$facts['year'],$facts['today']);return['field'=>$condition['field'],'op'=>'date_between','min'=>$r['min'],'max'=>$r['max']];}
            return$condition;
        };
        foreach($data['rule_sets']as&$set)foreach($set['rules']as&$rule)$rule['when']=$project($rule['when']);unset($set,$rule);
        return$data;
    }
    public static function birthRange(int $min,?int $max,int $year,string $today):array
    {
        $from=$max===null?1:max(1,$year-$max);$to=$year-$min;
        return['min'=>sprintf('%04d-01-01',$from),'max'=>$to<1?'0000-01-01':min(sprintf('%04d-12-31',$to),$today)];
    }
    public static function date(mixed $value):bool{return is_string($value)&&preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/',$value)===1&&checkdate((int)substr($value,5,2),(int)substr($value,8,2),(int)substr($value,0,4));}
    private static function condition(mixed $node,array $fields,array &$refs,int $depth,int &$count):void
    {
        if(!is_array($node)||$depth>6||++$count>256)self::fail();
        foreach(['all','any']as$branch)if(array_key_exists($branch,$node)){
            if(count($node)!==1)self::fail();foreach(self::list($node[$branch],32,1)as$child)self::condition($child,$fields,$refs,$depth+1,$count);return;}
        self::keys($node,['field','op','value','values','min','max']);$id=$node['field']??null;$op=$node['op']??null;
        if(!is_string($id)||!isset($fields[$id])||!in_array($op,['eq','in','contains','filled','between','birth_year_age','date_between'],true))self::fail();$refs[$id]=true;
        if($op==='filled'){if(count($node)!==2)self::fail();return;}
        $expectedKeys=match($op){'eq','contains'=>['field','op','value'],'in'=>['field','op','values'],default=>['field','op','min','max']};
        if(array_diff(array_keys($node),$expectedKeys)!==[])self::fail();
        if($op==='eq'||$op==='contains'){if(!array_key_exists('value',$node))self::fail();self::conditionValue($node['value'],$fields[$id],$op);}
        if($op==='in'){foreach(self::list($node['values']??null,100,1)as$v)self::conditionValue($v,$fields[$id],$op);}
        if(in_array($op,['between','birth_year_age'],true)){if((!is_int($node['min']??null)&&!is_float($node['min']??null))||!is_finite((float)$node['min']))self::fail();if(!array_key_exists('max',$node)||($node['max']!==null&&((!is_int($node['max'])&&!is_float($node['max']))||!is_finite((float)$node['max']))))self::fail();if($node['max']!==null&&$node['min']>$node['max'])self::fail();}
        if($op==='between'&&$fields[$id]['type']!=='number')self::fail();
        if($op==='birth_year_age'&&($fields[$id]['type']!=='date'||!is_int($node['min'])||$node['min']<0||$node['min']>9998||($node['max']!==null&&(!is_int($node['max'])||$node['max']>9998))))self::fail();
        if($op==='date_between'&&($fields[$id]['type']!=='date'||!self::date($node['min']??null)||!self::date($node['max']??null)||$node['min']>$node['max']))self::fail();
        if($fields[$id]['options']!==[]){$known=array_column($fields[$id]['options'],'id');foreach($op==='in'?($node['values']??[]):(isset($node['value'])?[$node['value']]:[])as$v)if(!in_array($v,$known,true))self::fail();}
    }
    private static function conditionValue(mixed $value,array $field,string $op):void
    {
        $type=$field['type'];
        if($op==='contains'&&!in_array($type,['text','textarea','email','tel','checkboxes','multiselect'],true))self::fail();
        if($type==='checkbox'){if(!is_bool($value))self::fail();return;}
        if($type==='number'){if((!is_int($value)&&!is_float($value))||!is_finite((float)$value))self::fail();return;}
        if(!is_string($value))self::fail();self::text($value,8192);
        if($type==='date'&&!self::date($value))self::fail();
        if(in_array($type,['checkboxes','multiselect'],true)&&$op!=='contains')self::fail();
    }
    private static function references(mixed $values,array $known):void{foreach(self::list($values,128)as$value)if(!is_string($value)||!in_array($value,$known,true))self::fail();if(count(array_unique($values))!==count($values))self::fail();}
    private static function id(mixed $value):bool{return is_string($value)&&preg_match('/\A[a-z][a-z0-9_]{0,63}\z/',$value)===1;}
    private static function list(mixed $value,int $max,int $min=0):array{if(!is_array($value)||!array_is_list($value)||count($value)<$min||count($value)>$max)self::fail();return$value;}
    private static function text(mixed $value,int $max=8000,bool $required=false):string{if(!is_string($value)||preg_match('//u',$value)!==1||strlen($value)>$max||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value)||$required&&trim($value)==='')self::fail();return$value;}
    private static function keys(array $value,array $allowed):void{if(array_diff(array_keys($value),$allowed)!==[])self::fail();}
    private static function fail(string $issue='forms.definition_invalid'):never{throw new FormDefinitionException($issue);}
}
