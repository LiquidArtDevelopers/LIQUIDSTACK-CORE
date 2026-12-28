<?php

declare(strict_types=1);

namespace App\Core\SchoolPress;

/** El editor conserva las intervenciones literales. El texto con rayas es solo una vista compatible. */
final class Interview
{
    public const MAX_PAIRS = 50;

    /** @return list<array{question:string, answer:string}> */
    public static function draft(mixed $pairs, int $maxPairs = self::MAX_PAIRS, string $farewell = ''): array
    {
        if (!is_array($pairs) || !array_is_list($pairs) || !$pairs || count($pairs) > $maxPairs) {
            throw new RequestError('invalid');
        }
        $length = mb_strlen($farewell, 'UTF-8');
        foreach ($pairs as $pair) {
            if (!is_array($pair) || count($pair) !== 2) {
                throw new RequestError('invalid');
            }
            foreach (['question', 'answer'] as $field) {
                $text = $pair[$field] ?? null;
                if (!is_string($text) || str_contains($text, "\0")) {
                    throw new RequestError('invalid');
                }
                $length += mb_strlen($text, 'UTF-8');
            }
        }
        if ($length > 6000) {
            throw new RequestError('invalid');
        }
        return $pairs;
    }

    public static function forReview(array $pairs): array
    {
        $complete = [];
        foreach ($pairs as $pair) {
            $question = preg_match('/\S/u', $pair['question']) === 1;
            $answer = preg_match('/\S/u', $pair['answer']) === 1;
            if ($question !== $answer) {
                throw new RequestError('incomplete');
            }
            if ($question) {
                $complete[] = $pair;
            }
        }
        if (!$complete) {
            throw new RequestError('incomplete');
        }
        return $complete;
    }

    private static function closingLine(string $farewell): string
    {
        return preg_match('/\S/u', $farewell) === 1 ? "\n\n— " . $farewell : '';
    }

    public static function body(array $pairs, string $farewell = ''): string
    {
        return implode("\n\n", array_map(
            static fn (array $pair): string => '— ' . $pair['question'] . "\n— " . $pair['answer'],
            $pairs
        )) . self::closingLine($farewell);
    }

    /** Un editor antiguo devuelve el texto completo. No convertir el cierre en otra pregunta. */
    public static function legacyPairs(mixed $body, string $previousFarewell, string $farewell): array
    {
        // El límite conjunto se comprueba en draft(), una vez retiradas las rayas de diálogo.
        if (!is_string($body) || str_contains($body, "\0")) {
            throw new RequestError('invalid');
        }
        foreach ([$previousFarewell, $farewell] as $text) {
            $suffix = self::closingLine($text);
            if ($suffix !== '' && str_ends_with($body, $suffix)) {
                $body = substr($body, 0, -strlen($suffix));
                break;
            }
        }
        return self::read(['body' => $body, 'pairs' => null]);
    }

    public static function read(array $story): array
    {
        if ($story['pairs'] !== null) {
            return json_decode($story['pairs'], true, 8, JSON_THROW_ON_ERROR);
        }

        // El editor antiguo insertaba rayas con o sin espacio y una línea vacía entre parejas.
        // Interpretar solo para la vista, sin reescribir originales, versiones ni textos ya aprobados.
        $body = str_replace(["\r\n", "\r"], "\n", $story['body']);
        $separator = preg_match('/^\h*—/mu', $body) ? '/\n\h*\n(?=\h*—)/u' : '/\n\h*\n/u';
        $pairs = [];
        foreach (preg_split($separator, $body) as $block) {
            $turns = preg_split('/\n(?=\h*—)/u', $block);
            if (count($turns) === 1) {
                // Sin rayas, la primera línea es la pregunta y las siguientes forman la respuesta.
                $turns = explode("\n", $block, 2);
            }
            $turns = preg_replace('/^\h*—\h?/u', '', $turns);
            foreach (array_chunk($turns, 2) as $turn) {
                $pairs[] = ['question' => $turn[0], 'answer' => $turn[1] ?? ''];
            }
        }
        return $pairs;
    }
}
