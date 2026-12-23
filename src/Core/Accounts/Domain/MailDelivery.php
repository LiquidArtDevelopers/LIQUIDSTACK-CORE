<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
interface MailDelivery
{
    public function deliver(ResetMessage $message): void;
}
