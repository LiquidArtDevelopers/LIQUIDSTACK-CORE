<?php
/**
 * Copy: ALT de 3–18 palabras; pie opcional de 2–20 palabras.
 * Galería de 0–26 imágenes con derivados responsive y enlace al tamaño mayor.
 * viewer=false conserva la navegación directa al archivo. Los enlaces a
 * destinos nunca abren el visor. Controles compartidos de 1–4 palabras.
 * layout: grid (compatible), mosaic (encuadre completo), strip (fila de fotos).
 * presentation=teaser: título de 1–6 palabras, descripción opcional de 2–35
 * palabras y CTA opcional de 2–5 palabras. Módulo div con artículos/H3.
 */
function controller_moduleImageGrid01(int $i = 0, array $params = []): string
{
    $pad = sprintf('%02d', max(0, $i));
    $count = max(0, min(26, (int) ($params['items'] ?? 3)));
    $variant = ($params['variant'] ?? '') === 'logos' ? 'logos' : 'photos';
    $teaser = $variant === 'photos' && ($params['presentation'] ?? null) === 'teaser';
    $layout = !$teaser && $variant === 'photos' && in_array($params['layout'] ?? null, ['mosaic', 'strip'], true)
        ? $params['layout'] : 'grid';
    $destinationLinks = $teaser || ($params['link_mode'] ?? null) === 'destination';
    unset($params['{header-primary}']);
    $levels = resolve_header_levels($params, '{header-primary}', 3);
    $headingTag = 'h' . max(2, $levels['base']);
    $modifier = is_string($params['modifier'] ?? null) ? $params['modifier'] : '';
    $modifier = preg_match('/^[a-z][a-z0-9-]{0,47}$/D', $modifier) === 1 ? ' moduleImageGrid01--' . $modifier : '';
    $sizes = $teaser ? '(min-width: 1400px) 30vw, (min-width: 800px) 45vw, 100vw' : match ($layout) {
        'mosaic' => '(min-width: 1400px) 27vw, (min-width: 800px) 40vw, 100vw',
        'strip' => '(min-width: 1400px) 25vw, (min-width: 800px) 50vw, 100vw',
        default => '(min-width: 1400px) 400px, (min-width: 800px) 30vw, 45vw',
    };
    $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $text = static function (string $key): string {
        $entry = $GLOBALS[$key] ?? null;
        return is_object($entry) && is_scalar($entry->text ?? null) ? trim((string) $entry->text) : '';
    };
    $asset = static function (string $path): string {
        $path = trim($path);
        if ($path === '' || preg_match('/[\x00-\x20\x7f\\\\<>"`,]|%0[ad]/i', $path) || str_starts_with($path, '//')) { return ''; }
        $scheme = strtolower((string) parse_url($path, PHP_URL_SCHEME));
        if ($scheme === '' && preg_match('#(?:^|/)\.\.(?:/|$)#', $path)) { return ''; }
        if ($scheme !== '' && !in_array($scheme, ['https', 'http'], true)) { return ''; }
        if ($scheme !== '' && filter_var($path, FILTER_VALIDATE_URL) === false) { return ''; }
        if (parse_url($path, PHP_URL_USER) !== null || parse_url($path, PHP_URL_PASS) !== null) { return ''; }
        return $scheme === '' ? rtrim((string) ($_ENV['RAIZ'] ?? ''), '/') . '/' . ltrim($path, '/') : $path;
    };
    $items = '';
    $renderedCount = 0;
    for ($index = 0; $index < $count; $index++) {
        $prefix = "moduleImageGrid01_{$pad}_" . chr(97 + $index);
        $key = $prefix . '_img';
        $image = $GLOBALS[$key] ?? null;
        if (!is_object($image)) { continue; }
        $src = $asset(is_scalar($image->src ?? null) ? (string) $image->src : '');
        if ($src === '') { continue; }
        $linkKey = $prefix . '_link';
        $destination = '';
        $destinationTitle = '';
        if ($destinationLinks) {
            $link = $GLOBALS[$linkKey] ?? null;
            $rawHref = is_object($link) && is_string($link->href ?? null) ? $link->href : '';
            if (preg_match('/[\x00-\x1f\x7f]/', $rawHref)) continue;
            $href = trim($rawHref);
            if ($href === '' || $asset($href) === '' || (!str_starts_with($href, '/') && !preg_match('#^https?://#i', $href))) continue;
            $destination = resolve_localized_href($href, ['include_lang' => false]);
            $destinationTitle = is_scalar($link->title ?? null) ? (string) $link->title : '';
        }
        $width = max(1, min(20000, is_scalar($image->width ?? null) ? (int) $image->width : 600));
        $height = max(1, min(20000, is_scalar($image->height ?? null) ? (int) $image->height : 600));
        $candidates = [];
        $largest = $src;
        for ($candidate = 1; $candidate <= 5; $candidate++) {
            $entry = $GLOBALS[$key . '_srcset' . sprintf('%02d', $candidate)] ?? '';
            if (is_object($entry)) $entry = $entry->text ?? '';
            if (!is_string($entry) || preg_match('/^(\S+)\s+([1-9][0-9]{0,4})w$/D', trim($entry), $parts) !== 1) { continue; }
            $url = $asset($parts[1]);
            if ($url === '') { continue; }
            $descriptor = (int) $parts[2];
            if ($descriptor > 20000) { continue; }
            $candidates[$descriptor] = $url;
        }
        ksort($candidates);
        foreach ($candidates as $descriptor => $url) {
            if ($descriptor > $width) { $largest = $url; }
            $candidates[$descriptor] = $url . ' ' . $descriptor . 'w';
        }
        $captionKey = $prefix . '_caption';
        $caption = $GLOBALS[$captionKey] ?? null;
        $captionText = is_object($caption) && is_scalar($caption->text ?? null) ? trim((string) $caption->text) : '';
        $alt = is_scalar($image->alt ?? null) ? (string) $image->alt : '';
        $title = is_scalar($image->title ?? null) ? (string) $image->title : '';
        $imageMarkup = '<img data-lang-format="text" data-lang="' . $key . '" src="' . $escape($src) . '"'
            . ($candidates === [] ? '' : ' srcset="' . $escape(implode(', ', $candidates)) . '" sizes="' . $escape($sizes) . '"')
            . ' width="' . $width . '" height="' . $height . '" alt="' . $escape($alt) . '" title="' . $escape($title) . '" loading="lazy" decoding="async">';
        if ($teaser) {
            $headingKey = $prefix . '_heading';
            $descriptionKey = $prefix . '_description';
            $ctaKey = $prefix . '_cta';
            $heading = $text($headingKey);
            if ($heading === '') { continue; }
            $description = $text($descriptionKey);
            $cta = $text($ctaKey);
            $items .= '<article class="moduleImageGrid01-card"><a class="moduleImageGrid01-link" data-lang-format="text" data-lang="' . $linkKey . '" href="' . $escape($destination) . '"'
                . ($destinationTitle === '' ? '' : ' title="' . $escape($destinationTitle) . '"') . '>' . $imageMarkup
                . '<span class="moduleImageGrid01-shade" aria-hidden="true"></span><span class="moduleImageGrid01-tint" aria-hidden="true"></span>'
                . '<div class="moduleImageGrid01-copy"><' . $headingTag . ' class="moduleImageGrid01-heading" data-lang-format="text" data-lang="' . $headingKey . '">' . $escape($heading) . '</' . $headingTag . '>'
                . '<div class="moduleImageGrid01-details">'
                . ($description === '' ? '' : '<p class="moduleImageGrid01-description" data-lang-format="text" data-lang="' . $descriptionKey . '">' . $escape($description) . '</p>')
                . ($cta === '' ? '' : '<span class="moduleImageGrid01-cta"><span data-lang-format="text" data-lang="' . $ctaKey . '">' . $escape($cta) . '</span><span aria-hidden="true">↗</span></span>')
                . '</div></div></a></article>';
        } else {
            $items .= '<figure><a' . ($destinationLinks ? ' data-lang-format="text" data-lang="' . $linkKey . '"' : ' data-grid-image-link') . ' href="' . $escape($destinationLinks ? $destination : $largest) . '"' . ($destinationTitle === '' ? '' : ' title="' . $escape($destinationTitle) . '"') . '>' . $imageMarkup . '</a>'
                . ($captionText === '' ? '' : '<figcaption data-lang-format="text" data-lang="' . $captionKey . '">' . $escape($captionText) . '</figcaption>') . '</figure>';
        }
        $renderedCount++;
    }
    if ($items === '') { return ''; }
    if ($layout === 'mosaic' && $renderedCount < 3) {
        $effectiveSizes = $renderedCount === 1
            ? '(min-width: 1000px) 960px, 100vw'
            : '(min-width: 800px) 40vw, 100vw';
        // Replace only the exact sizes attribute produced above, after invalid images are omitted.
        $items = str_replace(' sizes="' . $escape($sizes) . '"', ' sizes="' . $escape($effectiveSizes) . '"', $items);
    }
    $viewer = '';
    if (!$destinationLinks && ($params['viewer'] ?? true) !== false) {
        $viewer = render('App/templates/_moduleImageGrid01Viewer.html', [
            '{close}' => $escape($text('moduleImageGrid01_viewer_close') ?: 'Close'),
            '{previous}' => $escape($text('moduleImageGrid01_viewer_previous') ?: 'Previous image'),
            '{next}' => $escape($text('moduleImageGrid01_viewer_next') ?: 'Next image'),
            '{single}' => $renderedCount === 1 ? ' hidden' : '',
            '{inline}' => filter_var($_ENV['DEV_MODE'] ?? false, FILTER_VALIDATE_BOOLEAN) ? ' data-inline-group' : '',
        ]);
    }
    return render('App/templates/_moduleImageGrid01.html', [
        '{variant}' => $variant,
        '{layout}' => $layout,
        '{count}' => (string) $renderedCount,
        '{presentation}' => $teaser ? ' moduleImageGrid01--teaser' : '',
        '{modifier}' => $modifier,
        '{items}' => $items,
        '{viewer}' => $viewer,
    ]);
}
