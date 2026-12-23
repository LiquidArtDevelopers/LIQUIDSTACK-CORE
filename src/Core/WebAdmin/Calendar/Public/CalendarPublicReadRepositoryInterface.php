<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Public;
use DateTimeImmutable;
interface CalendarPublicReadRepositoryInterface
{
    public function publishedEvents(string $locale, ?string $category = null): array;
    public function findPublished(string $locale, string $slug): ?array;
    public function occurrences(DateTimeImmutable $from, DateTimeImmutable $to, string $locale, ?string $category = null, int $limit = 2000): array;
    public function directories(string $kind): array;
}
