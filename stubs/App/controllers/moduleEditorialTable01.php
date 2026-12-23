<?php
/**
 * One editorial table, preserving up to 200 rows and 16 logical columns.
 * Required: meaningful caption, thead with TH cells, and non-empty tbody.
 * Rowspan/colspan must form a complete rectangular grid in each row group.
 * Copy and safe links only: no active markup, styles, scripts or form controls.
 */
function controller_moduleEditorialTable01(int $i = 0, array $params = []): string
{
    $pad = sprintf('%02d', max(0, $i));
    $key = 'moduleEditorialTable01_' . $pad . '_table';
    $value = $GLOBALS[$key] ?? null;
    $source = is_object($value) && is_string($value->text ?? null) ? $value->text : '';
    if (trim($source) === '' || strlen($source) > 1000000) return '';
    $document = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    try {
        $loaded = $document->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><html><body>' . $source . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
    if (!$loaded || $document->getElementsByTagName('table')->length !== 1) return '';
    $table = $document->getElementsByTagName('table')->item(0);
    if (!$table instanceof DOMElement || $table->parentNode?->nodeName !== 'body') return '';
    $escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeHref = static function (string $href): string {
        $href = trim($href);
        if ($href === '' || preg_match('/[\x00-\x20\x7f\\\\<>"`]|%0[ad]/i', $href) || str_starts_with($href, '//')) return '';
        $scheme = strtolower((string) parse_url($href, PHP_URL_SCHEME));
        if ($scheme === '' && str_starts_with($href, '/')) return resolve_localized_href($href, ['include_lang' => false]);
        if ($scheme === '' && preg_match('/^#[A-Za-z][A-Za-z0-9_.:-]*$/D', $href)) return $href;
        if ($scheme === 'mailto') return filter_var(substr($href, 7), FILTER_VALIDATE_EMAIL) ? $href : '';
        if ($scheme === 'tel') return preg_match('/^\+?[0-9][0-9 .()-]{4,24}$/D', substr($href, 4)) ? $href : '';
        return in_array($scheme, ['https', 'http'], true) && filter_var($href, FILTER_VALIDATE_URL)
            && parse_url($href, PHP_URL_USER) === null && parse_url($href, PHP_URL_PASS) === null ? $href : '';
    };
    $inline = static function (DOMNode $node) use (&$inline, $escape, $safeHref): string {
        if ($node instanceof DOMText) return $escape($node->textContent);
        if (!$node instanceof DOMElement) return '';
        $tag = strtolower($node->tagName);
        if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'select', 'textarea', 'button', 'svg', 'math', 'template', 'noscript', 'audio', 'video', 'img', 'link', 'meta', 'base'], true)) return '';
        if ($tag === 'br') return '<br>';
        $children = '';
        foreach ($node->childNodes as $child) $children .= $inline($child);
        if ($tag !== 'a') return $children;
        $href = $safeHref($node->getAttribute('href'));
        return $href === '' ? $children : '<a href="' . $escape($href) . '">' . $children . '</a>';
    };
    $content = static function (DOMNode $node) use ($inline): string {
        $html = '';
        foreach ($node->childNodes as $child) $html .= $inline($child);
        return $html;
    };
    $hasCopy = static fn (string $html): bool => preg_match('/[^\s\x{200B}]/u', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')) === 1;
    $groups = []; $caption = null;
    foreach ($table->childNodes as $node) {
        if (!$node instanceof DOMElement) continue;
        $tag = strtolower($node->tagName);
        if ($tag === 'caption') { if ($caption !== null) return ''; $caption = $node; }
        elseif (in_array($tag, ['thead', 'tbody', 'tfoot'], true)) { if (isset($groups[$tag])) return ''; $groups[$tag] = $node; }
        elseif (!in_array($tag, ['colgroup', 'script', 'style'], true)) return '';
    }
    if (!$caption instanceof DOMElement || trim($caption->textContent) === '' || !isset($groups['thead'], $groups['tbody'])) return '';
    $captionHtml = $content($caption);
    if (!$hasCopy($captionHtml)) return '';
    $captionId = 'moduleEditorialTable01-' . $pad . '-caption';
    $html = '<table><caption id="' . $captionId . '">' . $captionHtml . '</caption>';
    $totalRows = 0; $columns = null; $hasBodyCopy = false;
    foreach (['thead', 'tbody', 'tfoot'] as $groupTag) {
        if (!isset($groups[$groupTag])) continue;
        $rows = [];
        foreach ($groups[$groupTag]->childNodes as $row) {
            if (!$row instanceof DOMElement) continue;
            if (strtolower($row->tagName) !== 'tr') return '';
            $rows[] = $row;
        }
        if ($rows === []) return '';
        $totalRows += count($rows);
        if ($totalRows > 200) return '';
        $grid = []; $groupHtml = '<' . $groupTag . '>';
        foreach ($rows as $rowIndex => $row) {
            $cells = [];
            foreach ($row->childNodes as $cell) if ($cell instanceof DOMElement) {
                $cellTag = strtolower($cell->tagName);
                if (!in_array($cellTag, ['th', 'td'], true) || ($groupTag === 'thead' && $cellTag !== 'th')) return '';
                $cells[] = $cell;
            }
            if ($cells === [] && empty($grid[$rowIndex])) return '';
            $column = 0; $groupHtml .= '<tr>';
            foreach ($cells as $cell) {
                while (isset($grid[$rowIndex][$column])) $column++;
                $spans = [];
                foreach (['colspan' => 16, 'rowspan' => 200] as $attribute => $maximum) {
                    $raw = $cell->hasAttribute($attribute) ? $cell->getAttribute($attribute) : '1';
                    if (!preg_match('/^[1-9][0-9]{0,2}$/D', $raw) || (int) $raw > $maximum) return '';
                    $spans[$attribute] = (int) $raw;
                }
                if ($column + $spans['colspan'] > 16 || $rowIndex + $spans['rowspan'] > count($rows)) return '';
                for ($r = $rowIndex; $r < $rowIndex + $spans['rowspan']; $r++) for ($c = $column; $c < $column + $spans['colspan']; $c++) {
                    if (isset($grid[$r][$c])) return '';
                    $grid[$r][$c] = true;
                }
                $cellTag = strtolower($cell->tagName); $attributes = '';
                foreach ($spans as $attribute => $span) if ($span > 1) $attributes .= ' ' . $attribute . '="' . $span . '"';
                if ($cellTag === 'th') {
                    $scope = $cell->getAttribute('scope');
                    if (!in_array($scope, ['col', 'row', 'colgroup', 'rowgroup'], true)) $scope = $groupTag === 'thead' ? 'col' : 'row';
                    $attributes .= ' scope="' . $scope . '"';
                }
                $cellHtml = $content($cell);
                if ($groupTag === 'tbody' && $hasCopy($cellHtml)) $hasBodyCopy = true;
                $groupHtml .= '<' . $cellTag . $attributes . '>' . $cellHtml . '</' . $cellTag . '>';
                $column += $spans['colspan'];
            }
            $logicalColumns = count($grid[$rowIndex] ?? []);
            if ($columns === null) $columns = $logicalColumns;
            if ($logicalColumns !== $columns) return '';
            $groupHtml .= '</tr>';
        }
        $html .= $groupHtml . '</' . $groupTag . '>';
    }
    if ($columns === null || $columns === 0 || !$hasBodyCopy) return '';
    $html .= '</table>';
    $dev = filter_var($_ENV['DEV_MODE'] ?? getenv('DEV_MODE') ?? false, FILTER_VALIDATE_BOOLEAN);
    $editor = $dev ? ' data-inline-field-meta="' . $escape(json_encode([
        'text' => ['richTextActions' => ['br']],
    ], JSON_UNESCAPED_SLASHES)) . '"' : '';
    return render('App/templates/_moduleEditorialTable01.html', ['{key}' => $key, '{caption-id}' => $captionId, '{table}' => $html, '{editor-attributes}' => $editor]);
}
