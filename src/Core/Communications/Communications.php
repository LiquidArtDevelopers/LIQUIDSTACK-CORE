<?php

declare(strict_types=1);

namespace App\Core\Communications;

use App\Core\Accounts\Http\Admin\{AccountsAdminRuntime,AccountsAdminRuntimeFactory};
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Http\WebAdminBrand;
use App\Core\WebAdmin\Mail\{WebAdminMailMessage,WebAdminMailTransportInterface};
use App\Core\WebAdmin\Outbox\WebAdminOutboxDispatchReport;
use RuntimeException;

final class Communications
{
    private readonly string $directory;
    private readonly string $permission;
    private readonly int $batch;

    public function __construct(private readonly ModuleRuntimeContext $context)
    {
        $path = $context->projectRoot() . '/App/config/communications.php';
        if (!is_file($path) || is_link($path)) throw new RuntimeException('Communications disabled.');
        $options = require $path;
        $permission = $options['permission'] ?? null;
        $batch = $options['batch'] ?? 3;
        if (!is_string($permission) || $permission === '' || !is_int($batch) || $batch < 1 || $batch > 20) {
            throw new RuntimeException('Invalid communications configuration.');
        }
        $this->permission = $permission;
        $this->batch = $batch;
        $media = $context->environment()['LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT'] ?? null;
        $root = realpath($context->projectRoot());
        $parent = is_string($media) && $media !== '' ? realpath(dirname($media)) : false;
        if (!$root || !$parent || dirname($parent) === $parent) throw new RuntimeException('Private storage unavailable.');
        $dir = $parent . DIRECTORY_SEPARATOR . 'communications';
        if (is_link($dir) || is_link($dir . DIRECTORY_SEPARATOR . CampaignQueue::FILENAME)
            || str_starts_with(strtolower($dir . DIRECTORY_SEPARATOR), strtolower($root . DIRECTORY_SEPARATOR))) {
            throw new RuntimeException('Invalid private storage.');
        }
        $this->directory = $dir;
    }

    public function queue(): CampaignQueue
    {
        return new CampaignQueue($this->directory);
    }

    public function audience(AccountsAdminRuntime $runtime): CampaignAudience
    {
        return new CampaignAudience($runtime, $this->permission);
    }

    public function message(array $campaign, array $recipient): WebAdminMailMessage
    {
        $brand = WebAdminBrand::forProject($this->context->projectRoot());
        $name = $brand?->name ?? '';
        $lang = $brand?->locale === 'eu' ? 'eu' : 'es';
        $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<!doctype html><html lang="' . $lang . '"><meta charset="utf-8"><body>'
            . '<div style="max-width:640px;margin:auto;padding:24px;color:#182c31;font:16px/1.6 Arial,sans-serif">'
            . '<p style="color:#275f53;font-weight:bold">' . $escape($name) . '</p>'
            . '<h1 style="font-size:24px">' . $escape($campaign['subject']) . '</h1>'
            . '<p>' . nl2br($escape($campaign['body']), false) . '</p></div></body></html>';
        return new WebAdminMailMessage($recipient['email'], null, $campaign['subject'],
            $campaign['body'] . ($name !== '' ? "\n\n" . $name : ''), $html);
    }

    /** Invites have priority. Never open a new store or send campaigns on bootstrap. */
    public function dispatch(WebAdminConfig $config, WebAdminMailTransportInterface $transport,
        WebAdminOutboxDispatchReport $base, int $limit): WebAdminOutboxDispatchReport
    {
        $limit = min($this->batch, $limit - $base->examined());
        if ($limit < 1 || !is_file($this->directory . DIRECTORY_SEPARATOR . CampaignQueue::FILENAME)) return $base;
        $queue = $this->queue();
        if (!$queue->pending()) return $base;
        $runtime = (new AccountsAdminRuntimeFactory())->create($this->context, $config);
        $result = $queue->dispatch($transport, $this->audience($runtime)->resolve(...), $this->message(...), $limit, 40, paced: true);
        // A withdrawal is recorded in the campaign. It is not a failed SMTP attempt.
        $attempted = $result['examined'] - $result['skipped'];
        return new WebAdminOutboxDispatchReport(
            $base->examined() + $attempted,
            $base->claimed() + $attempted,
            $base->sent() + $result['sent'],
            $base->retryScheduled() + $result['retry_scheduled'],
            $base->permanentlyFailed() + $result['failed'] + $result['uncertain'],
            $base->fenced()
        );
    }
}
