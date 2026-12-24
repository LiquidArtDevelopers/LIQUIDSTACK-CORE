<?php
/**
 * Copy: title 2–10 words, body and changes 6–35 words, actions 1–8 words.
 * Pass a trusted server model (current token + same-origin JS marker) or
 * preview=true in the showroom. Preview cannot navigate or check versions.
 */
function controller_moduleReleaseNotice01(int $i = 0, array $params = []): string
{
    $preview = ($params['preview'] ?? false) === true;
    $model = is_array($params['model'] ?? null) ? $params['model'] : [];
    $token = $model['version'] ?? null;
    $url = $model['marker'] ?? null;
    if (!$preview && (!is_string($token) || !preg_match('/\A[a-z0-9_-]{8,80}\z/D', $token)
        || !is_string($url) || !preg_match('~\A/(?:[\w-]+/)*[\w-]+\.js\z~D', $url))) return '';

    $pad = sprintf('%02d', max(0, $i));
    $prefix = 'moduleReleaseNotice01_' . $pad . '_';
    $id = 'moduleReleaseNotice01-' . $pad;
    $source = is_array($params['catalog'] ?? null) ? $params['catalog'] : [];
    unset($params['{header-primary}']);
    $levels = resolve_header_levels($params, '{header-primary}', 2);
    $replace = [
        '{id}' => $id,
        '{heading}' => 'h' . max(2, $levels['base']),
        '{mode}' => $preview ? 'data-release-preview' : 'data-release-version="' . $token . '" data-release-marker="' . $url . '"',
        '{prefix}' => $prefix,
        '{launcher}' => '',
    ];
    foreach (['title', 'body', 'changes', 'refresh', 'later', 'preview'] as $name) {
        $key = $prefix . $name;
        $entry = $source[$key] ?? $GLOBALS[$key] ?? null;
        $text = $entry->text ?? null;
        if ($name === 'preview' && !$preview) continue;
        if (!is_string($text) || trim($text) === '') return '';
        $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if ($name === 'preview') {
            $replace['{launcher}'] = '<button type="button" aria-haspopup="dialog" aria-controls="' . $id
                . '" data-release-launch data-lang-format="text" data-lang="' . $key . '">' . $escaped . '</button>';
        } else {
            $replace['{' . $name . '}'] = $escaped;
        }
    }
    return render('App/templates/_moduleReleaseNotice01.html', $replace);
}
