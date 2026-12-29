<?php

declare(strict_types=1);

namespace App\Core\Commerce\Persistence;

use App\Core\Commerce\Money;
use App\Core\Commerce\ProductAvailabilityStatus;
use App\Core\Commerce\ProductLocalizationDraft;
use DateTimeImmutable;

/** Optional support for creating a draft and its canonical membership in one transaction. */
interface CommerceCategorizedProductRepositoryInterface extends CommerceCatalogRepositoryInterface
{
    /** @param list<string> $activeLocales */
    public function createProduct(
        string $publicId,
        ?string $sku,
        ?Money $price,
        ProductAvailabilityStatus $availability,
        string $primaryLocale,
        array $activeLocales,
        ProductLocalizationDraft $source,
        DateTimeImmutable $now,
        ?string $canonicalCategoryPublicId = null
    ): void;
}
