<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\SchoolDocuments;

use App\Core\WebAdmin\Http\WebAdminUi as Ui;
use InvalidArgumentException;

/** Bibliographic fields only. Recipient categories belong exclusively to DocumentAudience. */
final class DocumentMetadata
{
    /** @internal Also used before the HTTP request is dispatched. */
    public static function validSlugs(mixed $values): bool
    {
        if (!is_array($values) || !array_is_list($values) || count($values) > 64) return false;
        $seen = [];
        foreach ($values as $slug) {
            if (!is_string($slug) || !preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $slug) || isset($seen[$slug])) return false;
            $seen[$slug] = true;
        }
        return true;
    }

    /** Absent fields preserve metadata on replacement. An explicit empty selection clears it. */
    public static function categories(array $fields, array $available, array $old): array
    {
        if (!array_key_exists('document_categories', $fields) && !isset($fields['document_categories_present'])) return $old;
        $values = $fields['document_categories'] ?? [];
        if (!self::validSlugs($values) || array_diff($values, array_keys($available))) {
            throw new InvalidArgumentException(Ui::text('Revisa las categorías del documento.',
                'Berrikusi dokumentuaren kategoriak.'));
        }
        return $values;
    }

    /** Use the original local save date only for older records/forms without classification. */
    public static function classification(array $fields, ?array $old, int $saved): array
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

    public static function titles(int $year, string $level, string $type, array $input): array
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
}
