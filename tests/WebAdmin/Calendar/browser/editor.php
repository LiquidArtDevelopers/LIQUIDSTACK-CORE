<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__, 4);
require $root.'/vendor/autoload.php';
use App\Core\WebAdmin\Calendar\Http\CalendarHtmlRenderer;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;
$dirs=['categories'=>[
    ['public_id'=>'10000000-0000-4000-8000-000000000001','name'=>'Atletismo','color'=>'#245eb4'],
    ['public_id'=>'10000000-0000-4000-8000-000000000002','name'=>'Actividades del club','color'=>'#cf5574'],
], 'venues'=>[['public_id'=>'20000000-0000-4000-8000-000000000001','name'=>'Instalaciones del club']],
'organizers'=>[['public_id'=>'30000000-0000-4000-8000-000000000001','name'=>'Equipo de organización']]];
$event=['public_id'=>'40000000-0000-4000-8000-000000000001','starts_local'=>'2030-02-05T17:30','ends_local'=>'2030-02-05T19:30','timezone'=>'UTC',
'category_ids'=>[$dirs['categories'][0]['public_id']], 'localizations'=>['es'=>['title'=>'Jornada de puertas abiertas', 'slug'=>'jornada-puertas-abiertas',
'description'=>'Una jornada para descubrir las instalaciones y conocer todas las actividades del club.']]];
$event['lock_version']=2;
$event['exceptions']=[
    ['occurrence_key'=>'2030-02-06T17:30','action'=>'move','starts_local'=>'2030-02-07T18:00','ends_local'=>null,'lock_version'=>1],
];
$shell=new WebAdminShellContext('/admin','fixture-token','/calendar',true,[new WebAdminNavigationItem('webadmin','Calendario','/calendar','webadmin.calendar.view')]);
$renderer=new CalendarHtmlRenderer();
$css=file_get_contents($root.'/modules/webadmin/published/assets/webadmin.css')."\n".file_get_contents($root.'/modules/webadmin/published/assets/webadmin-calendar.css');
$js=file_get_contents($root.'/modules/webadmin/published/assets/webadmin.js')."\n".file_get_contents($root.'/modules/webadmin/published/assets/webadmin-calendar.js');
$html=($argv[1]??'')==='index'
    ? $renderer->index('/admin','fixture-token',[],$dirs,'events','',1,false,true,$shell)
    : $renderer->event('/admin','fixture-token',$event,$dirs,['es','eu'],'UTC',true,true,false,false,$shell);
$html=preg_replace('~<link\b[^>]*>|<script\b[^>]*>.*?</script>~s','',$html);
$html=str_replace('</head>','<style>'.$css.'</style></head>',$html);
$html=str_replace('</body>','<script>'.$js.'</script></body>',$html);
echo $html;
