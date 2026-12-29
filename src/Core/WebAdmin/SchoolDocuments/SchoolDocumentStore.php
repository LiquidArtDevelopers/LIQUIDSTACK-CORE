<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\SchoolDocuments;

use App\Core\Http\UploadedFile;
use InvalidArgumentException;
use RuntimeException;

/**
 * One bounded, atomically replaced snapshot per school year and document type.
 * A withdrawal keeps the revision, preventing stale editors from resurrecting a file.
 */
final class SchoolDocumentStore
{
    private readonly string $directory;
    /** @var array<string,string> */
    public readonly array $kinds;

    public function __construct(string $root, array $environment)
    {
        $this->kinds = PublishedSchoolDocuments::kinds($root);
        $base = trim((string) ($environment['LIQUIDSTACK_WEBADMIN_SCHOOL_DOCUMENTS_ROOT'] ?? ''));
        $media = rtrim(str_replace('\\', '/', (string) ($environment['LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT'] ?? '')), '/');
        if ($base === '' && $media !== '') {
            $base = dirname($media) . '/school-documents';
        }
        if ($base === '' && in_array($environment['DEV_MODE'] ?? null, [true, 1, '1'], true)) {
            $base = $root . '/storage/webadmin/school-documents';
        }
        $base = rtrim(str_replace('\\', '/', $base), '/');
        if (!preg_match('~\A(?:[a-zA-Z]:)?/[^/]~', $base)
            || preg_match('~(?:^|/)(?:\.{1,2}|public|public_html|www)(?:/|$)~i', $base)
            || str_contains($base, "\0")
            || ($media !== '' && str_starts_with(strtolower($base) . '/', strtolower($media) . '/'))) {
            throw new RuntimeException('school_documents.invalid_directory');
        }
        $this->directory = $base;
    }

    /** @internal The private PDFs are separate from all public .record snapshots. */
    public function familyRoot(bool $create): ?string
    {
        $path = $this->directory . '/families';
        return $this->ensure($create, $path . '/files') ? $path : null;
    }

    /** @internal Separate from protected files and the one-per-year calendar snapshots. */
    public function libraryRoot(bool $create): ?string
    {
        $path = $this->directory . '/library';
        return $this->ensure($create, $path . '/files') ? $path : null;
    }

    private function ensure(bool $create, ?string $directory = null): bool
    {
        $path = $directory ?? $this->directory;
        $missing = [];
        while (!is_dir($path)) {
            if (is_link($path) || file_exists($path) || dirname($path) === $path) {
                throw new RuntimeException('school_documents.invalid_path');
            }
            $missing[] = $path;
            $path = dirname($path);
        }
        if (is_link($path) || str_replace('\\', '/', (string) realpath($path)) !== $path) {
            throw new RuntimeException('school_documents.linked_path');
        }
        if (!$create) {
            return $missing === [];
        }
        foreach (array_reverse($missing) as $part) {
            if ((!@mkdir($part, 0700) && !is_dir($part)) || is_link($part)
                || str_replace('\\', '/', (string) realpath($part)) !== $part) {
                throw new RuntimeException('school_documents.create');
            }
        }
        return true;
    }

    private function path(int $year, string $kind): string
    {
        if ($year < 2000 || $year > 2099 || !isset($this->kinds[$kind])) {
            throw new InvalidArgumentException('Selecciona el año de inicio del curso y un tipo de documento válido.');
        }
        return $this->directory . "/$year-$kind.record";
    }

    /** @return list<int> */
    public function years(): array
    {
        if (!$this->ensure(false)) {
            return [];
        }
        $years = [];
        foreach (new \DirectoryIterator($this->directory) as $item) {
            if (!preg_match('/\A(20\d\d)-(calendar|hh|lh)\.record\z/', $item->getFilename(), $m)) {
                continue;
            }
            $year = (int) $m[1];
            if (!isset($this->kinds[$m[2]]) || isset($years[$year]) || $item->isLink() || !$item->isFile()) {
                continue;
            }
            // Listing past courses should not read years of PDF bodies. A public file
            // is only linked and served after read() verifies its complete digest.
            $stream = @fopen($item->getPathname(), 'rb');
            if (!$stream) {
                continue;
            }
            try {
                $header = json_decode((string) fgets($stream, 1024), true, 4);
                if (is_array($header) && ($header['year'] ?? null) === $year
                    && ($header['kind'] ?? null) === $m[2] && isset($header['sha256'])
                    && ($header['bytes'] ?? null) === fstat($stream)['size'] - ftell($stream)) {
                    $years[$year] = $year;
                }
            } finally {
                fclose($stream);
            }
        }
        rsort($years, SORT_NUMERIC);
        return $years;
    }

    public function links(int $year, string $kind, array $snapshot): ?array
    {
        if (!isset($this->kinds[$kind], $snapshot['sha256'])
            || ($snapshot['year'] ?? null) !== $year || ($snapshot['kind'] ?? null) !== $kind) {
            return null;
        }
        $url = PublishedSchoolDocuments::PREFIX . "/$year/$kind/" . $snapshot['sha256'];
        return [
            'open' => $url . '/open.pdf',
            'download' => $url . '/download.pdf',
            'bytes' => $snapshot['bytes'],
            'sha256' => $snapshot['sha256'],
        ];
    }

    public function read(int $year, string $kind, bool $includePdf = false): array
    {
        $file = $this->path($year, $kind);
        if (!$this->ensure(false) || (!file_exists($file) && !is_link($file))) {
            return ['version' => 'initial'];
        }
        if (is_link($file) || !is_file($file) || !($stream = @fopen($file, 'rb'))) {
            throw new RuntimeException('school_documents.read');
        }
        try {
            $line = fgets($stream, 1024);
            $state = json_decode((string) $line, true, 4, JSON_THROW_ON_ERROR);
            $pdf = stream_get_contents($stream, SchoolPdf::LIMIT + 1);
            if (!is_string($pdf) || !is_array($state) || strlen($pdf) > SchoolPdf::LIMIT
                || ($state['year'] ?? null) !== $year || ($state['kind'] ?? null) !== $kind
                || ($state['bytes'] ?? null) !== strlen($pdf)
                || !is_int($state['saved'] ?? null) || !is_int($state['actor'] ?? null)
                || !preg_match('/\A[a-f0-9]{32}\z/', (string) ($state['version'] ?? ''))
                || ($state['sha256'] ?? null) !== ($pdf !== '' ? hash('sha256', $pdf) : null)) {
                throw new RuntimeException('school_documents.corrupt');
            }
            if ($includePdf && $pdf !== '') {
                $state['pdf'] = $pdf;
            }
            return $state;
        } finally {
            fclose($stream);
        }
    }

    /** Returns false if the submitted editor revision is stale. */
    public function publish(int $year, string $kind, string $version, int $actor, ?UploadedFile $upload): bool
    {
        $file = $this->path($year, $kind);
        $pdf = $upload ? SchoolPdf::fromUpload($upload) : '';
        $this->ensure(true);
        $lockPath = $this->directory . '/.publish.lock';
        if (is_link($lockPath) || !($lock = @fopen($lockPath, 'cb'))) {
            throw new RuntimeException('school_documents.lock');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('school_documents.lock');
            }
            $old = $this->read($year, $kind);
            if (!hash_equals($old['version'], $version) || (!$upload && !isset($old['sha256']))) {
                return false;
            }
            $state = [
                'year' => $year, 'kind' => $kind, 'actor' => $actor, 'saved' => time(),
                'version' => bin2hex(random_bytes(16)), 'bytes' => strlen($pdf),
                'sha256' => $pdf === '' ? null : hash('sha256', $pdf),
            ];
            $data = json_encode($state, JSON_THROW_ON_ERROR) . "\n" . $pdf;
            $tmp = $this->directory . '/.' . bin2hex(random_bytes(16));
            if (!($stream = @fopen($tmp, 'xb'))) {
                throw new RuntimeException('school_documents.temp');
            }
            try {
                if (!chmod($tmp, 0600) || fwrite($stream, $data) !== strlen($data) || !fflush($stream)) {
                    throw new RuntimeException('school_documents.write');
                }
                fclose($stream);
                if (!rename($tmp, $file)) {
                    throw new RuntimeException('school_documents.replace');
                }
                return true;
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
        } finally {
            fclose($lock);
        }
    }
}
