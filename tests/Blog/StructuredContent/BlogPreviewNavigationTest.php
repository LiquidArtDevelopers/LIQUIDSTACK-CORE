<?php

declare(strict_types=1);

namespace Tests\Blog\StructuredContent;

use App\Core\Blog\PublicDelivery\BlogPublicMediaRoute;
use App\Core\Blog\PublicFeed\BlogPublicCardThumbnail;
use App\Core\Blog\PublicFeed\BlogPublicCardThumbnailCandidate;
use App\Core\Blog\StructuredContent\Rendering\BlogPreviewNavigation;
use PHPUnit\Framework\TestCase;

final class BlogPreviewNavigationTest extends TestCase
{
    public function testRendersLocalizedHeadingsAndPublicMediaWithEscapedLabels(): void
    {
        $path = BlogPublicMediaRoute::path('37000000-0000-4000-8000-000000000001', 480);
        $thumbnail = new BlogPublicCardThumbnail('Gela "berria"', [
            new BlogPublicCardThumbnailCandidate($path, 480, 360),
        ]);
        $context = [
            'index' => '/albisteak/',
            'latest' => true,
            'related' => [[
                'url' => '/albisteak/basoa/',
                'locale' => 'eu',
                'h1' => 'Basoa & eskola',
                'excerpt' => '<Gure txokoa>',
                'published_at' => '2030-01-03T08:00:00+00:00',
                'thumbnail' => $thumbnail->toResourceData(),
            ]],
        ];
        $html = BlogPreviewNavigation::render('eu', $context);
        self::assertStringContainsString('Azken albisteak', $html);
        self::assertStringContainsString('Albiste guztiak ikusi', $html);
        self::assertStringContainsString('href="/albisteak/" rel="up"', $html);
        self::assertStringContainsString('href="/albisteak/basoa/">Basoa &amp; eskola', $html);
        self::assertStringContainsString('&lt;Gure txokoa&gt;', $html);
        self::assertStringContainsString('src="' . $path . '"', $html);
        self::assertStringContainsString('alt="Gela &quot;berria&quot;"', $html);
        self::assertStringContainsString('width="480" height="360"', $html);
        $context['latest'] = false;
        self::assertStringContainsString('Lotutako albisteak', BlogPreviewNavigation::render('eu', $context));
    }

    public function testSkipsForeignLocalesAndNonLocalLinksWithoutLosingAValidCard(): void
    {
        $html = BlogPreviewNavigation::render('es', [
            'index' => '//outside.example.test/',
            'related' => [
                ['locale' => 'eu', 'url' => '/eu/bertan/', 'h1' => 'Bertan'],
                ['locale' => 'es', 'url' => 'https://outside.example.test/', 'h1' => 'Otro'],
                [
                    'locale' => 'es',
                    'url' => '/noticias/aula/',
                    'h1' => 'Aula',
                    'thumbnail' => ['src' => '//outside.example.test/img.avif'],
                ],
            ],
        ]);
        self::assertStringContainsString('Noticias relacionadas', $html);
        self::assertStringContainsString('href="/noticias/aula/"', $html);
        self::assertStringNotContainsString('Bertan', $html);
        self::assertStringNotContainsString('outside.example.test', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertSame('', BlogPreviewNavigation::render('eu', []));
    }
}
