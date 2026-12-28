<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Public;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

final class CalendarPublicText
{
    public static function labels(string $locale): array
    {
        $labels = match (explode('-', $locale)[0]) {
            'es' => ['title'=>'Calendario de eventos','upcoming'=>'Próximos eventos','details'=>'Información del evento','year'=>'Año','month'=>'Mes','week'=>'Semana','today'=>'Hoy','previous'=>'Anterior','next'=>'Siguiente','category'=>'Categoría','all'=>'Todas las categorías','filter'=>'Filtrar','empty'=>'No hay eventos publicados en este período.','loading'=>'Cargando eventos…','error'=>'No se ha podido actualizar el calendario. Inténtalo de nuevo.','all_day'=>'Todo el día','cancelled'=>'Cancelado','when'=>'Fecha y hora','timezone'=>'Zona horaria','venue'=>'Lugar','organizer'=>'Organiza','phone'=>'Teléfono','website'=>'Web del evento','more'=>'Ver todos','view_event'=>'Ver evento','back'=>'Volver al calendario','days'=>['Lun','Mar','Mié','Jue','Vie','Sáb','Dom'],'months'=>['enero','febrero','marzo','abril','mayo','junio','julio','agosto','septiembre','octubre','noviembre','diciembre']],
            'eu' => ['title'=>'Ekitaldien egutegia','upcoming'=>'Hurrengo ekitaldiak','details'=>'Ekitaldiaren informazioa','year'=>'Urtea','month'=>'Hilabetea','week'=>'Astea','today'=>'Gaur','previous'=>'Aurrekoa','next'=>'Hurrengoa','category'=>'Kategoria','all'=>'Kategoria guztiak','filter'=>'Iragazi','empty'=>'Ez dago argitaratutako ekitaldirik aldi honetan.','loading'=>'Ekitaldiak kargatzen…','error'=>'Ezin izan da egutegia eguneratu. Saiatu berriro.','all_day'=>'Egun osoa','cancelled'=>'Bertan behera','when'=>'Data eta ordua','timezone'=>'Ordu-eremua','venue'=>'Lekua','organizer'=>'Antolatzailea','phone'=>'Telefonoa','website'=>'Ekitaldiaren webgunea','more'=>'Guztiak ikusi','view_event'=>'Ekitaldia ikusi','back'=>'Egutegira itzuli','days'=>['Al','Ar','Az','Og','Or','Lr','Ig'],'months'=>['urtarrila','otsaila','martxoa','apirila','maiatza','ekaina','uztaila','abuztua','iraila','urria','azaroa','abendua']],
            default => ['title'=>'Event calendar','upcoming'=>'Upcoming events','details'=>'Event information','year'=>'Year','month'=>'Month','week'=>'Week','today'=>'Today','previous'=>'Previous','next'=>'Next','category'=>'Category','all'=>'All categories','filter'=>'Filter','empty'=>'There are no published events in this period.','loading'=>'Loading events…','error'=>'The calendar could not be updated. Please try again.','all_day'=>'All day','cancelled'=>'Cancelled','when'=>'Date and time','timezone'=>'Time zone','venue'=>'Location','organizer'=>'Organizer','phone'=>'Telephone','website'=>'Event website','more'=>'View all','view_event'=>'View event','back'=>'Back to calendar','days'=>['Mon','Tue','Wed','Thu','Fri','Sat','Sun'],'months'=>['January','February','March','April','May','June','July','August','September','October','November','December']],
        };
        $labels['series_finished']=match(explode('-',$locale)[0]){'es'=>'Serie sin próximas citas publicadas. Se muestra la fecha de inicio de la serie.','eu'=>'Ez dago argitaratutako hurrengo hitzordurik. Seriearen hasierako data ageri da.',default=>'No upcoming occurrences are published. The series start date is shown.'};
        $labels['organizer_phone']=match(explode('-',$locale)[0]){'es'=>'Teléfono de la organización','eu'=>'Antolatzailearen telefonoa',default=>'Organizer telephone'};
        $labels['organizer_website']=match(explode('-',$locale)[0]){'es'=>'Web de la organización','eu'=>'Antolatzailearen webgunea',default=>'Organizer website'};
        $labels['event_table']=match(explode('-',$locale)[0]){'es'=>'Tabla de datos del evento','eu'=>'Ekitaldiaren datuen taula',default=>'Event data table'};
        $labels['end_unknown']=match(explode('-',$locale)[0]){'es'=>'Sin hora de finalización indicada','eu'=>'Amaiera-ordurik zehaztu gabe',default=>'End time not specified'};
        $labels['day_legend'] = match (explode('-', $locale)[0]) {
            'es' => 'Tipos de jornada',
            'eu' => 'Egun motak',
            default => 'Day types',
        };
        $labels['grid_scroll'] = match (explode('-', $locale)[0]) {
            'es' => 'Desliza la tabla o usa las flechas para ver todos los días.',
            'eu' => 'Irristatu taula edo erabili geziak egun guztiak ikusteko.',
            default => 'Swipe or use the arrow keys to see all days.',
        };
        return $labels;
    }
    public static function escape(mixed $text): string { return htmlspecialchars(is_scalar($text) ? (string) $text : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    public static function url(mixed $url): string
    {
        if (!is_string($url) || $url === '' || preg_match('/[\x00-\x20\x7f\\\\<>"\x27`]/', $url) || str_contains($url, '//') && !str_starts_with($url, 'https://') && !str_starts_with($url, 'http://')) return '';
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) return $url;
        $parts = parse_url($url);
        return is_array($parts) && in_array($parts['scheme'] ?? '', ['https','http'], true) && filter_var($url,FILTER_VALIDATE_URL) && !isset($parts['user']) && !isset($parts['pass']) ? $url : '';
    }
    public static function color(mixed $color): string { return is_string($color) && preg_match('/\A#[0-9a-fA-F]{6}\z/', $color) ? $color : '#4b5563'; }
    public static function description(string $source,int $sectionLevel=2,string $tableLabel='Event data table'): string
    {
        $sectionLevel=max(2,min(6,$sectionLevel));
        if (!str_contains($source, '<')) return implode('', array_map(static fn(string $p):string => '<p>'.nl2br(self::escape($p),false).'</p>', preg_split('/\R\s*\R/u',trim($source)) ?: []));
        $document = new DOMDocument(); $previous = libxml_use_internal_errors(true);
        try { $document->loadHTML('<?xml encoding="UTF-8"><div id="calendar-description">'.$source.'</div>', LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING); }
        finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
        $root=$document->getElementById('calendar-description');
        $render = static function(DOMNode $node) use (&$render,$sectionLevel,$tableLabel):string {
            if($node instanceof DOMText)return self::escape($node->data);
            if(!$node instanceof DOMElement)return '';
            $tag=strtolower($node->tagName);if(in_array($tag,['script','style','iframe','object','embed','svg','math'],true))return '';
            $inner='';foreach($node->childNodes as $child)$inner.=$render($child);
            if(!in_array($tag,['p','br','strong','b','em','i','u','s','code','pre','ul','ol','li','blockquote','a','h2','h3','h4','h5','h6','table','caption','thead','tbody','tfoot','tr','th','td'],true))return $inner;
            if($tag==='br')return '<br>';
            $attrs='';if($tag==='a'){$value=$node->getAttribute('href');$href=self::url($value);if($href===''&&preg_match('/\Amailto:([^\s?]+)\z/',$value,$email)&&filter_var($email[1],FILTER_VALIDATE_EMAIL))$href=$value;if($href===''&&preg_match('/\Atel:\+?[0-9]{6,15}\z/',$value))$href=$value;if($href==='')return $inner;$attrs=' href="'.self::escape($href).'"';}
            if(in_array($tag,['th','td'],true)){
                foreach(['colspan','rowspan'] as $name){$value=$node->getAttribute($name);if(preg_match('/\A[1-9][0-9]{0,2}\z/D',$value)&&(int)$value<=100)$attrs.=' '.$name.'="'.(int)$value.'"';}
                $scope=$node->getAttribute('scope');if($tag==='th'&&in_array($scope,['row','col','rowgroup','colgroup'],true))$attrs.=' scope="'.$scope.'"';
            }
            if(preg_match('/\Ah[2-6]\z/',$tag))$tag='h'.min(6,(int)substr($tag,1)+$sectionLevel-1);
            $html='<'.$tag.$attrs.'>'.$inner.'</'.$tag.'>';
            return $tag==='table'?'<div class="sectionCalendarEvent01-table" role="region" tabindex="0" aria-label="'.self::escape($tableLabel).'">'.$html.'</div>':$html;
        };
        $html='';if($root)foreach($root->childNodes as $child)$html.=$render($child);return $html;
    }
    public static function excerpt(string $source,int $length=220):string
    {
        $text=trim(preg_replace('/\s+/u',' ',strip_tags(self::description($source)))??'');
        preg_match('/\A.{0,'.max(1,min(500,$length)).'}/us',$text,$match);return $match[0]??'';
    }
}
