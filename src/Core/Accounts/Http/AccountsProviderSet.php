<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http;
use App\Core\Accounts\Domain\AdmissionProvider;
use App\Core\Accounts\Domain\MailDelivery;
use App\Core\Accounts\Domain\AuthenticationProvider;
use App\Core\Accounts\Security\CredentialVerifier;
use App\Core\Accounts\Security\LocalCredentialVerifier;
final class AccountsProviderSet
{
    public function __construct(
        public readonly AdmissionProvider $admission,
        public readonly MailDelivery $mail,
        public readonly CredentialVerifier $credentials = new LocalCredentialVerifier(),
        public readonly ?AuthenticationProvider $authentication = null,
    ) {}
}
