<?php
declare(strict_types=1);

namespace App\Core\Communications;

use DomainException;

/** Modelo editable. La preferencia de una cuenta se decide en el directorio, nunca en el POST. */
final class MailDraft
{
    private static function string(array $input, string $key, int $max = 65000): string
    {
        $value = $input[$key] ?? '';
        if (!is_string($value) || strlen($value)>$max || !mb_check_encoding($value,'UTF-8')) {
            throw new DomainException('El borrador contiene un campo no válido o demasiado largo.');
        }
        return $value;
    }

    private static function ids(array $input, string $key, int $limit): array
    {
        $ids = $input[$key] ?? [];
        if (!is_array($ids) || !array_is_list($ids) || count($ids)>$limit) throw new DomainException('Revisa la selección.');
        foreach ($ids as $id) {
            if (!is_string($id) || strlen($id)>90) throw new DomainException('Revisa la selección.');
        }
        return array_values(array_unique($ids));
    }

    public static function read(array $input, array $catalog): array
    {
        $draft = [
            'attachments'=>self::ids($input,'attachments',8),
        ];
        $used = [];
        foreach ($draft['attachments'] as $id) {
            if (($catalog[$id]['kind'] ?? '') !== 'attachment') throw new DomainException('Vuelve a seleccionar los adjuntos.');
            $used[$id] = $catalog[$id];
        }
        foreach (['eu','es'] as $lang) {
            $draft['subject_'.$lang] = self::string($input, 'subject_'.$lang, 600);
            $rich = MailRichText::clean(self::string($input, 'html_'.$lang, 200000), $catalog);
            $draft['body_'.$lang] = $rich['text'];
            $draft['html_'.$lang] = $rich['html'];
            $draft['files_'.$lang] = $used + array_intersect_key($catalog, array_flip($rich['images']));
            if (count($rich['images']) > 6 || array_sum(array_column($draft['files_'.$lang],'size')) > 10 * 1024 * 1024) {
                throw new DomainException('Cada versión admite seis imágenes y un máximo de 10 MiB entre imágenes y adjuntos.');
            }
        }
        return $draft;
    }
}
