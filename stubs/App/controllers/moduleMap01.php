<?php
/**
 * Copy: iframe title 3–15 words; optional external link label 2–6 words.
 * Neutral module: an OpenStreetMap embed and optional native external link.
 * Content is optional; invalid data is omitted in production. DEV retains a
 * non-interactive editing placeholder so a saved invalid source can be repaired.
 */
function controller_moduleMap01(int $i = 0, array $params = []): string
{
    $pad = sprintf('%02d', max(0, $i));
    $mapKey = "moduleMap01_{$pad}_map";
    $linkKey = "moduleMap01_{$pad}_link";
    $map = $GLOBALS[$mapKey] ?? null;
    $link = $GLOBALS[$linkKey] ?? null;
    $read = static fn (mixed $entry, string $field): string => is_object($entry) && is_string($entry->{$field} ?? null) ? trim($entry->{$field}) : '';
    $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $dev = filter_var($_ENV['DEV_MODE'] ?? getenv('DEV_MODE') ?? false, FILTER_VALIDATE_BOOLEAN);
    // Los mensajes de herramienta se traducen en servidor, fuera de los campos editables del mapa.
    $editorLabel = $read($GLOBALS['moduleMap01_00_editor'] ?? null, 'text');
    $handle = $dev ? '<button type="button" class="moduleMap01-editor-handle">'
        . $escape($editorLabel !== '' ? $editorLabel : 'Editar mapa · Ctrl + doble clic') . '</button>' : '';
    $invalid = static function () use ($dev, $map, $mapKey, $escape, $handle, $read): string {
        if (!$dev || !is_object($map)) return '';
        $notice = $read($GLOBALS['moduleMap01_00_invalid'] ?? null, 'text');
        return render('App/templates/_moduleMap01.html', [
            '{modifier}' => ' moduleMap01--invalid', '{editor-attributes}' => ' data-inline-group', '{editor-handle}' => $handle,
            // Keep the stored fields addressable without publishing an invalid
            // source on an iframe, anchor, image or other active URL consumer.
            '{map}' => '<p class="moduleMap01-editor-notice">'
                . $escape($notice !== '' ? $notice : 'Mapa no disponible. Revisa la URL HTTPS de inserción de OpenStreetMap y el título.')
                . '</p><span hidden data-lang-format="text" data-lang="' . $escape($mapKey) . '"></span>',
            '{link}' => '',
        ]);
    };
    $url = static function (string $value, string $path): ?array {
        if ($value === '' || strlen($value) > 2048 || preg_match('/[\x00-\x20\x7f\\\\<>"`]|%0[ad]/i', $value)) return null;
        try { $parts = parse_url($value); } catch (ValueError) { return null; }
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || ($parts['host'] ?? '') !== 'www.openstreetmap.org'
            || ($parts['path'] ?? '/') !== $path
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) return null;
        return $parts;
    };
    $src = $read($map, 'src'); $title = $read($map, 'title');
    $parts = $url($src, '/export/embed.html');
    if ($parts === null || $title === '' || isset($parts['fragment'])) return $invalid();
    parse_str($parts['query'] ?? '', $query);
    $coordinates = static function (mixed $value, int $count): ?array {
        if (!is_string($value)) return null;
        $numbers = explode(',', $value);
        if (count($numbers) !== $count) return null;
        foreach ($numbers as $number) if (preg_match('/^-?\d{1,3}(?:\.\d{1,12})?$/D', $number) !== 1) return null;
        return array_map('floatval', $numbers);
    };
    $marker = $coordinates($query['marker'] ?? null, 2);
    $bbox = $coordinates($query['bbox'] ?? null, 4);
    if (array_diff(array_keys($query), ['bbox', 'layer', 'marker']) !== [] || ($query['layer'] ?? '') !== 'mapnik'
        || $marker === null || abs($marker[0]) > 90 || abs($marker[1]) > 180
        || $bbox === null || abs($bbox[0]) > 180 || abs($bbox[2]) > 180 || abs($bbox[1]) > 90 || abs($bbox[3]) > 90
        || $bbox[0] >= $bbox[2] || $bbox[1] >= $bbox[3]) return $invalid();
    $href = $read($link, 'href'); $label = $read($link, 'text');
    $external = $url($href, '/') !== null && $label !== ''
        ? '<a data-lang-format="text" data-lang="' . $linkKey . '" href="' . $escape($href) . '" target="_blank" rel="noopener noreferrer">' . $escape($label) . '</a>' : '';
    return render('App/templates/_moduleMap01.html', [
        '{modifier}' => '', '{link}' => $external,
        '{map}' => '<iframe data-lang="' . $mapKey . '" src="' . $escape($src) . '" title="' . $escape($title) . '" width="960" height="600" loading="lazy" referrerpolicy="no-referrer"></iframe>',
        '{editor-attributes}' => $dev ? ' data-inline-group' : '',
        '{editor-handle}' => $handle,
    ]);
}
