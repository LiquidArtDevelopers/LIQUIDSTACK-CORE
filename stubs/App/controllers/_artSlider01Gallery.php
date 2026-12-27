<?php

declare(strict_types=1);

/** Photo projection for artSlider01. Database access and publication rules belong to the caller. */
function liquidstack_art_slider01_gallery(
    array $params,
    int $items,
    string $prefix,
    string $heading,
    callable $read,
    callable $escape,
    callable $safeUrl
): string {
    $runtime = array_key_exists('items_data', $params);
    if ($runtime && !is_array($params['items_data'])) return '';
    $rows = $runtime ? array_values(array_slice($params['items_data'], 0, 50)) : array_fill(0, $items, []);
    $photos = [];
    $portrait = false;
    foreach ($rows as $i => $row) {
        if (!is_array($row)) continue;
        $base = $runtime ? '' : $prefix . '_card' . chr(97 + $i);
        $key = $base . '_img';
        $field = static function (string $name) use ($runtime, $row, $read, $key): string {
            $value = $runtime ? ($row[$name] ?? '') : $read($key, $name);
            return is_string($value) || is_int($value) ? (string) $value : '';
        };
        $src = $safeUrl($field('src'), true);
        $width = filter_var($field('width'), FILTER_VALIDATE_INT);
        $height = filter_var($field('height'), FILTER_VALIDATE_INT);
        $caption = $runtime ? $field('caption') : $read($base . '_caption');
        $alt = trim($field('alt')) ?: trim($caption);
        if ($src === '' || $alt === '' || $width < 1 || $width > 20000 || $height < 1 || $height > 20000) {
            continue;
        }
        $values = $runtime ? explode(',', $field('srcset'), 6) : [];
        $candidates = [];
        for ($c = 1; $c <= 5; $c++) {
            $value = $runtime ? ($values[$c - 1] ?? '') : $read($key . '_srcset' . sprintf('%02d', $c));
            if (!preg_match('/^([^\s,]+)\s+([1-9][0-9]{0,4})w$/D', trim($value), $parts)) continue;
            $url = $safeUrl($parts[1], true);
            $candidateWidth = (int) $parts[2];
            if ($url !== '' && $candidateWidth <= $width) {
                $candidates[$candidateWidth] = $url . ' ' . $candidateWidth . 'w';
            }
        }
        ksort($candidates);
        $portrait = $portrait || $height > $width;
        $captionBinding = $runtime ? '' : ' data-lang="' . $base . '_caption" data-lang-format="text"';
        $photos[] = [
            '{src}' => $escape($src),
            '{alt}' => $escape($alt),
            '{title}' => $escape($field('title')),
            '{width}' => (string) $width,
            '{height}' => (string) $height,
            '{binding}' => $runtime ? '' : ' data-lang="' . $key . '" data-lang-format="text"',
            '{caption}' => trim($caption) === '' ? '' : '<figcaption' . $captionBinding . '>'
                . $escape($caption) . '</figcaption>',
            '{responsive}' => $candidates === [] ? '' : $escape(implode(', ', $candidates)),
        ];
    }
    $count = count($photos);
    if (!$count) return '';
    $sizes = match (true) {
        $count <= 2 => '(min-width: 1000px) 920px, 92vw',
        $count === 3 => '(min-width: 800px) 46vw, 92vw',
        default => '(min-width: 1150px) 31vw, (min-width: 800px) 46vw, 92vw',
    };
    $cards = '';
    foreach ($photos as $photo) {
        if ($photo['{responsive}'] !== '') {
            $photo['{responsive}'] = ' srcset="' . $photo['{responsive}'] . '" sizes="' . $sizes . '"';
        }
        $cards .= render('App/templates/_artSlider01Photo.html', $photo);
    }

    $inline = filter_var($_ENV['DEV_MODE'] ?? false, FILTER_VALIDATE_BOOLEAN) ? ' data-inline-group' : '';
    $label = static fn (string $name, string $fallback): string =>
        $escape(trim($read($prefix . '_' . $name)) ?: $fallback);
    $playback = $count < 2 ? '' : '<button type="button" class="artSlider01-playback" hidden' . $inline . '>'
        . '<span data-lang="' . $prefix . '_pause" data-lang-format="text">' . $label('pause', 'Pause') . '</span>'
        . '<span data-lang="' . $prefix . '_resume" data-lang-format="text" hidden>' . $label('resume', 'Play') . '</span>'
        . '</button>';
    $classes = 'artSlider01--gallery artSlider01--photos-' . min(4, $count)
        . ($portrait ? ' artSlider01--portrait' : '');
    $modifier = $params['{classVar}'] ?? '';
    if (is_string($modifier) && preg_match('/\A[a-zA-Z0-9_-]+(?: [a-zA-Z0-9_-]+)*\z/', $modifier)) {
        $classes .= ' ' . $modifier;
    }
    return render('App/templates/_artSlider01.html', [
        '{classVar}' => $classes,
        '{head}' => render('App/templates/_artSlider01Viewer.html', [
            '{header-primary}' => $heading,
            '{label}' => $label('headerPrimary', 'Photo gallery'),
            '{playback}' => $playback,
            '{close-label}' => $label('close', 'Close photo'),
            '{inline-group}' => $inline,
            '{prefix}' => $prefix,
        ]),
        '{artSlider01-track}' => $cards,
        '{inline-group}' => $inline,
        '{previous-key}' => $prefix . '_previous',
        '{previous-label}' => $label('previous', 'Previous photo'),
        '{next-key}' => $prefix . '_next',
        '{next-label}' => $label('next', 'Next photo'),
    ]);
}
