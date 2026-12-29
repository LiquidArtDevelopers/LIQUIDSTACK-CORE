<?php

declare(strict_types=1);

namespace Tests\Commerce;

use App\Core\Commerce\CommerceCapabilities;
use App\Core\Modules\Commerce\CommerceInquiryWebAdminNavigationProvider;
use App\Core\Modules\Commerce\CommerceTaxonomyWebAdminNavigationProvider;
use App\Core\Modules\Commerce\CommerceWebAdminNavigationProvider;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;
use PHPUnit\Framework\TestCase;

final class CommerceNavigationProviderTest extends TestCase
{
    public function testCommerceNavigationUsesIndependentCapabilities(): void
    {
        $catalog = (new CommerceWebAdminNavigationProvider())
            ->webAdminNavigationItem();
        $taxonomies = (new CommerceTaxonomyWebAdminNavigationProvider())
            ->webAdminNavigationItem();
        $inquiries = (new CommerceInquiryWebAdminNavigationProvider())
            ->webAdminNavigationItem();

        self::assertSame('commerce', $catalog->module());
        self::assertSame('Productos', $catalog->label());
        self::assertSame('Solicitudes', $inquiries->label());
        self::assertSame('/commerce', $catalog->suffix());
        self::assertSame(
            CommerceCapabilities::PRODUCTS_VIEW,
            $catalog->requiredCapability()
        );
        self::assertSame('/commerce/taxonomies', $taxonomies->suffix());
        self::assertSame(
            CommerceCapabilities::TAXONOMIES_VIEW,
            $taxonomies->requiredCapability()
        );
        self::assertSame('/commerce/inquiries', $inquiries->suffix());
        self::assertSame(
            CommerceCapabilities::INQUIRIES_VIEW,
            $inquiries->requiredCapability()
        );
        self::assertSame(9, count(CommerceCapabilities::all()));
        self::assertSame(
            CommerceCapabilities::all(),
            array_values(array_unique(CommerceCapabilities::all()))
        );
    }

    public function testSidebarKeepsTaxonomyAccessForUsersWithoutTheProductList(): void
    {
        $catalog = (new CommerceWebAdminNavigationProvider())->webAdminNavigationItem();
        $taxonomies = (new CommerceTaxonomyWebAdminNavigationProvider())->webAdminNavigationItem();
        $inquiries = (new CommerceInquiryWebAdminNavigationProvider())->webAdminNavigationItem();
        $renderer = new WebAdminShellRenderer();
        // The shell receives only the entries authorized for this session, in any order.
        for ($mask = 0; $mask < 8; ++$mask) {
            $items = [];
            if ($mask & 1) $items[] = $taxonomies;
            if ($mask & 2) $items[] = $catalog;
            if ($mask & 4) $items[] = $inquiries;
            $context = new WebAdminShellContext('/gestor', null, '/commerce/taxonomies', false, $items);
            $html = $renderer->render('Catálogo', '', $context);
            self::assertSame($mask !== 0, str_contains($html, 'id="webadmin-nav-commerce"'));
            self::assertSame((int) (bool) ($mask & 2), substr_count($html, 'href="/gestor/commerce"'));
            self::assertSame((int) (($mask & 3) === 1), substr_count($html, 'href="/gestor/commerce/taxonomies"'));
            self::assertSame((int) (bool) ($mask & 4), substr_count($html, 'href="/gestor/commerce/inquiries"'));
            if (($mask & 3) === 1) {
                self::assertStringContainsString('href="/gestor/commerce/taxonomies" aria-current="page"', $html);
            }
            // The product workspace still needs its own list of permitted sections.
            self::assertSame($items, $context->moduleNavigation());
        }
    }

    public function testProductPagesAndTaxonomiesShareOneCurrentLinkButInquiriesStayIndependent(): void
    {
        $items = [
            (new CommerceWebAdminNavigationProvider())->webAdminNavigationItem(),
            (new CommerceInquiryWebAdminNavigationProvider())->webAdminNavigationItem(),
            (new CommerceTaxonomyWebAdminNavigationProvider())->webAdminNavigationItem(),
            new WebAdminNavigationItem('webadmin', 'Calendario', '/calendar', 'webadmin.calendar.view'),
        ];
        $renderer = new WebAdminShellRenderer();
        foreach ([
            '/commerce' => '/commerce',
            '/commerce/products/new' => '/commerce',
            '/commerce/products/edit' => '/commerce',
            '/commerce/taxonomies' => '/commerce',
            '/commerce/taxonomies/categories' => '/commerce',
            '/commerce/settings' => '/commerce',
            '/commerce/inquiries' => '/commerce/inquiries',
            '/commerce/inquiries/detail' => '/commerce/inquiries',
            '/calendar' => '/calendar',
        ] as $path => $active) {
            $context = new WebAdminShellContext('/admin', null, $path, false, $items);
            $html = $renderer->render('Gestión', '', $context);
            self::assertSame(1, substr_count($html, 'aria-current="page"'), $path);
            self::assertStringContainsString('href="/admin' . $active . '" aria-current="page"', $html, $path);
            self::assertStringNotContainsString('href="/admin/commerce/taxonomies"', $html);
            self::assertSame(2, substr_count($html, 'href="/admin/commerce'));
        }
    }
}
