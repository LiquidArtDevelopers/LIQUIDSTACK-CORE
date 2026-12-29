<?php

declare(strict_types=1);

namespace App\Core\Commerce\Http;

/** Optional extension. Read-only installations do not require reply storage or SMTP. */
interface CommerceAdminInquiryReplyRuntimeInterface extends CommerceAdminHttpRuntimeInterface
{
    public function inquiryRepliesReady(): bool;

    /** False for a denied mutation. Replays never duplicate jobs. Terminal failures raise a conflict. */
    public function queueInquiryReply(
        string $inquiryPublicId,
        #[\SensitiveParameter] string $subject,
        #[\SensitiveParameter] string $message,
        string $operationId,
        #[\SensitiveParameter] string $sessionToken,
        #[\SensitiveParameter] string $csrfToken
    ): bool;
}
