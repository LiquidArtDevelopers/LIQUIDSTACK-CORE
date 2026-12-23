<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
final class AdmissionAmbiguous extends \RuntimeException
{
    public function __construct() { parent::__construct('Admission identity is ambiguous.'); }
}
