<?php
/**
 * Directrices de copy para hero07:
 * - Bloque {hero07-content}: módulo H1 o contenido equivalente inyectado.
 * - Alt/title de imagen: 5-10 palabras descriptivas.
 * El recurso controla únicamente escenario, overlay e imagen editable.
 */
function controller_hero07(int $i = 0, array $params = []): string
{
    $pad = sprintf('%02d', max(0, $i));

    $escapeAttr = static fn ($value): string => htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );

    $assetUrl = static function (string $src): string {
        $src = trim($src);
        if ($src === '' || preg_match('/[\x00-\x20\x7f\\\\<>"`,]|%0[ad]/i', $src) === 1 || str_starts_with($src, '//')) return '';
        $scheme = strtolower((string) parse_url($src, PHP_URL_SCHEME));
        if ($scheme !== '') return in_array($scheme, ['http', 'https'], true)
            && filter_var($src, FILTER_VALIDATE_URL) !== false && parse_url($src, PHP_URL_USER) === null
            && parse_url($src, PHP_URL_PASS) === null ? $src : '';

        $root = rtrim((string) ($_ENV['RAIZ'] ?? ''), '/');

        return $root . '/' . ltrim($src, '/');
    };

    $imageKey = "hero07_{$pad}_img";
    $imageObj = $GLOBALS[$imageKey] ?? null;

    $devMode = filter_var(
        $_ENV['DEV_MODE'] ?? getenv('DEV_MODE') ?? false,
        FILTER_VALIDATE_BOOLEAN
    );
    $editorAttributes = $devMode
        ? 'data-inline-background'
            . ' data-inline-background-target=".hero07-media"'
            . ' data-inline-background-image-key="' . $escapeAttr($imageKey) . '"'
        : '';

    $imageSrc = is_object($imageObj) && is_scalar($imageObj->src ?? null)
        ? (string) $imageObj->src
        : 'assets/img/dummy/dummy02.avif';
    $imageAlt = is_object($imageObj) && is_scalar($imageObj->alt ?? null)
        ? (string) $imageObj->alt
        : 'Escena de Matrix';
    $imageTitle = is_object($imageObj) && is_scalar($imageObj->title ?? null)
        ? (string) $imageObj->title
        : '';
    $imageWidth = max(1, min(20000, (int) (
        is_object($imageObj) && is_scalar($imageObj->width ?? null) ? $imageObj->width : 2560
    )));
    $imageHeight = max(1, min(20000, (int) (
        is_object($imageObj) && is_scalar($imageObj->height ?? null) ? $imageObj->height : 1722
    )));
    $imageSrc = $assetUrl($imageSrc);
    if ($imageSrc === '') $imageSrc = $assetUrl('assets/img/dummy/dummy02.avif');
    $srcset = [];
    foreach ([
        "hero07_{$pad}_img_srcset01", "hero07_{$pad}_img_srcset02",
        "hero07_{$pad}_img_srcset03", "hero07_{$pad}_img_srcset04",
        "hero07_{$pad}_img_srcset05",
    ] as $key) {
        $candidate = $GLOBALS[$key] ?? '';
        if (is_object($candidate)) $candidate = $candidate->text ?? '';
        if (!is_string($candidate) || preg_match('/^(\S+)\s+([1-9][0-9]{0,4})w$/D', trim($candidate), $parts) !== 1) continue;
        $url = $assetUrl($parts[1]);
        $width = (int) $parts[2];
        if ($url !== '' && $width <= 20000) $srcset[$width] = $url . ' ' . $width . 'w';
    }
    ksort($srcset);
    if ($srcset === []) $srcset[$imageWidth] = $imageSrc . ' ' . $imageWidth . 'w';
    $sizesKey = "hero07_{$pad}_img_sizes";
    $sizes = $GLOBALS[$sizesKey] ?? '100vw';
    if (is_object($sizes)) $sizes = $sizes->text ?? '';
    if (!is_string($sizes) || trim($sizes) === '' || strlen($sizes) > 512 || preg_match('/[\x00-\x1f<>]/', $sizes) === 1) $sizes = '100vw';
    $position = $params['{img-object-position-y}'] ?? 'center';
    if (!is_string($position) || (!in_array($position, ['top', 'center', 'bottom'], true) && preg_match('/^(?:100|[0-9]{1,2})%$/D', $position) !== 1)) $position = 'center';

    // Native Blog projects typed media through these placeholders. Retain the
    // resource contract while validating overrides instead of replacing HTML
    // attributes blindly. Producers may already have escaped attribute text.
    $decode = static fn (string $value): string => html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $explicitSrc = is_string($params['{img-src}'] ?? null) ? $assetUrl($decode($params['{img-src}'])) : '';
    $imageBinding = $imageKey;
    if ($explicitSrc !== '') {
        $imageSrc = $explicitSrc;
        foreach (['{img-width}' => 'imageWidth', '{img-height}' => 'imageHeight'] as $key => $variable) {
            $value = $params[$key] ?? null;
            if ((is_int($value) || is_string($value) && preg_match('/\A[1-9][0-9]{0,4}\z/D', $value) === 1)
                && (int) $value >= 1 && (int) $value <= 20000) $$variable = (int) $value;
        }
        if (is_string($params['{img-alt}'] ?? null)) $imageAlt = $decode($params['{img-alt}']);
        if (is_string($params['{img-title}'] ?? null)) $imageTitle = $decode($params['{img-title}']);
        $srcset = [];
        if (is_string($params['{img-srcset}'] ?? null)) foreach (explode(',', $decode($params['{img-srcset}'])) as $candidate) {
            if (preg_match('/\A(\S+)\s+([1-9][0-9]{0,4})w\z/D', trim($candidate), $parts) !== 1) continue;
            $url = $assetUrl($parts[1]); $width = (int) $parts[2];
            if ($url !== '' && $width <= 20000) $srcset[$width] = $url . ' ' . $width . 'w';
        }
        ksort($srcset);
        if ($srcset === []) $srcset[$imageWidth] = $imageSrc . ' ' . $imageWidth . 'w';
        $explicitSizes = is_string($params['{img-sizes}'] ?? null) ? $decode($params['{img-sizes}']) : '';
        if (trim($explicitSizes) !== '' && strlen($explicitSizes) <= 512 && preg_match('/[\x00-\x1f<>]/', $explicitSizes) !== 1) $sizes = $explicitSizes;
        // Dynamic media must not bind back to a dummy/catalog image on locale
        // hydration or expose a static inline-background editor in development.
        $imageBinding = '';
        $editorAttributes = '';
    }
    $classVar = "hero07_{$pad}_classVar";
    if (is_string($params['{classVar}'] ?? null) && strlen($params['{classVar}']) <= 512
        && preg_match('/\A[A-Za-z0-9_-]+(?: [A-Za-z0-9_-]+)*\z/D', $params['{classVar}']) === 1) $classVar = $params['{classVar}'];
    if (array_key_exists('{editor-attributes}', $params) && $params['{editor-attributes}'] === '') $editorAttributes = '';

    $vars = [
        '{classVar}'          => $classVar,
        '{editor-attributes}' => $editorAttributes,
        '{hero07-content}'    => is_string($params['{hero07-content}'] ?? null) ? $params['{hero07-content}'] : '',
        '{img-dl}'            => $imageBinding,
        '{img-src}'           => $escapeAttr($imageSrc),
        '{img-srcset}'        => $escapeAttr(implode(', ', $srcset)),
        '{img-sizes}'         => $escapeAttr(trim($sizes)),
        '{img-alt}'           => $escapeAttr($imageAlt),
        '{img-title}'         => $escapeAttr($imageTitle),
        '{img-width}'         => (string) $imageWidth,
        '{img-height}'        => (string) $imageHeight,
        '{img-object-position-y}' => $position,
    ];

    return render('App/templates/_hero07.html', $vars);
}
?>
