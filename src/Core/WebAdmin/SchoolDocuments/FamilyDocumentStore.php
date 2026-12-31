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

    /** @return array<string,string> */
    public function documentCategories(): array
    {
        return $this->storage->documentCategories;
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
        if (isset($row['denied'][DocumentAudience::person($account->id())])) return false;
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
        $records = $this->publicLibrary ? $this->storage->libraryRecords($year) : [];
        foreach ($root === null ? [] : new \DirectoryIterator($root) as $entry) {
            if (!$entry->isFile() || $entry->isLink()
                || !preg_match('/\A(20\d\d)-([a-f0-9]{24})\.json\z/', $entry->getFilename(), $m)
                || ($year !== null && (int) $m[1] !== $year)) {
                continue;
            }
            $record = $this->read($root, (int) $m[1], $m[2]);
            if ($record !== null && $this->accepts($record['level'], $record['type'])) {
                if ($this->storage->generic) {
                    $record['source'] = $this->publicLibrary ? 'public' : 'private';
                    $record['categories'] = $record['content_categories'] ?? [];
                    $record['type'] = 'document';
                }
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

    /** @internal Only content categories are public. Never expose account grants, recipients or disk paths. */
    public static function presentation(array $row): array
    {
        $result = [
            'year' => $row['year'], 'level' => $row['level'], 'type' => $row['type'],
            'title' => ['eu' => $row['title']['eu'], 'es' => $row['title']['es']], 'bytes' => $row['bytes'],
        ];
        if ($row['type'] === 'document') {
            $result += ['placement' => $row['placement'], 'date' => $row['date']];
        }
        if (isset($row['source'], $row['categories'])) {
            $result += ['id' => $row['id'], 'source' => $row['source'], 'categories' => $row['categories']];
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
        if ($this->storage->generic && isset($record['kind']) && $record['id'] === $record['kind'] . '-' . $record['year']) {
            $links = $this->storage->links($record['year'], $record['kind'], $record);
            if (!$links) throw new InvalidArgumentException('school_documents.not_public');
            return ['open' => $links['open'], 'download' => $links['download']];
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

    private static function validHashes(mixed $set): bool
    {
        if (!is_array($set)) return false;
        foreach ($set as $hash => $flag) if (!preg_match('/\A[0-9a-f]{64}\z/', (string)$hash) || $flag !== true) return false;
        return true;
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
            || array_key_exists('audience', $row) || array_key_exists('denied', $row))) return null;
        if (!$this->publicLibrary && isset($row['public_library'])) return null;
        if (!is_array($row) || ($row['id'] ?? null) !== $id || ($row['year'] ?? null) !== $year
            || !in_array($row['level'] ?? null, [...self::LEVELS, 'general'], true)
            || (array_key_exists('denied', $row) && !self::validHashes($row['denied']))
            || (array_key_exists('audience', $row) && (!is_array($row['audience']['categories'] ?? null)
                || (!$row['audience']['categories'] && empty($row['audience']['individual']))
                || !in_array($row['audience']['match'] ?? 'any', ['any','all'], true)
                || !self::validHashes($row['audience']['individual'] ?? [])
                || !self::validHashes($row['audience']['grants'] ?? null)
                || !is_int($row['audience']['count'] ?? null)
                || count(array_filter($row['audience']['categories'], AccountsCategories::validKey(...))) !== count($row['audience']['categories'])))
            || (array_key_exists('content_categories', $row) && !DocumentMetadata::validSlugs($row['content_categories']))
            || !in_array($row['type'] ?? null, ['timetable', 'document'], true)
            || !is_string($row['title']['eu'] ?? null) || !is_string($row['title']['es'] ?? null)
            || !is_int($row['saved'] ?? null) || !is_int($row['bytes'] ?? null)
            || (isset($row['created']) && !is_int($row['created']) && !is_float($row['created']))
            || $row['bytes'] < 1 || $row['bytes'] > SchoolPdf::LIMIT
            || !is_string($row['version'] ?? null) || !preg_match('/\A[a-f0-9]{32}\z/', $row['version'])
            || !is_string($row['sha256'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/', $row['sha256'])) {
            throw new RuntimeException('school_documents.invalid_family_record');
        }
        unset($row['categories'], $row['source']);
        if ($row['type'] === 'document') {
            $row = DocumentMetadata::classification($row, null, $row['saved']) + $row;
        } elseif ($this->storage->generic) {
            // Old timetable IDs, permissions and files stay in place. Only the displayed classification changes.
            $row += ['placement' => 'fixed', 'date' => '', 'content_categories' => ['horarios', substr($row['level'], 0, 2)]];
            $row = DocumentMetadata::classification($row, null, $row['saved']) + $row;
        }
        return $row;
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
        $hasTags = array_key_exists('document_categories', $fields) || array_key_exists('document_categories_present', $fields);
        if ($hasTags && (!$this->storage->generic || $accessOnly || (!$upload && !$metadataOnly))) {
            throw new InvalidArgumentException('school_documents.invalid_categories');
        }
        if ($level === 'general' && $type === 'timetable') {
            throw new InvalidArgumentException(Ui::text('Elige el nivel del horario.', 'Hautatu ordutegiaren maila.'));
        }
        if ($create && $type === 'timetable' && !in_array($level, $this->timetableLevels, true)) {
            throw new InvalidArgumentException(Ui::text('Este nivel no admite horarios nuevos.', 'Maila honetan ezin da ordutegi berririk igo.'));
        }
        if (array_key_exists('audience', $fields) || array_key_exists('denied', $fields)
            || ((!$this->audience || $metadataOnly || (!$create && !$accessOnly)) && array_intersect(['individual','match','reviewed','revoke'], array_keys($fields)))
            || ($this->publicLibrary && (array_key_exists('scope', $fields) || array_key_exists('categories', $fields)))
            || ($metadataOnly && (array_key_exists('categories', $fields) || ($fields['scope'] ?? 'keep') !== 'keep'))) {
            throw new InvalidArgumentException(Ui::text('Selección no disponible.', 'Ezin da hautaketa hori egin.'));
        }
        if ($this->storage->generic && $this->publicLibrary && !$create && $this->accepts($level, $type)
            && preg_match('/\A(calendar|hh|lh)-(20\d\d)\z/', $fields['id'], $legacy)) {
            if ((int) $legacy[2] !== $year || !isset($this->storage->kinds[$legacy[1]]) || $accessOnly || ($metadataOnly && $upload)) {
                throw new InvalidArgumentException('school_documents.invalid_reference');
            }
            return $this->storage->publish($year, $legacy[1], $fields['version'], $actor, $upload, $fields, $metadataOnly);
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
        $title = ($upload || $metadataOnly) && !$keepTitle ? DocumentMetadata::titles($year, $level, $type, $fields) : [];
        $pdf = $upload ? SchoolPdf::fromUpload($upload) : null;
        $scope = $fields['scope'] ?? null;
        $audience = null;
        // A changed record fails the version check under the lock below.
        $denied = $accessOnly && ($existingRoot = $this->root(false)) ? ($this->read($existingRoot, $year, $id)['denied'] ?? []) : [];
        if ($upload || $accessOnly) {
            if (!$this->audience && ($scope !== null || isset($fields['categories']))) {
                throw new InvalidArgumentException(Ui::text('Selección no disponible.', 'Ezin da hautaketa hori egin.'));
            }
            if ($this->audience) {
                $replace = !$create && !$accessOnly;
                if ($accessOnly && $scope === 'revoke' && isset($fields['revoke'])) {
                    if (!isset($this->audience->people()[$fields['revoke']])) throw new InvalidArgumentException(Ui::text('Cuenta no disponible.', 'Kontua ez dago erabilgarri.'));
                } elseif (!$replace && $scope === 'categories') {
                    $audience = $this->audience->snapshot($fields['categories'] ?? [], $fields['individual'] ?? [], $fields['match'] ?? 'any', $fields['reviewed'] ?? null, $denied);
                } elseif (isset($fields['individual']) || isset($fields['match']) || isset($fields['revoke'])) {
                    throw new InvalidArgumentException(Ui::text('Revisa la selección.', 'Berrikusi hautaketa.'));
                } elseif ($scope === 'all' && !isset($fields['categories']) && isset($fields['reviewed']) && !$replace) {
                    DocumentAudience::checkReview($fields['reviewed'], array_keys($this->audience->people($denied)));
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
            $storedType = !$create && $this->storage->generic && $type === 'document' && ($old['type'] ?? null) === 'timetable'
                ? 'timetable' : $type;
            if (is_link($path) || ($create && $old) || (!$create && (!$old
                || $old['type'] !== $storedType || $old['level'] !== $level
                || !hash_equals($old['version'], $fields['version'])))) {
                return false;
            }
            if ($create && $type === 'timetable') {
                foreach ($this->records($year) as $existing) {
                    $existingType = $this->storage->generic
                        ? $this->read($root, $year, $existing['id'])['type'] : $existing['type'];
                    if ($existingType === $type && $existing['level'] === $level) {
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
                    'id' => $id, 'year' => $year, 'level' => $level, 'type' => $storedType, 'title' => $title,
                    'actor' => $actor, 'saved' => time(), 'version' => $version,
                    'sha256' => hash('sha256', $pdf), 'bytes' => strlen($pdf),
                ];
                if ($type === 'document') {
                    $record['created'] = $old['created'] ?? $old['saved'] ?? microtime(true);
                    $record += DocumentMetadata::classification($accessOnly ? [] : $fields, $old, $record['saved']);
                }
                if ($this->storage->generic || isset($old['content_categories'])) {
                    $default = $storedType === 'timetable' ? ['horarios', substr($level, 0, 2)] : [];
                    $record['content_categories'] = DocumentMetadata::categories($fields, $this->documentCategories(),
                        $old['content_categories'] ?? $default);
                }
                if ($this->publicLibrary) $record['public_library'] = true;
                if (isset($old['denied'])) $record['denied'] = $old['denied'];
                if ($scope === 'revoke') {
                    $record['denied'][DocumentAudience::person($fields['revoke'])] = true;
                }
                if ($metadataOnly || $scope === 'keep' || $scope === 'revoke') $audience = $old['audience'] ?? null;
                if ($audience !== null) $record['audience'] = $audience;
                $target = $root . '/files/' . $version . '.pdf';
                $tmp = $root . '/.' . $version;
                self::write($target, $pdf);
                try {
                    $metadata = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    if (strlen($metadata) > 1500000) throw new InvalidArgumentException(Ui::text('Demasiados destinatarios.', 'Hartzaile gehiegi.'));
                    self::write($tmp, $metadata);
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
