<?php
declare(strict_types=1);

use App\Core\WebAdmin\Calendar\CalendarDayPlan;
use App\Core\WebAdmin\Calendar\Http\CalendarHtmlRenderer;
use App\Core\WebAdmin\Http\WebAdminPageAssets;
use App\Core\WebAdmin\Http\WebAdminShellContext;

if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__, 4).'/vendor/autoload.php';

$data = json_decode(stream_get_contents(STDIN), true, 12, JSON_THROW_ON_ERROR);
$languages = ['es', 'eu'];
if (($argv[1] ?? '') === 'normalize') {
    echo json_encode(CalendarDayPlan::normalize($data, $languages), JSON_THROW_ON_ERROR);
    exit;
}
$assets = new WebAdminPageAssets(
    ['/assets/modules/webadmin/webadmin-calendar.css'], ['/assets/modules/webadmin/webadmin-calendar.js']
);
$context = new WebAdminShellContext('/panel', 'test', '/calendar', assets: $assets);
echo (new CalendarHtmlRenderer())->days('/panel', 'token', $data, $languages, $context);
