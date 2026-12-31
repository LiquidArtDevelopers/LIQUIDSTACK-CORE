<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Documents;

use DateTimeImmutable;
use DateTimeZone;
use function App\Core\Support\controller;

/** Presentación de PDF ya autorizados. Cada enlace conserva la ruta de su proveedor. */
final class DocumentLibrary
{
    private const TEXT = [
        'es' => [
            'reference' => 'Documentos de consulta', 'fixed' => 'Documentos fijos',
            'archive' => 'Archivo por años', 'open' => 'Abrir', 'download' => 'Descargar',
            'pager' => [
                'previous' => 'Página anterior', 'next' => 'Página siguiente',
                'page' => 'Página', 'month' => 'Mes', 'all' => 'Todos los meses',
            ],
            'months' => [
                'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio',
                'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre',
            ],
        ],
        'eu' => [
            'reference' => 'Kontsultarako dokumentuak', 'fixed' => 'Dokumentu iraunkorrak',
            'archive' => 'Artxiboa urtez urte', 'open' => 'Ireki', 'download' => 'Deskargatu',
            'pager' => [
                'previous' => 'Aurreko orria', 'next' => 'Hurrengo orria',
                'page' => 'Orria', 'month' => 'Hilabetea', 'all' => 'Hilabete guztiak',
            ],
            'months' => [
                'Urtarrila', 'Otsaila', 'Martxoa', 'Apirila', 'Maiatza', 'Ekaina',
                'Uztaila', 'Abuztua', 'Iraila', 'Urria', 'Azaroa', 'Abendua',
            ],
        ],
    ];

    /**
     * Separa una colección ya autorizada para poder elegir un recurso por ubicación.
     * Mantiene los enlaces del proveedor y el orden de los fijos.
     * @param list<array<string,mixed>> $files
     * @return array{fixed:list<array<string,mixed>>,dated:list<array<string,mixed>>}
     */
    public static function split(array $files): array
    {
        $groups = ['fixed' => [], 'dated' => []];
        foreach ($files as $file) {
            $placement = self::placement($file);
            if ($placement !== null) $groups[$placement][] = $file;
        }
        usort($groups['dated'], static fn(array $a, array $b) => $b['date'] <=> $a['date']);
        return $groups;
    }

    private static function placement(mixed $file): ?string
    {
        if (!is_array($file) || ($file['type'] ?? null) !== 'document') return null;
        $placement = $file['placement'] ?? null;
        if ($placement === 'fixed') return 'fixed';
        $date = $file['date'] ?? null;
        if ($placement !== 'dated' || !is_string($date)
            || !preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) return null;
        return 'dated';
    }

    /**
     * Recibe FamilySchoolDocuments::all() o PublishedSchoolDocuments::library().
     * No mezcla los dos orígenes, amplía permisos ni interpreta el curso como fecha.
     * @param list<array<string,mixed>> $files
     */
    public static function render(array $files, string $locale, string $id = 'documents', bool $viewer = false, bool $personal = false): string
    {
        $locale = $locale === 'eu' ? 'eu' : 'es';
        $text = self::TEXT[$locale];
        if (!preg_match('/\A[A-Za-z][A-Za-z0-9_-]*\z/', $id)) $id = 'documents';
        $fixed = $mine = $dated = [];
        foreach ($files as $file) {
            $placement = self::placement($file);
            if ($placement === null) continue;
            $title = $file['title'][$locale] ?? null;
            $bytes = $file['bytes'] ?? null;
            if (!is_string($title) || trim($title) === '' || !is_int($bytes) || $bytes <= 0
                || !self::localLink($file['open'] ?? null) || !self::localLink($file['download'] ?? null)) continue;
            $item = [
                'title' => trim($title), 'meta' => 'PDF · ' . ceil($bytes / 1024) . "\u{00a0}KiB",
                'href' => $file['open'], 'open_label' => $text['open'], 'pdf_viewer' => $viewer,
                'download_href' => $file['download'], 'download_label' => $text['download'],
            ];
            if ($personal && !empty($file['directed'])) {
                $mine[] = $item;
            } elseif ($placement === 'fixed') {
                $fixed[] = $item;
            } else {
                $dated[$file['date']][] = $item;
            }
        }
        if (!$mine && !$fixed && !$dated) return '';

        $columns = '';
        if ($fixed || $mine) {
            $blocks = [];
            if ($mine) $blocks[] = ['title' => $locale === 'eu' ? 'Niretzat' : 'Para mí', 'open' => true,
                'periods' => self::periods('', ['' => $mine])];
            if ($fixed) $blocks[] = ['title' => $personal ? $text['reference'] : $text['fixed'], 'open' => true,
                'periods' => self::periods('', ['' => $fixed])];
            $columns .= self::column($id, 'fixed', $personal ? ($locale === 'eu' ? 'Nire dokumentuak' : 'Mis documentos') : $text['reference'], $blocks);
        }
        if ($dated) {
            krsort($dated, SORT_STRING);
            $years = [];
            foreach ($dated as $date => $documents) {
                [$year, $month, $day] = explode('-', $date);
                $label = $locale === 'eu' ? "$year/$month/$day" : "$day/$month/$year";
                $years[$year][$month][$label] = $documents;
            }
            $current = (new DateTimeImmutable('now', new DateTimeZone('Europe/Madrid')))->format('Y');
            $active = isset($years[$current]) ? $current : (string) array_key_first($years);
            $archive = [];
            foreach ($years as $year => $months) {
                $periods = [];
                foreach ($months as $month => $dates) {
                    array_push($periods, ...self::periods($text['months'][(int) $month - 1], $dates));
                }
                $archive[] = ['title' => (string) $year, 'open' => (string) $year === $active, 'periods' => $periods];
            }
            $columns .= self::column($id, 'archive', $text['archive'], $archive);
        }
        $pager = htmlspecialchars(json_encode($text['pager'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
        return '<div class="documentLibrary sectionDocumentArchive01' . ($personal ? ' documentLibrary--personal' : '') . '" data-language-ssr-region id="' . $id . '" lang="' . $locale . '" data-pager="' . $pager . '">'
            . $columns . '</div>';
    }

    private static function localLink(mixed $url): bool
    {
        if (!is_string($url) || strlen($url) > 2048 || !str_starts_with($url, '/')) return false;
        $decoded = rawurldecode($url);
        return !str_starts_with($decoded, '//') && !preg_match('/[\x00-\x20\x7f\\\\<>"\x60]/', $url)
            && !preg_match('#[\x00-\x1f\x7f\\\\]|(?:^|/)\.\.(?:/|[?]|$)#', $decoded);
    }

    // Los límites de sectionDocumentLibrary01 son por grupo, periodo y entrada.
    // No recortar los PDF que compartan fecha ni los años más antiguos.
    private static function periods(string $label, array $dates): array
    {
        $entries = [];
        foreach ($dates as $date => $documents) {
            foreach (array_chunk($documents, 100) as $links) {
                $entries[] = ['date' => $date, 'documents' => $links];
            }
        }
        $periods = [];
        foreach (array_chunk($entries, 100) as $block) {
            $periods[] = ['label' => $label, 'entries' => $block];
        }
        return $periods;
    }

    private static function column(string $id, string $kind, string $heading, array $groups): string
    {
        $sections = '';
        $batches = [];
        foreach ($groups as $group) {
            foreach (array_chunk($group['periods'], 24) as $periods) {
                $batches[] = ['periods' => $periods] + $group;
            }
        }
        foreach (array_chunk($batches, 50) as $index => $block) {
            $sections .= controller('sectionDocumentLibrary01', 0, [
                'id' => $id . '-' . $kind . ($index === 0 ? '' : '-' . $index),
                'heading' => $heading,
                'groups' => $block,
            ]);
        }
        return '<div class="documentLibrary-' . $kind . '">' . $sections . '</div>';
    }
}
