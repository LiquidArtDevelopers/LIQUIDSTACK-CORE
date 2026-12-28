<?php
/**
 * Copy: slot {content}, 1 titular de 3–14 palabras y CTA opcional de 2–5 palabras.
 * Imagen principal: ALT vacío si es decorativa; emblema/icono, ALT de 2–10 palabras.
 * Header fotográfico: panel oscuro de lectura y marca opcional, sin branding propio.
 * Con media=video, video_curtain=true habilita la salida por franjas al hacer scroll.
 */
function controller_heroSports01(int $i = 0, array $params = []): string
{
    $pad = sprintf('%02d', max(0, $i));
    $dev = filter_var($_ENV['DEV_MODE'] ?? getenv('DEV_MODE') ?? false, FILTER_VALIDATE_BOOLEAN);
    $content = is_string($params['{content}'] ?? null) ? $params['{content}'] : '';
    if (trim($content) === '') return '';
    $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $asset = static function (mixed $value): string {
        if (!is_string($value)) return '';
        $src = trim($value);
        if ($src === '' || preg_match('/[\x00-\x20\x7f\\\\<>"`,]|%0[ad]/i', $src) === 1 || str_starts_with($src, '//')) return '';
        $scheme = strtolower((string) parse_url($src, PHP_URL_SCHEME));
        if ($scheme !== '') return in_array($scheme, ['http', 'https'], true)
            && filter_var($src, FILTER_VALIDATE_URL) !== false
            && parse_url($src, PHP_URL_USER) === null && parse_url($src, PHP_URL_PASS) === null ? $src : '';
        if (preg_match('#(?:^|/)\.\.(?:/|$)#', $src) === 1) return '';
        return rtrim((string) ($_ENV['RAIZ'] ?? ''), '/') . '/' . ltrim($src, '/');
    };
    $dimension = static function (mixed $value, int $fallback): int {
        return is_scalar($value) && filter_var($value, FILTER_VALIDATE_INT) !== false
            ? max(1, min(20000, (int) $value)) : $fallback;
    };
    $readImage = static function (string $key) use ($asset, $escape, $dimension): ?array {
        $image = $GLOBALS[$key] ?? null;
        if (!is_object($image)) return null;
        $src = $asset($image->src ?? '');
        if ($src === '') return null;
        return [
            'src' => $escape($src),
            'alt' => $escape(is_scalar($image->alt ?? null) ? $image->alt : ''),
            'title' => $escape(is_scalar($image->title ?? null) ? $image->title : ''),
            'width' => $dimension($image->width ?? null, 1600),
            'height' => $dimension($image->height ?? null, 900),
        ];
    };
    $key = "heroSports01_{$pad}_img";
    $image = $readImage($key);
    $media = '';
    if ($image !== null) {
        $candidates = [];
        for ($candidate = 1; $candidate <= 5; $candidate++) {
            $entry = $GLOBALS[$key . '_srcset' . sprintf('%02d', $candidate)] ?? '';
            if (is_object($entry)) $entry = $entry->text ?? '';
            if (!is_string($entry) || preg_match('/^(\S+)\s+([1-9][0-9]{0,4})w$/D', trim($entry), $parts) !== 1) continue;
            $url = $asset($parts[1]);
            $width = (int) $parts[2];
            if ($url !== '' && $width <= 20000) $candidates[$width] = $url . ' ' . $width . 'w';
        }
        ksort($candidates);
        $sizes = $GLOBALS[$key . '_sizes'] ?? '100vw';
        if (is_object($sizes)) $sizes = $sizes->text ?? '';
        if (!is_string($sizes) || trim($sizes) === '' || strlen($sizes) > 512 || preg_match('/[\x00-\x1f<>]/', $sizes) === 1) $sizes = '100vw';
        $media = '<img class="heroSports01-media" data-lang-format="text" data-lang="' . $key . '" src="' . $image['src'] . '"'
            . ($candidates === [] ? '' : ' srcset="' . $escape(implode(', ', $candidates)) . '" sizes="' . $escape(trim($sizes)) . '"')
            . ' alt="' . $image['alt'] . '" title="' . $image['title'] . '" width="' . $image['width'] . '" height="' . $image['height'] . '" fetchpriority="high" decoding="async">';
    }
    $videoSources = '';
    $hasVideo = false;
    if (($params['media'] ?? 'image') === 'video') {
        foreach (['webm' => 'video/webm', 'mp4' => 'video/mp4'] as $format => $mime) {
            $sourceKey = "heroSports01_{$pad}_video_{$format}";
            $source = $GLOBALS[$sourceKey] ?? null;
            $url = $asset(is_object($source) ? ($source->src ?? '') : '');
            $hasVideo = $hasVideo || $url !== '';
            if ($url !== '' || $dev) $videoSources .= '<source data-lang-format="text" data-lang="' . $sourceKey . '"'
                . ($dev ? ' data-inline-local-extensions="' . $format . '"' : '')
                . ($url === '' ? '' : ' src="' . $escape($url) . '"') . ' type="' . $mime . '">';
        }
    }
    if ($videoSources !== '') {
        if ($image === null) $media .= '<div class="heroSports01-video-spacer" aria-hidden="true"></div>';
        $label = static function (string $suffix, string $fallback) use ($pad): string {
            $value = $GLOBALS["heroSports01_{$pad}_video_{$suffix}"] ?? null;
            return is_object($value) && is_string($value->text ?? null) && trim($value->text) !== '' ? $value->text : $fallback;
        };
        $play = $label('play', 'Reproducir vídeo'); $pause = $label('pause', 'Pausar vídeo');
        $curtain = '';
        if ($hasVideo && ($params['video_curtain'] ?? false) === true) {
            $columns = static fn (mixed $n, int $default): int =>
                is_int($n) && $n >= 3 && $n <= 15 ? $n : $default;
            $stagger = $params['curtain_stagger'] ?? null;
            // The sine envelope stays monotonic up to 1/pi.
            if (!is_float($stagger) || !($stagger >= 0.01 && $stagger <= 0.31)) $stagger = 0.31;
            $curtain = ' data-hero-curtain="' . $columns($params['curtain_columns'] ?? null, 7) . '"'
                . ' data-hero-curtain-mobile="' . $columns($params['curtain_columns_mobile'] ?? null, 5) . '"'
                . ' data-hero-curtain-stagger="' . $stagger . '"';
        }
        $media .= '<video class="heroSports01-video" data-hero-video' . $curtain . ' muted loop playsinline preload="metadata" aria-hidden="true" tabindex="-1" width="1920" height="1080"'
            . ($image === null ? '' : ' poster="' . $image['src'] . '"') . '>' . $videoSources . '</video>'
            . '<button class="heroSports01-video-toggle" type="button" data-hero-video-toggle hidden aria-pressed="false" data-lang-format="text"'
            . ' data-play-label="' . $escape($play) . '" data-pause-label="' . $escape($pause) . '"'
            . ' data-play-key="heroSports01_' . $pad . '_video_play" data-pause-key="heroSports01_' . $pad . '_video_pause">' . $escape($play) . '</button>';
        if ($dev) {
            foreach (['play' => $play, 'pause' => $pause] as $kind => $text) {
                $media .= '<span hidden data-hero-video-label="' . $kind . '" data-lang-format="text" data-lang="heroSports01_'
                    . $pad . '_video_' . $kind . '">' . $escape($text) . '</span>';
            }
        }
    }
    // The sources have no hit target of their own. Keep the native editor's
    // group on the media only so editing a headline never selects the video.
    if ($dev && $videoSources !== '') {
        $editorLabel = $GLOBALS['heroSports01_00_editor']->text ?? '';
        $media = '<div class="heroSports01-media-editor" data-inline-group>' . $media
            . '<button type="button" class="heroSports01-editor-handle">'
            . $escape(is_string($editorLabel) && trim($editorLabel) !== '' ? $editorLabel : 'Editar vídeo · Ctrl + doble clic') . '</button></div>';
    }
    $decorations = [];
    foreach (['emblem', 'icon'] as $role) {
        $decorationKey = "heroSports01_{$pad}_{$role}";
        $decoration = $readImage($decorationKey);
        $decorations[$role] = $decoration === null ? '' : '<img class="heroSports01-' . $role . '" data-lang-format="text" data-lang="' . $decorationKey . '" src="' . $decoration['src'] . '"'
            . ' alt="' . $decoration['alt'] . '" title="' . $decoration['title'] . '" width="' . $decoration['width'] . '" height="' . $decoration['height'] . '" decoding="async">';
    }
    $position = static function (mixed $value, string $axis): string {
        $keywords = $axis === 'x' ? ['left' => '0%', 'center' => '50%', 'right' => '100%'] : ['top' => '0%', 'center' => '50%', 'bottom' => '100%'];
        if (!is_string($value)) return '50%';
        return $keywords[$value] ?? (preg_match('/^(?:100|[0-9]{1,2})%$/D', $value) === 1 ? $value : '50%');
    };
    // A personalised heading must be re-rendered with the next authorised page.
    $languageAttributes = ($params['reactive_language'] ?? false) === true
        ? ' id="heroSports01-' . $pad . '" data-language-ssr-region' : '';
    return render('App/templates/_heroSports01.html', [
        '{language-ssr-attributes}' => $languageAttributes,
        '{classVar}' => "heroSports01_{$pad}_classVar",
        '{navigation-state}' => ($params['fixed_navigation'] ?? false) === true ? 'after-navigation' : 'standalone',
        '{media-state}' => $image === null && $videoSources === '' ? 'without-media' : 'with-media',
        '{editor-attributes}' => $dev && $image !== null ? 'data-inline-background data-inline-background-target=".heroSports01-media" data-inline-background-image-key="' . $key . '"' : '',
        '{position}' => $position($params['object_position_x'] ?? 'center', 'x') . ' ' . $position($params['object_position_y'] ?? 'center', 'y'),
        '{media}' => $media,
        '{emblem}' => $decorations['emblem'],
        '{icon}' => $decorations['icon'],
        '{content}' => $content,
    ]);
}
