<?php

declare(strict_types=1);

use App\Core\Http\Request;
use Tests\Communications\Fixtures\DeskRuntime;

$run = getenv('COMMUNICATIONS_UI_RUN');
if (PHP_SAPI !== 'cli-server' || !is_string($run) || !preg_match('/\A[a-f0-9]{24}\z/', $run)
    || ($_SERVER['REMOTE_ADDR'] ?? '')!=='127.0.0.1') {
    http_response_code(404);
    exit;
}
$core = dirname(__DIR__,3);
require $core.'/vendor/autoload.php';
require __DIR__.'/DeskRuntime.php';
$request = Request::fromGlobals();
$path = $request->path();
if (preg_match('~\A/assets/modules/webadmin/((?:communications/)?[a-z0-9.-]+\.(js|css))\z~', $path, $match)) {
    $file = $core.'/modules/webadmin/published/assets/'.$match[1];
    if (!is_file($file)) { http_response_code(404); exit; }
    header('Content-Type: '.($match[2]==='js'?'application/javascript':'text/css'));
    readfile($file);
    return;
}
if ($path==='/favicon.ico') {http_response_code(204);exit;}
if ($path!=='/admin/communications') {http_response_code(404);exit;}
if (!hash_equals($run,$_SERVER['HTTP_X_UI_TEST'] ?? '')) {http_response_code(403);exit;}
$fixture = new DeskRuntime(sys_get_temp_dir().'/communications-ui-'.$run);
$fixture->handle($request)->emit();
