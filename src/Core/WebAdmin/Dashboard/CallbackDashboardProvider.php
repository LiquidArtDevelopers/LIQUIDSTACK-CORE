<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Dashboard;

use App\Core\WebAdmin\Media\MediaCatalogRepositoryInterface;
use Closure;
use DateTimeImmutable;
use DateTimeZone;

/** Defers optional module configuration until an authorized dashboard read. */
final class CallbackDashboardProvider implements WebAdminDashboardMediaProviderInterface
{
    private readonly Closure $reader;
    public function __construct(private readonly array $definition, callable $reader)
    {
        $this->reader = Closure::fromCallable($reader);
    }
    public function definition(): array { return $this->definition; }
    public function snapshot(DateTimeImmutable $now, DateTimeZone $zone, ?MediaCatalogRepositoryInterface $media = null): array
    {
        return $media === null ? ($this->reader)($now, $zone) : ($this->reader)($now, $zone, $media);
    }
}
