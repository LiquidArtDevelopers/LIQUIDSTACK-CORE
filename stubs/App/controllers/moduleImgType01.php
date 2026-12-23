<?php
/**
 * Copy: ALT de 0–18 palabras; título opcional de 0–12 palabras.
 * La imagen conserva los atributos responsive del catálogo y admite parámetros
 * explícitos de presentación. Los valores se validan y escapan una sola vez.
 */
function controller_moduleImgType01(int $i = 0, array $params = []): string
{
    $pad = sprintf('%02d', max(0, $i));
    $key = "moduleImgType01_{$pad}_img";
    $text = static function (mixed $value): string {
        if (is_object($value)) $value = $value->text ?? '';
        return is_scalar($value) ? (string) $value : '';
    };
    $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $asset = static function (mixed $value) use ($text): string {
        $url = trim($text($value));
        if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\<>"`,]|%0[ad]/i', $url) || str_starts_with($url, '//')) return '';
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== '') return in_array($scheme, ['http', 'https'], true)
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && parse_url($url, PHP_URL_USER) === null && parse_url($url, PHP_URL_PASS) === null ? $url : '';
        if (preg_match('#(?:^|/)\.\.(?:/|$)#', $url)) return '';
        return rtrim((string) ($_ENV['RAIZ'] ?? ''), '/') . '/' . ltrim($url, '/');
    };
    $candidates = [];
    for ($index = 1; $index <= 5; $index++) {
        $value = $text($GLOBALS[$key . '_srcset' . sprintf('%02d', $index)] ?? '');
        if (trim($value) !== '') $candidates[] = $value;
    }
    $image = $GLOBALS[$key] ?? null;
    $read = static fn (string $field): string => is_object($image) ? $text($image->{$field} ?? '') : '';
    $values = [
        '{img-src}' => $read('src'), '{img-alt}' => $read('alt'), '{img-title}' => $read('title'),
        '{img-width}' => $GLOBALS[$key . '_width'] ?? '', '{img-height}' => $GLOBALS[$key . '_height'] ?? '',
        '{img-loading}' => $GLOBALS[$key . '_loading'] ?? '', '{img-srcset}' => implode(', ', $candidates),
        '{img-sizes}' => $GLOBALS[$key . '_sizes'] ?? '',
    ];
    // Preserve the public placeholder priority; unknown/private replacements
    // cannot inject markup into the template or replace its editor binding.
    foreach (array_keys($values) as $placeholder) if (array_key_exists($placeholder, $params)) $values[$placeholder] = $params[$placeholder];
    $srcset = [];
    foreach (explode(',', $text($values['{img-srcset}'])) as $candidate) {
        if (!preg_match('/^(\S+)\s+([1-9][0-9]{0,4}w|(?:[1-9][0-9]*|[0-9]+\.[0-9]+)x)$/D', trim($candidate), $parts)) continue;
        $url = $asset($parts[1]);
        $size = (float) substr($parts[2], 0, -1);
        if ($url !== '' && $size > 0 && $size <= (str_ends_with($parts[2], 'w') ? 20000 : 10)) $srcset[$parts[2]] = $url . ' ' . $parts[2];
    }
    $sizes = trim($text($values['{img-sizes}']));
    if (strlen($sizes) > 512 || preg_match('/[\x00-\x1f<>]/', $sizes)) $sizes = '';
    $dimension = static function (mixed $value) use ($text): string {
        $raw = $text($value);
        return preg_match('/^[1-9][0-9]{0,4}$/D', $raw) && (int) $raw <= 20000 ? $raw : '';
    };
    $classes = $text($params['{classVar}'] ?? "moduleImgType01_{$pad}_classVar");
    if (!preg_match('/^[A-Za-z0-9_ -]{1,240}$/D', $classes)) $classes = "moduleImgType01_{$pad}_classVar";
    $loading = $text($values['{img-loading}']);
    return render('App/templates/_moduleImgType01.html', [
        '{classVar}' => $escape($classes), '{img-dl}' => $key,
        '{img-src}' => $escape($asset($values['{img-src}'])),
        '{img-alt}' => $escape($text($values['{img-alt}'])),
        '{img-title}' => $escape($text($values['{img-title}'])),
        '{img-width}' => $dimension($values['{img-width}']), '{img-height}' => $dimension($values['{img-height}']),
        '{img-loading}' => in_array($loading, ['lazy', 'eager'], true) ? $loading : 'lazy',
        '{img-srcset}' => $escape(implode(', ', $srcset)), '{img-sizes}' => $escape($sizes),
        '{fit-class}' => ($params['fit'] ?? null) === 'intrinsic' ? 'moduleImgType01--intrinsic' : '',
    ]);
}
