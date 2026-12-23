<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class AuthenticationAmbiguous extends \RuntimeException
{
    public function __construct(){parent::__construct('Account authentication identity is ambiguous.');}
}
