<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\SchoolDocuments;

use App\Core\Modules\ModuleRegistry;
use Throwable;

/**
 * Consumer API. No database or session is opened by a public read.
 * Consumers must check kinds() before offering any fallback from their own files.
 */
final class PublishedSchoolDocuments
{
    public const PREFIX = '/_liquidstack/school-documents';
    public const TYPES = ['calendar' => 'Calendario escolar', 'hh' => 'Horario de Infantil (HH)', 'lh' => 'Horario de Primaria (LH)'];

    public static function enabled(string $projectRoot): bool
    {
        $config = self::options($projectRoot);
        return ($config['public_library'] ?? false) === true || self::kinds($projectRoot) !== [] || (($config['kinds'] ?? null) === []
            && ($config['private']['audiences'] ?? false) === true
            && is_string($config['private']['permission'] ?? null)
            && ModuleRegistry::forProject($projectRoot)->isEnabled('accounts'));
    }

    /** @internal Non-secret, project-owned settings. */
    public static function options(string $projectRoot): array
    {
        $file = $projectRoot . '/App/config/modules/documents.php';
        $generic = is_file($file) || is_link($file);
        if (!$generic) $file = $projectRoot . '/App/config/modules/school-documents.php';
        if (!is_file($file) || is_link($file) || is_link(dirname($file))) {
            return [];
        }
        $level = ob_get_level();
        ob_start();
        try {
            $config = (static fn(string $path) => require $path)($file);
            $output = ob_get_clean();
            return $output === '' && is_array($config) && ($config['enabled'] ?? null) === true ? ($generic ? $config + ['kinds' => []] : $config) : [];
        } catch (Throwable) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            return [];
        }
    }

    /** @return array<string,string> Allowed public document identifiers and their labels. */
    public static function kinds(string $projectRoot): array
    {
        $config = self::options($projectRoot);
        $kinds = array_key_exists('kinds', $config) ? $config['kinds'] : ['calendar'];
        if (!$config || !is_array($kinds) || !array_is_list($kinds)) {
            return [];
        }
        $allowed = [];
        foreach ($kinds as $kind) {
            if (!is_string($kind) || !isset(self::TYPES[$kind])) {
                return [];
            }
            // A private area never falls back to public timetable files, even if
            // Accounts is disabled or the private configuration becomes invalid.
            if ($kind !== 'calendar' && array_key_exists('private', $config)) {
                continue;
            }
            $allowed[$kind] = self::TYPES[$kind];
        }
        return $allowed;
    }

    /** @return array{open: string, download: string, bytes: int, sha256: string}|null */
    public static function find(string $projectRoot, int $year, string $kind, ?array $environment = null): ?array
    {
        try {
            if (!isset(self::kinds($projectRoot)[$kind]) || !ModuleRegistry::forProject($projectRoot)->isEnabled('webadmin')) {
                return null;
            }
            $store = new SchoolDocumentStore($projectRoot, $environment ?? $_ENV);
            return $store->links($year, $kind, $store->read($year, $kind));
        } catch (Throwable) {
            return null;
        }
    }

    /** Distinguish an explicitly withdrawn slot from one that has never been published. */
    public static function withdrawn(string $projectRoot, int $year, string $kind, ?array $environment = null): bool
    {
        if (!isset(self::kinds($projectRoot)[$kind]) || !ModuleRegistry::forProject($projectRoot)->isEnabled('webadmin')) return false;
        $row = (new SchoolDocumentStore($projectRoot, $environment ?? $_ENV))->read($year, $kind);
        return $row['version'] !== 'initial' && $row['sha256'] === null;
    }

    /**
     * Only the opt-in public collection. Never use a private collection as fallback.
     * @return list<array{year:int,level:string,type:string,title:array{eu:string,es:string},bytes:int,open:string,download:string,placement:string,date:string}>
     */
    public static function library(string $projectRoot, ?array $environment = null): array
    {
        try {
            $store = FamilyDocumentStore::forPublicProject($projectRoot, $environment ?? $_ENV);
            if (!$store) return [];
            $list = [];
            foreach ($store->records() as $row) {
                $list[] = FamilyDocumentStore::presentation($row) + $store->publicLinks($row);
            }
            return $list;
        } catch (Throwable) {
            return [];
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
}
