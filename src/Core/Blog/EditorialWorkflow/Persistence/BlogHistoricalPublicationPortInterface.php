<?php

declare(strict_types=1);

namespace App\Core\Blog\EditorialWorkflow\Persistence;

use App\Core\Blog\BlogDraft;
use DateTimeImmutable;

/** Optional importer capability; ordinary publication retains its existing port. */
interface BlogHistoricalPublicationPortInterface
{
    public function publishImportedSnapshot(
        string $localizationPublicId,
        int $expectedLockVersion,
        BlogDraft $draft,
        string $actorPublicId,
        DateTimeImmutable $now,
        DateTimeImmutable $publishedAt
    ): bool;
}
