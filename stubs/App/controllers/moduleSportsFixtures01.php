<?php

/**
 * Directrices de copy para moduleSportsFixtures01:
 * - Caption: 3-12 palabras que identifiquen la jornada o competición.
 * - Ayuda: 6-18 palabras que expliquen el desplazamiento horizontal.
 * - Equipos, categoría y lugar: 1-12 palabras por campo.
 * - Fecha y hora: etiquetas ya localizadas por el consumidor.
 * - Items: 0-26. Cero items devuelve ''. No consulta DB ni decide calendarios.
 * - items_data acepta arrays de presentación; sin él, usa el catálogo data-lang.
 */
function controller_moduleSportsFixtures01(int $i = 0, array $params = []): string
{
    $pad = sprintf('%02d', max(0, $i));
    $read = static function (string $key, string $property = 'text'): string {
        $entry = $GLOBALS[$key] ?? null;
        $value = is_object($entry) ? ($entry->{$property} ?? '')
            : (is_array($entry) ? ($entry[$property] ?? '') : '');
        return is_scalar($value) ? trim((string) $value) : '';
    };
    $escape = static fn (string $value): string => htmlspecialchars(
        $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
    $text = static fn (mixed $value): string => is_scalar($value)
        ? trim((string) $value) : '';

    $runtime = array_key_exists('items_data', $params);
    $items = [];
    if ($runtime) {
        $source = is_array($params['items_data']) ? $params['items_data'] : [];
        foreach (array_slice(array_values($source), 0, 26) as $row) {
            if (!is_array($row) || $text($row['home'] ?? '') === '') {
                continue;
            }
            $item = [];
            foreach (['home', 'away', 'category', 'date_label', 'time', 'venue'] as $field) {
                $item[$field] = $text($row[$field] ?? '');
            }
            $items[] = $item;
        }
    } else {
        $count = max(0, min(26, (int) ($params['items'] ?? 3)));
        foreach (array_slice(range('a', 'z'), 0, $count) as $letter) {
            $home = $read("moduleSportsFixtures01_{$pad}_{$letter}_home");
            if ($home === '') {
                continue;
            }
            $items[] = [
                'home' => $home,
                'away' => $read("moduleSportsFixtures01_{$pad}_{$letter}_away"),
                'category' => $read("moduleSportsFixtures01_{$pad}_{$letter}_category"),
                'date_label' => $read("moduleSportsFixtures01_{$pad}_{$letter}_date"),
                'time' => $read("moduleSportsFixtures01_{$pad}_{$letter}_time"),
                'venue' => $read("moduleSportsFixtures01_{$pad}_{$letter}_venue"),
                '_letter' => $letter,
            ];
        }
    }
    if ($items === []) {
        return '';
    }

    $captionKey = "moduleSportsFixtures01_{$pad}_caption";
    $hintKey = "moduleSportsFixtures01_{$pad}_hint";
    $versusKey = "moduleSportsFixtures01_{$pad}_versus";
    $caption = $text($params['caption'] ?? $read($captionKey));
    if ($caption === '') {
        return '';
    }
    $hint = $text($params['hint'] ?? $read($hintKey));
    $versus = $text($params['versus_label'] ?? $read($versusKey));
    // Los valores que entrega el consumidor no son editables en el catálogo.
    $binding = static fn (string $key, bool $override): string => $override
        ? '' : ' data-lang-format="text" data-lang="' . $escape($key) . '"';
    $columnLabels = is_array($params['column_labels'] ?? null) ? $params['column_labels'] : [];
    $headers = [
        'match' => "moduleSportsFixtures01_{$pad}_header_match",
        'category' => "moduleSportsFixtures01_{$pad}_header_category",
        'date' => "moduleSportsFixtures01_{$pad}_header_date",
        'time' => "moduleSportsFixtures01_{$pad}_header_time",
        'venue' => "moduleSportsFixtures01_{$pad}_header_venue",
    ];
    $headerHtml = '';
    foreach ($headers as $field => $key) {
        $headerHtml .= '<th scope="col"' . $binding($key, isset($columnLabels[$field])) . '>'
            . $escape($text($columnLabels[$field] ?? $read($key))) . '</th>';
    }
    $rows = '';
    foreach ($items as $item) {
        $languageAttribute = static function (string $field) use ($runtime, $pad, $item, $escape): string {
            if ($runtime) {
                return '';
            }
            $key = 'moduleSportsFixtures01_' . $pad . '_' . $item['_letter'] . '_' . $field;
            return ' data-lang-format="text" data-lang="' . $escape($key) . '"';
        };
        $match = '<span' . $languageAttribute('home') . '>' . $escape($item['home']) . '</span>';
        if ($item['away'] !== '') {
            if ($versus !== '') {
                $match .= '<span class="moduleSportsFixtures01-versus"'
                    . $binding($versusKey, isset($params['versus_label'])) . '>' . $escape($versus) . '</span>';
            }
            $match .= '<span' . $languageAttribute('away') . '>' . $escape($item['away']) . '</span>';
        }
        $rows .= '<tr><th scope="row"><div class="moduleSportsFixtures01-match">'
            . $match . '</div></th>';
        foreach (['category', 'date', 'time', 'venue'] as $field) {
            $valueField = $field === 'date' ? 'date_label' : $field;
            $rows .= '<td' . $languageAttribute($field) . '>'
                . $escape($item[$valueField]) . '</td>';
        }
        $rows .= '</tr>';
    }

    $id = 'moduleSportsFixtures01-' . $pad;
    $hintHtml = $hint === '' ? '' : '<p class="moduleSportsFixtures01-hint" id="'
        . $id . '-hint"' . $binding($hintKey, isset($params['hint'])) . '>' . $escape($hint) . '</p>';
    // El mapa final es cerrado: parámetros desconocidos no pueden sustituir filas o IDs.
    return render('App/templates/_moduleSportsFixtures01.html', [
        '{classVar}' => "moduleSportsFixtures01_{$pad}_classVar",
        '{caption-id}' => $id . '-caption',
        '{caption-binding}' => $binding($captionKey, isset($params['caption'])),
        '{caption-text}' => $escape($caption),
        '{hint}' => $hintHtml,
        '{description-attribute}' => $hint === '' ? '' : ' aria-describedby="' . $id . '-hint"',
        '{headers}' => $headerHtml,
        '{rows}' => $rows,
    ]);
}
