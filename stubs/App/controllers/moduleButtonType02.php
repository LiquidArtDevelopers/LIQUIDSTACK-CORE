<?php
/**
 * Directrices de copy para moduleButtonType02:
 * - Texto visible (span): 3-5 palabras con acción o beneficio claro.
 * - Title del enlace: 3-6 palabras describiendo el destino.
 * - Icono: imagen editable; si es decorativa, deja alt y title vacíos.
 * - download=true solicita la descarga de un archivo del propio sitio.
 * Se recomienda un único enlace por recurso para favorecer la conversión.
 */
function controller_moduleButtonType02(int $i = 0, array $params = []): string
{
    $pad         = sprintf('%02d', $i);
    $ctaLinkObj  = $GLOBALS["moduleButtonType02_{$pad}_cta_link"] ?? null;
    $ctaSpanObj  = $GLOBALS["moduleButtonType02_{$pad}_cta_span"] ?? null;
    $ctaImageObj = $GLOBALS["moduleButtonType02_{$pad}_cta_img"] ?? null;

    $readField = static function ($value, string $field): string {
        if (is_object($value) && isset($value->{$field})) {
            return (string) $value->{$field};
        }

        if (is_array($value) && isset($value[$field])) {
            return (string) $value[$field];
        }

        return '';
    };

    $escapeAttribute = static fn (string $value): string => htmlspecialchars(
        $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );

    $resolveAssetUrl = static function (string $src): string {
        if ($src === '' || preg_match('#^(?:[a-z][a-z0-9+.-]*:|//)#i', $src) === 1) {
            return $src;
        }

        $root = rtrim((string) ($_ENV['RAIZ'] ?? ''), '/');

        return $root . '/' . ltrim($src, '/');
    };

    $ctaImageSrc = $readField($ctaImageObj, 'src');
    if ($ctaImageSrc === '') {
        $ctaImageSrc = 'assets/img/system/arrow-forward-outline.svg';
    }

    $download = ($params['download'] ?? false) === true;
    $vars = [
        '{classVar}'           => "moduleButtonType02_{$pad}_classVar",
        '{cta-link-dl}'        => "moduleButtonType02_{$pad}_cta_link",
        '{cta-link-href}'      => $escapeAttribute(resolve_localized_href($readField($ctaLinkObj, 'href'), ['include_lang' => !$download])),
        '{cta-link-title}'     => $escapeAttribute($readField($ctaLinkObj, 'title')),
        '{cta-link-span-dl}'   => "moduleButtonType02_{$pad}_cta_span",
        '{cta-link-span-text}' => $readField($ctaSpanObj, 'text'),
        '{cta-img-dl}'         => "moduleButtonType02_{$pad}_cta_img",
        '{cta-img-src}'        => $escapeAttribute($resolveAssetUrl($ctaImageSrc)),
        '{cta-img-alt}'        => $escapeAttribute($readField($ctaImageObj, 'alt')),
        '{cta-img-title}'      => $escapeAttribute($readField($ctaImageObj, 'title')),
    ];

    $vars = array_replace($vars, $params);
    $hasHrefOverride = array_key_exists('{cta-link-href}', $params);
    // An explicit href belongs to the caller's configuration/view model, not
    // the fallback JSON entry. Keep title, label and image bindings editable.
    $href = is_string($vars['{cta-link-href}'] ?? null)
        ? html_entity_decode($vars['{cta-link-href}'], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
    $safeHref = static function (string $value): bool {
        if ($value === '') return true;
        if (preg_match('/[\x00-\x20\x7f\\\\<>"`]|%0[ad]/i', $value) || str_starts_with($value, '//')) return false;
        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
        if ($scheme === 'mailto') return filter_var(substr($value, 7), FILTER_VALIDATE_EMAIL) !== false;
        if ($scheme === 'tel') return preg_match('/^\+?[0-9][0-9().-]{5,24}$/D', substr($value, 4)) === 1;
        if ($scheme !== '') return in_array($scheme, ['http', 'https'], true)
            && filter_var($value, FILTER_VALIDATE_URL) !== false
            && parse_url($value, PHP_URL_USER) === null && parse_url($value, PHP_URL_PASS) === null;
        return preg_match('#(?:^|/)\.\.(?:/|$)#', $value) !== 1;
    };
    $vars['{cta-link-href}'] = $escapeAttribute($safeHref($href) ? $href : '');
    $vars['{download}'] = $download && $vars['{cta-link-href}'] !== '' ? ' download' : '';
    $dev = filter_var($_ENV['DEV_MODE'] ?? getenv('DEV_MODE') ?? false, FILTER_VALIDATE_BOOLEAN);
    $vars['{editor-attributes}'] = $dev && $hasHrefOverride
        ? ' data-inline-field-meta="' . $escapeAttribute(json_encode([
            'href' => ['readOnly' => true, 'helpText' => 'Destino definido por el recurso o su configuración; el JSON no es su fuente.'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '"' : '';

    return render('App/templates/_moduleButtonType02.html', $vars);
}
?>
