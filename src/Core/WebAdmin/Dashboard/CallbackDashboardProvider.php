<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Dashboard;

use Closure;
use DateTimeImmutable;
use DateTimeZone;

/** Defers optional module configuration until an authorized dashboard read. */
final class CallbackDashboardProvider implements WebAdminDashboardProviderInterface
{
    private readonly Closure $reader;
    public function __construct(private readonly array $definition, callable $reader)
    {
        $this->reader = Closure::fromCallable($reader);
    }
    public function definition(): array { return $this->definition; }
    public function snapshot(DateTimeImmutable $now, DateTimeZone $zone): array { return ($this->reader)($now, $zone); }
}
