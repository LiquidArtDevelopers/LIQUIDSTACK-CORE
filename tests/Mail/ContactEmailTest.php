<?php

declare(strict_types=1);

use App\Core\Mail\ContactEmail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContactEmailTest extends TestCase
{
    public static function recipients(): iterable
    {
        foreach (['es', 'eu', 'en'] as $locale) {
            yield "{$locale} team" => [$locale, 'Admin', 'consulta_admin'];
            yield "{$locale} receipt" => [$locale, 'User', 'consulta_user'];
        }
    }

    #[DataProvider('recipients')]
    public function testRendersOneDocumentWithSeparatePlainText(
        string $locale,
        string $variant,
        string $section
    ): void {
        $root = dirname(__DIR__, 2) . '/stubs/App';
        $catalog = json_decode(
            (string) file_get_contents("{$root}/config/languages/_email/{$locale}.json"),
            false,
            512,
            JSON_THROW_ON_ERROR
        );
        $copy = $catalog->{$section};
        $details = [
            'nombre' => "Maite O'Connor & Iñaki",
            'telefono' => '123456789',
            'correo' => 'example@example.test',
            'datetime' => '07/02/2026 10:15',
            'consulta' => "HTML & CSS\n<img src=\"x\"> {nombre}",
        ];
        $message = ContactEmail::create(
            "{$root}/templates/_formContact{$variant}.html",
            $locale,
            'R&D',
            'example.test',
            $copy,
            $variant === 'Admin' ? 'R&D' : $details['nombre'],
            $details
        );

        $html = $message['html'];
        self::assertStringContainsString('<html lang="' . $locale . '">', $html);
        self::assertSame(1, substr_count($html, '<html'));
        self::assertSame(1, substr_count($html, '<h1'));
        self::assertSame(1, substr_count($html, 'src="cid:'));
        self::assertStringContainsString('R&amp;D', $html);
        self::assertStringContainsString('O&#039;Connor &amp; Iñaki', $html);
        self::assertStringContainsString('HTML &amp; CSS<br>', $html);
        self::assertStringContainsString('&lt;img src=&quot;x&quot;&gt; {nombre}', $html);
        self::assertStringNotContainsString('<img src="x">', $html);
        self::assertStringNotContainsString('{header', $html);
        self::assertStringNotContainsString('{consulta}', $html);
        self::assertStringNotContainsString('cid:', $message['text']);
        self::assertStringNotContainsString('<style>', $message['text']);
        self::assertStringContainsString($details['consulta'], $message['text']);
        self::assertStringContainsString($details['nombre'], $message['text']);
        foreach ([$html, $message['text']] as $body) {
            self::assertStringContainsString($copy->title, $body);
            self::assertStringContainsString($copy->datosEncabezado, $body);
            self::assertStringContainsString($copy->explicacion, $body);
            self::assertLessThan(
                strrpos($body, $copy->datosEncabezado),
                strpos($body, $copy->explicacion)
            );
            self::assertSame(
                $variant === 'Admin',
                str_contains($body, $catalog->consulta_admin->headerLang)
            );
        }
    }
}
