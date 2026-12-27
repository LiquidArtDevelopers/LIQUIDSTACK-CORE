<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\SchoolDocuments;

use App\Core\Modules\ModuleRegistry;
use Throwable;

/**
 * Consumer API. No database or session is opened by a public read.
 * A missing replacement leaves the consumer free to render its bundled edition.
 */
final class PublishedSchoolDocuments
{
    public const PREFIX = '/_liquidstack/school-documents';
    public const TYPES = ['calendar' => 'Calendario escolar', 'hh' => 'Horario de Infantil (HH)', 'lh' => 'Horario de Primaria (LH)'];

    public static function enabled(string $projectRoot): bool
    {
        $file = $projectRoot . '/App/config/modules/school-documents.php';
        if (!is_file($file) || is_link($file)) {
            return false;
        }
        try {
            $config = (static fn(string $path) => require $path)($file);
            return is_array($config) && ($config['enabled'] ?? null) === true;
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array{open: string, download: string, bytes: int, sha256: string}|null */
    public static function find(string $projectRoot, int $year, string $kind, ?array $environment = null): ?array
    {
        try {
            if (!self::enabled($projectRoot) || !ModuleRegistry::forProject($projectRoot)->isEnabled('webadmin')) {
                return null;
            }
            $snapshot = (new SchoolDocumentStore($projectRoot, $environment ?? $_ENV))->read($year, $kind);
            return self::links($year, $kind, $snapshot);
        } catch (Throwable) {
            return null;
        }
    }

    /** @return list<int> School years with at least one active replacement, newest first. */
    public static function years(string $projectRoot, ?array $environment = null): array
    {
        try {
            if (self::enabled($projectRoot) && ModuleRegistry::forProject($projectRoot)->isEnabled('webadmin')) {
                return (new SchoolDocumentStore($projectRoot, $environment ?? $_ENV))->years();
            }
        } catch (Throwable) {
            // Do not suppress the school's original version if the optional store is unavailable.
        }
        return [];
    }

    /** @internal */
    public static function links(int $year, string $kind, array $snapshot): ?array
    {
        if (!isset($snapshot['sha256'])) {
            return null;
        }
        $url = self::PREFIX . "/$year/$kind/" . $snapshot['sha256'];
        return [
            'open' => $url . '/open.pdf',
            'download' => $url . '/download.pdf',
            'bytes' => $snapshot['bytes'],
            'sha256' => $snapshot['sha256'],
        ];
    }
}
