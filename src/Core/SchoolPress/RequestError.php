<?php

declare(strict_types=1);

namespace App\Core\SchoolPress;

use RuntimeException;

final class RequestError extends RuntimeException
{
    public function __construct(string $reason, int $status = 422, public readonly int $retryAfter = 0)
    {
        parent::__construct($reason, $status);
    }
}
