<?php
/**
 * Copy: títulos de 2–8 palabras, introducciones de 15–65 palabras.
 * Contactos y enlaces de 1–15 palabras; patrocinadores con ALT de 1–10 palabras.
 * Compositor neutro para un footer exterior; sponsors 0–26, grupos 0–6 y enlaces 0–26.
 */
function controller_footerClub01(int $i = 0, array $params = []): string
{
    $pad = sprintf('%02d', max(0, $i));
    $prefix = 'footerClub01_' . $pad;
    $dev = filter_var($_ENV['DEV_MODE'] ?? getenv('DEV_MODE') ?? false, FILTER_VALIDATE_BOOLEAN);
    $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $read = static function (string $key, string $field = 'text'): string {
        $entry = $GLOBALS[$key] ?? null;
        return is_object($entry) && is_scalar($entry->{$field} ?? null) ? (string) $entry->{$field} : '';
    };
    $limit = static fn (string $key, int $default, int $maximum): int => is_int($params[$key] ?? null)
        ? max(0, min($maximum, $params[$key])) : $default;
    $safeHref = static function (string $value, bool $asset = false): string {
        if ($value === '' || preg_match('/[\x00-\x20\x7f\\\\<>"`]|%0[ad]/i', $value) || str_starts_with($value, '//')) return '';
        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
        if ($scheme !== '') {
            if (!$asset && $scheme === 'tel') return preg_match('/^tel:\+?[0-9][0-9().-]{5,24}$/D', $value) ? $value : '';
            if (!$asset && $scheme === 'mailto') return filter_var(substr($value, 7), FILTER_VALIDATE_EMAIL) ? $value : '';
            return in_array($scheme, ['http', 'https'], true) && filter_var($value, FILTER_VALIDATE_URL)
                && parse_url($value, PHP_URL_USER) === null && parse_url($value, PHP_URL_PASS) === null ? $value : '';
        }
        if (!$asset) return str_starts_with($value, '/') || preg_match('/^#[A-Za-z][A-Za-z0-9_-]*$/D', $value)
            ? resolve_localized_href($value, ['include_lang' => false]) : '';
        if (preg_match('#(?:^|/)\.\.(?:/|$)#', $value)) return '';
        return rtrim((string) ($_ENV['RAIZ'] ?? ''), '/') . '/' . ltrim($value, '/');
    };
    $navigationImage = static function (string $key) use ($read, $safeHref, $escape): string {
        $source = $safeHref($read($key, 'src'), true);
        if ($source === '' || !preg_match('/\.(?:avif|webp|png|jpe?g|gif|svg)$/i', (string) parse_url($source, PHP_URL_PATH))) return '';
        $candidates = [];
        for ($candidate = 1; $candidate <= 5; $candidate++) {
            $value = $GLOBALS[$key . '_srcset' . sprintf('%02d', $candidate)] ?? '';
            if (is_object($value)) $value = $value->text ?? '';
            if (!is_string($value) || !preg_match('/^(\S+)\s+([1-9][0-9]{0,4})w$/D', trim($value), $parts)) continue;
            $url = $safeHref($parts[1], true); $width = (int) $parts[2];
            if ($url !== '' && $width <= 20000 && preg_match('/\.(?:avif|webp|png|jpe?g|gif|svg)$/i', (string) parse_url($url, PHP_URL_PATH))) $candidates[$width] = $url . ' ' . $width . 'w';
        }
        ksort($candidates);
        $editorMeta = filter_var($_ENV['DEV_MODE'] ?? getenv('DEV_MODE') ?? false, FILTER_VALIDATE_BOOLEAN)
            ? ' data-inline-field-meta="' . $escape(json_encode(['alt' => [
                'readOnly' => true, 'helpText' => 'Pictograma decorativo: su ALT permanece vacío.',
            ], 'title' => [
                'readOnly' => true, 'helpText' => 'Pictograma decorativo: el nombre accesible pertenece al enlace; no usa tooltip.',
            ]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '"' : '';
        return '<img class="footerClub01-nav-icon" data-lang-format="text" data-lang="' . $key . '" src="' . $escape($source) . '" alt="" aria-hidden="true" width="40" height="40" loading="lazy" decoding="async"' . $editorMeta
            . ($candidates === [] ? '' : ' srcset="' . $escape(implode(', ', $candidates)) . '" sizes="40px"') . '>';
    };
    $anchor = static function (string $key, bool $allowPlain = true, ?string $imageKey = null) use ($read, $safeHref, $escape, $navigationImage): string {
        $text = $read($key); if (trim($text) === '') return '';
        $href = $safeHref($read($key, 'href'));
        $image = $imageKey === null ? '' : $navigationImage($imageKey);
        // Keep image and text bindings separate during a reactive locale change.
        $label = $image . '<span class="footerClub01-nav-text" data-lang-format="text" data-lang="' . $key . '">' . $escape($text) . '</span>';
        if ($href === '') return $allowPlain ? '<span' . ($image === '' ? '' : ' class="footerClub01-nav-link--icon"') . '>' . $label . '</span>' : '';
        $title = $read($key, 'title');
        $target = $read($key, 'target') === '_blank' && !str_starts_with($href, 'mailto:') && !str_starts_with($href, 'tel:') ? ' target="_blank" rel="noopener noreferrer"' : '';
        return '<a' . ($image === '' ? '' : ' class="footerClub01-nav-link--icon"') . ' data-lang-format="text" data-lang="' . $key . '" href="' . $escape($href) . '"'
            . ($title === '' ? '' : ' title="' . $escape($title) . '"') . $target . '>' . $label . '</a>';
    };
    $sponsors = '';
    for ($index = 0; $index < $limit('items', 7, 26); $index++) {
        $key = $prefix . '_sponsor_' . chr(97 + $index) . '_img';
        $image = $GLOBALS[$key] ?? null;
        if (!is_object($image)) continue;
        $src = $safeHref($read($key, 'src'), true); if ($src === '') continue;
        $width = max(1, min(20000, (int) ($image->width ?? 320)));
        $height = max(1, min(20000, (int) ($image->height ?? 160)));
        $candidates = [];
        for ($candidate = 1; $candidate <= 5; $candidate++) {
            $value = $GLOBALS[$key . '_srcset' . sprintf('%02d', $candidate)] ?? '';
            if (is_object($value)) $value = $value->text ?? '';
            if (!is_string($value) || !preg_match('/^(\S+)\s+([1-9][0-9]{0,4})w$/D', trim($value), $parts)) continue;
            $url = $safeHref($parts[1], true); $candidateWidth = (int) $parts[2];
            if ($url !== '' && $candidateWidth <= 20000) $candidates[$candidateWidth] = $url . ' ' . $candidateWidth . 'w';
        }
        ksort($candidates);
        $img = '<img data-lang-format="text" data-lang="' . $key . '" src="' . $escape($src) . '" alt="' . $escape($read($key, 'alt')) . '" title="' . $escape($read($key, 'title')) . '" width="' . $width . '" height="' . $height . '" loading="lazy" decoding="async"'
            . ($candidates === [] ? '' : ' srcset="' . $escape(implode(', ', $candidates)) . '" sizes="(min-width: 800px) 220px, 45vw"') . '>';
        $linkKey = $prefix . '_sponsor_' . chr(97 + $index) . '_link';
        $href = $safeHref($read($linkKey, 'href'));
        $sponsors .= '<li>' . ($href === '' ? '<div>' . $img . '</div>' : '<a data-lang-format="text" data-lang="' . $linkKey . '" href="' . $escape($href) . '">' . $img . '</a>') . '</li>';
    }
    $sponsorTitleKey = $prefix . '_sponsors_title'; $sponsorTitle = $read($sponsorTitleKey);
    $sponsorIntroKey = $prefix . '_sponsors_intro'; $sponsorIntro = $read($sponsorIntroKey);
    $sponsorId = $prefix . '-sponsors';
    $sponsorContent = is_string($params['{sponsors-content}'] ?? null) ? trim($params['{sponsors-content}']) : '';
    $sponsorSection = ($sponsors === '' && $sponsorContent === '') || trim($sponsorTitle) === '' ? '' : '<section class="footerClub01-sponsors" aria-labelledby="' . $sponsorId . '"><div class="footerClub01-inner"><h2 id="' . $sponsorId . '" data-lang-format="text" data-lang="' . $sponsorTitleKey . '">' . $escape($sponsorTitle) . '</h2>'
        . ($sponsorIntro === '' ? '' : '<p data-lang-format="text" data-lang="' . $sponsorIntroKey . '">' . $escape($sponsorIntro) . '</p>') . '</div>' . ($sponsorContent === '' ? '<div class="footerClub01-inner"><ul class="footerClub01-logos" role="list">' . $sponsors . '</ul></div>' : $sponsorContent) . '</section>';
    $contactForm = is_string($params['{contact-form}'] ?? null) ? $params['{contact-form}'] : '';
    $contactDetails = '';
    for ($index = 0; $index < $limit('contact_items', 2, 6); $index++) $contactDetails .= $anchor($prefix . '_contact_' . chr(97 + $index) . '_link');
    $contactDetails .= $anchor($prefix . '_contact_email_link');
    $addressKey = $prefix . '_contact_address_link';
    $address = $anchor($addressKey);
    $contactDetails .= $address;
    $contactAddress = $contactDetails === '' ? '' : '<address class="footerClub01-details">' . $contactDetails . '</address>';
    $contactLayout = '<div class="footerClub01-contact-layout">'
        . (trim($contactForm) === '' ? '' : '<div class="footerClub01-form">' . $contactForm . '</div>') . $contactAddress . '</div>';
    if (($params['contact_layout'] ?? '') === 'artForm01') {
        $logoKey = $prefix . '_contact_logo_img';
        $logoSrc = $safeHref($read($logoKey, 'src'), true);
        $contactLogo = $logoSrc === '' ? '' : '<img class="footerClub01-contact-logo" data-lang-format="text" data-lang="' . $logoKey . '" src="' . $escape($logoSrc) . '" alt="' . $escape($read($logoKey, 'alt')) . '" title="' . $escape($read($logoKey, 'title')) . '" width="500" height="202" loading="lazy" decoding="async">';
        $mapKey = $prefix . '_contact_map';
        $mapSrc = $safeHref($read($mapKey, 'src'));
        $mapTitle = trim($read($mapKey, 'title'));
        $contactMap = !str_starts_with($mapSrc, 'https://') || $mapTitle === '' ? '' : '<iframe class="footerClub01-map" data-lang-format="text" data-lang="' . $mapKey . '" src="' . $escape($mapSrc) . '" title="' . $escape($mapTitle) . '" width="640" height="420" loading="lazy" referrerpolicy="no-referrer"></iframe>';
        if ($dev && is_object($GLOBALS[$mapKey] ?? null)) {
            $mapEditorLabel = trim($read('moduleMap01_00_editor'));
            if ($contactMap === '') $contactMap = '<span hidden data-lang-format="text" data-lang="' . $mapKey . '"></span>';
            $contactMap = '<div class="footerClub01-map-editor" data-inline-group>' . $contactMap
                . '<button type="button" class="footerClub01-editor-handle">'
                . $escape($mapEditorLabel !== '' ? $mapEditorLabel : 'Editar mapa · Ctrl + doble clic') . '</button></div>';
        }
        $contactLayout = controller('artForm01', $i, [
            '{form-slot}' => $contactForm,
            '{details-slot}' => '<div class="footerClub01-visit">' . $contactLogo . $contactAddress . $contactMap . '</div>',
        ]);
    }
    $contactTitleKey = $prefix . '_contact_title'; $contactTitle = $read($contactTitleKey);
    $contactIntroKey = $prefix . '_contact_intro'; $contactIntro = $read($contactIntroKey);
    $contactId = is_string($params['contact_id'] ?? null) && preg_match('/^[a-z][a-z0-9-]{0,63}$/D', $params['contact_id'])
        ? $params['contact_id'] : ($i === 0 ? 'contacto' : $prefix . '-contact');
    $contactSection = trim($contactTitle) === '' || (trim($contactForm) === '' && $contactDetails === '') ? ''
        : '<section class="footerClub01-contact" id="' . $escape($contactId) . '" aria-labelledby="' . $escape($contactId) . '-title"><div class="footerClub01-inner"><h2 id="' . $escape($contactId) . '-title" data-lang-format="text" data-lang="' . $contactTitleKey . '">' . $escape($contactTitle) . '</h2>'
            . ($contactIntro === '' ? '' : '<p class="footerClub01-intro" data-lang-format="text" data-lang="' . $contactIntroKey . '">' . $escape($contactIntro) . '</p>')
            . $contactLayout . '</div></section>';
    $navigation = is_string($params['{navigation}'] ?? null) ? $params['{navigation}'] : '';
    if (trim($navigation) === '') {
        $groups = '';
        for ($group = 0; $group < $limit('nav_groups', 5, 6); $group++) {
            $base = $prefix . '_nav_' . chr(97 + $group);
            $title = $read($base . '_title'); if (trim($title) === '') continue;
            $items = '';
            for ($item = 0; $item < $limit('nav_items', 12, 26); $item++) {
                $itemBase = $base . '_' . chr(97 + $item);
                $link = $anchor($itemBase . '_link', true, $itemBase . '_img');
                if ($link !== '') $items .= '<li>' . $link . '</li>';
            }
            if ($items === '') continue;
            $groups .= '<div class="footerClub01-nav-group"><h2 data-lang-format="text" data-lang="' . $base . '_title">' . $escape($title) . '</h2><ul role="list">' . $items . '</ul></div>';
        }
        $navigation = $groups === '' ? '' : '<div class="footerClub01-nav-grid">' . $groups . '</div>';
    }
    // The attribute binding must read the same source used by the editor/i18n.
    // Keep the first catalog's label as a fallback for existing consumers.
    $navLabel = $read($prefix . '_navigation_aria', 'ariaLabel');
    if (trim($navLabel) === '') $navLabel = $read($prefix . '_navigation_label');
    $navigationSection = trim($navigation) === '' ? '' : '<nav class="footerClub01-navigation" data-lang-format="text" data-lang="' . $prefix . '_navigation_aria" aria-label="' . $escape($navLabel) . '"><div class="footerClub01-inner">' . $navigation . '</div></nav>';
    $legal = '';
    for ($index = 0; $index < $limit('legal_items', 0, 6); $index++) $legal .= $anchor($prefix . '_legal_' . chr(97 + $index) . '_link', false);
    $rights = $read($prefix . '_copyright'); $credit = $read($prefix . '_credit');
    $developerKey = $prefix . '_developer_link';
    $developerHref = $safeHref($read($developerKey, 'href'));
    $developerLogoKey = $prefix . '_developer_logo_img';
    $developerLogoSrc = $safeHref($read($developerLogoKey, 'src'), true);
    $developer = $credit === '' ? '' : '<p data-lang-format="text" data-lang="' . $prefix . '_credit">' . $escape($credit) . '</p>';
    if ($developerHref !== '' && $developerLogoSrc !== '') {
        $developer = '<a class="footerClub01-developer" data-lang-format="text" data-lang="' . $developerKey . '" href="' . $escape($developerHref) . '" target="_blank" rel="noopener noreferrer"><img data-lang-format="text" data-lang="' . $developerLogoKey . '" src="' . $escape($developerLogoSrc) . '" alt="' . $escape($read($developerLogoKey, 'alt')) . '" title="' . $escape($read($developerLogoKey, 'title')) . '" width="713" height="713" loading="lazy" decoding="async"><span data-lang-format="text" data-lang="' . $prefix . '_credit">' . $escape($credit) . '</span></a>';
    }
    $credits = $rights === '' && $credit === '' && $legal === '' ? '' : '<div class="footerClub01-credits"><div class="footerClub01-inner">'
        . ($legal === '' ? '' : '<div class="footerClub01-legal">' . $legal . '</div>')
        . ($rights === '' ? '' : '<p data-lang-format="text" data-lang="' . $prefix . '_copyright">' . $escape($rights) . '</p>')
        . $developer . '</div></div>';
    if ($sponsorSection === '' && $contactSection === '' && $navigationSection === '' && $credits === '') return '';
    return render('App/templates/_footerClub01.html', [
        '{sponsors}' => $sponsorSection, '{contact}' => $contactSection,
        '{navigation}' => $navigationSection, '{credits}' => $credits,
    ]);
}
