<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class AdmissionUnavailable extends \RuntimeException
{
    public function __construct() { parent::__construct('Admission service is unavailable.'); }
}
