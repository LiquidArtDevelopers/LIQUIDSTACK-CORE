<?php
declare(strict_types=1);

namespace App\Core\WebAdmin\Calendar\Http;

use App\Core\WebAdmin\Authentication\WebAdminAuthenticationService;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Calendar\CalendarService;
use App\Core\WebAdmin\Calendar\PdoCalendarRepository;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicConfig;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalog;
use App\Core\WebAdmin\Media\MediaCatalogRepositoryInterface;
use App\Core\WebAdmin\Media\MediaPickerReference;
use Throwable;

final class CalendarHttpRuntime
{
    public function __construct(
        private readonly WebAdminConfig $config,
        private readonly WebAdminAuthenticationService $authentication,
        private readonly WebAdminAuthorizationService $authorization,
        private readonly PdoCalendarRepository $repository,
        private readonly CalendarService $service,
        private readonly WebAdminNavigationCatalog $navigation,
        private readonly array $languages,
        private readonly ?CalendarPublicConfig $publicConfig = null,
        private readonly ?MediaCatalogRepositoryInterface $mediaCatalog = null,
        public readonly bool $daysReady = false,
        public readonly ?string $projectRoot = null,
    ) {}

    public function config(): WebAdminConfig { return $this->config; }
    public function authentication(): WebAdminAuthenticationService { return $this->authentication; }
    public function authorization(): WebAdminAuthorizationService { return $this->authorization; }
    public function repository(): PdoCalendarRepository { return $this->repository; }
    public function service(): CalendarService { return $this->service; }
    public function navigation(): WebAdminNavigationCatalog { return $this->navigation; }
    public function languages(): array { return $this->languages; }
    public function timezone(): string { return $this->publicConfig?->timezone() ?? 'UTC'; }
    public function featuredMediaReference(string $publicId): ?MediaPickerReference
    {
        if ($this->mediaCatalog === null) return null;
        try {
            foreach ($this->mediaCatalog->catalogAssetsByPublicIds([$publicId]) as $asset) {
                if ($asset->publicId() !== $publicId) continue;
                return new MediaPickerReference($asset->publicId(), $asset->label(),
                    $this->config->basePath().'/media/file?'.http_build_query([
                        'asset'=>$asset->publicId(), 'width'=>(string)$asset->thumbnailWidth(),
                    ], '', '&', PHP_QUERY_RFC3986));
            }
        } catch (Throwable) {
            // An unavailable/quarantined selection must not break the editor
            // or invent a thumbnail variant that the private library lacks.
        }
        return null;
    }
    public function previewUrl(array $event, string $locale): ?string
    {
        if (!in_array($event['status']??'', ['published','cancelled'], true)) return null;
        $slug = $event['localizations'][$locale]['slug'] ?? null;
        return is_string($slug) ? $this->publicConfig?->eventPath($locale, $slug) : null;
    }
}
