<?php

declare(strict_types=1);

namespace App\Core\SchoolPress;

use PDO;
use RuntimeException;

/** Cabecera común del colegio. Classroom guarda el WebP y su referencia en la misma transacción privada. */
final class Identity
{
    private const MAX_BYTES = 400 * 1024;
    private const MAX_SIDE = 4096;
    private const MAX_PIXELS = 8_000_000;
    private const OUTPUT_SIDE = 1024;

    public function __construct(private readonly PDO $db, private readonly array $initial)
    {
    }

    public function install(): void
    {
        $this->db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS identity (
                id INTEGER PRIMARY KEY CHECK(id=1),
                name TEXT NOT NULL, shortName TEXT NOT NULL, school TEXT NOT NULL, tagline TEXT NOT NULL,
                theme TEXT NOT NULL, version INTEGER NOT NULL,
                logo_hash TEXT, logo_webp BLOB,
                CHECK ((logo_hash IS NULL) = (logo_webp IS NULL))
            )
            SQL);
        $this->db->prepare(
            'INSERT INTO identity (id, name, shortName, school, tagline, theme, version)
             VALUES (1, :name, :shortName, :school, :tagline, :theme, :version) ON CONFLICT(id) DO NOTHING'
        )->execute($this->initial + ['version' => 1]);
    }

    public function current(): array
    {
        $row = $this->db->query(
            'SELECT name, shortName, school, tagline, theme, logo_hash AS logo, version FROM identity WHERE id=1'
        )->fetch();
        $row['logo'] = $row['logo'] === null ? '' : '/egunkaria/identity-logo/' . $row['logo'];
        return $row;
    }

    /** Solo se sirve la imagen actual. Al sustituirla o quitarla, la URL anterior deja de resolver. */
    public function logo(string $hash): ?string
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $hash)) {
            return null;
        }
        $stmt = $this->db->prepare('SELECT logo_webp FROM identity WHERE id=1 AND logo_hash=?');
        $stmt->execute([$hash]);
        $bytes = $stmt->fetchColumn();
        return is_string($bytes) ? $bytes : null;
    }

    public function change(mixed $input): void
    {
        if (!is_array($input)) {
            throw new RequestError('invalid');
        }
        if (($input['version'] ?? null) !== $this->current()['version']) {
            throw new RequestError('conflict', 409);
        }
        $values = [];
        foreach (['name' => 80, 'shortName' => 16, 'school' => 100, 'tagline' => 140] as $key => $limit) {
            $value = $input[$key] ?? null;
            if (!is_string($value) || preg_match('/\p{Cc}/u', $value) !== 0 || mb_strlen($value, 'UTF-8') > $limit
                || ($key !== 'tagline' && !preg_match('/\S/u', $value))) {
                throw new RequestError('invalid');
            }
            $values[$key] = trim($value);
        }
        if (!in_array($input['theme'] ?? null, ['baserri', 'space', 'press'], true)) {
            throw new RequestError('invalid');
        }
        $values['theme'] = $input['theme'];
        $replaceLogo = array_key_exists('logo', $input);
        $stmt = $this->db->prepare(
            'UPDATE identity SET name=:name, shortName=:shortName, school=:school, tagline=:tagline,
             theme=:theme, version=version+1' . ($replaceLogo ? ', logo_hash=:hash, logo_webp=:webp' : '') . ' WHERE id=1'
        );
        foreach ($values as $key => $value) {
            $stmt->bindValue(':' . $key, $value);
        }
        if ($replaceLogo) {
            $webp = $input['logo'] === '' ? null : self::encodeLogo($input['logo']);
            $stmt->bindValue(':hash', $webp === null ? null : hash('sha256', $webp));
            $stmt->bindValue(':webp', $webp, $webp === null ? PDO::PARAM_NULL : PDO::PARAM_LOB);
        }
        $stmt->execute();
    }

    private static function encodeLogo(mixed $input): string
    {
        if (!is_string($input) || !preg_match('~\Adata:(image/(?:png|jpeg|webp));base64,~', $input, $prefix)) {
            throw new RequestError('logo');
        }
        $payload = substr($input, strlen($prefix[0]));
        if (strlen($payload) > 4 * intdiv(self::MAX_BYTES + 2, 3)) {
            throw new RequestError('logo');
        }
        $bytes = base64_decode($payload, true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_BYTES || base64_encode($bytes) !== $payload) {
            throw new RequestError('logo');
        }
        // Acotar el trabajo del decodificador antes de reservar los píxeles de la imagen.
        $size = @getimagesizefromstring($bytes);
        if (!$size || $size['mime'] !== $prefix[1] || min($size[0], $size[1]) < 1
            || max($size[0], $size[1]) > self::MAX_SIDE || $size[0] * $size[1] > self::MAX_PIXELS) {
            throw new RequestError('logo');
        }
        $source = @imagecreatefromstring($bytes);
        if (!$source || imagesx($source) !== $size[0] || imagesy($source) !== $size[1]) {
            throw new RequestError('logo');
        }
        // La codificación parte de un lienzo nuevo para descartar metadatos y datos añadidos al archivo.
        $scale = min(1, self::OUTPUT_SIDE / max($size[0], $size[1]));
        $width = max(1, (int) round($size[0] * $scale));
        $height = max(1, (int) round($size[1] * $scale));
        $canvas = imagecreatetruecolor($width, $height);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        if (!imagecopyresampled($canvas, $source, 0, 0, 0, 0, $width, $height, $size[0], $size[1])) {
            throw new RequestError('logo');
        }
        ob_start();
        try {
            $ok = imagewebp($canvas, null, 92);
            $webp = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (!$ok || !$webp || (@getimagesizefromstring($webp)['mime'] ?? '') !== 'image/webp') {
            throw new RuntimeException('No se pudo codificar el logotipo.');
        }
        return $webp;
    }
}
