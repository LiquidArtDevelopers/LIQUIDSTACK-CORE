<?php

declare(strict_types=1);

namespace App\Core\SchoolPress;

use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Media\MediaException;
use App\Core\WebAdmin\Media\Usage\MediaUsageProviderInterface;
use Throwable;

/** Selection itself is a reference, even before a child writes an article. */
final class SchoolPressMediaUsage implements MediaUsageProviderInterface
{
    public function __construct(private readonly ModuleRuntimeContext $context) {}

    public function usedPublicIds(array $mediaPublicIds): array
    {
        try {
            return SchoolPress::photosInUse($this->context, $mediaPublicIds);
        } catch (Throwable) {
            throw new MediaException('webadmin.media.usage_provider_unavailable');
        }
    }
}
