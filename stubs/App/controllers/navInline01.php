<?php
declare(strict_types=1);

/**
 * Horizontal navigation with an optional trusted server-rendered actions slot.
 * Use 2–7 brief links. Bind text, title and destination to the same entry.
 */
function controller_navInline01(int $i = 0, array $params = []): string
{
    $prefix = sprintf('navInline01_%02d', max(0, $i));
    $read = static function (string $key, string $field = 'text'): string {
        $item = $GLOBALS[$key] ?? null;
        return is_object($item) && is_string($item->{$field} ?? null) ? trim($item->{$field}) : '';
    };
    $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $url = static function (string $value, bool $isImage = false): string {
        if ($value === '' || preg_match('/[\x00-\x20\x7f\\\\<>"`]|%0[ad]/i', $value) || str_starts_with($value, '//')) return '';
        if (str_starts_with($value, '/')) return $value;
        if (!$isImage && preg_match('/^#[A-Za-z][\w-]*$/D', $value)) return $value;
        return preg_match('~^https?://~i', $value) && filter_var($value, FILTER_VALIDATE_URL)
            && parse_url($value, PHP_URL_USER) === null ? $value : '';
    };
    $modifier = is_string($params['modifier'] ?? null) && preg_match('/^[a-zA-Z][\w-]*$/D', $params['modifier']) ? $params['modifier'] : '';
    $count = min(26, max(0, (int)($params['items'] ?? 4)));
    $active = $params['active'] ?? null;
    $links = '';
    for ($index = 0; $index < $count; $index++) {
        $key = $prefix . '_' . chr(97 + $index) . '_link';
        $text = $read($key);
        $href = $url($read($key, 'href'));
        if ($text === '' || $href === '') continue;
        $title = $read($key, 'title');
        $links .= '<li><a data-lang="' . $key . '" data-lang-format="text" href="' . $escape($href) . '"'
            . ($title === '' ? '' : ' title="' . $escape($title) . '"')
            . ($index === $active ? ' aria-current="page"' : '') . '>' . $escape($text) . '</a></li>';
    }
    if ($links === '') return '';
    $brand = '';
    $img = $prefix . '_brand_img';
    $home = $prefix . '_brand_link';
    $src = $url($read($img, 'src'), true);
    $href = $url($read($home, 'href'));
    if ($href !== '' && $src !== '' && $read($img, 'alt') !== '') {
        $brand = '<a data-lang="' . $home . '" data-lang-format="text" href="' . $escape($href) . '" title="'
            . $escape($read($home, 'title')) . '"><img data-lang="' . $img . '" src="' . $escape($src)
            . '" alt="' . $escape($read($img, 'alt')) . '" width="' . max(1, (int)($GLOBALS[$img]->width ?? 120))
            . '" height="' . max(1, (int)($GLOBALS[$img]->height ?? 54)) . '"></a>';
    }
    return render('App/templates/_navInline01.html', [
        '{list-id}' => $prefix . '-links', '{modifier}' => $modifier,
        '{label-key}' => $prefix . '_aria', '{label}' => $escape($read($prefix . '_aria', 'ariaLabel')),
        '{toggle-key}' => $prefix . '_toggle', '{toggle}' => $escape($read($prefix . '_toggle', 'ariaLabel')),
        '{brand}' => $brand, '{links}' => $links,
        '{actions}' => is_string($params['{actions}'] ?? null) ? $params['{actions}'] : '',
    ]);
}
