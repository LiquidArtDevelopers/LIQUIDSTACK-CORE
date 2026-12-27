<?php
declare(strict_types=1);

/** Both cloud controllers own their templates. Only catalogue/SSR data is shared. */
function bubbleCloudFields(string $resource, int $i, array $params, int $defaultCount): array
{
    $pad = sprintf('%02d', max(0, $i));
    $runtime = array_key_exists('labels', $params);
    $labels = $runtime && is_array($params['labels']) ? array_values($params['labels']) : [];
    $count = is_int($params['items'] ?? null) ? $params['items'] : ($runtime ? count($labels) : $defaultCount);
    $escape = static fn (mixed $value): string => is_string($value)
        ? htmlspecialchars(trim($value), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '';
    $binding = static fn (string $key): string => $runtime ? '' :
        ' data-lang="' . $key . '" data-lang-format="text"';
    $hintKey = "{$resource}_{$pad}_hint";
    $hint = $escape($runtime ? ($params['hint'] ?? '') : ($GLOBALS[$hintKey]->text ?? ''));
    $hintId = "{$resource}-{$pad}-hint";
    $description = $hint === '' ? '' : ' aria-describedby="' . $hintId . '"';
    $items = '';
    for ($index = 0; $index < min(26, $count); $index++) {
        $letter = chr(97 + $index);
        $key = "{$resource}_{$pad}_{$letter}_text";
        $text = $escape($runtime ? ($labels[$index] ?? '') : ($GLOBALS[$key]->text ?? ''));
        if ($text === '') continue;
        $items .= '<li><button type="button" disabled' . $description . $binding($key) . '>'
            . $text . '</button></li>';
    }
    if ($items === '') return [];

    $class = $params['{classVar}'] ?? '';
    return [
        '{classVar}' => is_string($class) && preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]*\z/', $class)
            ? $class : "{$resource}_{$pad}_classVar",
        '{hint}' => $hint === '' ? '' : '<p id="' . $hintId . '"' . $binding($hintKey) . '>' . $hint . '</p>',
        '{items}' => $items,
        '{gravity}' => bubbleCloudNumber($params['gravity'] ?? null, $resource === 'moduleBubbleCloud01' ? 0.18 : 0.01),
        '{bounce}' => bubbleCloudNumber($params['bounce'] ?? null, $resource === 'moduleBubbleCloud01' ? 0.72 : 0.68),
        '{scroll-push}' => bubbleCloudNumber($params['scroll_push'] ?? null, 0.65),
        '{pointer-push}' => bubbleCloudNumber($params['pointer_push'] ?? null, 0.6),
    ];
}

function bubbleCloudNumber(mixed $value, float $default, float $min = 0, float $max = 1): string
{
    return (string) (is_numeric($value) && is_finite((float) $value)
        ? max($min, min($max, (float) $value)) : $default);
}
