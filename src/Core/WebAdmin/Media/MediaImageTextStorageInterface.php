<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Media;

/** Optional storage capability for private, immutable library defaults. */
interface MediaImageTextStorageInterface extends MediaStorageInterface
{
    public function stageImageText(string $stagingDirectory, MediaImageText $text): void;

    public function imageText(string $publicId): MediaImageText;
}
