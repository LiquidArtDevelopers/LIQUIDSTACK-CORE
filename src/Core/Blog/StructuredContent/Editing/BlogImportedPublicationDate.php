<?php

declare(strict_types=1);

namespace App\Core\Blog\StructuredContent\Editing;

use App\Core\Blog\BlogInput;
use DateTimeImmutable;

/** Historical content date; operation, revision and audit clocks remain current. */
final class BlogImportedPublicationDate
{
    private readonly DateTimeImmutable $publishedAt;

    public function __construct(DateTimeImmutable $publishedAt)
    {
        $this->publishedAt = BlogInput::utc($publishedAt);
    }

    public function publishedAt(): DateTimeImmutable
    {
        return $this->publishedAt;
    }
}
