<?php

declare(strict_types=1);

namespace App\Core\Podcast;

use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Media\MediaException;
use App\Core\WebAdmin\Media\Usage\MediaUsageProviderInterface;
use Throwable;

/** Classroom covers belong to SchoolPress grants. Only independent selections pin assets here. */
final class PodcastMediaUsage implements MediaUsageProviderInterface
{
    public function __construct(private readonly ModuleRuntimeContext $context) {}

    public function usedPublicIds(array $mediaPublicIds): array
    {
        try {
            $covers = Podcast::store($this->context)?->referencedCovers() ?? [];
            return array_values(array_filter($mediaPublicIds,
                static fn(string $id): bool => in_array('media:' . $id, $covers, true)));
        } catch (Throwable) {
            throw new MediaException('webadmin.media.usage_provider_unavailable');
        }
    }
}
