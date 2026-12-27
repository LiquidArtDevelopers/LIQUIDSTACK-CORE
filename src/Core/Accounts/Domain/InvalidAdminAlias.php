<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;

final class InvalidAdminAlias extends \InvalidArgumentException
{
    public function __construct() { parent::__construct('accounts.invalid_admin_alias'); }
}
