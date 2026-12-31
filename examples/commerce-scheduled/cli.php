<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $root = dirname(__DIR__, 3);
    require_once $root.'/vendor/autoload.php';
    exit(\App\Core\Commerce\Scheduled\Console::run($root, $argv));
}
