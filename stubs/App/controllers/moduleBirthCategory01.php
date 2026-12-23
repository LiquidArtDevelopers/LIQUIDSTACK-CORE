<?php
/**
 * Copy: label 2–8 words; hint/status 6–35 words; category 1–8 words;
 * body 10–100 words. 0–26 categories, neutral module owned by a section.
 * Receives a server-resolved model: no clock, season or admission decisions.
 * This information preview does not submit a registration or alter fields.
 */
function controller_moduleBirthCategory01(int $i = 0, array $params = []): string
{
    $model = $params['model'] ?? null;
    if (!is_array($model) || !is_array($model['categories'] ?? null)
        || $model['categories'] === [] || count($model['categories']) > 26) return '';
    $pad = sprintf('%02d', max(0, $i));
    $prefix = 'moduleBirthCategory01_' . $pad . '_';
    $id = 'moduleBirthCategory01-' . $pad;
    $inline = filter_var($_ENV['DEV_MODE'] ?? getenv('DEV_MODE') ?? false, FILTER_VALIDATE_BOOLEAN);
    $escape = static fn (mixed $v): string => htmlspecialchars(is_string($v) ? $v : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $read = static function (string $key): string {
        $entry = $GLOBALS[$key] ?? null;
        return is_object($entry) && is_string($entry->text ?? null) ? $entry->text : '';
    };
    $date = static fn (mixed $v): bool => is_string($v) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $v) === 1
        && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4));
    $today = $model['season']['as_of'] ?? null;
    if (!$date($today)) return '';
    unset($params['{header-primary}']);
    $levels = resolve_header_levels($params, '{header-primary}', 3);
    $heading = 'h' . max(2, $levels['base']);
    if (isset($params['items']) && $params['items'] !== count($model['categories'])) return '';
    foreach (['range_from', 'range_to', 'range_empty'] as $key) if (trim($read($prefix . $key)) === '') return '';
    $copy = static fn (string $name): string => '<span data-lang-format="text" data-lang="' . $prefix . $name . '">' . $escape($read($prefix . $name)) . '</span>';
    $displayDate = static fn (string $iso): string => implode('/', array_reverse(explode('-', $iso)));
    $cards = ''; $rules = []; $seen = [];
    foreach (array_values($model['categories']) as $index => $category) {
        if (!is_array($category)) return '';
        $key = $category['key'] ?? null;
        $minimum = $category['birth_date_min'] ?? null;
        $maximum = $category['birth_date_max'] ?? null;
        $empty = ($category['range_empty'] ?? false) === true;
        if (!is_string($key) || preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/', $key) !== 1 || isset($seen[$key])
            || (!$empty && (($minimum !== null && !$date($minimum)) || !$date($maximum)
                || ($minimum !== null && $minimum > $maximum)))) return '';
        $seen[$key] = true;
        $letter = chr(97 + $index);
        $titleKey = $prefix . $letter . '_title'; $bodyKey = $prefix . $letter . '_body';
        $title = $read($titleKey); $body = $read($bodyKey);
        if (trim($title) === '' || trim($body) === '') return '';
        $rules[] = ['key' => $key, 'min' => $empty ? null : $minimum, 'max' => $empty ? null : $maximum, 'empty' => $empty];
        $range = $empty ? '<p>' . $copy('range_empty') . '</p>' : '<dl class="moduleBirthCategory01-range">'
            . ($minimum === null ? '' : '<div><dt>' . $copy('range_from') . '</dt><dd><time datetime="' . $escape($minimum) . '">' . $displayDate($minimum) . '</time></dd></div>')
            . '<div><dt>' . $copy('range_to') . '</dt><dd><time datetime="' . $escape($maximum) . '">' . $displayDate($maximum) . '</time></dd></div></dl>';
        $cards .= '<article class="moduleBirthCategory01-card" data-birth-rule="' . $escape($key) . '"' . ($inline ? ' data-inline-group="' . $id . '-' . $letter . '"' : '') . '>'
            . '<' . $heading . ' data-lang-format="text" data-lang="' . $titleKey . '">' . $escape($title) . '</' . $heading . '>'
            . $range . '<p data-lang-format="text" data-lang="' . $bodyKey . '">' . $escape($body) . '</p></article>';
    }
    // All JSON is attribute-escaped. Only range data travels to the browser.
    // No personal birth date, HTML, form fields, API key or tariff is exported.
    $configuration = json_encode(['asOf' => $today, 'rules' => $rules], JSON_THROW_ON_ERROR);
    $replacements = [
        '{id}' => $id, '{prefix}' => $prefix, '{configuration}' => $escape($configuration),
        '{today}' => $escape($today), '{cards}' => $cards,
        '{inline-controls-group}' => $inline ? ' data-inline-group="' . $id . '-controls"' : '',
        '{inline-status-group}' => $inline ? ' data-inline-group="' . $id . '-status"' : '',
        '{season}' => $escape(is_string($model['season']['label'] ?? null) ? $model['season']['label'] : ''),
    ];
    foreach (['label', 'hint', 'all', 'missing', 'invalid', 'unmatched', 'matched', 'season'] as $name) {
        $value = $read($prefix . $name);
        if (trim($value) === '') return '';
        $replacements['{' . $name . '-text}'] = $escape($value);
    }
    return render('App/templates/_moduleBirthCategory01.html', $replacements);
}
