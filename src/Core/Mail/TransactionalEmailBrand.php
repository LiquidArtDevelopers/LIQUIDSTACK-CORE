<?php

declare(strict_types=1);

namespace App\Core\Mail;

use App\Core\Support\Paths;
use Throwable;

/** Optional project artwork. Neither message content nor a request supplies a file path. */
final class TransactionalEmailBrand
{
    /** @return array{path:string,alt:string,width:int,height:int}|null */
    public static function logo(): ?array
    {
        $root = realpath(Paths::projectRoot());
        if ($root === false) {
            return null;
        }
        $config = $root . '/App/config/transactional-email.php';
        if (!is_file($config) || !is_readable($config) || is_link($config)
            || is_link(dirname($config)) || is_link(dirname($config, 2))) {
            return null;
        }

        $level = ob_get_level();
        ob_start();
        try {
            $data = (static fn(string $file): mixed => require $file)($config);
            $output = ob_get_clean();
            if ($output !== '' || !is_array($data)
                || !is_string($data['logo'] ?? null)
                || !preg_match('/\A[a-z0-9][a-z0-9_-]{0,63}\.png\z/', $data['logo'])
                || !is_string($data['alt'] ?? null) || trim($data['alt']) === ''
                || strlen($data['alt']) > 120 || preg_match('/[\x00-\x1f\x7f]/', $data['alt'])
                || !is_int($data['width'] ?? null) || $data['width'] < 24 || $data['width'] > 152) {
                return null;
            }

            $file = $root . '/public/assets/mail/' . $data['logo'];
            if (!is_file($file) || !is_readable($file) || is_link($file)
                || is_link(dirname($file)) || is_link(dirname($file, 2)) || is_link(dirname($file, 3))
                || filesize($file) > 131072) {
                return null;
            }
            $size = @getimagesize($file);
            if (!$size || $size[2] !== IMAGETYPE_PNG || !$size[0] || !$size[1]
                || $size[0] > 1024 || $size[1] > 1024) {
                return null;
            }
            $width = $data['width'];
            $height = (int)round($width * $size[1] / $size[0]);
            if ($height < 12 || $height > 80) {
                return null;
            }

            return ['path' => $file, 'alt' => trim($data['alt']), 'width' => $width, 'height' => $height];
        } catch (Throwable) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            return null;
        }
    }
}
