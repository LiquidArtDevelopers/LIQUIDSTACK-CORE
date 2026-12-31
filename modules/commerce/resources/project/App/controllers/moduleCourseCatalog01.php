<?php
declare(strict_types=1);

/** Schedules, availability and prices are managed data. Editorial content belongs to the parent section. */
function controller_moduleCourseCatalog01(int $i=0,array $params=[]): string
{
    $escape=static fn(string $text):string=>htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $locale=($params['locale']??'es')==='eu'?'eu':'es';
    $eu=$locale==='eu';
    $portal=($params['portal']??false)===true;
    $endpoint=$channel='';
    if (!$portal) {
        $file=dirname(__DIR__).'/config/scheduled.php';
        if (!is_file($file)||is_link($file)) return '';
        $config=require $file;
        $channel=$params['channel']??'';
        if (!is_string($channel)||!isset($config['channels'][$channel])) return '';
        $endpoint=$config['paths'][$locale]??'';
        if (!$endpoint || !preg_match('~^/(?!/)[\pL\pN._/-]+$~uD',$endpoint)) return '';
    }
    return render('App/templates/_moduleCourseCatalog01.html',[
        '{instance}'=>(string)max(0,$i),
        '{view}'=>($params['view']??'')==='cards'?'cards':'week',
        '{level}'=>(string)max(2,min(5,(int)($params['header_level']??2))),
        '{label}'=>$escape($params['label']??($eu?'Ikastaroak':'Cursos')),
        '{locale}'=>$locale,
        '{endpoint}'=>$escape($endpoint),
        '{channel}'=>$escape($channel),
        '{mode}'=>$portal?'portal':'embedded',
        '{locale-region}'=>$portal?'':' data-language-ssr-region',
        '{loading}'=>$eu?'Ordutegiak kargatzen…':'Cargando horarios…',
    ]);
}
