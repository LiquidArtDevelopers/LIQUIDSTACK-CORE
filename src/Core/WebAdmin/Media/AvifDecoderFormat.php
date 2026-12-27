<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Media;

/** Some versions of ImageMagick report the HEIC decoder for AV1 images. */
final class AvifDecoderFormat
{
    public static function matches(
        string $format,
        string $mime,
        int $width,
        int $height,
        ?string $path = null,
        ?string $blob = null
    ): bool {
        if ($mime !== 'image/avif' || $width < 1 || $height < 1) {
            return false;
        }
        $format = strtoupper($format);
        if ($format === 'AVIF') {
            return true;
        }
        // The caller has already checked the MIME, container and dimensions.
        // Never allow HEIC based on its file extension or a decoder alias alone.
        // PHP 8.2 added AVIF dimensions to getimagesize. Older versions
        // cannot provide this independent check for an ambiguous decoder.
        if ($format !== 'HEIC' || PHP_VERSION_ID < 80200 || !defined('IMAGETYPE_AVIF')
            || ($path === null) === ($blob === null)) {
            return false;
        }
        try {
            $info = $path !== null ? @getimagesize($path) : @getimagesizefromstring($blob);
            return is_array($info)
                && ($info[2] ?? null) === IMAGETYPE_AVIF
                && ($info['mime'] ?? null) === $mime
                && ($info[0] ?? null) === $width
                && ($info[1] ?? null) === $height;
        } catch (\Throwable) {
            return false;
        }
    }
}
