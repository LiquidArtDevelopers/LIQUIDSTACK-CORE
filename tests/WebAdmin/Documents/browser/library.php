<?php

declare(strict_types=1);

use App\Core\Support\Paths;
use App\Core\WebAdmin\Documents\DocumentLibrary;

if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__, 4);
require $root . '/vendor/autoload.php';
Paths::setProjectRoot($root . '/stubs');

$year = (int) (new DateTimeImmutable('now', new DateTimeZone('Europe/Madrid')))->format('Y');
$file = static fn(string $id, ?string $date = null): array => [
    'type' => 'document', 'placement' => $date === null ? 'fixed' : 'dated', 'date' => $date,
    'title' => ['es' => 'Acta ' . $id, 'eu' => 'Akta ' . $id], 'bytes' => 1300,
    'open' => '/files?id=' . $id . '&mode=open', 'download' => '/files?id=' . $id . '&mode=download',
];

// Keep the active year between two other tabs. Same-day groups span page boundaries.
$files = [$file('past', ($year - 1) . '-10-15'), $file('future', ($year + 1) . '-02-03')];
for ($i = 1; $i <= 7; $i++) $files[] = $file('fixed' . $i);
for ($i = 1; $i <= 6; $i++) {
    $files[] = $file('jan' . $i, $year . ($i <= 2 ? '-01-18' : '-01-01'));
    $files[] = $file('dec' . $i, $year . ($i === 1 ? '-12-30' : '-12-20'));
}

echo '<!doctype html><html lang="es"><meta charset="utf-8"><title>Library</title><body data-year="' . $year . '">',
    DocumentLibrary::render($files, 'es', 'library-es', true),
    DocumentLibrary::render($files, 'eu', 'library-eu'),
    '</body></html>';
