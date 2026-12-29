<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Dashboard;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

final class WebAdminDashboardService
{
    /**
     * @param list<WebAdminDashboardProviderInterface> $providers
     * @param null|Closure():\App\Core\WebAdmin\Media\MediaCatalogRepositoryInterface $mediaCatalog
     */
    public function __construct(private readonly array $providers = [], private readonly ?Closure $mediaCatalog = null)
    {
        $ids = [];
        foreach ($providers as $provider) {
            if (!$provider instanceof WebAdminDashboardProviderInterface) throw new InvalidArgumentException('Invalid dashboard provider.');
            $d = $provider->definition();
            if (!preg_match('/^[a-z][a-z0-9-]*$/D', $d['id']) || isset($ids[$d['id']])) throw new InvalidArgumentException('Invalid dashboard identity.');
            foreach ([$d['path'], $d['create_path']] as $path) {
                if ($path !== null && !preg_match('#^/[a-z0-9/_-]+$#D', $path)) throw new InvalidArgumentException('Invalid dashboard path.');
            }
            $ids[$d['id']] = true;
        }
    }

    /** @param callable(string):bool $can */
    public function summary(callable $can, DateTimeImmutable $now, DateTimeZone $zone): array
    {
        $sections = [];
        $media = null;
        $checkedMedia = false;
        foreach ($this->providers as $provider) {
            $definition = $provider->definition();
            if (!$can($definition['view'])) continue;
            $editable = true;
            foreach ($definition['write'] as $capability) $editable = $editable && $can($capability);
            try {
                $images = $provider instanceof WebAdminDashboardMediaProviderInterface && ($definition['thumbnails'] ?? false);
                if ($images && !$checkedMedia && $this->mediaCatalog !== null) {
                    $checkedMedia = true;
                    if ($can('webadmin.media.view')) {
                        try { $media = ($this->mediaCatalog)(); } catch (Throwable) { /* Optional library unavailable. */ }
                    }
                }
                if ($images && $media !== null) {
                    try {
                        $data = $provider->snapshot($now, $zone, $media);
                    } catch (Throwable) {
                        // Missing media schema or unreadable image. Keep counts and links usable.
                        $data = $provider->snapshot($now, $zone);
                    }
                } else {
                    $data = $provider->snapshot($now, $zone);
                }
                $sections[] = ['definition' => $definition, 'editable' => $editable, 'available' => true, 'data' => $data];
            } catch (Throwable) {
                // A missing optional module schema must not hide the dashboard,
                // expose SQL errors, or present a failed query as a real zero.
                $sections[] = ['definition' => $definition, 'editable' => $editable, 'available' => false, 'data' => null];
            }
        }
        return $sections;
    }
}
