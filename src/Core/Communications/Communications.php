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
    public readonly string $language;
    public readonly bool $senderEnabled;
    private readonly ?string $workerFile;
    private readonly array $smtpHosts;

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
        $locale = $options['default_language'] ?? WebAdminBrand::forProject($context->projectRoot())?->locale;
        $this->language = $locale === 'eu' ? 'eu' : 'es';
        $this->senderEnabled = ($options['manage_sender'] ?? false) === true;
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
        $file = $options['worker_status'] ?? null;
        $this->workerFile = is_string($file) && preg_match('/\A[a-z0-9_-]+\.json\z/', $file)
            ? $parent . DIRECTORY_SEPARATOR . $file : null;
        $this->smtpHosts = $options['smtp_hosts'] ?? [];
    }

    public function permission(): string
    {
        return $this->permission;
    }

    public function sender(): CampaignSender
    {
        if (!$this->senderEnabled) throw new RuntimeException('Sender settings disabled.');
        $env = $this->context->environment();
        $env[CampaignSender::HOSTS_ENV] ??= $this->smtpHosts;
        return new CampaignSender($this->directory, $env);
    }

    /** Read the private scheduler heartbeat without starting an email dispatch. */
    public function worker(): ?array
    {
        if ($this->workerFile === null) return null;
        $unknown = ['state'=>'unknown','utc'=>''];
        if (!is_file($this->workerFile) || is_link($this->workerFile)) return $unknown;
        $state = json_decode((string) @file_get_contents($this->workerFile, false, null, 0, 4097), true);
        $utc = $state['utc'] ?? null;
        if (!is_string($utc) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|\+00:00)$/D', $utc)
            || !is_bool($state['ok'] ?? null) || !is_bool($state['alert'] ?? null)) return $unknown;
        $ts = strtotime($utc);
        if (!$ts || $ts > time() + 5) return $unknown;
        $health = time() - $ts > 130 ? 'stale' : ($state['ok'] && !$state['alert'] ? 'ready' : 'error');
        return ['state'=>$health,'utc'=>$utc];
    }

    /** Only the reviewed identity is kept with the message. SMTP credentials remain private. */
    public static function identity(array $profile): array
    {
        return array_intersect_key($profile, array_flip(['id','name','from','reply','signature']));
    }

    public function queue(): CampaignQueue
    {
        return new CampaignQueue($this->directory);
    }

    public function publications(): CommunicationStore
    {
        return $this->queue()->workspace();
    }

    public function audience(AccountsAdminRuntime $runtime): CampaignAudience
    {
        return new CampaignAudience($runtime, $this->permission, $this->language);
    }

    public function message(array $campaign, array $recipient): WebAdminMailMessage
    {
        $brand = WebAdminBrand::forProject($this->context->projectRoot());
        if (isset($campaign['versions'])) {
            return RichDelivery::message($this->publications(), $campaign, $recipient, $brand?->name ?? '');
        }
        $name = $brand?->name ?? '';
        $lang = $brand?->locale === 'eu' ? 'eu' : 'es';
        $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $signature = $campaign['sender']['signature'] ?? '';
        $html = '<!doctype html><html lang="' . $lang . '"><meta charset="utf-8"><body>'
            . '<div style="max-width:640px;margin:auto;padding:24px;color:#182c31;font:16px/1.6 Arial,sans-serif">'
            . '<p style="color:#275f53;font-weight:bold">' . $escape($name) . '</p>'
            . '<h1 style="font-size:24px">' . $escape($campaign['subject']) . '</h1>'
            . '<p>' . nl2br($escape($campaign['body']), false) . '</p>'
            . ($signature !== '' ? '<hr><p>' . nl2br($escape($signature), false) . '</p>' : '') . '</div></body></html>';
        if ($signature !== '') $name = $signature;
        return new WebAdminMailMessage($recipient['email'], null, $campaign['subject'],
            $campaign['body'] . ($name !== '' ? "\n\n" . $name : ''), $html, ($campaign['sender']['reply'] ?? '') ?: null);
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
        $identity = null;
        if ($this->senderEnabled) {
            $snapshot = $this->sender()->snapshot();
            $identity = self::identity($snapshot['profile']);
            if ($transport instanceof CampaignTransport) {
                $transport = new CampaignTransport($snapshot['configuration']);
            }
        }
        $compose = function (array $campaign, array $recipient) use ($identity): WebAdminMailMessage {
            // Never send a previously reviewed message with a different identity.
            if (isset($campaign['sender']) && $campaign['sender'] !== $identity) {
                throw new RuntimeException('Campaign sender changed.');
            }
            return $this->message($campaign, $recipient);
        };
        $result = $queue->dispatch($transport, $this->audience($runtime)->resolve(...), $compose, $limit, 40, paced: true);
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
