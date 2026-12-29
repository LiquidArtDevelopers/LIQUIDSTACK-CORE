<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\SchoolDocuments;

use App\Core\Accounts\Http\Admin\AccountsAccessCatalogLoader;
use App\Core\Accounts\Domain\AccountPrincipal;
use App\Core\Accounts\AccountsCategories;
use App\Core\WebAdmin\Documents\DocumentAudience;
use App\Core\WebAdmin\Http\WebAdminUi as Ui;
use App\Core\Http\UploadedFile;
use App\Core\Modules\ModuleRegistry;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * The collection is selected by the server, never by an uploaded field.
 * A private level is a sorting label, not a separate permission.
 */
final class FamilyDocumentStore
{
    private const LEVELS = ['hh', 'lh', 'hh2', 'hh3', 'hh4', 'hh5', 'lh1', 'lh2', 'lh3', 'lh4', 'lh5', 'lh6'];

    private function __construct(
        private readonly SchoolDocumentStore $storage,
        public readonly array $levels,
        public readonly string $permission,
        public readonly ?DocumentAudience $audience,
        public readonly ?string $role,
        private readonly bool $publicLibrary = false,
        public readonly array $timetableLevels = []
    ) {
    }

    public static function forProject(string $root, #[\SensitiveParameter] array $environment): ?self
    {
        $config = PublishedSchoolDocuments::options($root)['private'] ?? null;
        if (!is_array($config)) return null;
        $directed = ($config['audiences'] ?? false) === true;
        $role = $config['role'] ?? null;
        if ($directed && !array_key_exists('levels', $config)) $config['levels'] = [];
        if (!PublishedSchoolDocuments::enabled($root)
            || (array_key_exists('audiences', $config) && !is_bool($config['audiences']))
            || ($role !== null && (!is_string($role) || !preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/', $role)))
            || !is_array($config['levels'] ?? null) || !array_is_list($config['levels'])
            || (!$directed && !$config['levels']) || !is_string($config['permission'] ?? null)) {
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
            $levels = array_values(array_unique($config['levels']));
            return new self(new SchoolDocumentStore($root, $environment), $levels, $config['permission'],
                $directed ? new DocumentAudience($root, $environment, $config['permission'], $role) : null, $role,
                timetableLevels: $directed ? self::timetableLevels($config, $levels) : $levels);
        } catch (Throwable) {
            return null;
        }
    }

    /** Only new timetables are restricted. Misconfiguration must not hide existing PDFs or extend their access. */
    private static function timetableLevels(array $config, array $levels): array
    {
        if (!array_key_exists('timetable_levels', $config)) return $levels;
        $choices = $config['timetable_levels'];
        if (!is_array($choices) || !array_is_list($choices)) return [];
        $allowed = [];
        foreach ($choices as $level) {
            if (!in_array($level, $levels, true) || in_array($level, $allowed, true)) return [];
            $allowed[] = $level;
        }
        return $allowed;
    }

    /** A public collection does not require Accounts or borrow its permissions. */
    public static function forPublicProject(string $root, #[\SensitiveParameter] array $environment): ?self
    {
        try {
            if ((PublishedSchoolDocuments::options($root)['public_library'] ?? false) !== true
                || !ModuleRegistry::forProject($root)->isEnabled('webadmin')) return null;
            return new self(new SchoolDocumentStore($root, $environment), [], '', null, null, true);
        } catch (Throwable) {
            return null;
        }
    }

    private function root(bool $create): ?string
    {
        return $this->publicLibrary ? $this->storage->libraryRoot($create) : $this->storage->familyRoot($create);
    }

    public function accepts(string $level, string $type): bool
    {
        if ($this->publicLibrary) return $level === 'general' && $type === 'document';
        return ($level === 'general' && $type === 'document' && $this->audience !== null)
            || in_array($level, $this->levels, true);
    }

    /** The same authorization decision protects both the index and direct requests. */
    public function visibleTo(AccountPrincipal $account, array $row): bool
    {
        if ($this->publicLibrary || !$account->hasPermission($this->permission) || ($this->role && !$account->hasRole($this->role))) return false;
        if (!array_key_exists('audience', $row)) return true;
        try {
            return $this->audience?->permits($account, $row['audience']) === true;
        } catch (Throwable) {
            return false;
        }
    }

    /** @return list<array<string,mixed>> */
    public function records(?int $year = null): array
    {
        $root = $this->root(false);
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
            if ($record !== null && $this->accepts($record['level'], $record['type'])) {
                $records[] = $record;
            }
        }
        // Fijos en orden de alta, también al cambiar el título o sustituir el PDF.
        $key = fn(array $item): array => ($item['placement'] ?? null) === 'fixed'
            ? [1, $item['created'] ?? $item['saved'], $item['id']]
            : [0, -$item['year'], array_search($item['level'], $this->levels, true),
                $item['type'] === 'timetable' ? 0 : 1, -$item['saved'], $item['id']];
        usort($records, static fn(array $a, array $b): int => $key($a) <=> $key($b));
        return $records;
    }

    /** @internal Do not expose storage paths, actor IDs, category identifiers or grant data. */
    public static function presentation(array $row): array
    {
        $result = [
            'year' => $row['year'], 'level' => $row['level'], 'type' => $row['type'],
            'title' => ['eu' => $row['title']['eu'], 'es' => $row['title']['es']], 'bytes' => $row['bytes'],
        ];
        if ($row['type'] === 'document') {
            $result += ['placement' => $row['placement'], 'date' => $row['date']];
        }
        return $result;
    }

    /** @return array{open:string,download:string} */
    public function publicLinks(array $record): array
    {
        if (!$this->publicLibrary || ($record['public_library'] ?? false) !== true
            || array_key_exists('audience', $record) || !$this->accepts($record['level'], $record['type'])) {
            throw new InvalidArgumentException('school_documents.not_public');
        }
        $url = PublishedSchoolDocuments::PREFIX . '/library/' . $record['year'] . '/' . $record['id'] . '/' . $record['version'];
        return ['open' => $url . '/open.pdf', 'download' => $url . '/download.pdf'];
    }

    /** @internal No private identifier or filename is accepted by the HTTP route. */
    public function publicPdf(int $year, string $id, string $version): ?string
    {
        if (!$this->publicLibrary || $year < 2000 || $year > 2099
            || !preg_match('/\A[a-f0-9]{24}\z/', $id) || !preg_match('/\A[a-f0-9]{32}\z/', $version)) return null;
        $root = $this->root(false);
        $row = $root === null ? null : $this->read($root, $year, $id);
        if (!$row || !hash_equals($row['version'], $version)) return null;
        return self::verifiedPdf($root, $row);
    }

    private static function verifiedPdf(string $root, array $row): string
    {
        $source = $root . '/files/' . $row['version'] . '.pdf';
        $pdf = is_link($source) || !is_file($source) ? false : @file_get_contents($source, false, null, 0, SchoolPdf::LIMIT + 1);
        if (!is_string($pdf) || strlen($pdf) !== $row['bytes'] || !hash_equals($row['sha256'], hash('sha256', $pdf))) {
            throw new RuntimeException('documents.invalid_revision');
        }
        return $pdf;
    }

    /** An Accounts identifier never supplies a filesystem path. */
    public function resolve(string $id): ?array
    {
        if ($this->publicLibrary || !preg_match('/\Aschool-(20\d\d)-([a-f0-9]{24})-([a-f0-9]{32})-(open|download)\z/', $id, $m)) {
            return null;
        }
        $root = $this->storage->familyRoot(false);
        $record = $root === null ? null : $this->read($root, (int) $m[1], $m[2]);
        if (!$record || !$this->accepts($record['level'], $record['type']) || !hash_equals($record['version'], $m[3])) {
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
        $row = json_decode((string) file_get_contents($path, false, null, 0, 1500000), true, 6, JSON_THROW_ON_ERROR);
        // Even a misplaced private metadata file cannot enter the public catalogue.
        if ($this->publicLibrary && (($row['public_library'] ?? null) !== true
            || ($row['type'] ?? null) !== 'document' || ($row['level'] ?? null) !== 'general'
            || array_key_exists('audience', $row))) return null;
        if (!$this->publicLibrary && isset($row['public_library'])) return null;
        if (!is_array($row) || ($row['id'] ?? null) !== $id || ($row['year'] ?? null) !== $year
            || !in_array($row['level'] ?? null, [...self::LEVELS, 'general'], true)
            || (array_key_exists('audience', $row) && (!is_array($row['audience']['categories'] ?? null)
                || !$row['audience']['categories'] || !is_array($row['audience']['grants'] ?? null)
                || !is_int($row['audience']['count'] ?? null)
                || count(array_filter($row['audience']['categories'], AccountsCategories::validKey(...))) !== count($row['audience']['categories'])))
            || !in_array($row['type'] ?? null, ['timetable', 'document'], true)
            || !is_string($row['title']['eu'] ?? null) || !is_string($row['title']['es'] ?? null)
            || !is_int($row['saved'] ?? null) || !is_int($row['bytes'] ?? null)
            || (isset($row['created']) && !is_int($row['created']) && !is_float($row['created']))
            || $row['bytes'] < 1 || $row['bytes'] > SchoolPdf::LIMIT
            || !is_string($row['version'] ?? null) || !preg_match('/\A[a-f0-9]{32}\z/', $row['version'])
            || !is_string($row['sha256'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/', $row['sha256'])) {
            throw new RuntimeException('school_documents.invalid_family_record');
        }
        if ($row['type'] === 'document') {
            $row = self::classification($row, null, $row['saved']) + $row;
        }
        return $row;
    }

    /** Use the original local save date only for older records/forms without classification. */
    private static function classification(array $fields, ?array $old, int $saved): array
    {
        if (!array_key_exists('placement', $fields) && !array_key_exists('date', $fields)) {
            if ($old) return ['placement' => $old['placement'], 'date' => $old['date']];
            $day = (new \DateTimeImmutable('@' . $saved))->setTimezone(new \DateTimeZone('Europe/Madrid'));
            return ['placement' => 'dated', 'date' => $day->format('Y-m-d')];
        }
        $placement = $fields['placement'] ?? null;
        $date = $fields['date'] ?? '';
        if (!in_array($placement, ['dated', 'fixed'], true) || !is_string($date)
            || (($placement === 'dated' || $date !== '') && (!preg_match('/\A(\d{4})-(\d\d)-(\d\d)\z/', $date, $parts)
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])))) {
            throw new InvalidArgumentException(Ui::text('Revisa la ubicación y la fecha del documento.', 'Berrikusi dokumentuaren kokapena eta data.'));
        }
        return ['placement' => $placement, 'date' => $date];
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
                throw new InvalidArgumentException(Ui::text('El título debe tener como máximo 120 caracteres de texto.', 'Izenburuak 120 karaktere izan ditzake gehienez.'));
            }
        }
        if ($eu === '' && $es === '') {
            throw new InvalidArgumentException(Ui::text('Indica el título del documento en al menos un idioma.', 'Idatzi dokumentuaren izenburua hizkuntza batean gutxienez.'));
        }
        return ['eu' => $eu === '' ? $es : $eu, 'es' => $es === '' ? $eu : $es];
    }

    /**
     * Publish raw PDF bytes under a random revision. A single atomic metadata
     * replacement makes that revision visible. Stale links stop resolving.
     */
    public function publish(array $fields, int $actor, ?UploadedFile $upload, bool $accessOnly = false, bool $metadataOnly = false): bool
    {
        $year = (int) $fields['year'];
        $level = $fields['level'];
        $type = $fields['type'];
        $create = $fields['id'] === 'new';
        if ($level === 'general' && $type === 'timetable') {
            throw new InvalidArgumentException(Ui::text('Elige el nivel del horario.', 'Hautatu ordutegiaren maila.'));
        }
        if ($create && $type === 'timetable' && !in_array($level, $this->timetableLevels, true)) {
            throw new InvalidArgumentException(Ui::text('Este nivel no admite horarios nuevos.', 'Maila honetan ezin da ordutegi berririk igo.'));
        }
        if (array_key_exists('audience', $fields)
            || ($this->publicLibrary && (array_key_exists('scope', $fields) || array_key_exists('categories', $fields)))
            || ($metadataOnly && (array_key_exists('categories', $fields) || ($fields['scope'] ?? 'keep') !== 'keep'))) {
            throw new InvalidArgumentException(Ui::text('Selección no disponible.', 'Ezin da hautaketa hori egin.'));
        }
        if ($year < 2000 || $year > 2099 || !$this->accepts($level, $type)
            || !in_array($type, ['timetable', 'document'], true)
            || ($metadataOnly && ($accessOnly || $create || $upload || $type !== 'document'))
            || ($accessOnly && (!$this->audience || $create || $upload))
            || ($create && (!$upload || $fields['version'] !== 'initial'))
            || (!$create && !preg_match('/\A[0-9a-f]{24}\z/', $fields['id']))) {
            throw new InvalidArgumentException(Ui::text('Comprueba el año y el tipo de documento.', 'Egiaztatu urtea eta dokumentu mota.'));
        }
        $id = $create ? bin2hex(random_bytes(12)) : $fields['id'];
        $keepTitle = !$create && $type === 'document'
            && !array_key_exists('title_eu', $fields) && !array_key_exists('title_es', $fields);
        $title = ($upload || $metadataOnly) && !$keepTitle ? self::titles($year, $level, $type, $fields) : [];
        $pdf = $upload ? SchoolPdf::fromUpload($upload) : null;
        $scope = $fields['scope'] ?? null;
        $audience = null;
        if ($upload || $accessOnly) {
            if (!$this->audience && ($scope !== null || isset($fields['categories']))) {
                throw new InvalidArgumentException(Ui::text('Selección no disponible.', 'Ezin da hautaketa hori egin.'));
            }
            if ($this->audience) {
                $replace = !$create && !$accessOnly;
                if (!$replace && $scope === 'categories') {
                    $audience = $this->audience->snapshot($fields['categories'] ?? []);
                } elseif ($scope !== ($replace ? 'keep' : 'all') || isset($fields['categories'])) {
                    throw new InvalidArgumentException(Ui::text('Revisa quién puede ver el PDF.', 'Berrikusi nork ikus dezakeen PDFa.'));
                }
            }
        }
        $root = $this->root(true);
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
                        throw new InvalidArgumentException(Ui::text('Ya hay un horario para este nivel y curso. Usa «Sustituir PDF» en el horario existente.', 'Maila horrek badu ordutegia ikasturte honetan. Hautatu «Ordeztu PDFa» lehendik dagoen ordutegian.'));
                    }
                }
            }
            if ($old && isset($old['audience']) && !$this->audience && ($upload || $metadataOnly)) {
                throw new InvalidArgumentException(Ui::text('El documento está restringido.', 'Dokumentuak sarbide mugatua du.'));
            }
            if ($accessOnly || $metadataOnly) {
                $pdf = self::verifiedPdf($root, $old);
            }
            if ($pdf !== null) {
                if ($accessOnly || $keepTitle) $title = $old['title'];
                $version = bin2hex(random_bytes(16));
                $record = [
                    'id' => $id, 'year' => $year, 'level' => $level, 'type' => $type, 'title' => $title,
                    'actor' => $actor, 'saved' => time(), 'version' => $version,
                    'sha256' => hash('sha256', $pdf), 'bytes' => strlen($pdf),
                ];
                if ($type === 'document') {
                    $record['created'] = $old['created'] ?? $old['saved'] ?? microtime(true);
                    $record += self::classification($accessOnly ? [] : $fields, $old, $record['saved']);
                }
                if ($this->publicLibrary) $record['public_library'] = true;
                if ($metadataOnly || $scope === 'keep') $audience = $old['audience'] ?? null;
                if ($audience !== null) $record['audience'] = $audience;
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
