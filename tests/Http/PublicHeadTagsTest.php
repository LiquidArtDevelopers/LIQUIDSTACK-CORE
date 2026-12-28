<?php

declare(strict_types=1);

use App\Core\Blog\PublicShell\BlogPublicShellDefaultSecurityPolicy;
use App\Core\Http\PublicHeadTags;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicConfig;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicSecurity;
use PHPUnit\Framework\TestCase;

final class PublicHeadTagsTest extends TestCase
{
    private const ENV = [
        'RAIZ' => 'https://site.example',
        'DEV_MODE' => '0',
        'GTM_ID' => 'GTM-A123456',
        'COOKIE_LAD_KEY' => 'test-only',
        'COOKIE_LAD_COLOR' => 'ABCDEF',
    ];

    public function testMissingOrInvalidConfigurationAddsNoScriptsOrOrigins(): void
    {
        foreach ([null, ' ', [], 14, '" onload="bad', "GTM-ABC\nX", '<script>'] as $value) {
            $environment = ['GTM_ID' => $value, 'COOKIE_LAD_KEY' => $value, 'DEV_MODE' => '0'];
            self::assertSame('', PublicHeadTags::gtm($environment));
            self::assertSame('', PublicHeadTags::cookieLad($environment));
            self::assertSame([], PublicHeadTags::sources($environment));
        }
        self::assertSame('', PublicHeadTags::gtm(['GTM_ID'=>'G-INVALID']));
        self::assertSame('', PublicHeadTags::gtm([]));
        self::assertSame('', PublicHeadTags::cookieLad([]));
    }

    public function testIndependentTagsInPublicHeadWithNoAdditionalGates(): void
    {
        $manager = ['GTM_ID' => ' GTM-A123456 '];
        $widget = ['COOKIE_LAD_KEY' => 'test-only', 'COOKIE_LAD_COLOR' => '#ABCDEF'];
        $expected = <<<'HTML'
<script async src="https://www.googletagmanager.com/gtm.js?id=GTM-A123456"></script>
<script>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());
</script>
HTML;
        self::assertSame($expected, PublicHeadTags::gtm($manager));
        self::assertSame('', PublicHeadTags::cookieLad($manager));
        self::assertSame('', PublicHeadTags::gtm($widget));
        self::assertSame(
            '<script defer src="https://webda.eus/apis/cookielad/loader.js?key=test-only&amp;color=abcdef&amp;v=1.802"></script>',
            PublicHeadTags::cookieLad($widget)
        );
        self::assertStringContainsString('color=000000', PublicHeadTags::cookieLad(['COOKIE_LAD_COLOR'=>'" bad'] + $widget));
        self::assertSame($expected, PublicHeadTags::gtm(self::ENV, '" onload="bad'));
        self::assertSame($expected, PublicHeadTags::gtm(['DEV_MODE'=>'1'] + self::ENV));
        self::assertNotContains('https://webda.eus', PublicHeadTags::sources($manager)['script']);
        self::assertSame(['https://webda.eus'], PublicHeadTags::sources($widget)['script']);
    }

    public function testNoncesAndPublicPolicyForBlogAndCalendar(): void
    {
        $policy = BlogPublicShellDefaultSecurityPolicy::fromEnvironment(self::ENV);
        $blog = $policy->context();
        $calendar = new CalendarPublicSecurity(self::ENV, new CalendarPublicConfig());
        self::assertNotSame($blog->nonce(), $policy->context()->nonce());
        foreach ([[$blog->nonce(), $blog->headers()], [$calendar->nonce, $calendar->headers]] as [$nonce,$headers]) {
            $csp = $headers['Content-Security-Policy'];
            self::assertStringContainsString("'nonce-$nonce' 'strict-dynamic'", $csp);
            self::assertMatchesRegularExpression('~connect-src [^;]*https://webda\.eus\b~', $csp);
            self::assertMatchesRegularExpression('~connect-src [^;]*https://region1\.google-analytics\.com\b~', $csp);
            self::assertDoesNotMatchRegularExpression("~script-src [^;]*'unsafe-(inline|eval)'~", $csp);
            $html = PublicHeadTags::gtm(self::ENV, $nonce) . PublicHeadTags::cookieLad(self::ENV, $nonce);
            self::assertSame(3, substr_count($html, '<script nonce="' . $nonce . '"'));
        }
        $empty = BlogPublicShellDefaultSecurityPolicy::fromEnvironment([])->context();
        self::assertStringNotContainsString('googletagmanager', $empty->headers()['Content-Security-Policy']);
        self::assertStringNotContainsString('webda.eus', $empty->headers()['Content-Security-Policy']);
    }
}
