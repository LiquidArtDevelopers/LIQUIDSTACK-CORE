<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Media;

use InvalidArgumentException;

/** Server-owned throughput policy. Zero and unlimited are deliberately unsupported. */
final class MediaUploadRateLimits
{
    public const DEFAULT_USER_PER_HOUR = 20;
    public const DEFAULT_IP_PER_HOUR = 40;

    public function __construct(
        private readonly int $userPerHour = self::DEFAULT_USER_PER_HOUR,
        private readonly int $ipPerHour = self::DEFAULT_IP_PER_HOUR
    ) {
        if ($userPerHour < 1 || $userPerHour > 500
            || $ipPerHour < $userPerHour || $ipPerHour > 1000) {
            throw new InvalidArgumentException('Invalid bounded Media upload limits.');
        }
    }

    public function userPerHour(): int { return $this->userPerHour; }
    public function ipPerHour(): int { return $this->ipPerHour; }
}
