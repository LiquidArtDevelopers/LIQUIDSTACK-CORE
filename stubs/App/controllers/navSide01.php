<?php
declare(strict_types=1);

/**
 * Side navigation. Open/close labels: 1–22 characters. Links: 1–48 characters.
 * Up to 26 links. Only {top} and {footer} accept trusted server-rendered HTML.
 */
function controller_navSide01(int $i = 0, array $params = []): string
{
    $pad = sprintf('%02d', max(0, $i));
    $prefix = "navSide01_{$pad}_";
    $read = static function (string $key, string $field = 'text'): string {
        $entry = $GLOBALS[$key] ?? null;
        return is_object($entry) && is_string($entry->{$field} ?? null) ? trim($entry->{$field}) : '';
    };
    $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $valid = static function (string $href): bool {
        if ($href === '' || preg_match('/[\x00-\x20\x7f\\\\<>"`]|%0[ad]/i', $href) || str_starts_with($href, '//')) {
            return false;
        }
        return str_starts_with($href, '/') || preg_match('/^#[A-Za-z][\w-]*$/D', $href)
            || (preg_match('~^https?://~i', $href) && filter_var($href, FILTER_VALIDATE_URL)
                && parse_url($href, PHP_URL_USER) === null);
    };
    $open = $read($prefix . 'open');
    $close = $read($prefix . 'close');
    if ($open === '' || $close === '') {
        return '';
    }
    $links = '';
    $count = min(26, max(0, (int)($params['items'] ?? 5)));
    for ($index = 0; $index < $count; $index++) {
        $letter = chr(97 + $index);
        $key = "{$prefix}{$letter}_link";
        $text = $read($key);
        $href = $read($key, 'href');
        if ($text === '' || !$valid($href)) {
            continue;
        }
        $href = resolve_localized_href($href, ['absolute' => false, 'include_lang' => false]);
        $title = $read($key, 'title');
        $links .= '<li><a data-lang="' . $key . '" data-lang-format="text" href="' . $escape($href) . '"'
            . ($title === '' ? '' : ' title="' . $escape($title) . '"')
            . (($params['active'] ?? null) === $index ? ' aria-current="page"' : '') . '>'
            . $escape($text) . '</a></li>';
    }
    if ($links === '') {
        return '';
    }

    $modifier = $params['modifier'] ?? '';
    return render('App/templates/_navSide01.html', [
        '{modifier}' => is_string($modifier) && preg_match('/^[a-zA-Z][\w-]*$/D', $modifier) ? $modifier : '',
        '{panel-id}' => "navSide01-{$pad}",
        '{open-key}' => $prefix . 'open',
        '{open}' => $escape($open),
        '{close-key}' => $prefix . 'close',
        '{close}' => $escape($close),
        '{links}' => $links,
        '{top}' => is_string($params['{top}'] ?? null) ? $params['{top}'] : '',
        '{footer}' => is_string($params['{footer}'] ?? null) ? $params['{footer}'] : '',
    ]);
}
