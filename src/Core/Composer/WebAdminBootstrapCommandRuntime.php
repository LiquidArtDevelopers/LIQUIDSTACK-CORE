<?php

declare(strict_types=1);

namespace App\Core\Composer;

use App\Core\Modules\Migrations\MigrationCatalog;
use App\Core\Modules\Migrations\MigrationDatabasePlan;
use App\Core\Modules\Migrations\MigrationDatabasePlanner;
use App\Core\Modules\Migrations\MigrationScopeCollection;
use App\Core\WebAdmin\Bootstrap\BootstrapInvitationResendResult;
use App\Core\WebAdmin\Bootstrap\BootstrapOnboardingResult;
use App\Core\WebAdmin\Bootstrap\BootstrapResult;
use App\Core\WebAdmin\Bootstrap\WebAdminBootstrapInvitationAudience;
use App\Core\WebAdmin\Outbox\WebAdminOutboxDispatchReport;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Support\SystemClock;
use App\Core\WebAdmin\Bootstrap\WebAdminBootstrapService;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use PDO;

final class WebAdminBootstrapCommandRuntime implements
    WebAdminBootstrapCommandRuntimeInterface,
    WebAdminOnboardCommandRuntimeInterface
{
    /**
     * @param array<string, mixed> $bootstrapEnvironment
     */
    public function __construct(
        private readonly PDO $connection,
        private readonly MigrationCatalog $catalog,
        private readonly MigrationScopeCollection $scopes,
        private readonly array $bootstrapEnvironment,
        private readonly WebAdminConfig $config,
        private readonly MigrationDatabasePlanner $planner = new MigrationDatabasePlanner(),
        private readonly bool $queueInvitations = false
    ) {
    }

    public function preview(): MigrationDatabasePlan
    {
        return $this->planner->plan(
            $this->connection,
            $this->catalog,
            $this->scopes
        );
    }

    public function bootstrap(): BootstrapResult
    {
        return (new WebAdminBootstrapService(
            $this->connection,
            $this->config,
            queueInvitations: $this->queueInvitations
        ))->bootstrap($this->bootstrapEnvironment);
    }

    public function onboard(): BootstrapOnboardingResult
    {
        $bootstrap = $this->bootstrap();
        $audience = new WebAdminBootstrapInvitationAudience(
            $this->connection,
            WebAdminTableNames::fromPdo($this->connection, $this->config->tablePrefix()),
            new SystemClock()
        );

        return new BootstrapOnboardingResult(
            $bootstrap,
            new WebAdminOutboxDispatchReport(0, 0, 0, 0, 0, 0),
            $audience->recoveryReadiness()
        );
    }

    public function resendInvitations(): BootstrapInvitationResendResult
    {
        return (new WebAdminBootstrapService(
            $this->connection,
            $this->config
        ))->resendInvitations();
    }
}
