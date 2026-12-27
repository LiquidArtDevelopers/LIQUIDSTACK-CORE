<?php
/**
 * Copy: heading 3–9 words; item title 1–9 words; CTA 1–3 words.
 * Images retain editable src/alt/title and optional responsive candidates.
 * Article with relative child headings; 0–26 items, scoped controls.
 * gallery=true uses catalogue photos or an explicit list in items_data.
 * Each photo needs src, width, height and alt; srcset, title and caption are optional.
 */
function controller_artSlider01(int $i = 0, array $params = []): string
{
    global $lang;
    $pad = sprintf('%02d', max(0, $i));
    $prefix = "artSlider01_{$pad}";
    $levels = resolve_header_levels($params, '{header-primary}', 3);
    $escape = static fn (mixed $value): string => htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $read = static function (string $key, string $field = 'text'): string {
        $entry = $GLOBALS[$key] ?? null;
        if (is_string($entry) && $field === 'text') return $entry;
        $value = is_object($entry) ? ($entry->{$field} ?? '') : (is_array($entry) ? ($entry[$field] ?? '') : '');
        return is_scalar($value) ? (string) $value : '';
    };
    $safeUrl = static function (string $value, bool $asset = false) use ($lang): string {
        if ($value === '' || preg_match('/[\x00-\x20\x7f\\\\<>"`]|%0[ad]/i', $value) || str_starts_with($value, '//')) return '';
        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
        if ($scheme !== '') return in_array($scheme, ['https', 'http'], true) && filter_var($value, FILTER_VALIDATE_URL)
            && parse_url($value, PHP_URL_USER) === null && parse_url($value, PHP_URL_PASS) === null ? $value : '';
        if (preg_match('#(?:^|/)\.\.(?:/|$)#', $value)) return '';
        return $asset ? rtrim((string) ($_ENV['RAIZ'] ?? ''), '/') . '/' . ltrim($value, '/') : resolve_localized_href($value, ['lang' => $lang]);
    };
    $title = $read($prefix . '_headerPrimary');
    $heading = is_string($params['{header-primary}'] ?? null) ? $params['{header-primary}']
        : (trim($title) === '' ? '' : '<h' . $levels['base'] . ' data-lang="' . $prefix . '_headerPrimary" data-lang-format="text">' . $escape($title) . '</h' . $levels['base'] . '>');
    $items = is_int($params['items'] ?? null) ? max(0, min(26, $params['items'])) : 0;
    if (($params['gallery'] ?? false) === true) {
        require_once __DIR__ . '/_artSlider01Gallery.php';
        return liquidstack_art_slider01_gallery($params, $items, $prefix, $heading, $read, $escape, $safeUrl);
    }
    $cards = '';
    for ($j = 0; $j < $items; $j++) {
        $base = $prefix . '_card' . chr(97 + $j);
        $imageKey = $base . '_img';
        $src = $safeUrl($read($imageKey, 'src'), true);
        if ($src === '') continue;
        $width = max(1, min(20000, (int) $read($imageKey, 'width') ?: 640));
        $height = max(1, min(20000, (int) $read($imageKey, 'height') ?: 420));
        $candidates = [];
        for ($c = 1; $c <= 5; $c++) {
            $value = $read($imageKey . '_srcset' . sprintf('%02d', $c));
            if (!preg_match('/^([^\s,]+)\s+([1-9][0-9]{0,4})w$/D', trim($value), $parts)) continue;
            $url = $safeUrl($parts[1], true); $candidateWidth = (int) $parts[2];
            if ($url !== '' && $candidateWidth <= 20000) $candidates[$candidateWidth] = $url . ' ' . $candidateWidth . 'w';
        }
        ksort($candidates);
        $cards .= '<div class="artSlider01-card"><img data-lang="' . $imageKey . '" src="' . $escape($src) . '" alt="' . $escape($read($imageKey, 'alt')) . '" title="' . $escape($read($imageKey, 'title')) . '" width="' . $width . '" height="' . $height . '" loading="lazy" decoding="async"'
            . ($candidates === [] ? '' : ' srcset="' . $escape(implode(', ', $candidates)) . '" sizes="(min-width: 800px) 25vw, 50vw"') . '>';
        foreach (['meta' => 'span', 'h4' => 'h' . $levels['child'], 'tags' => 'p'] as $field => $tag) {
            $text = $read($base . '_' . $field);
            if (trim($text) !== '') $cards .= '<' . $tag . ' class="' . $field . '" data-lang="' . $base . '_' . $field . '" data-lang-format="text">' . $escape($text) . '</' . $tag . '>';
        }
        $href = $safeUrl($read($base . '_read', 'href')); $text = $read($base . '_read');
        if ($href !== '' && trim($text) !== '') $cards .= '<a class="read-more" data-lang="' . $base . '_read" data-lang-format="text" href="' . $escape($href) . '">' . $escape($text) . '</a>';
        $cards .= '</div>';
    }
    if ($cards === '') return '';
    $viewHref = $safeUrl($read($prefix . '_viewmore', 'href')); $viewText = $read($prefix . '_viewmore');
    $viewMore = $viewHref === '' || trim($viewText) === '' ? '' : '<a class="view-more" data-lang="' . $prefix . '_viewmore" data-lang-format="text" href="' . $escape($viewHref) . '">' . $escape($viewText) . '</a>';
    return render('App/templates/_artSlider01.html', [
        '{classVar}' => $prefix . '_classVar',
        '{head}' => $heading === '' && $viewMore === '' ? '' : '<div class="artSlider01-head">' . $heading . $viewMore . '</div>',
        '{artSlider01-track}' => $cards,
        '{inline-group}' => filter_var($_ENV['DEV_MODE'] ?? false, FILTER_VALIDATE_BOOLEAN) ? ' data-inline-group' : '',
        '{previous-key}' => $prefix . '_previous', '{previous-label}' => $escape(trim($read($prefix . '_previous')) ?: 'Previous'),
        '{next-key}' => $prefix . '_next', '{next-label}' => $escape(trim($read($prefix . '_next')) ?: 'Next'),
    ]);
}
