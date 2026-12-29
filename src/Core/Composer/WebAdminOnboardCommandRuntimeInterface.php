<?php

declare(strict_types=1);

namespace App\Core\Composer;

use App\Core\Modules\Migrations\MigrationDatabasePlan;
use App\Core\WebAdmin\Bootstrap\BootstrapOnboardingResult;

interface WebAdminOnboardCommandRuntimeInterface
{
    /** Inspects migration state without modifying it. */
    public function preview(): MigrationDatabasePlan;

    /**
     * Prepare protected identities for self-service or verify delivery when
     * the operator explicitly requested the legacy invitation workflow.
     */
    public function onboard(): BootstrapOnboardingResult;
}
