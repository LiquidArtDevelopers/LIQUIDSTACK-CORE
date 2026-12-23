<?php
declare(strict_types=1);
namespace App\Core\Forms;

/** Neutral executable fixtures used by the resource showroom and isolated tests. */
final class FormExamples
{
    public static function contact():array
    {
        $fields=[['id'=>'name','type'=>'text','required'=>true,'max_length'=>160,'autocomplete'=>'name'],['id'=>'email','type'=>'email','required'=>true,'max_length'=>254,'autocomplete'=>'email'],['id'=>'message','type'=>'textarea','required'=>true,'max_length'=>4000],['id'=>'privacy','type'=>'checkbox','required'=>true]];
        $copy=[];foreach(['es','eu'] as $locale){$es=$locale==='es';$copy[$locale]=['title'=>$es?'Contacta con nosotros':'Jarri gurekin harremanetan','intro'=>'','submit'=>$es?'Enviar':'Bidali','success'=>$es?'Hemos recibido tu mensaje.':'Zure mezua jaso dugu.','fields'=>[
                'name'=>['label'=>$es?'Nombre y apellidos':'Izen-abizenak'],'email'=>['label'=>$es?'Correo electrónico':'Helbide elektronikoa'],'message'=>['label'=>$es?'Mensaje':'Mezua'],'privacy'=>['label'=>$es?'He leído y acepto la política de privacidad.':'Pribatutasun politika irakurri eta onartu dut.']],'blocks'=>[]];}
        return ['schema_version'=>1,'key'=>'contact_basic','revision'=>1,'action'=>'contact','locales'=>['es','eu'],'timezone'=>'Europe/Madrid','fields'=>$fields,'blocks'=>[],'rule_sets'=>[],'copy'=>$copy];
    }
    public static function conditional():array
    {
        $data=self::contact();$data['key']='conditional_example';$data['fields']=array_merge(array_slice($data['fields'],0,2),[
            ['id'=>'birth_date','type'=>'date','required'=>true,'past_only'=>true,'date_range'=>['mode'=>'calendar_birth_age','min'=>0,'max'=>100]],
            ['id'=>'sex','type'=>'select','required'=>true,'options'=>[['id'=>'female'],['id'=>'male'],['id'=>'other']]],
            ['id'=>'level','type'=>'radio','required'=>true,'options'=>[['id'=>'beginner'],['id'=>'experienced']]],
            ['id'=>'category_id','type'=>'select','required'=>true,'options'=>[['id'=>'junior'],['id'=>'open']]],
            ['id'=>'schedule_id','type'=>'select','required'=>true,'options'=>[['id'=>'afternoon'],['id'=>'evening']]],
        ],array_slice($data['fields'],2));
        $data['blocks']=[['id'=>'junior_info','type'=>'table'],['id'=>'open_info','type'=>'notice'],['id'=>'experienced_info','type'=>'text']];
        $data['rule_sets']=[['id'=>'birth_categories','fallback'=>'show_all','rules'=>[
            ['id'=>'junior','when'=>['field'=>'birth_date','op'=>'birth_year_age','min'=>0,'max'=>15],'show_blocks'=>['junior_info'],'allow_options'=>['category_id'=>['junior'],'schedule_id'=>['afternoon']],'set_values'=>['category_id'=>'junior']],
            ['id'=>'open','when'=>['field'=>'birth_date','op'=>'birth_year_age','min'=>16,'max'=>null],'show_blocks'=>['open_info'],'allow_options'=>['category_id'=>['open'],'schedule_id'=>['evening']],'set_values'=>['category_id'=>'open']],
        ]],['id'=>'level_information','fallback'=>'hide','rules'=>[['id'=>'experienced','when'=>['all'=>[['field'=>'level','op'=>'eq','value'=>'experienced'],['field'=>'sex','op'=>'in','values'=>['female','male','other']]]],'show_blocks'=>['experienced_info']]]]];
        foreach($data['locales'] as $locale){$es=$locale==='es';$data['copy'][$locale]['title']=$es?'Formulario condicional':'Baldintzapeko formularioa';$data['copy'][$locale]['intro']=$es?'Categorías calculadas por año natural {year}.':'{year} urte naturalaren arabera kalkulatutako kategoriak.';
            $data['copy'][$locale]['fields']+=['birth_date'=>['label'=>$es?'Fecha de nacimiento':'Jaioteguna'],'sex'=>['label'=>$es?'Sexo':'Sexua','options'=>['female'=>$es?'Femenino':'Emakumea','male'=>$es?'Masculino':'Gizona','other'=>$es?'Otro / prefiero no indicarlo':'Beste bat / ez dut adierazi nahi']],
                'level'=>['label'=>$es?'Nivel':'Maila','options'=>['beginner'=>$es?'Iniciación':'Hastapena','experienced'=>$es?'Con experiencia':'Esperientziarekin']],
                'category_id'=>['label'=>$es?'Categoría':'Kategoria','options'=>['junior'=>$es?'Escuela':'Eskola','open'=>$es?'Abierta':'Irekia']],
                'schedule_id'=>['label'=>$es?'Horario':'Ordutegia','options'=>['afternoon'=>$es?'17:00–18:30':'17:00–18:30','evening'=>$es?'18:30–20:00':'18:30–20:00']]];
            $data['copy'][$locale]['blocks']=['junior_info'=>['title'=>$es?'Escuela':'Eskola','text'=>$es?'Categoría hasta 15 años según año de nacimiento.':'15 urte arteko kategoria, jaiotza-urtearen arabera.','columns'=>[$es?'Modalidad':'Modalitatea',$es?'Información':'Informazioa'],'rows'=>[[$es?'Mensual':'Hilekoa',$es?'Consulta las condiciones del curso.':'Kontsultatu ikastaroaren baldintzak.']]],'open_info'=>['title'=>$es?'Categoría abierta':'Kategoria irekia','text'=>$es?'Desde 16 años según año de nacimiento.':'16 urtetik aurrera, jaiotza-urtearen arabera.'],'experienced_info'=>['title'=>$es?'Con experiencia':'Esperientziarekin','text'=>$es?'Indica tu experiencia en el mensaje.':'Adierazi zure esperientzia mezuan.']];
        }
        return $data;
    }
}
