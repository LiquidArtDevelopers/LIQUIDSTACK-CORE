<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class AdmissionConflict extends \RuntimeException
{
    public function __construct() { parent::__construct('Account admission conflicts with an existing identity.'); }
}
