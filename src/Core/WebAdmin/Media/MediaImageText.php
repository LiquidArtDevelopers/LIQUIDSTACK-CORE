<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Media;

/** Optional library defaults. The article owns its final accessible text. */
final class MediaImageText
{
    public readonly string $alt;
    public readonly string $title;

    public function __construct(string $alt = '', string $title = '')
    {
        $this->alt = self::singleLine($alt);
        $this->title = self::singleLine($title);
    }

    private static function singleLine(string $value): string
    {
        if (strlen($value) > 500 || preg_match('/[\p{Cc}\p{Zl}\p{Zp}<>]/u', $value) !== 0) {
            throw new MediaException('webadmin.media.image_text_invalid');
        }

        return trim($value);
    }

    /** @return array{alt:string,title:string} */
    public function toArray(): array
    {
        return ['alt' => $this->alt, 'title' => $this->title];
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['alt' => '[redacted]', 'title' => '[redacted]'];
    }
}
