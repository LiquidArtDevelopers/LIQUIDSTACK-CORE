<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\SchoolDocuments;

use App\Core\Accounts\Http\Admin\AccountsAccessCatalogLoader;
use App\Core\Http\UploadedFile;
use App\Core\Modules\ModuleRegistry;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * One shared collection for permitted families. The level is a sorting label,
 * not a child profile, a class membership or a separate permission.
 */
final class FamilyDocumentStore
{
    private const LEVELS = ['hh', 'lh', 'hh2', 'hh3', 'hh4', 'hh5', 'lh1', 'lh2', 'lh3', 'lh4', 'lh5', 'lh6'];

    private function __construct(
        private readonly SchoolDocumentStore $storage,
        public readonly array $levels,
        public readonly string $permission
    ) {
    }

    public static function forProject(string $root, #[\SensitiveParameter] array $environment): ?self
    {
        $config = PublishedSchoolDocuments::options($root)['private'] ?? null;
        if (!is_array($config) || !PublishedSchoolDocuments::enabled($root)
            || !is_array($config['levels'] ?? null) || !array_is_list($config['levels'])
            || !$config['levels'] || !is_string($config['permission'] ?? null)) {
            return null;
        }
        foreach ($config['levels'] as $level) {
            if (!in_array($level, self::LEVELS, true)) {
                return null;
            }
        }
        try {
            $modules = ModuleRegistry::forProject($root);
            if (!$modules->isEnabled('accounts') || !$modules->isEnabled('webadmin')
                || !in_array($config['permission'], (new AccountsAccessCatalogLoader())->load($root)->codes(), true)) {
                return null;
            }
            return new self(new SchoolDocumentStore($root, $environment),
                array_values(array_unique($config['levels'])), $config['permission']);
        } catch (Throwable) {
            return null;
        }
    }

    /** @return list<array<string,mixed>> */
    public function records(?int $year = null): array
    {
        $root = $this->storage->familyRoot(false);
        if ($root === null) {
            return [];
        }
        $records = [];
        foreach (new \DirectoryIterator($root) as $entry) {
            if (!$entry->isFile() || $entry->isLink()
                || !preg_match('/\A(20\d\d)-([a-f0-9]{24})\.json\z/', $entry->getFilename(), $m)
                || ($year !== null && (int) $m[1] !== $year)) {
                continue;
            }
            $record = $this->read($root, (int) $m[1], $m[2]);
            if ($record !== null && in_array($record['level'], $this->levels, true)) {
                $records[] = $record;
            }
        }
        $key = fn(array $item): array => [-$item['year'], array_search($item['level'], $this->levels, true),
            $item['type'] === 'timetable' ? 0 : 1, -$item['saved'], $item['id']];
        usort($records, static fn(array $a, array $b): int => $key($a) <=> $key($b));
        return $records;
    }

    /** An Accounts identifier never supplies a filesystem path. */
    public function resolve(string $id): ?array
    {
        if (!preg_match('/\Aschool-(20\d\d)-([a-f0-9]{24})-([a-f0-9]{32})-(open|download)\z/', $id, $m)) {
            return null;
        }
        $root = $this->storage->familyRoot(false);
        $record = $root === null ? null : $this->read($root, (int) $m[1], $m[2]);
        if (!$record || !in_array($record['level'], $this->levels, true) || !hash_equals($record['version'], $m[3])) {
            return null;
        }
        return ['root' => $root, 'inline' => $m[4] === 'open'] + $record;
    }

    private function read(string $root, int $year, string $id): ?array
    {
        $path = $root . "/$year-$id.json";
        if (!is_file($path) || is_link($path)) {
            return null;
        }
        $row = json_decode((string) file_get_contents($path, false, null, 0, 4097), true, 5, JSON_THROW_ON_ERROR);
        if (!is_array($row) || ($row['id'] ?? null) !== $id || ($row['year'] ?? null) !== $year
            || !in_array($row['level'] ?? null, self::LEVELS, true)
            || !in_array($row['type'] ?? null, ['timetable', 'document'], true)
            || !is_string($row['title']['eu'] ?? null) || !is_string($row['title']['es'] ?? null)
            || !is_int($row['saved'] ?? null) || !is_int($row['bytes'] ?? null)
            || $row['bytes'] < 1 || $row['bytes'] > SchoolPdf::LIMIT
            || !is_string($row['version'] ?? null) || !preg_match('/\A[a-f0-9]{32}\z/', $row['version'])
            || !is_string($row['sha256'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/', $row['sha256'])) {
            throw new RuntimeException('school_documents.invalid_family_record');
        }
        return $row;
    }

    private static function titles(int $year, string $level, string $type, array $input): array
    {
        if ($type === 'timetable') {
            $name = strtoupper($level) . ' · ' . $year . '/' . ($year + 1);
            return ['eu' => $name, 'es' => $name];
        }
        $eu = trim((string) ($input['title_eu'] ?? ''));
        $es = trim((string) ($input['title_es'] ?? ''));
        foreach ([$eu, $es] as $title) {
            if (!preg_match('/\A[^\p{C}<>]{0,120}\z/u', $title)) {
                throw new InvalidArgumentException('El título debe tener como máximo 120 caracteres de texto.');
            }
        }
        if ($eu === '' && $es === '') {
            throw new InvalidArgumentException('Indica el título del documento en al menos un idioma.');
        }
        return ['eu' => $eu === '' ? $es : $eu, 'es' => $es === '' ? $eu : $es];
    }

    /**
     * Publish raw PDF bytes under a random revision. A single atomic metadata
     * replacement makes that revision visible. Stale links stop resolving.
     */
    public function publish(array $fields, int $actor, ?UploadedFile $upload): bool
    {
        $year = (int) $fields['year'];
        $level = $fields['level'];
        $type = $fields['type'];
        $create = $fields['id'] === 'new';
        if ($year < 2000 || $year > 2099 || !in_array($level, $this->levels, true)
            || !in_array($type, ['timetable', 'document'], true)
            || ($create && (!$upload || $fields['version'] !== 'initial'))
            || (!$create && !preg_match('/\A[0-9a-f]{24}\z/', $fields['id']))) {
            throw new InvalidArgumentException('Comprueba el curso, el nivel y el tipo de documento.');
        }
        $id = $create ? bin2hex(random_bytes(12)) : $fields['id'];
        $title = $upload ? self::titles($year, $level, $type, $fields) : [];
        $pdf = $upload ? SchoolPdf::fromUpload($upload) : null;
        $root = $this->storage->familyRoot(true);
        $lockPath = $root . '/.publish.lock';
        if (is_link($lockPath) || !($lock = @fopen($lockPath, 'cb'))) {
            throw new RuntimeException('school_documents.family_lock');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('school_documents.family_lock');
            }
            $path = $root . "/$year-$id.json";
            $old = $this->read($root, $year, $id);
            if (is_link($path) || ($create && $old) || (!$create && (!$old
                || $old['type'] !== $type || $old['level'] !== $level
                || !hash_equals($old['version'], $fields['version'])))) {
                return false;
            }
            if ($create && $type === 'timetable') {
                foreach ($this->records($year) as $existing) {
                    if ($existing['type'] === $type && $existing['level'] === $level) {
                        throw new InvalidArgumentException('Ya hay un horario para este nivel y curso. Usa «Sustituir PDF» en el horario existente.');
                    }
                }
            }
            if ($pdf !== null) {
                $version = bin2hex(random_bytes(16));
                $record = [
                    'id' => $id, 'year' => $year, 'level' => $level, 'type' => $type, 'title' => $title,
                    'actor' => $actor, 'saved' => time(), 'version' => $version,
                    'sha256' => hash('sha256', $pdf), 'bytes' => strlen($pdf),
                ];
                $target = $root . '/files/' . $version . '.pdf';
                $tmp = $root . '/.' . $version;
                self::write($target, $pdf);
                try {
                    self::write($tmp, json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                    if (!rename($tmp, $path)) {
                        throw new RuntimeException('school_documents.family_rename');
                    }
                } catch (Throwable $failure) {
                    @unlink($target);
                    @unlink($tmp);
                    throw $failure;
                }
            } elseif (!unlink($path)) {
                throw new RuntimeException('school_documents.family_remove');
            }
            if ($old) {
                @unlink($root . '/files/' . $old['version'] . '.pdf');
            }
            return true;
        } finally {
            fclose($lock);
        }
    }

    private static function write(string $path, string $contents): void
    {
        if (!($stream = @fopen($path, 'xb'))) {
            throw new RuntimeException('school_documents.family_create');
        }
        $ok = false;
        try {
            $ok = chmod($path, 0600) && fwrite($stream, $contents) === strlen($contents) && fflush($stream);
            if (!$ok) {
                throw new RuntimeException('school_documents.family_write');
            }
        } finally {
            fclose($stream);
            if (!$ok) {
                @unlink($path);
            }
        }
    }
}
