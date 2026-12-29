<?php

declare(strict_types=1);

namespace Tests\Blog;

use App\Core\Blog\Admin\BlogArticleThumbnails;
use App\Core\Blog\Analytics\BlogArticleAnalyticsSummary;
use App\Core\Blog\BlogPostSummary;
use App\Core\Blog\BlogPostVariant;
use App\Core\Blog\Http\BlogAdminHtmlRenderer;
use App\Core\Blog\Seo\BlogSeoScore;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\WebAdmin\Media\PdoMediaRepository;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;

final class BlogAdminArticleListTest extends TestCase
{
    private const ONE = '10000000-0000-4000-8000-000000000001';
    private const TWO = '20000000-0000-4000-8000-000000000002';
    private const IMAGE = '30000000-0000-4000-8000-000000000003';
    private const COVER = '40000000-0000-4000-8000-000000000004';

    public function testCoverPriorityAndFallbackRespectThePrivateCatalogAndConfiguredPrefixes(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_sqlite es necesario.');
        }
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec(<<<'SQL'
            PRAGMA foreign_keys=ON;
            CREATE TABLE test_blog_post_localizations (id INTEGER PRIMARY KEY, public_id TEXT);
            CREATE TABLE test_blog_content_docs (id INTEGER PRIMARY KEY, localization_id INTEGER);
            CREATE TABLE test_blog_content_media (
                document_id INTEGER, block_public_id TEXT, role TEXT, media_asset_public_id TEXT, created_at TEXT
            );
            CREATE TABLE test_wa_media_assets (id INTEGER PRIMARY KEY, public_id TEXT, label TEXT);
            CREATE TABLE test_wa_media_variants (asset_id INTEGER, mime TEXT, width INTEGER);
            CREATE TABLE test_wa_media_quarantines (asset_id INTEGER);
            INSERT INTO test_blog_content_docs VALUES (11,1),(12,2);
            INSERT INTO test_wa_media_variants VALUES
                (1,'image/avif',480),(2,'image/avif',960),(2,'image/avif',320),(2,'image/png',100);
            SQL);
        $pdo->prepare('INSERT INTO test_blog_post_localizations VALUES (1,?),(2,?)')
            ->execute([self::ONE, self::TWO]);
        $pdo->prepare("INSERT INTO test_blog_content_media VALUES
            (11,'a','image',?,'2026-01-01'),(11,'b','cover',?,'2026-02-01'),
            (12,'a','poster',?,'2026-01-01'),(12,'b','image',?,'2026-02-01')")
            ->execute([self::IMAGE, self::COVER, self::COVER, self::IMAGE]);
        $pdo->prepare("INSERT INTO test_wa_media_assets VALUES (1,?,'Image'),(2,?,'Cover')")
            ->execute([self::IMAGE, self::COVER]);
        $thumbnails = new BlogArticleThumbnails(
            $pdo,
            MigrationScope::forTablePrefix('blog', 'test_blog_'),
            new PdoMediaRepository($pdo, WebAdminTableNames::fromPdo($pdo, 'test_wa_'), true)
        );
        self::assertSame([], $thumbnails->forLocalizations([]));
        $covers = $thumbnails->forLocalizations([self::ONE, self::TWO, self::ONE]);
        self::assertSame(['asset' => self::COVER, 'width' => 320], $covers[self::ONE]);
        self::assertSame(['asset' => self::IMAGE, 'width' => 480], $covers[self::TWO]);
        $pdo->exec('INSERT INTO test_wa_media_quarantines VALUES (2)');
        self::assertSame([self::TWO => $covers[self::TWO]], $thumbnails->forLocalizations([self::ONE, self::TWO]));
        self::assertSame([], $thumbnails->forLocalizations([self::ONE]));
    }

    public function testListOnlyExposesAllowedPrivatePicturesAndAnalyticsAndRetiresPublishedPosts(): void
    {
        $now = new DateTimeImmutable('2026-12-29T14:00:00Z');
        $summary = new BlogPostSummary(
            self::ONE, self::TWO, 'eu', 'test', 'Proba', BlogPostVariant::PUBLISHED, $now, 1, $now
        );
        $analytics = [self::TWO => new BlogArticleAnalyticsSummary(self::TWO, 123, 80, 20, 6000, 40, 30)];
        $images = [self::TWO => ['asset' => self::COVER, 'width' => 320]];
        $renderer = new BlogAdminHtmlRenderer();
        $html = $renderer->index(
            '/gestor/blog', [$summary], true, canViewMedia: true, canPublish: true,
            publicPaths: ['eu' => '/eu/blog'], csrf: 'fixture', canDelete: true,
            analyticsByLocalization: $analytics, showAnalytics: true,
            seoScoresByLocalization: [self::TWO => BlogSeoScore::fromCounts(9)], thumbnails: $images
        );
        self::assertStringContainsString('src="/gestor/media/file?asset=' . self::COVER . '&amp;width=320"', $html);
        self::assertStringContainsString('action="/gestor/blog/posts/unpublish"', $html);
        self::assertStringNotContainsString('action="/gestor/blog/posts/trash"', $html);
        self::assertStringContainsString('data-webadmin-dialog', $html);
        self::assertSame(1, preg_match('~<div class="blogAdminPage__quickMetrics">(.*?)</div>~s', $html, $matches));
        self::assertStringContainsString('SEO 82%', strip_tags($matches[1]));
        self::assertStringContainsString('Vistas 123', strip_tags($matches[1]));
        self::assertStringContainsString(
            '<summary class="blogAdminPage__action blogAdminPage__action--metrics"'
            . ' title="Detalles y m&eacute;tricas" aria-label="Detalles y m&eacute;tricas"'
            . ' aria-describedby="blog-row-title-' . self::TWO . '">',
            $html
        );
        self::assertStringNotContainsString('blogAdminPage__action--url', $html);
        self::assertStringContainsString(
            'data-blog-quick-edit="/gestor/blog/posts/quick-edit?post=' . self::ONE . '&amp;locale=eu"'
            . ' aria-expanded="false" aria-controls="blog-quick-' . self::TWO . '" title="Edición rápida"',
            $html
        );
        self::assertStringContainsString('id="blog-quick-' . self::TWO . '" aria-label="Edición rápida"', $html);
        self::assertStringContainsString('class="blogAdminPage__scoreDetail"><dt>SEO</dt><dd>', $html);

        $read = $renderer->index(
            '/gestor/blog', [$summary], false, analyticsByLocalization: $analytics, thumbnails: $images
        );
        self::assertStringNotContainsString(self::COVER, $read);
        self::assertStringNotContainsString('/media/file', $read);
        self::assertStringNotContainsString('blogAdminPage__action--edit', $read);
        self::assertStringNotContainsString('blogAdminPage__editTitle', $read);
        self::assertStringNotContainsString('data-blog-quick-edit', $read);
        self::assertStringNotContainsString('Vistas', $read);
        self::assertStringNotContainsString('123</strong>', $read);
    }
}
