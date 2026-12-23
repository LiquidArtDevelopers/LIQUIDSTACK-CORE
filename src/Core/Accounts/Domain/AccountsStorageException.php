<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class AccountsStorageException extends \RuntimeException
{
    public function __construct() { parent::__construct('Account storage is unavailable.'); }
}
