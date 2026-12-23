<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class MailDeliveryFailed extends \RuntimeException
{
    public function __construct() { parent::__construct('Account message delivery failed.'); }
}
