<?php
/**
 * Copy: título de 2–12 palabras; introducción opcional de 15–65 palabras.
 * Compositor section/H2: slots de recursos confiables, sin contenido de fallback.
 */
function controller_sectionEditorial01(int $i = 0, array $params = []): string
{
    $pad = sprintf('%02d', max(0, $i));
    $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $read = static function (string $key): string {
        $value = $GLOBALS[$key] ?? null;
        $text = is_object($value) ? ($value->text ?? '') : '';
        return is_scalar($text) ? (string) $text : '';
    };
    $titleKey = "sectionEditorial01_{$pad}_title";
    $introKey = "sectionEditorial01_{$pad}_intro";
    // Opt-in for plain copy derived by the consumer's backend. Retain its
    // rendered value through the existing native SSR language binding.
    $ssrKeys = is_array($params['ssr_keys'] ?? null) ? $params['ssr_keys'] : [];
    $ssrBinding = static fn (string $key): string => in_array($key, $ssrKeys, true) ? ' data-lang-format="ssr"' : ' data-lang-format="text"';
    $title = $read($titleKey);
    $intro = $read($introKey);
    $content = is_string($params['{content}'] ?? null) ? $params['{content}'] : '';
    $aside = is_string($params['{aside}'] ?? null) ? $params['{aside}'] : '';
    $after = is_string($params['{after}'] ?? null) ? $params['{after}'] : '';
    $background = is_string($params['{background}'] ?? null) ? $params['{background}'] : '';
    if (!preg_match('/[^\s\x{200B}]/u', $title) || (trim($content) === '' && trim($aside) === '' && trim($after) === '')) {
        return '';
    }
    if (trim($content) === '') { $content = $aside; $aside = ''; }
    unset($params['{header-primary}']);
    $levels = resolve_header_levels($params, '{header-primary}', 2);
    $baseLevel = max(2, $levels['base']);
    $heading = 'h' . $baseLevel;
    // Slots confiables en rango natural: H3; el compositor escala descendientes.
    if ($baseLevel !== 2) {
        $shiftHeadings = static function (string $html) use ($baseLevel): string {
            if (trim($html) === '') return '';
            $document = new DOMDocument('1.0', 'UTF-8');
            $previous = libxml_use_internal_errors(true);
            try {
                $loaded = $document->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            } finally {
                libxml_clear_errors(); libxml_use_internal_errors($previous);
            }
            if (!$loaded) return '';
            $headings = iterator_to_array((new DOMXPath($document))->query('//h2|//h3|//h4|//h5|//h6'));
            foreach ($headings as $original) {
                $level = min(6, (int) substr($original->tagName, 1) + $baseLevel - 2);
                $replacement = $document->createElement('h' . $level);
                foreach ($original->attributes as $attribute) $replacement->setAttribute($attribute->name, $attribute->value);
                while ($original->firstChild !== null) $replacement->appendChild($original->firstChild);
                $original->parentNode->replaceChild($replacement, $original);
            }
            $result = '';
            foreach ($document->getElementsByTagName('body')->item(0)?->childNodes ?? [] as $node) $result .= $document->saveHTML($node);
            return $result;
        };
        $content = $shiftHeadings($content);
        $aside = $shiftHeadings($aside);
        $after = $shiftHeadings($after);
    }
    $id = is_string($params['id'] ?? null) ? $params['id'] : '';
    $id = preg_match('/^[a-z][a-z0-9-]{0,63}$/D', $id) === 1 ? $id : 'sectionEditorial01-' . $pad;
    $option = static fn (string $name, array $allowed, string $fallback): string => is_string($params[$name] ?? null) && in_array($params[$name], $allowed, true) ? $params[$name] : $fallback;
    $surface = $option('surface', ['plain', 'soft', 'dark', 'photo'], 'plain');
    if ($surface === 'photo' && trim($background) === '') $surface = 'dark';
    $edges = $option('edges', ['none', 'rise', 'fall'], 'none');
    $modifier = $params['modifier'] ?? '';
    $modifier = is_string($modifier) && preg_match('/^[a-z][a-z0-9-]{0,63}$/D', $modifier) === 1
        ? 'sectionEditorial01--' . $modifier : '';
    // Associate the native background editor with the image resource's own data-lang key.
    $backgroundEditor = '';
    if ($surface === 'photo' && filter_var($_ENV['DEV_MODE'] ?? false, FILTER_VALIDATE_BOOLEAN)
        && preg_match('/<img\b[^>]*\bdata-lang=(["\x27])([a-zA-Z][a-zA-Z0-9_]{0,159})\1/i', $background, $match) === 1) {
        $backgroundEditor = 'data-inline-background data-inline-background-target=".sectionEditorial01-background > img" data-inline-background-image-key="' . $escape($match[2]) . '"';
    }
    $split = trim($aside) !== '';
    return render('App/templates/_sectionEditorial01.html', [
        '{id}' => $escape($id),
        '{modifier}' => $modifier,
        '{editor-attributes}' => $backgroundEditor,
        '{language-ssr-attributes}' => ($params['reactive_language'] ?? false) === true ? ' data-language-ssr-region' : '',
        '{surface}' => $surface,
        '{edges}' => $edges,
        '{palette}' => $option('palette', ['brand', 'mono'], 'brand'),
        '{band}' => $edges === 'none' ? '' : '<div class="sectionEditorial01-band" aria-hidden="true"></div>',
        '{layout}' => $split ? 'split' : 'single',
        '{width}' => $option('width', ['standard', 'site', 'full'], 'standard'),
        '{heading-layout}' => $option('heading_layout', ['top', 'start', 'end'], 'top'),
        '{typography}' => $option('typography', ['standard', 'display', 'monumental'], 'standard'),
        '{panel}' => $option('panel', ['none', 'reading', 'framed'], 'none'),
        '{columns}' => $option('columns', ['editorial', 'equal', 'sidebar'], 'editorial'),
        '{aside-surface}' => $option('aside_surface', ['inherit', 'light'], 'inherit'),
        '{presentation}' => $option('presentation', ['editorial', 'banner'], 'editorial'),
        '{after-columns}' => $option('after_columns', ['one', 'two'], 'one'),
        '{after-width}' => $option('after_width', ['container', 'full'], 'container'),
        '{background}' => $surface === 'photo' ? '<div class="sectionEditorial01-background"'
            . (($params['background_media'] ?? null) === 'video' ? ' data-background-media="video"' : ' aria-hidden="true"')
            . '>' . $background . '</div>' : '',
        '{after}' => trim($after) === '' ? '' : '<div class="sectionEditorial01-after">' . $after . '</div>',
        '{heading}' => '<' . $heading . ' id="' . $escape($id) . '-title" data-lang="' . $titleKey . '"' . $ssrBinding($titleKey) . '>' . $escape($title) . '</' . $heading . '>',
        '{intro}' => trim($intro) === '' ? '' : '<p class="sectionEditorial01-intro" data-lang="' . $introKey . '"' . $ssrBinding($introKey) . '>' . $escape($intro) . '</p>',
        '{content}' => $content,
        '{aside}' => $split ? '<div class="sectionEditorial01-aside">' . $aside . '</div>' : '',
    ]);
}
