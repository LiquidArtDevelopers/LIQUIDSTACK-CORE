<?php

declare(strict_types=1);

namespace App\Core\Commerce;

final class CommerceConflictException extends CommerceException
{
    public const NOT_FOUND = 'not_found';
    public const STALE = 'stale';
    public const DUPLICATE = 'duplicate';
    public const DUPLICATE_SLUG = 'duplicate_slug';
    public const CATEGORY_CYCLE = 'category_cycle';
    public const CATEGORY_REQUIRED = 'category_required';
    public const INACTIVE_PRODUCT = 'inactive_product';
    public const BASKET_UNAVAILABLE = 'basket_unavailable';
    public const IDEMPOTENCY_MISMATCH = 'idempotency_mismatch';
    public const REPLY_FAILED = 'reply_failed';

    public function __construct(private readonly string $kind)
    {
        parent::__construct('Commerce operation conflicts with current state.');
    }

    public function kind(): string
    {
        return $this->kind;
    }
}
