<?php

declare(strict_types=1);

namespace App\Core\Composer;

use App\Core\WebAdmin\Outbox\WebAdminOutboxDispatcher;
use App\Core\WebAdmin\Outbox\WebAdminOutboxDispatchReport;

final class WebAdminMailDispatchCommandRuntime implements
    WebAdminMailDispatchCommandRuntimeInterface
{
    public function __construct(
        private readonly WebAdminOutboxDispatcher $dispatcher,
        private readonly ?\Closure $campaigns = null
    ) {
    }

    public function dispatch(int $limit): WebAdminOutboxDispatchReport
    {
        $report = $this->dispatcher->dispatchBatch($limit);
        return $this->campaigns === null ? $report : ($this->campaigns)($report, $limit);
    }
}
