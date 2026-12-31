<?php

declare(strict_types=1);

namespace App\Core\Communications;

use DomainException;
use JsonException;
use SensitiveParameter;

final class PrivatePost
{
    private const ICONS = ['avisos','clock','date','alert','info'];

    public static function submit(CommunicationStore $store, string $actor, #[SensitiveParameter] array $post, array $audience): array
    {
        $raw = $post['payload'] ?? null;
        if (($post['action'] ?? null) !== 'save-post' || !is_string($raw) || strlen($raw) > 524288) {
            throw new DomainException('Revisa la operación y el tamaño de la publicación.');
        }
        try {
            $data = json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DomainException('No se pudo interpretar la publicación.');
        }
        $id = $data->id ?? null;
        $revision = $data->revision ?? null;
        $kind = $data->kind ?? null;
        if (!is_string($id) || !is_int($revision) || $revision < 0 || !in_array($kind, ['avisos','noticias'], true)
            || ($id !== '' && !preg_match('/\A[a-f0-9]{32}\z/', $id))) {
            throw new DomainException('Revisa el identificador, la versión y el tipo de publicación.');
        }
        $original = $store->find('post', '', $id);
        if ($revision !== ($original['revision'] ?? 0) || ($id !== '' && !$original)) {
            throw new DomainException('Esta publicación ha cambiado en otra pestaña. Recarga antes de continuar.', 409);
        }
        if (($original['kind'] ?? $kind) !== $kind) {
            throw new DomainException('No puedes cambiar el tipo de una publicación guardada.');
        }
        $category = $data->audience ?? null;
        if (!is_string($category) || ($category !== '' && !in_array($category, array_column($audience['categories'], 'id'), true))) {
            throw new DomainException('Selecciona una categoría que siga disponible.');
        }

        $news = $kind === 'noticias';
        $icon = $data->icon ?? $kind;
        if (!in_array($icon, $news ? ['noticias',''] : self::ICONS, true)) {
            throw new DomainException('Elige un icono de la lista.');
        }
        $catalog = $store->catalog($actor);
        $cover = $data->cover ?? '';
        if (!is_string($cover) || (isset($data->alt) && !is_object($data->alt))) {
            throw new DomainException('Revisa la imagen destacada y sus descripciones.');
        }
        if ($cover !== '') {
            if (!$news || !preg_match('~\A\?view=file&id=([a-f0-9]{32})\z~', $cover, $match)) {
                throw new DomainException('Elige una imagen destacada válida.');
            }
            // La portada debe superar las mismas comprobaciones que las imágenes del cuerpo.
            MailRichText::clean('<img data-id="'.$match[1].'">', $catalog);
        }
        $entry = [
            'id'=>$id === '' ? bin2hex(random_bytes(16)) : $id,
            'revision'=>$revision+1, 'kind'=>$kind, 'audience'=>$category,
            'icon'=>$news ? 'noticias' : $icon, 'cover'=>$cover, 'alt'=>[],
        ];
        foreach (['eu'=>'euskera','es'=>'castellano'] as $lang=>$name) {
            $version = $data->$lang ?? null;
            if (!is_array($version) || count($version) !== 2 || !is_string($version[1])) {
                throw new DomainException("Revisa la versión en $name.");
            }
            $title = self::plain($version[0], 150, 'El título');
            $alt = self::plain($data->alt->$lang ?? '', 250, 'El texto alternativo');
            if ($news) {
                $body = MailRichText::clean($version[1], $catalog)['html'];
                // Los párrafos vacíos del editor, los marcadores de listas y el alt no son texto de la noticia.
                $plain = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (!preg_match('/[^\s\p{Z}\p{Cf}]/u', $plain)) $body = '';
            } else {
                $body = self::plain($version[1], 1000, 'El aviso', true);
            }
            if (($title === '') !== ($body === '')) {
                throw new DomainException("Completa el título y el texto en $name o deja esa versión vacía.");
            }
            $entry[$lang] = [$title, $body];
            $entry['alt'][$lang] = $cover !== '' && $title !== '' ? $alt : '';
        }
        if ($entry['eu'][0] === '' && $entry['es'][0] === '') {
            throw new DomainException('Escribe el título y el texto en al menos un idioma.');
        }
        $files = $cover === '' ? [] : [$match[1]];
        if ($news) foreach (['eu','es'] as $lang) {
            $files = array_merge($files, MailRichText::clean($entry[$lang][1], $catalog)['images']);
        }
        return $store->save('post', $actor, $entry, $files);
    }

    private static function plain(#[SensitiveParameter] mixed $value, int $max, string $field, bool $lines = false): string
    {
        if (!is_string($value) || mb_strlen($value, 'UTF-8') > $max) {
            throw new DomainException("$field admite hasta $max caracteres.");
        }
        if (preg_match($lines ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x{7F}-\x{9F}]/u' : '/[\p{Cc}\p{Zl}\p{Zp}]/u', $value)
            || preg_match('/<\s*[a-z!\/?][^>]*>/iu', $value)) {
            throw new DomainException("$field debe estar en texto sin formato.");
        }
        $clean = str_replace(["\r\n", "\r"], "\n", $value);
        return preg_replace('/\A[\s\p{Z}\p{Cf}]+|[\s\p{Z}\p{Cf}]+\z/u', '', $clean);
    }
}
