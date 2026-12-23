<?php
/**
 * Copy: 1–20 párrafos editoriales, 15–100 palabras por párrafo.
 * Encabezados interiores H3–H6; listas y enlaces conservan el contenido aprobado.
 */
function controller_moduleEditorialBody01(int $i = 0, array $params = []): string
{
    $key = 'moduleEditorialBody01_' . sprintf('%02d', max(0, $i)) . '_body';
    $value = $GLOBALS[$key] ?? null;
    $body = is_object($value) && is_scalar($value->text ?? null) ? (string) $value->text : '';
    if (trim($body) === '') { return ''; }
    unset($params['{header-primary}']);
    $levels = resolve_header_levels($params, '{header-primary}', 3);
    $shift = $levels['base'] - 3;
    $document = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    try {
        $loaded = $document->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><html><body>' . $body . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    if (!$loaded) { return ''; }
    $escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeHref = static function (string $href): string {
        $href = trim($href);
        if ($href === '' || preg_match('/[\x00-\x20\x7f\\\\<>"`]|%0[ad]/i', $href) === 1 || str_starts_with($href, '//')) return '';
        $scheme = strtolower((string) parse_url($href, PHP_URL_SCHEME));
        if ($scheme === '' && str_starts_with($href, '/')) return resolve_localized_href($href, ['include_lang' => false]);
        if ($scheme === '' && preg_match('/^#[A-Za-z][A-Za-z0-9_.:-]*$/D', $href) === 1) return $href;
        if ($scheme === 'mailto') return filter_var(substr($href, 7), FILTER_VALIDATE_EMAIL) !== false ? $href : '';
        if ($scheme === 'tel') return preg_match('/^\+?[0-9][0-9 .()-]{4,24}$/D', substr($href, 4)) === 1 ? $href : '';
        return in_array($scheme, ['https', 'http'], true) && filter_var($href, FILTER_VALIDATE_URL) !== false
            && parse_url($href, PHP_URL_USER) === null && parse_url($href, PHP_URL_PASS) === null ? $href : '';
    };
    $hasCopy = static fn (string $html): bool => preg_match('/[^\s\x{200B}]/u', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')) === 1;
    $clean = static function (DOMNode $node) use (&$clean, $escape, $shift, $safeHref, $hasCopy): string {
        if ($node instanceof DOMText) { return $escape($node->textContent); }
        if (!$node instanceof DOMElement) { return ''; }
        $tag = strtolower($node->tagName);
        if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'svg', 'math', 'template', 'noscript', 'textarea', 'select'], true)) { return ''; }
        $children = '';
        foreach ($node->childNodes as $child) { $children .= $clean($child); }
        if (!in_array($tag, ['p', 'strong', 'b', 'em', 'i', 'ul', 'ol', 'li', 'a', 'br', 'h3', 'h4', 'h5', 'h6', 'blockquote'], true)) { return $children; }
        if ($tag === 'br') { return '<br>'; }
        if (preg_match('/^h[3-6]$/D', $tag) === 1) {
            if (!$hasCopy($children)) return '';
            $tag = 'h' . min(6, max(2, (int) substr($tag, 1) + $shift));
        }
        $attributes = '';
        if ($tag === 'a') {
            if (!$hasCopy($children)) return '';
            $href = $safeHref($node->getAttribute('href'));
            if ($href === '') { return $children; }
            $attributes = ' href="' . $escape($href) . '"';
        }
        return '<' . $tag . $attributes . '>' . $children . '</' . $tag . '>';
    };
    $html = '';
    foreach ($document->getElementsByTagName('body')->item(0)?->childNodes ?? [] as $node) { $html .= $clean($node); }
    if (!$hasCopy($html)) { return ''; }
    $dev = filter_var($_ENV['DEV_MODE'] ?? getenv('DEV_MODE') ?? false, FILTER_VALIDATE_BOOLEAN);
    $editor = $dev ? ' data-inline-field-meta="' . $escape(json_encode([
        'text' => ['richTextActions' => ['b', 'br']],
    ], JSON_UNESCAPED_SLASHES)) . '"' : '';
    return render('App/templates/_moduleEditorialBody01.html', ['{key}' => $key, '{body}' => $html, '{editor-attributes}' => $editor]);
}
