<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Public;
use App\Core\WebAdmin\Calendar\PdoCalendarRepository;
use DateTimeImmutable;
final class CalendarPublicPdoReader implements CalendarPublicScopedReadRepositoryInterface, CalendarSitemapReadInterface
{
    public function __construct(private readonly PdoCalendarRepository $repository,private readonly ?string $contentFallbackLocale=null) {}
    public function sitemapEvents(string $locale): iterable { return $this->repository->sitemapEvents($locale); }
    public function publishedEvents(string $locale, ?string $category = null): array { return $this->repository->publishedEvents($locale,$category); }
    public function findPublished(string $locale, string $slug): ?array { return $this->repository->findPublished($locale,$slug); }
    public function occurrences(DateTimeImmutable $from, DateTimeImmutable $to, string $locale, ?string $category = null, int $limit = 2000): array { return $this->repository->occurrences($from,$to,$locale,$category,$limit,$this->contentFallbackLocale); }
    public function directories(string $kind): array { return $this->repository->directories($kind); }
    public function occurrencesInCategories(DateTimeImmutable $from,DateTimeImmutable $to,string $locale,array $categoryIds,int $limit=2000,?string $fallbackLocale=null):array { return $this->repository->occurrencesInCategories($from,$to,$locale,$categoryIds,$limit,$fallbackLocale); }
}
