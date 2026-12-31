<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled;

use App\Core\Accounts\Domain\{Admission,AdmissionProvider};

/** Optional registration for course customers. Grants no membership or document permissions. */
final class CustomerAdmission implements AdmissionProvider
{
    public function admit(string $canonicalEmail): Admission
    {
        return new Admission('scheduled',bin2hex(random_bytes(16)),'');
    }
}
