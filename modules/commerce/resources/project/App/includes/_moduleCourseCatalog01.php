<?php
declare(strict_types=1);

// Include inside the editorial section's content slot, never as a standalone page.
return static function (string $channel,string $locale,int $instance=0,int $level=3): string {
    if (($_ENV['SCHEDULED_ENABLED']??'')!=='1') return '';
    $file=dirname(__DIR__).'/config/scheduled.php';
    if (!is_file($file)||is_link($file)) return '';
    $courseConfig=require $file;
    $view=$courseConfig['embedded_views'][$channel]??null;
    if (!in_array($view,['week','cards'],true)) return '';
    $labels=\App\Core\Commerce\Scheduled\Endpoint::channels($courseConfig,$locale);
    if (!isset($labels[$channel])) return '';
    return controller('moduleCourseCatalog01',$instance,[
        'channel'=>$channel,'locale'=>$locale,'label'=>$labels[$channel],
        'view'=>$view,'header_level'=>$level,
    ]);
};
