<?php

declare(strict_types=1);

use App\Core\WebAdmin\Http\WebAdminPageAssets;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;
use PHPUnit\Framework\TestCase;

final class WebAdminShellRendererTest extends TestCase
{
    public function testFeatureAssetsCanBeRevisedWithoutAllowingUnvalidatedQueryStrings(): void
    {
        $assets = new WebAdminPageAssets(
            ['/assets/modules/accounts/accounts-admin.css'], ['/assets/modules/accounts/accounts-admin.js'], revision: 2
        );
        $html = (new \App\Core\WebAdmin\Http\WebAdminPageDocumentRenderer())->render('Usuarios', '', $assets);
        self::assertStringContainsString('accounts-admin.css?v=2"', $html);
        self::assertStringContainsString('accounts-admin.js?v=2"', $html);
        self::assertMatchesRegularExpression('/webadmin\.css\?v=[0-9a-f]{12}"/', $html);
        self::assertStringNotContainsString('webadmin.css?v=2"', $html);
        $this->expectException(InvalidArgumentException::class);
        new WebAdminPageAssets(['/assets/modules/accounts/accounts-admin.css?v=2']);
    }

    public function testAuthenticatedShellComposesNavigationInspectorAndAssets(): void
    {
        $context = new WebAdminShellContext(
            basePath: '/admin',
            logoutCsrf: 'private-csrf',
            activePath: '/blog/editor',
            showUsersLink: true,
            moduleNavigation: [
                new WebAdminNavigationItem(
                    'blog',
                    'Art&iacute;culos',
                    '/blog',
                    'blog.articles.view'
                ),
                new WebAdminNavigationItem(
                    'feature',
                    'Ruta reservada',
                    '/users/export',
                    'feature.users.export'
                ),
            ],
            trustedInspectorHtml: '<section aria-labelledby="tools-title">'
                . '<h2 id="tools-title">SEO</h2></section>',
            assets: new WebAdminPageAssets(
                [
                    '/assets/modules/blog/blog-admin.css',
                    '/assets/modules/blog/blog-admin.css',
                ],
                ['/assets/modules/blog/blog-editor.js']
            )
        );

        $html = (new WebAdminShellRenderer())->render(
            'Editor &amp; SEO',
            '<article aria-labelledby="page-title">'
                . '<h1 id="page-title">Editar</h1></article>',
            $context
        );

        self::assertSame(1, substr_count($html, '<main'));
        self::assertSame(1, substr_count($html, 'id="webadmin-main"'));
        self::assertStringContainsString(
            'href="/admin/blog" aria-current="page"',
            $html
        );
        $document = new DOMDocument();
        self::assertTrue($document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new DOMXPath($document);
        $website = $xpath->query('//nav//a[@href="/"]');
        self::assertCount(1, $website);
        self::assertSame('Ir a la web', trim($website[0]->textContent));
        self::assertStringNotContainsString(
            'href="/admin/users" aria-current="page"',
            $html
        );
        self::assertStringNotContainsString('/admin/users/export', $html);
        self::assertStringContainsString(
            'data-webadmin-shell-inspector',
            $html
        );
        self::assertStringContainsString(
            'data-webadmin-inspector-toggle',
            $html
        );
        self::assertStringContainsString(
            'aria-controls="webadmin-inspector" aria-expanded="true"',
            $html
        );
        self::assertStringContainsString(
            'data-webadmin-shell-toggle',
            $html
        );
        self::assertStringContainsString(
            'aria-label="Cerrar men&uacute;" data-webadmin-shell-toggle',
            $html
        );
        self::assertStringContainsString(
            'data-webadmin-inspector-toggle><span '
                . 'class="webadminShell-toggleIcon"',
            $html
        );
        self::assertSame(2, substr_count(
            $html,
            'data-webadmin-toggle-label'
        ));
        self::assertStringContainsString(
            'action="/admin/logout"',
            $html
        );
        self::assertStringContainsString(
            'name="csrf" value="private-csrf"',
            $html
        );
        self::assertSame(1, substr_count(
            $html,
            '/assets/modules/blog/blog-admin.css'
        ));
        self::assertSame(1, substr_count(
            $html,
            '/assets/modules/blog/blog-editor.js'
        ));
        self::assertStringContainsString(
            '<title>Editor &amp; SEO</title>',
            $html
        );
    }

    public function testShellWithoutInspectorOrLogoutOmitsBothControls(): void
    {
        $html = (new WebAdminShellRenderer())->render(
            'Resumen',
            '<article aria-labelledby="title"><h1 id="title">Resumen</h1>'
                . '</article>',
            new WebAdminShellContext('/admin', null)
        );

        self::assertStringNotContainsString(
            'data-webadmin-shell-inspector',
            $html
        );
        self::assertStringNotContainsString(
            'data-webadmin-inspector-toggle',
            $html
        );
        self::assertStringNotContainsString('action="/admin/logout"', $html);
        self::assertStringContainsString(
            'href="/admin" aria-current="page"',
            $html
        );
    }

    public function testBlogHasOneSidebarLinkAndMarksTheMostSpecificTab(): void
    {
        $renderer = new WebAdminShellRenderer();
        $context = new WebAdminShellContext('/control', null, '/blog/categories/edit', false, [
            new WebAdminNavigationItem('blog', 'Categor&iacute;as', '/blog/categories', 'blog.categories.view'),
            new WebAdminNavigationItem('blog', 'Art&iacute;culos', '/blog', 'blog.articles.view'),
        ]);
        $sidebar = $renderer->render('Blog', '<article></article>', $context);
        self::assertSame(1, substr_count($sidebar, 'aria-current="page"'));
        self::assertStringContainsString('href="/control/blog" aria-current="page"', $sidebar);
        self::assertStringNotContainsString('/control/blog/categories', $sidebar);
        $tabs = $renderer->blogTabs($context);
        self::assertSame(1, substr_count($tabs, 'aria-current="page"'));
        self::assertStringContainsString('href="/control/blog/categories" aria-current="page"', $tabs);
        self::assertStringContainsString('href="/control/blog">Artículos', $tabs);
        self::assertStringNotContainsString('settings/presentation', $tabs . $sidebar);
    }

    public function testBlogSidebarUsesFirstPermittedDestinationAndNeverAddsArticleAccess(): void
    {
        $renderer = new WebAdminShellRenderer();
        $settings = new WebAdminNavigationItem('blog', 'Estilo editorial', '/blog/settings/presentation', 'blog.settings.manage');
        $categories = new WebAdminNavigationItem('blog', 'Categorías', '/blog/categories', 'blog.categories.view');
        foreach ([[$settings], [$categories], [$settings, $categories]] as $items) {
            $entry = count($items) === 2 ? $categories : $items[0];
            $context = new WebAdminShellContext('/admin', null, $entry->suffix(), false, $items);
            $html = $renderer->render('Blog', '', $context);
            $tabs = $renderer->blogTabs($context);
            self::assertStringContainsString('href="/admin' . $entry->suffix() . '" aria-current="page"', $html);
            self::assertStringNotContainsString('href="/admin/blog"', $html . $tabs);
            self::assertSame(count($items) === 1, $tabs === '');
        }
        self::assertSame('', $renderer->blogTabs(new WebAdminShellContext('/admin', null)));
        self::assertSame('', $renderer->blogTabs(null));
    }

    public function testNavigationGroupsDecorateOnlyAlreadyAuthorizedLinks(): void
    {
        $html = (new WebAdminShellRenderer())->render('Editar', '<article><h1>Editar</h1></article>', new WebAdminShellContext(
            '/control', 'csrf', '/calendar/organizers/edit', true, [
                new WebAdminNavigationItem('blog', 'Artículos', '/blog', 'blog.articles.view'),
                new WebAdminNavigationItem('webadmin', 'Eventos', '/calendar', 'webadmin.calendar.view'),
                new WebAdminNavigationItem('webadmin', 'Organizadores', '/calendar/organizers', 'webadmin.calendar.organizers.view'),
                new WebAdminNavigationItem('accounts', 'Cuentas privadas', '/accounts', 'accounts.members.view'),
                new WebAdminNavigationItem('feature', 'Ruta reservada', '/users/export', 'feature.users.export'),
            ]
        ));
        $document = new DOMDocument();
        self::assertTrue($document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new DOMXPath($document);
        self::assertCount(4, $xpath->query('//nav/div[@class="webadminShell-navGroup"]'));
        self::assertCount(1, $xpath->query('//nav//a[@href="/control/blog"]'));
        self::assertCount(1, $xpath->query('//nav//a[@href="/control/users"]'));
        self::assertCount(1, $xpath->query('//nav//a[@href="/control/accounts"]'));
        self::assertCount(1, $xpath->query('//nav//a[@href="/control/calendar/organizers"][@aria-current="page"]'));
        self::assertCount(1, $xpath->query('//*[@aria-current="page"]'));
        self::assertCount(0, $xpath->query('//a[@href="/control/users/export"]'));
        self::assertCount(0, $xpath->query('//nav//*[name()="svg"][@tabindex or not(@aria-hidden="true")]'));
        self::assertCount(1, $xpath->query('//button[@data-webadmin-shell-backdrop][@hidden][@tabindex="-1"]'));
        self::assertCount(1, $xpath->query('//header//button[@data-webadmin-shell-toggle]'));
        self::assertCount(0, $xpath->query('//a[contains(@href,"/control/media")]'));
    }

    /**
     * @dataProvider invalidAssetProvider
     * @param list<string> $stylesheets
     * @param list<string> $scripts
     */
    public function testPageAssetsRejectExternalOrNonModulePaths(
        array $stylesheets,
        array $scripts
    ): void {
        $this->expectException(InvalidArgumentException::class);

        new WebAdminPageAssets($stylesheets, $scripts);
    }

    /** @return array<string, array{list<string>, list<string>}> */
    public static function invalidAssetProvider(): array
    {
        return [
            'external stylesheet' => [
                ['https://example.test/blog.css'],
                [],
            ],
            'nested project stylesheet' => [
                ['/assets/css/nested/app.css'],
                [],
            ],
            'project script outside a module' => [
                [],
                ['/assets/js/app.js'],
            ],
            'traversal' => [
                ['/assets/modules/blog/../blog.css'],
                [],
            ],
            'wrong script extension' => [
                [],
                ['/assets/modules/blog/blog.css'],
            ],
        ];
    }

    public function testContextDebugInfoNeverExposesCsrfOrInspectorHtml(): void
    {
        $context = new WebAdminShellContext(
            '/admin',
            'never-log-this-csrf',
            '/users',
            true,
            [],
            '<p>never-log-this-inspector</p>'
        );
        ob_start();
        var_dump($context);
        $debug = (string) ob_get_clean();

        self::assertStringNotContainsString('never-log-this-csrf', $debug);
        self::assertStringNotContainsString(
            'never-log-this-inspector',
            $debug
        );
    }
}
