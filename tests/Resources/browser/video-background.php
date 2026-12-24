<?php

declare(strict_types=1);

use App\Core\Support\Paths;

// Run the installed consumer with synthetic catalog values. No HTTP, DB or media files.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$root = getcwd();
require $root . '/vendor/autoload.php';
Paths::setProjectRoot($root);
$_ENV = ['DEV_MODE' => '1', 'RAIZ' => 'https://preview.test', 'LANG_DEFAULT' => 'es'];
$GLOBALS['lang'] = 'es';
chdir($root . '/public');
$GLOBALS['moduleVideo01_42_video'] = ['poster' => 'assets/img/poster.avif', 'title' => 'Prueba visual'];
$GLOBALS['moduleVideo01_42_webm'] = ['src' => 'assets/video/test.webm'];
$GLOBALS['moduleVideo01_42_mp4'] = ['src' => 'assets/video/test.mp4'];
$GLOBALS['moduleVideo01_42_play'] = ['text' => 'Reproducir vídeo'];
$GLOBALS['moduleVideo01_42_pause'] = ['text' => 'Pausar vídeo'];
echo controller('moduleVideo01', 42, ['presentation' => 'background']);
