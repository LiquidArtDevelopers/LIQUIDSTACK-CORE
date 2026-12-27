<?php
declare(strict_types=1);

/**
 * Copy: 1–3 words per bubble (ideally up to 14 characters), 8–22 words per hint.
 * The parent section owns the heading. Use items (0–26) for editable catalog
 * entries, or labels + hint for a plain-text list supplied by the backend.
 */
function controller_moduleBubbleCloud01(int $i = 0, array $params = []): string
{
    $pad = sprintf('%02d', max(0, $i));
    $runtime = array_key_exists('labels', $params);
    $labels = $runtime && is_array($params['labels']) ? array_values($params['labels']) : [];
    $count = is_int($params['items'] ?? null) ? $params['items'] : ($runtime ? count($labels) : 8);
    $escape = static fn (mixed $value): string => is_string($value)
        ? htmlspecialchars(trim($value), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '';
    $binding = static fn (string $key): string => $runtime ? '' :
        ' data-lang="' . $key . '" data-lang-format="text"';
    $hintKey = "moduleBubbleCloud01_{$pad}_hint";
    $hint = $escape($runtime ? ($params['hint'] ?? '') : ($GLOBALS[$hintKey]->text ?? ''));
    $hintId = "moduleBubbleCloud01-{$pad}-hint";
    $description = $hint === '' ? '' : ' aria-describedby="' . $hintId . '"';
    $items = '';
    for ($index = 0; $index < min(26, $count); $index++) {
        $letter = chr(97 + $index);
        $key = "moduleBubbleCloud01_{$pad}_{$letter}_text";
        $text = $escape($runtime ? ($labels[$index] ?? '') : ($GLOBALS[$key]->text ?? ''));
        if ($text === '') continue;
        $items .= '<li><button type="button" disabled' . $description . $binding($key) . '>'
            . $text . '</button></li>';
    }
    if ($items === '') return '';

    $ratio = static fn (mixed $value, float $default): string =>
        (string) (is_numeric($value) && is_finite((float) $value) ? max(0, min(1, (float) $value)) : $default);
    $class = $params['{classVar}'] ?? '';
    return render('App/templates/_moduleBubbleCloud01.html', [
        '{classVar}' => is_string($class) && preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]*\z/', $class)
            ? $class : "moduleBubbleCloud01_{$pad}_classVar",
        '{hint}' => $hint === '' ? '' : '<p id="' . $hintId . '"' . $binding($hintKey) . '>' . $hint . '</p>',
        '{items}' => $items,
        '{gravity}' => $ratio($params['gravity'] ?? null, 0.18),
        '{bounce}' => $ratio($params['bounce'] ?? null, 0.72),
        '{links}' => ($params['links'] ?? true) === false ? '0' : '1',
    ]);
}
