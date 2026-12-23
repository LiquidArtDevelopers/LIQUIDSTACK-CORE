<?php

declare(strict_types=1);

use App\Core\Routing\PublicUrlPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicUrlPolicyTest extends TestCase
{
    public function testMissingFlagsKeepLegacySpelling(): void
    {
        $policy = new PublicUrlPolicy([]);
        self::assertFalse($policy->isExplicit());
        self::assertFalse($policy->omitsDefaultLanguagePrefix());
        self::assertSame('/es/tenis', $policy->normalizePath('/es/tenis/'));
        self::assertSame('/es/tenis', $policy->omitDefaultPrefix('/es/tenis', 'es'));
    }

    #[DataProvider('publicPaths')]
    public function testOptInSlashIsIdempotentAndDoesNotRewriteFiles(
        string $input,
        string $expected
    ): void {
        $policy = new PublicUrlPolicy(['URL_TRAILING_SLASH' => '1']);
        self::assertSame($expected, $policy->normalizePath($input));
        self::assertSame($expected, $policy->normalizePath($expected));
    }

    public static function publicPaths(): iterable
    {
        yield 'root' => ['/', '/'];
        yield 'spanish path' => ['/tenis', '/tenis/'];
        yield 'already canonical' => ['/tenis/', '/tenis/'];
        yield 'localized path' => ['/eu/tenisa', '/eu/tenisa/'];
        yield 'nested path' => ['/servicios/pistas', '/servicios/pistas/'];
        yield 'image' => ['/assets/logo.avif', '/assets/logo.avif'];
        yield 'document' => ['/documentos/memoria.pdf', '/documentos/memoria.pdf'];
    }

    public function testPrefixlessDefaultIsExplicitAndGeneric(): void
    {
        $policy = new PublicUrlPolicy(['LANG_DEFAULT_PREFIX' => '0']);
        self::assertSame('/tenis', $policy->omitDefaultPrefix('/es/tenis', 'es'));
        self::assertSame('/', $policy->omitDefaultPrefix('/es', 'es'));
        self::assertSame('/eu/tenisa', $policy->omitDefaultPrefix('/eu/tenisa', 'es'));
        self::assertSame('/news', $policy->omitDefaultPrefix('/en/news', 'en'));
        self::assertFalse((new PublicUrlPolicy(['LANG_DEFAULT_PREFIX' => 'false']))->isExplicit());
    }

    public function testQueriesAndFragmentsStayOutsideThePath(): void
    {
        $policy = new PublicUrlPolicy(['URL_TRAILING_SLASH' => '1']);
        self::assertSame('tenis/?utm_source=qa#horarios', $policy->normalizeHref('tenis?utm_source=qa#horarios'));
        self::assertSame('/eu/tenisa/?q=1', $policy->normalizeHref('/eu/tenisa?q=1'));
        self::assertSame('/tenis/?utm_source=qa', $policy->redirectLocation('/tenis/', 'utm_source=qa'));
        self::assertSame('/espa%C3%B1a/?q=a%20b', $policy->redirectLocation('/españa/', 'q=a%20b'));
    }

    public function testRedirectCannotEscapeOriginOrInjectHeaders(): void
    {
        $policy = new PublicUrlPolicy(['URL_TRAILING_SLASH' => '1']);
        self::assertNull($policy->redirectLocation('//other.test/'));
        self::assertNull($policy->redirectLocation("/tenis/\r\nX-Test: 1"));
        self::assertNull($policy->redirectLocation('/tenis/', "q=1\nX-Test: 1"));
        self::assertNull($policy->redirectLocation('/tenis\\other/'));
    }
}
