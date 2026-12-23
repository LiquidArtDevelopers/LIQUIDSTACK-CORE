<?php
/**
 * Copy: titular 3–9 palabras; introducción opcional 12–35; por imagen título
 * 2–8 palabras, subtítulo 0–20 y ALT 0–18; servicios 1–12 palabras.
 * Resumen de servicios 2–6 palabras. Article/H3 con unidades div/H4.
 * Colección nativa 0–26, sin fallback editorial ni placeholders privados abiertos.
 */
function controller_artWorksSkew01(int $i = 0, array $params = []): string
{
    $pad = sprintf('%02d', max(0, $i));
    $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $read = static function (string $key): string {
        $entry = $GLOBALS[$key] ?? null;
        return is_object($entry) && is_scalar($entry->text ?? null) ? (string) $entry->text : '';
    };
    $safeUrl = static function (mixed $value, bool $asset = false): string {
        if (!is_string($value)) return '';
        $url = trim($value);
        if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\<>"\x60]|%0[ad]/i', $url) === 1 || str_starts_with($url, '//')) return '';
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== '') {
            return in_array($scheme, ['http', 'https'], true) && filter_var($url, FILTER_VALIDATE_URL) !== false
                && parse_url($url, PHP_URL_USER) === null && parse_url($url, PHP_URL_PASS) === null ? $url : '';
        }
        if (preg_match('#(?:^|/)\.\.(?:/|$)#', $url) === 1) return '';
        if (!$asset && str_starts_with($url, '#')) return preg_match('/^#[A-Za-z][A-Za-z0-9_.:-]*$/D', $url) === 1 ? $url : '';
        if ($asset && str_starts_with($url, '#')) return '';
        return $asset
            ? rtrim((string) ($_ENV['RAIZ'] ?? ''), '/') . '/' . ltrim($url, '/')
            : resolve_localized_href('/' . ltrim($url, '/'), ['include_lang' => false]);
    };
    $number = static function (string $key, float $fallback, float $min, float $max) use ($params): string {
        $value = $params[$key] ?? $fallback;
        $numeric = is_scalar($value) && is_numeric($value) ? (float) $value : $fallback;
        if (!is_finite($numeric)) $numeric = $fallback;
        return (string) max($min, min($max, $numeric));
    };
    $countValue = $params['items'] ?? 4;
    $count = is_scalar($countValue) && filter_var($countValue, FILTER_VALIDATE_INT) !== false ? max(0, min(26, (int) $countValue)) : 4;
    $listValue = $params['list_items'] ?? 0;
    $listCount = is_scalar($listValue) && filter_var($listValue, FILTER_VALIDATE_INT) !== false ? max(0, min(26, (int) $listValue)) : 0;
    $devMode = filter_var($_ENV['DEV_MODE'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $titleKey = "artWorksSkew01_{$pad}_headerPrimary";
    $title = $read($titleKey);
    if ($count === 0 || trim($title) === '') return '';
    unset($params['{header-primary}']);
    $levels = resolve_header_levels($params, '{header-primary}', 3);
    $base = max(2, $levels['base']);
    $child = min(6, $base + 1);
    $items = '';
    $rendered = 0;
    for ($index = 0; $index < $count; $index++) {
        $pre = "artWorksSkew01_{$pad}_item" . chr(97 + $index);
        $itemTitle = $read($pre . '_title');
        $imageKey = $pre . '_img';
        $image = $GLOBALS[$imageKey] ?? null;
        $src = is_object($image) ? $safeUrl($image->src ?? '', true) : '';
        if ($src === '' || trim($itemTitle) === '') continue;
        $dimension = static fn (mixed $value, int $fallback): int => is_scalar($value) && filter_var($value, FILTER_VALIDATE_INT) !== false ? max(1, min(20000, (int) $value)) : $fallback;
        $width = $dimension($image->width ?? null, 1200);
        $height = $dimension($image->height ?? null, 675);
        $candidates = [];
        for ($candidate = 1; $candidate <= 5; $candidate++) {
            $entry = $GLOBALS[$imageKey . '_srcset' . sprintf('%02d', $candidate)] ?? '';
            if (is_object($entry)) $entry = $entry->text ?? '';
            if (!is_string($entry) || preg_match('/^(\S+)\s+([1-9][0-9]{0,4})w$/D', trim($entry), $parts) !== 1) continue;
            $url = $safeUrl($parts[1], true);
            $descriptor = (int) $parts[2];
            if ($url !== '' && $descriptor <= 20000) $candidates[$descriptor] = $url . ' ' . $descriptor . 'w';
        }
        ksort($candidates);
        $sizes = $GLOBALS[$imageKey . '_sizes'] ?? '';
        if (is_object($sizes)) $sizes = $sizes->text ?? '';
        if (!is_string($sizes) || trim($sizes) === '' || strlen($sizes) > 512 || preg_match('/[\x00-\x1f<>]/', $sizes) === 1) $sizes = '(min-width: 1400px) 66vw, (min-width: 800px) 80vw, 92vw';
        $alt = is_scalar($image->alt ?? null) ? $image->alt : '';
        $imageTitle = is_scalar($image->title ?? null) ? $image->title : '';
        $media = '<img data-lang-format="text" data-lang="' . $imageKey . '" src="' . $escape($src) . '"'
            . ($candidates === [] ? '' : ' srcset="' . $escape(implode(', ', $candidates)) . '" sizes="' . $escape($sizes) . '"')
            . ' width="' . $width . '" height="' . $height . '" alt="' . $escape($alt) . '" title="' . $escape($imageTitle) . '" loading="lazy" decoding="async">';
        $link = $GLOBALS[$pre . '_link'] ?? null;
        if (is_array($link)) $link = (object) $link;
        $href = is_object($link) ? $safeUrl($link->href ?? '') : '';
        if ($href === '') {
            $media = '<div class="artWorksSkew01-media" data-works-media>' . $media . '</div>';
        } else {
            $target = is_string($link->target ?? null) && in_array($link->target, ['_self', '_blank'], true) ? $link->target : '';
            $linkTitle = is_scalar($link->title ?? null) && trim((string) $link->title) !== '' ? (string) $link->title : $itemTitle;
            $media = '<a class="artWorksSkew01-media" data-works-media data-lang-format="text" data-lang="' . $pre . '_link" href="' . $escape($href) . '" title="' . $escape($linkTitle) . '"'
                . ($target === '' ? '' : ' target="' . $target . '"') . ($target === '_blank' ? ' rel="noopener noreferrer"' : '') . '>' . $media . '</a>';
        }
        $subtitle = $read($pre . '_subtitle');
        $indexText = $read($pre . '_index');
        $services = '';
        for ($service = 0; $service < $listCount; $service++) {
            $serviceKey = $pre . '_sub' . chr(97 + $service) . '_service';
            $serviceText = $read($serviceKey);
            if (trim($serviceText) === '') continue;
            $services .= '<li data-lang-format="text" data-lang="' . $serviceKey . '"' . ($devMode ? ' data-inline-collection-item' : '') . '>' . $escape($serviceText) . '</li>';
        }
        $summaryKey = $pre . '_services_summary';
        $summary = $read($summaryKey);
        $services = $services === '' || trim($summary) === '' ? ''
            : '<details class="artWorksSkew01-services" data-works-services><summary data-lang-format="text" data-lang="' . $summaryKey . '">' . $escape($summary) . '</summary>'
                . '<ul role="list"' . ($devMode ? ' data-inline-collection="lines" data-inline-collection-key="' . $pre . '_services"' : '') . '>' . $services . '</ul></details>';
        $items .= '<div class="artWorksSkew01-item ' . ($rendered % 2 === 0 ? 'is-left' : 'is-right') . '" data-works-item>' . $media
            . '<div class="artWorksSkew01-meta" data-works-text>'
            . (trim($indexText) === '' ? '' : '<span class="artWorksSkew01-index" data-lang-format="text" data-lang="' . $pre . '_index">' . $escape($indexText) . '</span>')
            . '<h' . $child . ' data-lang-format="text" data-lang="' . $pre . '_title">' . $escape($itemTitle) . '</h' . $child . '>'
            . (trim($subtitle) === '' ? '' : '<p data-lang-format="text" data-lang="' . $pre . '_subtitle">' . $escape($subtitle) . '</p>')
            . $services . '</div></div>';
        $rendered++;
    }
    if ($rendered === 0) return '';
    $introKey = "artWorksSkew01_{$pad}_intro";
    $intro = $read($introKey);
    return render('App/templates/_artWorksSkew01.html', [
        '{classVar}' => "artWorksSkew01_{$pad}_classVar",
        '{width}' => ($params['width'] ?? null) === 'site' ? 'site' : 'standard',
        '{surface}' => ($params['surface'] ?? null) === 'light' ? 'light' : 'dark',
        '{image-fit}' => ($params['image_fit'] ?? null) === 'natural' ? 'natural' : 'cover',
        '{header-primary}' => '<h' . $base . ' data-lang-format="text" data-lang="' . $titleKey . '">' . $escape($title) . '</h' . $base . '>',
        '{intro}' => trim($intro) === '' ? '' : '<p class="artWorksSkew01-intro" data-lang-format="text" data-lang="' . $introKey . '">' . $escape($intro) . '</p>',
        '{items}' => $items,
        '{skew-max}' => $number('{skew-max}', 14, 0, 30),
        '{skew-factor}' => $number('{skew-factor}', 12, 6, 30),
        '{skew-text-factor}' => $number('{skew-text-factor}', .5, 0, 1),
        '{skew-ease}' => $number('{skew-ease}', .12, .02, .4),
        '{skew-return}' => $number('{skew-return}', .22, .02, .6),
        '{skew-media-shift}' => $number('{skew-media-shift}', 40, 0, 160),
        '{skew-text-shift}' => $number('{skew-text-shift}', 220, 0, 500),
        '{skew-direction}' => $number('{skew-direction}', -1, -1, 1),
    ]);
}
