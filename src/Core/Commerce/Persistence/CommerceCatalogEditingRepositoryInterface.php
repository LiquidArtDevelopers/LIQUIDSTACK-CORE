<?php

declare(strict_types=1);

namespace App\Core\Commerce\Persistence;

use App\Core\Commerce\Money;
use App\Core\Commerce\ProductAvailabilityStatus;
use App\Core\Commerce\ProductLocalizationDraft;
use DateTimeImmutable;

/** Compound editor commands require a single transaction, including localized URL history. */
interface CommerceCatalogEditingRepositoryInterface extends CommerceCatalogRepositoryInterface
{
    /** @param array<string, string> $basePaths */
    public function saveAndActivateProduct(
        string $productPublicId,
        ProductLocalizationDraft $draft,
        int $expectedLockVersion,
        ProductAvailabilityStatus $availabilityStatus,
        ?Money $price,
        string $primaryLocale,
        array $basePaths,
        DateTimeImmutable $now
    ): void;

    /**
     * @param list<string> $categoryPublicIds
     * @param list<string> $tagPublicIds
     * @param array<string, string> $basePaths
     */
    public function assignProductTaxonomies(
        string $productPublicId,
        array $categoryPublicIds,
        string $canonicalCategoryPublicId,
        array $tagPublicIds,
        ?int $expectedLockVersion,
        string $primaryLocale,
        array $basePaths,
        DateTimeImmutable $now
    ): void;
}
