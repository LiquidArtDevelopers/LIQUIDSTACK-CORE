<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class AuthenticationUnavailable extends \RuntimeException
{
    public function __construct(){parent::__construct('Account authentication provider is unavailable.');}
}
