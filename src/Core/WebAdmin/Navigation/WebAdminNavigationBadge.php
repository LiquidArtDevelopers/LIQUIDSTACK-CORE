<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Navigation;

use InvalidArgumentException;

final class WebAdminNavigationBadge
{
    public function __construct(public readonly int $count, public readonly string $description)
    {
        if ($count < 1 || trim($description) === '') {
            throw new InvalidArgumentException('A navigation badge requires a positive count and a description.');
        }
    }
}
