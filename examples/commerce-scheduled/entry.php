<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    \App\Core\Commerce\Scheduled\Endpoint::run(dirname(__DIR__,3));
}
