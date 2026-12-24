<?php

declare(strict_types=1);

use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Http\WebAdminShellContextFactory;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalog;
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Forms/FormsFixture.php';

final class WebAdminShellActiveSectionTest extends TestCase
{
    public function testFullPathsAndSuffixesSelectOnlyTheClosestPermittedLink(): void
    {
        $fixture = new FormsFixture();
        $authorization = new WebAdminAuthorizationService(
            $fixture->pdo, WebAdminTableNames::fromPdo($fixture->pdo, 'wa_'), $fixture->clock
        );
        $links = new WebAdminNavigationCatalog([
            new WebAdminNavigationItem('webadmin', 'Calendar', '/calendar', 'webadmin.calendar.view'),
            new WebAdminNavigationItem('webadmin', 'Categorías', '/calendar/categories', 'webadmin.calendar.view'),
            new WebAdminNavigationItem('webadmin', 'Formularios', '/forms', 'webadmin.forms.view'),
        ]);
        $factory = new WebAdminShellContextFactory('/gestion', $authorization, $links);
        foreach ([
            '/gestion/calendar' => '/calendar',
            '/gestion/calendar/categories/edit' => '/calendar/categories',
            '/gestion/forms' => '/forms',
            '/forms' => '/forms',
            '/gestionados/calendar' => null,
        ] as $path => $active) {
            $context = $factory->create($fixture->sid, $fixture->csrf, $path);
            $html = (new WebAdminShellRenderer())->render('Page', '<h1>Page</h1>', $context);
            self::assertSame($active === null ? 0 : 1, substr_count($html, 'aria-current="page"'), $path);
            if ($active !== null) {
                self::assertStringContainsString('href="/gestion' . $active . '" aria-current="page"', $html);
            }
        }
        $fixture->pdo->exec("DELETE FROM wa_role_capabilities WHERE capability_id=(SELECT id FROM wa_capabilities WHERE code='webadmin.forms.view')");
        $context = $factory->create($fixture->sid, $fixture->csrf, '/gestion/forms');
        $html = (new WebAdminShellRenderer())->render('Page', '<h1>Page</h1>', $context);
        self::assertStringNotContainsString('href="/gestion/forms"', $html);
        self::assertStringNotContainsString('aria-current="page"', $html);
    }
}
