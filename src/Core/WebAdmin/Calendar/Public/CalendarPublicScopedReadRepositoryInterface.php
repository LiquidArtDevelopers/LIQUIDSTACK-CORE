<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Public;

use DateTimeImmutable;

/** Optional bounded union read: required only for registered collection scopes. */
interface CalendarPublicScopedReadRepositoryInterface extends CalendarPublicReadRepositoryInterface
{
    public function occurrencesInCategories(DateTimeImmutable $from, DateTimeImmutable $to, string $locale, array $categoryIds, int $limit = 2000, ?string $fallbackLocale = null): array;
}
