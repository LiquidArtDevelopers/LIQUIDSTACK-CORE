<?php

declare(strict_types=1);

namespace App\Core\Communications;

use App\Core\Http\UploadedFile;
use App\Core\WebAdmin\SchoolDocuments\SchoolPdf;
use DomainException;
use finfo;
use GdImage;
use InvalidArgumentException;
use SensitiveParameter;

final class MailFiles
{
    public const LIMIT = SchoolPdf::LIMIT;
    private const TYPES = [
        'jpg'=>'image/jpeg', 'jpeg'=>'image/jpeg', 'png'=>'image/png', 'pdf'=>'application/pdf',
    ];
    private const INVALID = 'El archivo no es válido. Vuelve a seleccionarlo.';
    private const TOO_LARGE = 'Cada archivo debe ocupar como máximo 5 MiB.';

    /** Recibe un archivo ya admitido por la frontera HTTP de Core. */
    public static function prepare(UploadedFile $upload, #[SensitiveParameter] string $name, string $kind): array
    {
        if ($upload->size() > self::LIMIT) throw new DomainException(self::TOO_LARGE);
        if ($upload->size() === 0) throw new DomainException('El archivo está vacío.');
        [$name, $mime] = self::metadata($name, $kind);
        if ($mime === 'application/pdf') {
            try {
                $bytes = SchoolPdf::fromUpload($upload);
            } catch (InvalidArgumentException $error) {
                throw new DomainException($error->getMessage());
            }
        } else {
            $source = @file_get_contents($upload->temporaryPath(), false, null, 0, self::LIMIT + 1);
            if (!is_string($source) || strlen($source) !== $upload->size()
                || (new finfo(FILEINFO_MIME_TYPE))->buffer($source) !== $mime) {
                throw new DomainException('La imagen y la extensión del archivo no coinciden.');
            }
            $bytes = self::image($source, $mime, $upload->temporaryPath(), $kind === 'image' ? 1440 : 2560);
        }
        $size = strlen($bytes);
        if ($size > self::LIMIT) throw new DomainException('La imagen procesada supera 5 MiB. Reduce su tamaño o expórtala como JPEG.');
        return ['name'=>$name, 'mime'=>$mime, 'data'=>base64_encode($bytes), 'size'=>$size, 'kind'=>$kind];
    }

    /** Solo para archivos preparados por el servidor, nunca para datos de un formulario. */
    public static function decode(#[SensitiveParameter] array $file): string
    {
        $size = $file['size'] ?? null;
        if (!is_string($file['kind'] ?? null) || !is_string($file['name'] ?? null)
            || !is_int($size) || $size < 1 || $size > self::LIMIT || !is_string($file['data'] ?? null)
            || strlen($file['data']) !== 4 * intdiv($size + 2, 3)) {
            throw new DomainException(self::INVALID);
        }
        [$name, $mime] = self::metadata($file['name'], $file['kind']);
        $bytes = base64_decode($file['data'], true);
        if ($file['name'] !== $name || ($file['mime'] ?? null) !== $mime
            || $bytes === false || strlen($bytes) !== $size
            || (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== $mime) {
            throw new DomainException(self::INVALID);
        }
        return $bytes;
    }

    /** @return array{string,string} */
    private static function metadata(#[SensitiveParameter] string $name, string $kind): array
    {
        if (!extension_loaded('fileinfo')) throw new DomainException('El servidor no puede comprobar el tipo de archivo en este momento.');
        if (!in_array($kind, ['image','attachment'], true) || strlen($name) > 1024
            || preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $name) !== 0) {
            throw new DomainException(self::INVALID);
        }
        $parts = explode('/', str_replace('\\', '/', $name));
        $name = end($parts);
        $dot = strrpos($name, '.');
        $ext = $dot === false ? '' : strtolower(substr($name, $dot + 1));
        $mime = self::TYPES[$ext] ?? null;
        if (!$mime || ($kind === 'image' && $mime === 'application/pdf')) {
            throw new DomainException($kind === 'image'
                ? 'Elige una imagen JPEG o PNG.'
                : 'Puedes adjuntar documentos PDF e imágenes JPEG o PNG.');
        }
        $stem = preg_replace('/[^\p{L}\p{M}\p{N} ()_-]+/u', '-', substr($name, 0, $dot));
        $stem = trim(mb_strcut($stem, 0, 100, 'UTF-8'), ' -_');
        if ($stem === '' || preg_match('/^(?:con|prn|aux|nul|com\d|lpt\d)$/iD', $stem)) $stem = 'archivo';
        return [$stem . '.' . $ext, $mime];
    }

    private static function image(#[SensitiveParameter] string $source, string $mime, #[SensitiveParameter] string $path, int $max): string
    {
        $png = $mime === 'image/png';
        $info = @getimagesizefromstring($source);
        if (!$info || $info[2] !== ($png ? IMAGETYPE_PNG : IMAGETYPE_JPEG)
            || !str_ends_with($source, $png ? "\0\0\0\0IEND\xaeB\x60\x82" : "\xff\xd9")
            || ($png && str_contains($source, "\0\0\0\x08acTL"))) {
            throw new DomainException('Selecciona una imagen JPEG o PNG completa y sin animación.');
        }
        [$width, $height] = $info;
        if (min($width, $height) < 1 || max($width, $height) > 8000 || $width * $height > 16_000_000) {
            throw new DomainException('Reduce la imagen a un máximo de 16 megapíxeles y 8000 píxeles por lado.');
        }
        if (!extension_loaded('gd')) throw new DomainException('El servidor no puede procesar imágenes en este momento.');
        $sourceImage = @imagecreatefromstring($source);
        if (!$sourceImage) throw new DomainException('No se ha podido leer la imagen.');
        $scale = min(1, $max / max($width, $height));
        $w = max(1, (int)round($width * $scale));
        $h = max(1, (int)round($height * $scale));
        $image = imagecreatetruecolor($w, $h);
        if (!$image) throw new DomainException('No se ha podido procesar la imagen.');
        if ($png) {
            imagealphablending($image, false);
            imagesavealpha($image, true);
        }
        if (!imagecopyresampled($image, $sourceImage, 0, 0, 0, 0, $w, $h, $width, $height)) {
            throw new DomainException('No se ha podido ajustar el tamaño de la imagen.');
        }
        unset($sourceImage);
        if (!$png && function_exists('exif_read_data')) {
            $orientation = @exif_read_data($path, 'IFD0')['Orientation'] ?? 1;
            $image = self::orient($image, (int)$orientation);
        }
        // Se crea un fichero nuevo a partir de los píxeles, sin los metadatos de la cámara.
        ob_start();
        try {
            $ok = $png ? @imagepng($image, null, 6) : @imagejpeg($image, null, 87);
            $bytes = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (!$ok || !$bytes) throw new DomainException('No se ha podido preparar la imagen para el correo.');
        return $bytes;
    }

    private static function orient(GdImage $image, int $orientation): GdImage
    {
        if (in_array($orientation, [2, 5, 7], true)) imageflip($image, IMG_FLIP_HORIZONTAL);
        if ($orientation === 4) imageflip($image, IMG_FLIP_VERTICAL);
        $degrees = match ($orientation) {
            3 => 180, 5, 8 => 90, 6, 7 => -90, default => 0,
        };
        if (!$degrees) return $image;
        $rotated = imagerotate($image, $degrees, 0);
        if (!$rotated) throw new DomainException('No se ha podido orientar la imagen.');
        return $rotated;
    }
}
