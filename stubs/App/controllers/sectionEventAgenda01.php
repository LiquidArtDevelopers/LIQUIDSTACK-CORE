<?php

/**
 * Directrices de copy para sectionEventAgenda01:
 * - H2: 4-12 palabras; introducción: 12-40 palabras.
 * - H3 de cada evento: 3-12 palabras; descripción: 12-35 palabras.
 * - Categoría/lugar: 1-10 palabras; CTA: 2-6 palabras.
 * - Fecha/hora llegan localizadas; datetime es ISO 8601 opcional, sin inferir zona.
 * - Items: 0-26; items_data recibe presentación, no entidades ni repositorios.
 * - Cero items devuelve ''. No registra rutas, reservas ni consultas.
 */
function controller_sectionEventAgenda01(int $i = 0, array $params = []): string
{
    $pad = sprintf('%02d', max(0, $i));
    $read = static function (string $key, string $property = 'text'): string {
        $entry = $GLOBALS[$key] ?? null;
        $value = is_object($entry) ? ($entry->{$property} ?? '')
            : (is_array($entry) ? ($entry[$property] ?? '') : '');
        return is_scalar($value) ? trim((string) $value) : '';
    };
    $text = static fn (mixed $value): string => is_scalar($value)
        ? trim((string) $value) : '';
    $escape = static fn (string $value): string => htmlspecialchars(
        $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
    $safeHref = static function (string $value): string {
        if ($value === '' || preg_match('/[\x00-\x20\x7f]|%0[ad]/i', $value) === 1) {
            return '';
        }
        if (str_starts_with($value, '/') && !str_starts_with($value, '//')
            && !str_contains($value, '\\')) {
            return $value;
        }
        if (preg_match('/\A#[A-Za-z][A-Za-z0-9_-]*\z/D', $value) === 1) {
            return $value;
        }
        return filter_var($value, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true)
            && parse_url($value, PHP_URL_USER) === null
            && parse_url($value, PHP_URL_PASS) === null ? $value : '';
    };
    $safeDatetime = static function (string $value): string {
        if (preg_match('/\A\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2}))?\z/D', $value) !== 1) {
            return '';
        }
        try {
            $date = new DateTimeImmutable($value);
            return $date->format('Y-m-d') === substr($value, 0, 10)
                && (strlen($value) === 10 || $date->format('H:i:s') === substr($value, 11, 8))
                ? $value : '';
        } catch (Exception) {
            return '';
        }
    };
    $runtime = array_key_exists('items_data', $params);
    $items = [];
    if ($runtime) {
        $source = is_array($params['items_data']) ? $params['items_data'] : [];
        foreach (array_slice(array_values($source), 0, 26) as $row) {
            if (!is_array($row) || $text($row['title'] ?? '') === '') {
                continue;
            }
            $item = [];
            foreach (['title', 'description', 'category', 'date_label', 'datetime', 'time', 'venue', 'link_label', 'href'] as $field) {
                $item[$field] = $text($row[$field] ?? '');
            }
            $items[] = $item;
        }
    } else {
        $count = max(0, min(26, (int) ($params['items'] ?? 3)));
        foreach (array_slice(range('a', 'z'), 0, $count) as $letter) {
            $title = $read("sectionEventAgenda01_{$pad}_{$letter}_title");
            if ($title === '') {
                continue;
            }
            $items[] = [
                'title' => $title,
                'description' => $read("sectionEventAgenda01_{$pad}_{$letter}_description"),
                'category' => $read("sectionEventAgenda01_{$pad}_{$letter}_category"),
                'date_label' => $read("sectionEventAgenda01_{$pad}_{$letter}_date"),
                'datetime' => $read("sectionEventAgenda01_{$pad}_{$letter}_date", 'datetime'),
                'time' => $read("sectionEventAgenda01_{$pad}_{$letter}_time"),
                'venue' => $read("sectionEventAgenda01_{$pad}_{$letter}_venue"),
                'link_label' => $read("sectionEventAgenda01_{$pad}_{$letter}_link"),
                'href' => $read("sectionEventAgenda01_{$pad}_{$letter}_link", 'href'),
                '_letter' => $letter,
            ];
        }
    }
    if ($items === []) {
        return '';
    }
    $headingKey = "sectionEventAgenda01_{$pad}_heading";
    $introKey = "sectionEventAgenda01_{$pad}_intro";
    $heading = $text($params['title'] ?? $read($headingKey));
    if ($heading === '') {
        return '';
    }
    $intro = $text($params['intro'] ?? $read($introKey));
    $binding = static fn (string $key, bool $override): string => $override
        ? '' : ' data-lang-format="text" data-lang="' . $escape($key) . '"';
    // Solo header_level es opción pública; no se inyecta HTML de encabezado.
    unset($params['{header-primary}']);
    $levels = resolve_header_levels($params, '{header-primary}', 2);
    $headingTag = 'h' . max(2, $levels['base']);
    $itemHeadingTag = 'h' . min(6, max(2, $levels['base']) + 1);
    $cards = '';
    foreach ($items as $item) {
        $languageAttribute = static function (string $field) use ($runtime, $pad, $item, $escape): string {
            return $runtime ? '' : ' data-lang-format="text" data-lang="'
                . $escape('sectionEventAgenda01_' . $pad . '_' . $item['_letter'] . '_' . $field) . '"';
        };
        $datetime = $safeDatetime($item['datetime']);
        $dateTag = $datetime === '' ? 'span' : 'time';
        $dateAttribute = $datetime === '' ? '' : ' datetime="' . $escape($datetime) . '"';
        if ($datetime !== '' && !$runtime) {
            $dateAttribute .= ' data-lang-datetime="sectionEventAgenda01_' . $pad . '_' . $item['_letter'] . '_date.datetime"';
        }
        $date = $item['date_label'] === '' ? '' : '<' . $dateTag
            . ' class="sectionEventAgenda01-date"' . $dateAttribute . $languageAttribute('date')
            . '>' . $escape($item['date_label']) . '</' . $dateTag . '>';
        $category = $item['category'] === '' ? '' : '<p class="sectionEventAgenda01-category"'
            . $languageAttribute('category') . '>' . $escape($item['category']) . '</p>';
        $description = $item['description'] === '' ? '' : '<p class="sectionEventAgenda01-description"'
            . $languageAttribute('description') . '>' . $escape($item['description']) . '</p>';
        $details = '';
        foreach (['time', 'venue'] as $field) {
            if ($item[$field] !== '') {
                $details .= '<li' . $languageAttribute($field) . '>' . $escape($item[$field]) . '</li>';
            }
        }
        $details = $details === '' ? '' : '<ul class="sectionEventAgenda01-details">' . $details . '</ul>';
        $href = $safeHref($item['href']);
        // El caller entrega el destino ya localizado; el helper central resuelve su base/política URL.
        $href = $href === '' ? '' : $safeHref(resolve_localized_href($href, ['include_lang' => false]));
        $link = $href === '' || $item['link_label'] === '' ? '' : '<a class="sectionEventAgenda01-link" href="'
            . $escape($href) . '"' . $languageAttribute('link') . '><span' . $languageAttribute('link')
            . '>' . $escape($item['link_label']) . '</span><span aria-hidden="true"> →</span></a>';
        $meta = $date === '' && $category === '' ? ''
            : '<div class="sectionEventAgenda01-meta">' . $date . $category . '</div>';
        $cards .= '<article class="sectionEventAgenda01-card">' . $meta
            . '<' . $itemHeadingTag . ' class="sectionEventAgenda01-title"'
            . $languageAttribute('title') . '>' . $escape($item['title']) . '</' . $itemHeadingTag . '>'
            . $description . $details . $link . '</article>';
    }
    $id = 'sectionEventAgenda01-' . $pad;
    return render('App/templates/_sectionEventAgenda01.html', [
        '{classVar}' => "sectionEventAgenda01_{$pad}_classVar",
        '{section-id}' => $id,
        '{heading-id}' => $id . '-heading',
        '{heading-tag}' => $headingTag,
        '{heading-binding}' => $binding($headingKey, isset($params['title'])),
        '{heading-text}' => $escape($heading),
        '{intro}' => $intro === '' ? '' : '<p class="sectionEventAgenda01-intro"'
            . $binding($introKey, isset($params['intro'])) . '>' . $escape($intro) . '</p>',
        '{items}' => $cards,
    ]);
}
