<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class InvalidPassword extends \RuntimeException
{
    public function __construct() { parent::__construct('The password does not meet the account policy.'); }
}
