<?php

declare(strict_types=1);

use App\Core\Modules\ModuleCatalog;
use App\Core\Modules\ModulePublishedSourceFinder;
use PHPUnit\Framework\TestCase;

final class CanonicalModuleDistributionTest extends TestCase
{
    public function testOptionalModulesPublishOnlyTheirDeclaredManagedFiles(): void
    {
        $root = dirname(__DIR__, 2);
        $catalog = ModuleCatalog::fromCoreRoot($root);

        $webadminFiles = [[
            'source' => 'published/.php.ini',
            'target' => 'public/.php.ini',
            'type' => 'file',
            'policy' => 'install_if_missing',
            'group' => 'module:webadmin:public/.php.ini',
            'track_state' => true,
        ], [
            'source' => 'published/assets',
            'target' => 'public/assets/modules/webadmin',
            'type' => 'dir',
            'policy' => 'managed_hash',
            'group' => 'module:webadmin:public/assets/modules/webadmin',
            'track_state' => true,
        ]];
        // Calendar is intrinsic to WebAdmin. Keep an exact project-owned target
        // allowlist rather than allowing an entire App, config or source tree.
        foreach ([
            ['App/app/showroom/calendarDemo.php', 'calendar-public-support'],
            ['App/app/_moduleCalendarPublicCollections.php', 'calendar-public-support'],
            ['App/app/_moduleCalendarPublicEvent.php', 'calendar-public-support'],
            ['App/app/_moduleCalendarPublicIndex.php', 'calendar-public-support'],
            ['App/app/_moduleCalendarPublicShell.php', 'calendar-public-support'],
            ['App/config/languages/calendar/en.json', 'calendar-public-support', 'merge_json_additive'],
            ['App/config/languages/calendar/es.json', 'calendar-public-support', 'merge_json_additive'],
            ['App/config/languages/calendar/eu.json', 'calendar-public-support', 'merge_json_additive'],
            ['App/controllers/_calendarResources.php', 'calendar-public-support'],
            ['App/controllers/heroCalendar01.php', 'resource-heroCalendar01'],
            ['App/controllers/moduleCalendarGrid01.php', 'resource-moduleCalendarGrid01'],
            ['App/controllers/sectionCalendar01.php', 'resource-sectionCalendar01'],
            ['App/controllers/sectionCalendarEvent01.php', 'resource-sectionCalendarEvent01'],
            ['App/controllers/sectionCalendarSlider01.php', 'resource-sectionCalendarSlider01'],
            ['App/templates/_heroCalendar01.html', 'resource-heroCalendar01'],
            ['App/templates/_moduleCalendarGrid01.html', 'resource-moduleCalendarGrid01'],
            ['App/templates/_sectionCalendar01.html', 'resource-sectionCalendar01'],
            ['App/templates/_sectionCalendarEvent01.html', 'resource-sectionCalendarEvent01'],
            ['App/templates/_sectionCalendarSlider01.html', 'resource-sectionCalendarSlider01'],
            ['App/views/calendar-event.php', 'calendar-public-support'],
            ['App/views/calendar-index.php', 'calendar-public-support'],
            ['src/js/calendar.js', 'calendar-public-support'],
            ['src/js/resources/_moduleCalendarGrid01.js', 'resource-moduleCalendarGrid01'],
            ['src/js/resources/_sectionCalendarSlider01.js', 'resource-sectionCalendarSlider01'],
            ['src/scss/calendar.scss', 'calendar-public-support'],
            ['src/scss/resources/_heroCalendar01.scss', 'resource-heroCalendar01'],
            ['src/scss/resources/_moduleCalendarGrid01.scss', 'resource-moduleCalendarGrid01'],
            ['src/scss/resources/_sectionCalendar01.scss', 'resource-sectionCalendar01'],
            ['src/scss/resources/_sectionCalendarEvent01.scss', 'resource-sectionCalendarEvent01'],
            ['src/scss/resources/_sectionCalendarSlider01.scss', 'resource-sectionCalendarSlider01'],
        ] as $file) {
            $webadminFiles[] = [
                'source' => 'resources/project/' . $file[0],
                'target' => $file[0],
                'type' => 'file',
                'policy' => $file[2] ?? 'managed_hash',
                'group' => 'module:webadmin:' . $file[1],
                'track_state' => true,
            ];
        }
        self::assertSame($webadminFiles, $catalog->get('webadmin')->projectFiles());

        $blog = $catalog->get('blog');
        self::assertSame([
            'artBlogArticle01',
            'moduleBlogArchive01',
            'moduleBlogCategoryBar01',
            'moduleBlogFilters01',
            'moduleBlogGrid02',
            'moduleBlogPagination01',
            'moduleBlogResults01',
            'moduleBlogSearch01',
            'sectionBlogCatalog01',
            'sectionBlogCatalog02',
            'sectionBlogFeatured01',
            'sectionBlogGrid01',
            'sectionBlogList01',
            'sectionBlogRelated01',
            'sectionBlogSlider01',
            'sectionBlogSlider02',
            'sectionBlogStack01',
        ], $blog->resources());
        self::assertCount(70, $blog->projectFiles());

        $targets = array_column($blog->projectFiles(), 'target');
        self::assertSame($targets, array_values(array_unique($targets)));
        foreach ([
            'public/assets/modules/blog',
            'App/app/_moduleBlogPublicArticle.php',
            'App/views/blog-article.php',
            'src/js/blogArticle.js',
            'src/scss/blogArticle.scss',
            'App/app/_moduleBlogPublicCollections.php',
            'App/app/_moduleBlogPublicIndex.php',
            'App/controllers/_moduleBlogResources.php',
            'src/js/modules/blog/blogCollectionLoader.js',
            'App/controllers/artBlogArticle01.php',
            'App/templates/_artBlogArticle01.html',
            'src/scss/_blogEditorialPalette.scss',
            'src/scss/resources/_artBlogArticle01.scss',
            'App/controllers/moduleBlogArchive01.php',
            'App/templates/_moduleBlogArchive01.html',
            'src/scss/resources/_moduleBlogArchive01.scss',
            'App/controllers/moduleBlogCategoryBar01.php',
            'App/templates/_moduleBlogCategoryBar01.html',
            'src/scss/resources/_moduleBlogCategoryBar01.scss',
            'App/controllers/moduleBlogFilters01.php',
            'App/templates/_moduleBlogFilters01.html',
            'src/scss/resources/_moduleBlogFilters01.scss',
            'src/js/resources/_moduleBlogFilters01.js',
            'App/controllers/moduleBlogPagination01.php',
            'App/templates/_moduleBlogPagination01.html',
            'src/scss/resources/_moduleBlogPagination01.scss',
            'src/js/resources/_moduleBlogPagination01.js',
            'App/controllers/moduleBlogResults01.php',
            'App/templates/_moduleBlogResults01.html',
            'src/scss/resources/_moduleBlogResults01.scss',
            'App/controllers/moduleBlogSearch01.php',
            'App/templates/_moduleBlogSearch01.html',
            'src/scss/resources/_moduleBlogSearch01.scss',
            'App/controllers/sectionBlogCatalog01.php',
            'App/templates/_sectionBlogCatalog01.html',
            'src/scss/resources/_sectionBlogCatalog01.scss',
            'App/controllers/sectionBlogCatalog02.php',
            'App/templates/_sectionBlogCatalog02.html',
            'src/scss/resources/_sectionBlogCatalog02.scss',
            'App/controllers/sectionBlogFeatured01.php',
            'App/controllers/sectionBlogGrid01.php',
            'App/controllers/moduleBlogGrid02.php',
            'App/templates/_moduleBlogGrid02.html',
            'src/scss/resources/_moduleBlogGrid02.scss',
            'src/js/resources/_moduleBlogGrid02.js',
            'App/controllers/sectionBlogList01.php',
            'App/controllers/sectionBlogRelated01.php',
            'App/templates/_sectionBlogRelated01.html',
            'src/scss/resources/_sectionBlogRelated01.scss',
            'App/controllers/sectionBlogSlider01.php',
            'src/js/resources/_sectionBlogSlider01.js',
            'App/controllers/sectionBlogSlider02.php',
            'App/templates/_sectionBlogSlider02.html',
            'src/scss/resources/_sectionBlogSlider02.scss',
            'src/js/resources/_sectionBlogSlider02.js',
            'App/controllers/sectionBlogStack01.php',
            'App/templates/_sectionBlogStack01.html',
            'src/scss/resources/_sectionBlogStack01.scss',
            'src/js/resources/_sectionBlogStack01.js',
            'App/views/showroom/_blog.php',
            'src/scss/showroom/blog.scss',
            'src/js/showroom/blog.js',
        ] as $target) {
            self::assertContains($target, $targets);
        }

        $published = array_keys(
            ModulePublishedSourceFinder::currentManagedFiles($catalog)
        );
        foreach ([
            'modules/blog/published/assets/blog-admin.css',
            'modules/blog/published/assets/blog-admin-list.js',
            'modules/blog/published/assets/blog-analytics.js',
            'modules/blog/published/assets/blog-editor.js',
            'modules/blog/published/assets/blog-public.css',
            'modules/blog/published/assets/blog-public.js',
            'modules/blog/published/assets/flags/es.svg',
            'modules/blog/published/assets/flags/es-pv.svg',
            'modules/blog/published/assets/flags/gb.svg',
            'modules/blog/published/assets/flags/LICENSE.flag-icons.txt',
            'modules/blog/published/assets/icons/position-center.svg',
            'modules/blog/published/assets/icons/position-left.svg',
            'modules/blog/published/assets/icons/position-right.svg',
            'modules/blog/resources/project/App/app/_moduleBlogPublicArticle.php',
            'modules/blog/resources/project/App/views/blog-article.php',
            'modules/blog/resources/project/src/js/blogArticle.js',
            'modules/blog/resources/project/src/scss/blogArticle.scss',
            'modules/blog/resources/project/App/app/_moduleBlogPublicCollections.php',
            'modules/blog/resources/project/App/app/_moduleBlogPublicIndex.php',
            'modules/blog/resources/project/App/controllers/_moduleBlogResources.php',
            'modules/blog/resources/project/src/js/modules/blog/blogCollectionLoader.js',
            'modules/blog/resources/project/App/controllers/artBlogArticle01.php',
            'modules/blog/resources/project/App/templates/_artBlogArticle01.html',
            'modules/blog/resources/project/App/controllers/moduleBlogArchive01.php',
            'modules/blog/resources/project/App/templates/_moduleBlogArchive01.html',
            'modules/blog/resources/project/App/controllers/moduleBlogCategoryBar01.php',
            'modules/blog/resources/project/App/templates/_moduleBlogCategoryBar01.html',
            'modules/blog/resources/project/App/controllers/moduleBlogFilters01.php',
            'modules/blog/resources/project/App/controllers/moduleBlogPagination01.php',
            'modules/blog/resources/project/App/templates/_moduleBlogPagination01.html',
            'modules/blog/resources/project/src/js/resources/_moduleBlogPagination01.js',
            'modules/blog/resources/project/App/controllers/moduleBlogResults01.php',
            'modules/blog/resources/project/App/templates/_moduleBlogResults01.html',
            'modules/blog/resources/project/src/scss/resources/_moduleBlogResults01.scss',
            'modules/blog/resources/project/App/controllers/moduleBlogSearch01.php',
            'modules/blog/resources/project/App/templates/_moduleBlogSearch01.html',
            'modules/blog/resources/project/App/controllers/sectionBlogCatalog01.php',
            'modules/blog/resources/project/App/templates/_sectionBlogCatalog01.html',
            'modules/blog/resources/project/src/scss/resources/_sectionBlogCatalog01.scss',
            'modules/blog/resources/project/App/controllers/sectionBlogCatalog02.php',
            'modules/blog/resources/project/App/templates/_sectionBlogCatalog02.html',
            'modules/blog/resources/project/src/scss/resources/_sectionBlogCatalog02.scss',
            'modules/blog/resources/project/App/controllers/sectionBlogGrid01.php',
            'modules/blog/resources/project/App/templates/_sectionBlogGrid01.html',
            'modules/blog/resources/project/App/controllers/moduleBlogGrid02.php',
            'modules/blog/resources/project/App/templates/_moduleBlogGrid02.html',
            'modules/blog/resources/project/App/controllers/sectionBlogRelated01.php',
            'modules/blog/resources/project/App/templates/_sectionBlogRelated01.html',
            'modules/blog/resources/project/App/views/showroom/_blog.php',
            'modules/blog/resources/project/src/js/resources/_moduleBlogFilters01.js',
            'modules/blog/resources/project/src/js/resources/_sectionBlogSlider01.js',
            'modules/blog/resources/project/App/controllers/sectionBlogSlider02.php',
            'modules/blog/resources/project/App/templates/_sectionBlogSlider02.html',
            'modules/blog/resources/project/src/js/resources/_sectionBlogSlider02.js',
            'modules/blog/resources/project/App/controllers/sectionBlogStack01.php',
            'modules/blog/resources/project/App/templates/_sectionBlogStack01.html',
            'modules/blog/resources/project/src/js/resources/_sectionBlogStack01.js',
            'modules/blog/resources/project/src/js/showroom/blog.js',
            'modules/blog/resources/project/src/scss/resources/_sectionBlogGrid01.scss',
            'modules/blog/resources/project/src/scss/resources/_moduleBlogGrid02.scss',
            'modules/blog/resources/project/src/scss/resources/_sectionBlogSlider02.scss',
            'modules/blog/resources/project/src/scss/resources/_sectionBlogStack01.scss',
            'modules/blog/resources/project/src/scss/resources/_moduleBlogArchive01.scss',
            'modules/blog/resources/project/src/scss/resources/_sectionBlogRelated01.scss',
            'modules/blog/resources/project/src/scss/_blogEditorialPalette.scss',
            'modules/blog/resources/project/src/scss/resources/_artBlogArticle01.scss',
            'modules/blog/resources/project/src/scss/showroom/blog.scss',
            'modules/commerce/resources/project/App/views/showroom/_commerce.php',
            'modules/commerce/resources/project/App/controllers/moduleCourseCatalog01.php',
            'modules/commerce/resources/project/App/includes/_moduleCourseCatalog01.php',
            'modules/commerce/resources/project/App/templates/_moduleCourseCatalog01.html',
            'modules/commerce/resources/project/App/views/scheduled/portal.php',
            'modules/commerce/resources/project/src/js/resources/_moduleCourseCatalog01.js',
            'modules/commerce/resources/project/src/scss/resources/_moduleCourseCatalog01.scss',
            'modules/commerce/resources/project/public/assets/scheduled-push/sw.js',
            'modules/commerce/resources/project/App/app/commerce/CommerceStockCard.php',
            'modules/commerce/resources/project/App/controllers/sectionCommerceStock01.php',
            'modules/commerce/resources/project/App/templates/_sectionCommerceStock01.html',
            'modules/commerce/resources/project/App/templates/_sectionCommerceStock01Button.html',
            'modules/commerce/resources/project/App/templates/_sectionCommerceStock01Card.html',
            'modules/commerce/resources/project/App/templates/_sectionCommerceStock01Empty.html',
            'modules/commerce/resources/project/App/templates/_sectionCommerceStock01Form.html',
            'modules/commerce/resources/project/App/templates/_sectionCommerceStock01Image.html',
            'modules/commerce/resources/project/src/js/resources/_sectionCommerceStock01.js',
            'modules/commerce/resources/project/src/scss/resources/_sectionCommerceStock01.scss',
            'modules/commerce/resources/project/src/js/showroom/commerce.js',
            'modules/commerce/resources/project/src/scss/showroom/commerce.scss',
            'modules/webadmin/published/assets/webadmin.css',
            'modules/webadmin/published/assets/webadmin.js',
            'modules/webadmin/published/assets/webadmin-communications.css',
            'modules/webadmin/published/assets/webadmin-communications.js',
            'modules/webadmin/published/assets/webadmin-dashboard.css',
            'modules/webadmin/published/assets/webadmin-media-picker.css',
            'modules/webadmin/published/assets/webadmin-media-picker.js',
            'modules/webadmin/published/assets/webadmin-rates.css',
            'modules/webadmin/published/assets/webadmin-rates.js',
            'modules/webadmin/published/assets/webadmin-school-documents.css',
            'modules/webadmin/published/assets/webadmin-school-documents.js',
            'modules/webadmin/published/assets/webadmin-social.css',
            'modules/webadmin/published/assets/webadmin-social.js',
            'modules/webadmin/published/assets/webadmin-calendar.css',
            'modules/webadmin/published/assets/webadmin-calendar.js',
            'modules/webadmin/published/assets/communications/audience.css',
            'modules/webadmin/published/assets/communications/audience.js',
            'modules/webadmin/published/assets/communications/compose.js',
            'modules/webadmin/published/assets/communications/composer.css',
            'modules/webadmin/published/assets/communications/desk.css',
            'modules/webadmin/published/assets/communications/desk.js',
            'modules/webadmin/published/assets/communications/dialog-motion.js',
            'modules/webadmin/published/assets/communications/dialog-water.js',
            'modules/webadmin/published/assets/communications/editor.js',
            'modules/webadmin/published/assets/communications/hero05-water.js',
            'modules/webadmin/published/assets/communications/library.js',
            'modules/webadmin/published/assets/forms-admin.css',
            'modules/webadmin/published/assets/forms-admin.js',
            'modules/webadmin/published/assets/imagotipo-l17s-white.svg',
            'modules/webadmin/published/assets/lad-liquid-metal.webp',
        ] as $source) {
            self::assertContains($source, $published);
        }
        foreach (array_slice($webadminFiles, 2) as $file) {
            $source = 'modules/webadmin/' . $file['source'];
            if ($file['policy'] === 'managed_hash') {
                self::assertContains($source, $published);
            } else {
                // Additive locale catalogs are declared above, not hash-managed.
                self::assertNotContains($source, $published);
            }
        }
        foreach (['Page', 'Login', 'Recover', 'Reset', 'Private'] as $page) {
            self::assertContains('modules/accounts/resources/project/App/app/_moduleAccounts' . $page . '.php', $published);
        }
        self::assertContains('modules/accounts/published/admin/accounts-admin.js', $published);
        self::assertContains('modules/accounts/published/admin/accounts-admin.css', $published);
        // The sign-in artwork and Forms belong to WebAdmin's published directory.
        // Neither requires the consumer to install an additional module.
        self::assertSame([
            'modules/webadmin/published/assets/communications/audience.css',
            'modules/webadmin/published/assets/communications/audience.js',
            'modules/webadmin/published/assets/communications/compose.js',
            'modules/webadmin/published/assets/communications/composer.css',
            'modules/webadmin/published/assets/communications/desk.css',
            'modules/webadmin/published/assets/communications/desk.js',
            'modules/webadmin/published/assets/communications/dialog-motion.js',
            'modules/webadmin/published/assets/communications/dialog-water.js',
            'modules/webadmin/published/assets/communications/editor.js',
            'modules/webadmin/published/assets/communications/hero05-water.js',
            'modules/webadmin/published/assets/communications/library.js',
            'modules/webadmin/published/assets/forms-admin.css',
            'modules/webadmin/published/assets/forms-admin.js',
            'modules/webadmin/published/assets/imagotipo-l17s-white.svg',
            'modules/webadmin/published/assets/lad-filaments.webp',
            'modules/webadmin/published/assets/lad-liquid-metal.webp',
            'modules/webadmin/published/assets/webadmin-access.css',
            'modules/webadmin/published/assets/webadmin-access.js',
            'modules/webadmin/published/assets/webadmin-calendar.css',
            'modules/webadmin/published/assets/webadmin-calendar.js',
            'modules/webadmin/published/assets/webadmin-communications.css',
            'modules/webadmin/published/assets/webadmin-communications.js',
            'modules/webadmin/published/assets/webadmin-dashboard.css',
            'modules/webadmin/published/assets/webadmin-media-picker.css',
            'modules/webadmin/published/assets/webadmin-media-picker.js',
            'modules/webadmin/published/assets/webadmin-rates.css',
            'modules/webadmin/published/assets/webadmin-rates.js',
            'modules/webadmin/published/assets/webadmin-school-documents.css',
            'modules/webadmin/published/assets/webadmin-school-documents.js',
            'modules/webadmin/published/assets/webadmin-social.css',
            'modules/webadmin/published/assets/webadmin-social.js',
            'modules/webadmin/published/assets/webadmin.css',
            'modules/webadmin/published/assets/webadmin.js',
        ], array_values(array_filter($published, static fn (string $source): bool =>
            str_starts_with($source, 'modules/webadmin/published/assets/')
        )));
        self::assertContains('modules/commerce/resources/project/App/app/commerce/CommerceSelection.php', $published);
        self::assertContains('modules/commerce/resources/project/src/js/resources/_commerceBasket.js', $published);
        self::assertContains('modules/commerce/published/assets/admin.css', $published);
        self::assertContains('modules/commerce/published/assets/admin.js', $published);
        foreach ([
            'blog-redaction.js',
            'redaction/bundle.js',
            'redaction/editor.css',
            'redaction/index.html',
            'redaction/picker.css',
        ] as $asset) {
            self::assertContains('modules/blog/published/assets/' . $asset, $published);
        }
        self::assertCount(227, $published);
    }
}
