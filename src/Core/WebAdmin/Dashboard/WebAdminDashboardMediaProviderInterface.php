<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Dashboard;

use App\Core\WebAdmin\Media\MediaCatalogRepositoryInterface;
use DateTimeImmutable;
use DateTimeZone;

/** Optional enrichment. Existing providers keep the original two-argument contract. */
interface WebAdminDashboardMediaProviderInterface extends WebAdminDashboardProviderInterface
{
    public function snapshot(
        DateTimeImmutable $now,
        DateTimeZone $zone,
        ?MediaCatalogRepositoryInterface $media = null
    ): array;
}
