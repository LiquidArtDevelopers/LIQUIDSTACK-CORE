<?php

declare(strict_types=1);

namespace Tests\WebAdmin\Media;

use App\Core\WebAdmin\Media\AvifDecoderFormat;
use PHPUnit\Framework\TestCase;

final class AvifDecoderFormatTest extends TestCase
{
    public function testNativeAvifRequiresItsMimeButNoSecondaryDecoder(): void
    {
        self::assertTrue(AvifDecoderFormat::matches('AVIF', 'image/avif', 40, 24));
        self::assertFalse(AvifDecoderFormat::matches('AVIF', 'image/heic', 40, 24));
        self::assertFalse(AvifDecoderFormat::matches('AVIF', 'image/avif', 0, 24));
        self::assertFalse(AvifDecoderFormat::matches('AVIF', 'image/avif', 40, -1));
        self::assertFalse(AvifDecoderFormat::matches('JPEG', 'image/avif', 40, 24));
    }

    public function testAliasRequiresDecodableContentBeyondTheBrand(): void
    {
        self::assertFalse(AvifDecoderFormat::matches('HEIC', 'image/avif', 40, 24));
        $this->assertAliasForBothSources(false, "\x00\x00\x00\x18ftypavif\x00\x00\x00\x00avifmif1");
    }

    public function testAliasRejectsRenamedJpegEvenWithMatchingDimensions(): void
    {
        if (!function_exists('imagejpeg')) {
            self::markTestSkipped('GD with JPEG encoding is required.');
        }
        $jpeg = $this->encodedImage(false);
        self::assertStringStartsWith("\xff\xd8", $jpeg);
        $this->assertAliasForBothSources(false, $jpeg);
    }

    public function testAliasAcceptsOnlyAnAvifWithTheExactDecodedDimensions(): void
    {
        if (!function_exists('imageavif') || !function_exists('imagecreatefromavif')) {
            self::markTestSkipped('GD with AVIF encoding and decoding is required.');
        }
        $avif = $this->encodedImage(true);
        self::assertSame('ftypavif', substr($avif, 4, 8));
        $this->assertAliasForBothSources(PHP_VERSION_ID >= 80200, $avif);
        $this->assertAliasForBothSources(false, $avif, 41, 24);
        $this->assertAliasForBothSources(false, $avif, 40, 23);
        self::assertFalse(AvifDecoderFormat::matches('HEIC', 'image/heic', 40, 24, blob: $avif));
        self::assertFalse(AvifDecoderFormat::matches('HEIF', 'image/avif', 40, 24, blob: $avif));
    }

    private function encodedImage(bool $avif): string
    {
        $image = imagecreatetruecolor(40, 24);
        self::assertNotFalse($image);
        ob_start();
        try {
            self::assertTrue($avif ? imageavif($image, null, 75, 10) : imagejpeg($image));

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function assertAliasForBothSources(
        bool $expected,
        string $bytes,
        int $width = 40,
        int $height = 24
    ): void {
        self::assertSame($expected, AvifDecoderFormat::matches(
            'HEIC', 'image/avif', $width, $height, blob: $bytes
        ));

        $path = sys_get_temp_dir() . '/liquidstack-avif-' . bin2hex(random_bytes(12)) . '.avif';
        try {
            self::assertSame(strlen($bytes), file_put_contents($path, $bytes));
            self::assertSame($expected, AvifDecoderFormat::matches(
                'HEIC', 'image/avif', $width, $height, path: $path
            ));
            if ($expected) {
                self::assertFalse(AvifDecoderFormat::matches(
                    'HEIC', 'image/avif', $width, $height, path: $path, blob: $bytes
                ));
            }
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
