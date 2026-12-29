<?php

declare(strict_types=1);

namespace App\Core\Blog\Admin;

/** The current variant must be reviewed in the full editor. */
final class BlogQuickEditConflict extends \RuntimeException
{
    public function __construct(public readonly bool $pendingDraft)
    {
        parent::__construct('The article requires the full editor.');
    }
}
