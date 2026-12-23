<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Dashboard;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

final class WebAdminDashboardService
{
    /** @param list<WebAdminDashboardProviderInterface> $providers */
    public function __construct(private readonly array $providers = [])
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
        foreach ($this->providers as $provider) {
            $definition = $provider->definition();
            if (!$can($definition['view'])) continue;
            $editable = true;
            foreach ($definition['write'] as $capability) $editable = $editable && $can($capability);
            try {
                $data = $provider->snapshot($now, $zone);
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
