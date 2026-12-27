<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;

final class AcceptanceRequired extends \RuntimeException
{
    public function __construct() { parent::__construct('accounts.acceptance_required'); }
}
