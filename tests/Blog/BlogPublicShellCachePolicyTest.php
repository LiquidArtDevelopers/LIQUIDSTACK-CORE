<?php

declare(strict_types=1);

use App\Core\Blog\PublicShell\BlogPublicShellCachePolicy;
use App\Core\Blog\PublicShell\BlogPublicShellSecurityContext;
use PHPUnit\Framework\TestCase;

final class BlogPublicShellCachePolicyTest extends TestCase
{
    public function testDefaultDoesNotChangeAnyResponseHeader(): void
    {
        $headers = ['Cache-Control' => 'public, max-age=60', 'Vary' => 'X-LiquidStack-Partial', 'Content-Type' => 'text/html'];
        self::assertSame($headers, BlogPublicShellCachePolicy::apply($headers, false));
        self::assertSame([], BlogPublicShellCachePolicy::apply([], false));
    }

    public function testOptInOverridesSharedCachingAndPreservesOtherHeaders(): void
    {
        $headers = ['Cache-Control' => 'public, max-age=60', 'Vary' => 'X-LiquidStack-Partial', 'Retry-After' => '300'];
        $private = BlogPublicShellCachePolicy::apply($headers, true);
        self::assertSame('no-store, private', $private['Cache-Control']);
        self::assertSame('X-LiquidStack-Partial', $private['Vary']);
        self::assertSame('300', $private['Retry-After']);
        self::assertSame('no-store, private', BlogPublicShellCachePolicy::apply([], true)['Cache-Control']);
    }

    public function testPreviewAndFailureRestrictionsRemainAndConflictingPublicIsRemoved(): void
    {
        foreach (['no-store, no-cache, must-revalidate', 'public, no-store, no-cache, must-revalidate'] as $cache) {
            $private = BlogPublicShellCachePolicy::apply(['Cache-Control' => $cache], true)['Cache-Control'];
            foreach (['no-store', 'no-cache', 'must-revalidate', 'private'] as $directive) {
                self::assertStringContainsString($directive, $private);
            }
            self::assertStringNotContainsString('public', $private);
        }
    }

    public function testCacheControlCannotBypassTheSecurityContextAllowlist(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new BlogPublicShellSecurityContext('fixednoncevalue00000000001', [
            'Content-Security-Policy' => "script-src 'nonce-fixednoncevalue00000000001'",
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
