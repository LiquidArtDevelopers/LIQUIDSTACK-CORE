<?php
declare(strict_types=1);

namespace App\Core\WebAdmin\Calendar\Public;

/** Optional streaming extension. Existing public readers retain their original contract. */
interface CalendarSitemapReadInterface
{
    /** @return iterable<array<string,mixed>> */
    public function sitemapEvents(string $locale): iterable;
}
