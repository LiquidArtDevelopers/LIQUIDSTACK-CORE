<?php
declare(strict_types=1);
namespace App\Core\Accounts\Domain;
interface AdmissionProvider
{
    /** null means no admission; failures must remain distinguishable from absence. */
    public function admit(string $canonicalEmail): ?Admission;
}
