<?php

declare(strict_types=1);

use App\Core\Communications\CampaignTransport;
use App\Core\WebAdmin\Mail\WebAdminMailConfiguration as Mail;
use App\Core\WebAdmin\Mail\WebAdminMailConfigurationLoader;
use Tests\Communications\Fixtures\DeskRuntime;

$run = getenv('COMMUNICATIONS_UI_RUN');
$port = getenv('COMMUNICATIONS_TEST_PORT');
if (PHP_SAPI !== 'cli' || !is_string($run) || !preg_match('/\A[a-f0-9]{24}\z/', $run)
    || !is_string($port) || !preg_match('/\A[1-9][0-9]{3,4}\z/', $port)) exit(2);
require dirname(__DIR__,3).'/vendor/autoload.php';
require __DIR__.'/DeskRuntime.php';

$app = new DeskRuntime(sys_get_temp_dir().'/communications-ui-'.$run);
$config=(new WebAdminMailConfigurationLoader())->load([Mail::SMTP_PORT_ENV=>$port]+$app->context->environment());
if (!$config->isLocalCaptureSmtp() || $config->smtpHost()!=='127.0.0.1' || $config->smtpPort()!==(int)$port) exit(3);
$queue=$app->service->queue();
$result=$queue->dispatch(new CampaignTransport($config),
    $app->service->audience($app->runtime)->resolve(...),$app->service->message(...));
if ($result['sent']!==2 || $queue->pending()) throw new RuntimeException(json_encode($result,JSON_THROW_ON_ERROR));
echo 'accepted';
