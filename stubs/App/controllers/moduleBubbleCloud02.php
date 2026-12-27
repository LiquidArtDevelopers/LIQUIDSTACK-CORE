<?php
declare(strict_types=1);

require_once __DIR__ . '/_bubbleCloud.php';

/**
 * Copy: 1–3 words per bubble (ideally up to 14 characters), 8–22 words per hint.
 * The parent section owns the heading. Use items (0–26) for editable catalog
 * entries, or labels + hint for a plain-text list supplied by the backend.
 */
function controller_moduleBubbleCloud02(int $i = 0, array $params = []): string
{
    $fields = bubbleCloudFields('moduleBubbleCloud02', $i, $params, 10);
    if (!$fields) return '';
    return render('App/templates/_moduleBubbleCloud02.html', $fields + [
        '{magnetism}' => bubbleCloudNumber($params['magnetism'] ?? null, 0.65),
        '{reach}' => bubbleCloudNumber($params['reach'] ?? null, 200, 80, 400),
    ]);
}
