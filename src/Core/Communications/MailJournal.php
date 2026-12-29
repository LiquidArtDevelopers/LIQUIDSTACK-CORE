<?php

declare(strict_types=1);

namespace App\Core\Communications;

use App\Core\Modules\Accounts\CommunicationsNavigationProvider;
use App\Core\Modules\ModuleRuntimeContext;
use Throwable;

/** Best effort only. Never change an SMTP outcome if the diagnostic store is unavailable. */
final class MailJournal
{
    public static function record(string $projectRoot, #[\SensitiveParameter] array $environment, string $kind,
        #[\SensitiveParameter] string $email, bool $sent): void
    {
        try {
            if (!in_array($kind, ['account_invitation','account_recovery','contact','receipt','recovery'], true)
                || !CommunicationsNavigationProvider::availableIn($projectRoot)) return;
            $service = new Communications(new ModuleRuntimeContext($projectRoot, $environment));
            // Do not retain free-form fields, identifiable local parts, URLs or delivery diagnostics.
            $domain = strrchr($email, '@');
            $masked = $domain && filter_var($email, FILTER_VALIDATE_EMAIL) ? mb_substr($email, 0, 1) . '…' . $domain : '—';
            $service->queue()->recordEvent($kind, $masked, $sent);
        } catch (Throwable) {
            // A successful submission must never trigger a second message.
        }
    }
}
