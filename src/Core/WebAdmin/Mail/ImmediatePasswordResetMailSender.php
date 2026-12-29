<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Mail;

use App\Core\WebAdmin\CredentialAction\PasswordResetDelivery;

/** Sends exactly one recovery message during the originating HTTP request. */
final class ImmediatePasswordResetMailSender implements
    PasswordResetMailSenderInterface
{
    public function __construct(
        private readonly WebAdminCredentialMailMessageFactory $messages,
        private readonly WebAdminMailTransportInterface $transport,
        private readonly ?\App\Core\Modules\ModuleRuntimeContext $context = null
    ) {
    }

    public function send(PasswordResetDelivery $delivery): void
    {
        try {
            $this->transport->send($this->messages->create(
                WebAdminCredentialMailMessageFactory::KIND_PASSWORD_RESET,
                $delivery->recipientEmail(),
                $delivery->locale(),
                $delivery->rawToken()
            ));
        } catch (\Throwable $e) {
            // Successful requests already have a dispatch timestamp in WebAdmin.
            if ($this->context) \App\Core\Communications\MailJournal::record(
                $this->context->projectRoot(), $this->context->environment(), 'recovery', $delivery->recipientEmail(), false
            );
            throw $e;
        }
    }
}
