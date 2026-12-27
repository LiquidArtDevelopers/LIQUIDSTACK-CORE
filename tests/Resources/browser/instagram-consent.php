<?php

declare(strict_types=1);

use App\Core\Support\Paths;

// Galerías y vídeos coexistentes. El navegador intercepta las solicitudes externas.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$root = dirname(__DIR__, 3);
require $root . '/vendor/autoload.php';
Paths::setProjectRoot($root . '/stubs');
chdir(Paths::projectRoot());
$_ENV = ['DEV_MODE' => '0', 'LANG_DEFAULT' => 'es', 'RAIZ' => 'https://preview.test'];
$GLOBALS['lang'] = 'es';
foreach (json_decode(file_get_contents('App/config/languages/templates/es.json'), false, 512, JSON_THROW_ON_ERROR) as $key => $entry) {
    if (str_starts_with($key, 'moduleInstagram01_00_')) {
        $GLOBALS[$key] = $entry;
    }
}
foreach ([0, 1] as $i) {
    $GLOBALS["moduleVideo01_0{$i}_youtube"] = (object) [
        'src' => 'https://www.youtube-nocookie.com/embed/0123456789' . $i,
        'title' => 'Vídeo ' . $i,
        'playLabel' => 'Ver',
    ];
    echo controller('moduleVideo01', $i, [
        'type' => 'youtube',
        'consent_policy' => $i === 0 ? 'social' : 'social_and_marketing',
    ]);
}
echo controller('moduleInstagram01', 0, ['items_data' => [
    ['permalink' => 'https://www.instagram.com/instagram/'],
    ['permalink' => 'https://www.instagram.com/p/First_01/'],
]]);
echo controller('moduleInstagram01', 1, ['items_data' => [
    ['permalink' => 'https://www.instagram.com/reel/Second_02/'],
]]);
