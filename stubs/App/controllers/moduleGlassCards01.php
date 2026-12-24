<?php
declare(strict_types=1);

/**
 * A neutral collection for an existing section. Each article uses its child heading.
 * Pass 0–26 editorial items or an items_data list from a read model. Runtime rows
 * are plain text. Only slots assembled by the server may contain trusted markup.
 * Copy per article: label (1–4 words), title (3–12), summary (5–20), caption (1–5).
 */
function controller_moduleGlassCards01(int $i = 0, array $params = []): string
{
    $prefix = 'moduleGlassCards01_' . sprintf('%02d', max(0, $i));
    $levels = resolve_header_levels($params, '{header-primary}', 2);
    $heading = 'h' . $levels['child'];
    $escape = static fn (mixed $value): string => htmlspecialchars(
        is_scalar($value) ? (string) $value : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'
    );
    $token = static fn (mixed $name): string =>
        is_string($name) && preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]*\z/', $name) ? $name : '';
    $read = static function (string $key, string $field = 'text'): string {
        $entry = $GLOBALS[$key] ?? null;
        $value = is_object($entry) ? ($entry->{$field} ?? '') : (is_array($entry) ? ($entry[$field] ?? '') : '');
        return is_scalar($value) ? trim((string)$value) : '';
    };
    $url = static function (mixed $value): string {
        if (!is_string($value) || $value === '' || preg_match('/[\x00-\x20\x7f<>"`\\\\]|%0[ad]/i', $value)
            || str_starts_with($value, '//')) return '';
        if ($value[0] === '/' || $value[0] === '#') return $value;
        return preg_match('~^https?://~i', $value) && filter_var($value, FILTER_VALIDATE_URL)
            && parse_url($value, PHP_URL_USER) === null && parse_url($value, PHP_URL_PASS) === null ? $value : '';
    };

    $runtime = array_key_exists('items_data', $params);
    $rows = $runtime && is_array($params['items_data']) ? array_values($params['items_data']) : [];
    $count = $runtime ? count($rows) : (is_int($params['items'] ?? null) ? $params['items'] : 3);
    $count = max(0, min(26, $count));
    $slots = is_array($params['slots'] ?? null) ? $params['slots'] : [];
    $cardClass = $token($params['{card-class}'] ?? '');
    $bind = static fn (string $key): string => $runtime ? '' :
        ' data-lang="' . $key . '" data-lang-format="text"';
    $cards = '';
    $rendered = 0;
    $template = <<<'HTML'
        <article class="{classes}" aria-labelledby="{title-id}">
            <span class="artPricingGlass01-glass" aria-hidden="true"></span>
            <div class="artPricingGlass01-cardBody">
                {top}
                <{tag} id="{title-id}">{title}</{tag}>
                {summary}
                {details}
            </div>
        </article>
    HTML;
    for ($j = 0; $j < $count; $j++) {
        $base = $prefix . '_' . chr(97 + $j);
        $row = $runtime ? ($rows[$j] ?? null) : [
            'title' => $read($base . '_title'),
            'href' => $read($base . '_title', 'href'),
            'label' => $read($base . '_label'),
            'summary' => $read($base . '_summary'),
            'caption' => $read($base . '_caption'),
        ];
        if (!is_array($row) || !is_string($row['title'] ?? null) || trim($row['title']) === '') continue;
        $link = $url($row['href'] ?? '');
        $title = $escape($row['title']);
        $binding = $bind($base . '_title');
        $title = $link !== ''
            ? '<a href="' . $escape($link) . '"' . $binding . '>' . $title . '</a>'
            : '<span' . $binding . '>' . $title . '</span>';
        $slot = static fn (string $key): string => is_string($slots[$j][$key] ?? null) ? $slots[$j][$key] : '';
        $text = static function (string $key, string $tag) use ($row, $base, $bind, $escape): string {
            $value = $escape($row[$key] ?? '');
            return trim($value) === '' ? '' : '<' . $tag . $bind($base . '_' . $key) . '>' . $value . '</' . $tag . '>';
        };
        $top = $slot('{leading}') . $text('label', 'span') . $slot('{action}');
        $details = $slot('{details}') ?: $text('caption', 'span');
        $cards .= strtr($template, [
            '{classes}' => implode(' ', array_filter([$cardClass, 'artPricingGlass01-card', $token($row['modifier'] ?? '')])),
            '{title-id}' => $base . '-title',
            '{tag}' => $heading,
            '{title}' => $title,
            '{top}' => $top === '' ? '' : '<div class="moduleGlassCards01-top">' . $top . '</div>',
            '{summary}' => $text('summary', 'p'),
            '{details}' => $details === '' ? '' : '<div class="moduleGlassCards01-details">' . $details . '</div>',
        ]);
        $rendered++;
    }
    if ($rendered === 0) return '';

    $rail = ($params['layout'] ?? 'grid') === 'rail' && $rendered > 1;
    $viewport = $prefix . '-viewport';
    $controls = '';
    if ($rail) {
        $buttons = '';
        foreach (['previous' => ['Previous', '15 18 9 12 15 6'], 'next' => ['Next', '9 18 15 12 9 6']] as $name => [$fallback, $points]) {
            $key = $prefix . '_' . $name;
            $value = $runtime ? ($params['labels'][$name] ?? '') : $read($key);
            $label = is_string($value) && trim($value) !== '' ? $value : $fallback;
            $buttons .= '<button type="button" data-glass-' . $name . ' aria-controls="' . $viewport . '">'
                . '<span' . $bind($key) . '>' . $escape($label) . '</span>'
                . '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" aria-hidden="true">'
                . '<polyline points="' . $points . '" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></button>';
        }
        $controls = '<div data-glass-controls hidden><span data-glass-progress aria-hidden="true"></span>' . $buttons . '</div>';
    }
    return render('App/templates/_moduleGlassCards01.html', [
        '{layout}' => $rail ? 'rail' : 'grid',
        '{classVar}' => $token($params['{classVar}'] ?? '') ?: $prefix . '_classVar',
        '{viewport-id}' => $viewport,
        '{viewport-attributes}' => $rail ? ' tabindex="0"' : '',
        '{cards}' => $cards,
        '{controls}' => $controls,
    ]);
}
