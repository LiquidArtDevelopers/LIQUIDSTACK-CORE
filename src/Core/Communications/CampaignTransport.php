<?php

declare(strict_types=1);

namespace App\Core\Communications;

use App\Core\WebAdmin\Mail\{LocalCaptureSmtpWebAdminTransport,PhpMailerWebAdminTransport,WebAdminMailConfiguration,WebAdminMailMessage,WebAdminMailTransportException,WebAdminMailTransportInterface};
use PHPMailer\PHPMailer\PHPMailer;
use RuntimeException;

/** Use WebAdmin's envelope, encryption and timeouts with an observable end-of-DATA. */
final class CampaignTransport implements WebAdminMailTransportInterface
{
    private string $result = 'failed';

    public function __construct(private readonly WebAdminMailConfiguration $configuration) {}

    public function outcome(): string { return $this->result; }

    public function send(WebAdminMailMessage $message): void
    {
        $this->result = 'failed';
        $smtp = new CampaignSmtp();
        $factory = static function () use ($smtp): PHPMailer {
            $mail = new PHPMailer(true);
            $mail->setSMTPInstance($smtp);
            return $mail;
        };
        $transport = $this->configuration->isLocalCaptureSmtp()
            ? new LocalCaptureSmtpWebAdminTransport($this->configuration, $factory)
            : new PhpMailerWebAdminTransport($this->configuration, $factory);
        try {
            $transport->send($message);
        } catch (WebAdminMailTransportException) {
            // Derive the outcome from the SMTP transaction, including a failed QUIT.
        } finally {
            $this->result = $smtp->result();
            $smtp->close();
        }
        if ($this->result === 'uncertain') throw new RuntimeException('Unconfirmed delivery.');
        if ($this->result !== 'accepted') throw new WebAdminMailTransportException();
    }
}
