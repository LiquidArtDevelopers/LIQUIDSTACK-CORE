<?php
declare(strict_types=1);

/**
 * Galería de 1 a 3 marcos. Cada elemento es un perfil o una publicación pública.
 * Título por elemento de 2 a 8 palabras y aviso de consentimiento de 10 a 25.
 * El origen de los enlaces es items_data. Los títulos se editan por posición.
 * Si la vista tiene un aviso común, puede suprimir este con show_consent=false.
 * Acepta exclusivamente enlaces oficiales. El título de cada marco describe la
 * publicación o el perfil en el idioma de la página. Sin HTML de terceros en SSR.
 */
function controller_moduleInstagram01(int $i = 0, array $params = []): string
{
    $pad = sprintf('%02d', max(0, $i));
    $prefix = "moduleInstagram01_{$pad}";
    $cards = '';
    $seen = [];
    $items = $params['items_data'] ?? [];
    $limit = min(3, max(0, (int) ($params['items'] ?? 3)));
    if (!$limit || !is_array($items)) {
        return '';
    }
    $copy = static function (string $key, string $fallback = ''): string {
        $text = $GLOBALS[$key]->text ?? '';
        $text = is_string($text) ? trim($text) : '';
        return htmlspecialchars($text !== '' ? $text : $fallback, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };
    foreach ($items as $item) {
        $url = is_array($item) ? ($item['permalink'] ?? null) : null;
        if (!is_string($url) || !preg_match(
            '~\Ahttps://(?:www\.)?instagram\.com/((?:p|reel)/[A-Za-z0-9_-]{5,32}|[a-zA-Z0-9_][a-zA-Z0-9_.]{0,29})/?\z~D',
            $url,
            $matches
        )) {
            continue;
        }
        $path = $matches[1];
        if (!str_contains($path, '/')) {
            if (str_ends_with($path, '.') || str_contains($path, '..')) {
                continue;
            }
            $path = strtolower($path);
        }
        $index = count($seen);
        $identity = str_contains($path, '/') ? 'post:' . basename($path) : 'profile:' . $path;
        if (isset($seen[$identity]) || in_array(strtolower($path), ['explore', 'accounts', 'direct', 'p', 'reel', 'reels', 'stories'], true)) {
            continue;
        }
        $seen[$identity] = true;
        $key = $prefix . '_' . chr(97 + $index) . '_title';
        $cards .= render('App/templates/_moduleInstagram01Item.html', [
            '{path}' => $path,
            '{kind}' => str_contains($path, '/') ? 'post' : 'profile',
            '{title-key}' => $key,
            '{title}' => $copy($key, 'Instagram ' . ($index + 1)),
        ]);
        if (count($seen) === $limit) {
            break;
        }
    }

    if ($cards === '') {
        return '';
    }

    $notice = '';
    if (($params['show_consent'] ?? true) && $copy($prefix . '_consent') !== '') {
        $notice = render('App/templates/_moduleInstagram01Consent.html', [
            '{notice-key}' => $prefix . '_consent',
            '{notice}' => $copy($prefix . '_consent'),
            '{action-key}' => $prefix . '_action',
            '{action}' => $copy($prefix . '_action', 'CookieLAD'),
        ]);
    }
    return $notice . render('App/templates/_moduleInstagram01.html', [
        '{classVar}' => $prefix . '_classVar', '{items}' => $cards,
    ]);
}
