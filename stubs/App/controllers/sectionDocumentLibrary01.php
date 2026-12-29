<?php
/**
 * Copy: título de 2–14 palabras; introducción opcional de 15–90 palabras.
 * Grupos de 1–8 palabras, periodos de 1–8 y enlaces de 2–50 palabras.
 * Biblioteca documental genérica: no decide rutas, permisos ni almacenamiento.
 */
function controller_sectionDocumentLibrary01(int $i = 0, array $params = []): string
{
    $pad = sprintf('%02d', max(0, $i));
    $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $text = static function (string $key): string {
        $entry = $GLOBALS[$key] ?? null;
        return is_object($entry) && is_string($entry->text ?? null) ? $entry->text : '';
    };
    // The caller declares the real owner of injected data; never invent JSON bindings.
    $bindingFor = static function (array $item): ?array {
        $binding = $item['inline'] ?? null;
        if (!is_array($binding) || !is_string($binding['key'] ?? null)
            || preg_match('/\A[A-Za-z][A-Za-z0-9_]{0,180}\z/', $binding['key']) !== 1) return null;
        $provider = $binding['provider'] ?? '';
        if (!is_string($provider) || ($provider !== '' && preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/', $provider) !== 1)) return null;
        return ['key' => $binding['key'], 'provider' => $provider];
    };
    $inline = static function (array $item) use ($escape, $bindingFor): string {
        $binding = $bindingFor($item);
        if ($binding === null) return '';
        return ' data-lang="' . $escape($binding['key']) . '" data-lang-format="text" data-inline-provider="' . $escape($binding['provider']) . '"';
    };
    $localized = static function (array $item, string $field, string $property = 'text') use ($bindingFor): mixed {
        $binding = $bindingFor($item);
        if ($binding !== null && $binding['provider'] === '') {
            $entry = $GLOBALS[$binding['key']] ?? null;
            if (is_object($entry) && is_string($entry->{$property} ?? null)) return $entry->{$property};
        }
        return $item[$field] ?? null;
    };
    $headingKey = "sectionDocumentLibrary01_{$pad}_heading";
    $introKey = "sectionDocumentLibrary01_{$pad}_intro";
    // Los catálogos externos pueden aportar su propio encabezado, sin tomar
    // prestados el texto, la introducción o la clave editable de una demo.
    $customHeading = is_string($params['heading'] ?? null);
    $headingItem = ['inline' => $params['heading_inline'] ?? null, 'title' => $customHeading ? $params['heading'] : $text($headingKey)];
    $heading = $localized($headingItem, 'title');
    $groups = $params['groups'] ?? [];
    if (trim($heading) === '' || !is_array($groups) || $groups === []) return '';
    unset($params['{header-primary}']);
    $levels = resolve_header_levels($params, '{header-primary}', 2);
    $base = max(2, $levels['base']);
    $groupTag = 'h' . min(6, $base + 1);
    $periodTag = 'h' . min(6, $base + 2);
    $safeHref = static function (mixed $value): string {
        if (!is_string($value) || strlen($value) > 2048) return '';
        $href = trim($value);
        if ($href === '' || preg_match('/[\x00-\x20\x7f\\\\<>"`]|%0[ad]/i', $href) || str_starts_with($href, '//')) return '';
        if (str_starts_with($href, '/')) return preg_match('#(?:^|/)\.\.(?:/|$)#', $href) ? '' : $href;
        return parse_url($href, PHP_URL_SCHEME) === 'https' && filter_var($href, FILTER_VALIDATE_URL) !== false
            && parse_url($href, PHP_URL_USER) === null && parse_url($href, PHP_URL_PASS) === null ? $href : '';
    };
    $groupHtml = '';
    foreach (array_slice($groups, 0, 50) as $group) {
        if (is_array($group)) $group['title'] = $localized($group, 'title');
        if (!is_array($group) || !is_string($group['title'] ?? null) || trim($group['title']) === '') continue;
        $periods = '';
        foreach (array_slice(is_array($group['periods'] ?? null) ? $group['periods'] : [], 0, 24) as $period) {
            if (!is_array($period)) continue;
            $entries = '';
            foreach (array_slice(is_array($period['entries'] ?? null) ? $period['entries'] : [], 0, 100) as $entry) {
                if (!is_array($entry)) continue;
                $links = '';
                foreach (array_slice(is_array($entry['documents'] ?? null) ? $entry['documents'] : [], 0, 100) as $document) {
                    if (is_array($document)) {
                        $document['title'] = $localized($document, 'title');
                        $document['link_title'] = $localized($document, 'link_title', 'title');
                        $document['href'] = $localized($document, 'href', 'href');
                    }
                    if (!is_array($document) || !is_string($document['title'] ?? null) || trim($document['title']) === '') continue;
                    $href = $safeHref($document['href'] ?? null);
                    if ($href === '') continue;
                    if (isset($document['download_href'])) {
                        $download = $safeHref($document['download_href']);
                        $openLabel = $document['open_label'] ?? null;
                        $downloadLabel = $document['download_label'] ?? null;
                        if ($download === '' || !is_string($openLabel) || trim($openLabel) === ''
                            || !is_string($downloadLabel) || trim($downloadLabel) === '') continue;
                        $name = $escape($document['title']);
                        $meta = is_string($document['meta'] ?? null) ? trim($document['meta']) : '';
                        $viewer = ($document['pdf_viewer'] ?? false) === true && str_starts_with($href, '/')
                            ? ' data-family-pdf="' . $name . '"' : '';
                        $links .= '<li><span class="sectionDocumentLibrary01-name"' . $inline($document) . '>' . $name . '</span> '
                            . ($meta !== '' ? '<small class="sectionDocumentLibrary01-meta">' . $escape($meta) . '</small> ' : '')
                            . '<a class="sectionDocumentLibrary01-open" href="' . $escape($href) . '" target="_blank" rel="noopener noreferrer"'
                            . $viewer . ' aria-label="' . $escape($openLabel) . ' · ' . $name . '">' . $escape($openLabel) . '</a> '
                            . '<a class="sectionDocumentLibrary01-download" href="' . $escape($download) . '" download'
                            . ' aria-label="' . $escape($downloadLabel) . ' · ' . $name . '">' . $escape($downloadLabel) . '</a></li>';
                        continue;
                    }
                    $title = is_string($document['link_title'] ?? null) ? $document['link_title'] : $document['title'];
                    $links .= '<li><a' . $inline($document) . ' href="' . $escape($href) . '" title="' . $escape($title) . '">' . $escape($document['title']) . '</a></li>';
                }
                if ($links === '') continue;
                $dateValue = $localized($entry, 'date');
                $date = is_string($dateValue) ? trim(str_replace("\0", ' ', $dateValue)) : '';
                $dateHtml = '';
                if ($date !== '') {
                    $format = preg_match('/\A\d{4}\/\d{2}\/\d{2}\z/', $date) ? 'Y/m/d' : 'd/m/Y';
                    $dateTime = DateTimeImmutable::createFromFormat('!' . $format, $date);
                    // El editor y el cambio de idioma reemplazan el texto del nodo enlazado.
                    $dateHtml = $dateTime !== false && $dateTime->format($format) === $date
                        ? '<p class="sectionDocumentLibrary01-date"><time datetime="' . $dateTime->format('Y-m-d') . '"'
                            . $inline($entry) . '>' . $escape($date) . '</time></p>'
                        : '<p class="sectionDocumentLibrary01-date"' . $inline($entry) . '>' . $escape($date) . '</p>';
                }
                $entries .= '<div class="sectionDocumentLibrary01-entry">' . $dateHtml . '<ul>' . $links . '</ul></div>';
            }
            if ($entries === '') continue;
            $labelValue = $localized($period, 'label');
            $label = is_string($labelValue) ? trim($labelValue) : '';
            $periods .= '<div class="sectionDocumentLibrary01-period">'
                . ($label === '' ? '' : '<' . $periodTag . $inline($period) . '>' . $escape($label) . '</' . $periodTag . '>') . $entries . '</div>';
        }
        if ($periods === '') continue;
        $open = ($group['open'] ?? ($groupHtml === '')) === true;
        $groupHtml .= '<article class="sectionDocumentLibrary01-group"><details' . ($open ? ' open' : '') . '>'
            . '<summary><' . $groupTag . $inline($group) . '>' . $escape($group['title']) . '</' . $groupTag . '></summary>'
            . '<div class="sectionDocumentLibrary01-periods">' . $periods . '</div></details></article>';
    }
    if ($groupHtml === '') return '';
    $id = is_string($params['id'] ?? null) && preg_match('/\A[A-Za-z][A-Za-z0-9_-]*\z/', $params['id'])
        ? $params['id'] : 'document-library-' . $pad;
    $intro = $customHeading ? '' : $text($introKey);
    $headingBinding = $customHeading ? '' : ' data-lang="' . $headingKey . '" data-lang-format="text"';
    return render('App/templates/_sectionDocumentLibrary01.html', [
        '{id}' => $id, '{classVar}' => "sectionDocumentLibrary01_{$pad}_classVar",
        '{language-ssr-attributes}' => ($params['reactive_language'] ?? false) === true ? ' data-language-ssr-region' : '',
        '{heading}' => '<h' . $base . ' id="' . $id . '-heading"'
            . ($inline($headingItem) ?: $headingBinding)
            . '>' . $escape($heading) . '</h' . $base . '>',
        '{intro}' => trim($intro) === '' ? '' : '<p class="sectionDocumentLibrary01-intro" data-lang="' . $introKey . '" data-lang-format="text">' . $escape($intro) . '</p>',
        '{groups}' => $groupHtml,
    ]);
}
