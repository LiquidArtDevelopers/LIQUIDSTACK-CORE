<?php
/**
 * Copy: encabezado de 2–8 palabras; nombres 1–8 palabras y función 0–10.
 * Colección de 0–26 contactos, H3 natural y nombres H4 relativos.
 */
function controller_moduleContacts01(int $i = 0, array $params = []): string
{
    $pad = sprintf('%02d', max(0, $i));
    $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $read = static function (string $key): string {
        $value = $GLOBALS[$key] ?? null;
        $text = is_object($value) ? ($value->text ?? '') : '';
        return is_scalar($text) ? (string) $text : '';
    };
    $runtime = array_key_exists('items_data', $params);
    $source = $runtime && is_array($params['items_data']) ? array_values($params['items_data']) : [];
    $count = $runtime
        ? min(26, count($source))
        : max(0, min(26, (int) ($params['items'] ?? 2)));
    unset($params['{header-primary}']);
    $levels = resolve_header_levels($params, '{header-primary}', 3);
    $titleKey = "moduleContacts01_{$pad}_title";
    $titleOverride = $runtime && is_string($params['title'] ?? null);
    $title = $titleOverride ? $params['title'] : $read($titleKey);
    $heading = 'h' . $levels['base'];
    $nameTag = trim($title) === '' ? $heading : 'h' . $levels['child'];
    $items = '';
    for ($index = 0; $index < $count; $index++) {
        $key = "moduleContacts01_{$pad}_" . chr(97 + $index);
        $item = $runtime ? ($source[$index] ?? []) : [];
        if ($runtime && !is_array($item)) { continue; }
        $get = static fn (string $field): string => $runtime ? (is_scalar($item[$field] ?? null) ? (string) $item[$field] : '') : $read($key . '_' . $field);
        $name = $get('name');
        if (trim($name) === '') { continue; }
        $dl = static fn (string $field): string => $runtime ? '' : ' data-lang-format="text" data-lang="' . $key . '_' . $field . '"';
        $role = $get('role');
        $phone = $get('phone');
        $phoneDigits = preg_replace('/[^0-9+]/', '', $phone) ?? '';
        $phoneHref = preg_match('/^\+?[0-9 ()\.-]{6,25}$/D', trim($phone)) === 1
            && preg_match('/^\+?[0-9]{6,15}$/D', $phoneDigits) === 1 ? 'tel:' . $phoneDigits : '';
        $email = $get('email');
        $emailHref = filter_var($email, FILTER_VALIDATE_EMAIL) !== false && preg_match('/%0[ad]/i', $email) !== 1 ? 'mailto:' . $email : '';
        $links = ($phoneHref === '' ? '' : '<a data-contact-phone href="' . $escape($phoneHref) . '"' . $dl('phone') . '>' . $escape($phone) . '</a>')
            . ($emailHref === '' ? '' : '<a data-contact-email href="' . $escape($emailHref) . '"' . $dl('email') . '>' . $escape($email) . '</a>');
        $items .= '<div class="moduleContacts01-person"><' . $nameTag . $dl('name') . '>' . $escape($name) . '</' . $nameTag . '>'
            . (trim($role) === '' ? '' : '<p' . $dl('role') . '>' . $escape($role) . '</p>')
            . ($links === '' ? '' : '<address>' . $links . '</address>')
            . '</div>';
    }
    if ($items === '') { return ''; }
    return render('App/templates/_moduleContacts01.html', [
        '{heading}' => trim($title) === '' ? '' : '<' . $heading . ($titleOverride ? '' : ' data-lang-format="text" data-lang="' . $titleKey . '"') . '>' . $escape($title) . '</' . $heading . '>',
        '{items}' => $items,
    ]);
}
