<?php

declare(strict_types=1);

namespace App\Core\SchoolPress;

/** Validación de los anclajes y lectura compatible de las historias. */
final class StoryContent
{
    public static function images(mixed $images, string $body): string
    {
        if (!is_array($images) || !array_is_list($images) || count($images) > 3) {
            throw new RequestError('invalid');
        }
        $paragraphs = preg_split('/\r\n|\n|\r/', $body);
        $count = max(1, count(array_filter($paragraphs, static fn ($p) => preg_match('/\S/u', $p) === 1)));
        $validated = [];
        foreach ($images as $item) {
            if (!is_array($item) || !PhotoAlbum::valid($item['image'] ?? null)
                || !is_int($item['after'] ?? null) || $item['after'] < 0 || $item['after'] >= $count
                || !in_array($item['align'] ?? null, ['top', 'left', 'center', 'right'], true)) {
                throw new RequestError('invalid');
            }
            $validated[] = ['image'=>$item['image'], 'after'=>$item['after'], 'align'=>$item['align']];
        }
        return json_encode($validated, JSON_THROW_ON_ERROR);
    }

    /** Las historias antiguas conservan exactamente sus campos, también al publicarse. */
    public static function read(array $story): array
    {
        if ($story['kind'] === 'interview') {
            $story['pairs'] = Interview::read($story);
        } else {
            unset($story['pairs'], $story['guest'], $story['farewell'], $story['reporter']);
        }
        if (in_array($story['kind'], ['culture','chapter'], true)) {
            // Los capítulos anteriores a las fotos interiores conservan NULL en esta columna.
            $story['inlineImages'] = json_decode($story['inlineImages'] ?? '[]', true, 4, JSON_THROW_ON_ERROR);
        } else {
            unset($story['inlineImages']);
        }
        if ($story['kind'] !== 'chapter') unset($story['bookId'], $story['bookTitle']);
        return $story;
    }
}
