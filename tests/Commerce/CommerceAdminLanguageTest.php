<?php

declare(strict_types=1);

use App\Core\Commerce\Http\CommerceAdminHtmlRenderer;
use App\Core\Commerce\Http\CommerceAdminInquiryReplyAction;
use App\Core\Commerce\LocalizedProduct;
use App\Core\Commerce\ProductAvailabilityStatus;
use App\Core\Commerce\ProductEditorialStatus;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminUi;
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;
use PHPUnit\Framework\TestCase;

final class CommerceAdminLanguageTest extends TestCase
{
    private const BASE = '/manage/commerce';

    private function renderInPanel(string $language, callable $render): string
    {
        $root = sys_get_temp_dir() . '/commerce-panel-' . bin2hex(random_bytes(6));
        $config = $root . '/App/config/webadmin-brand.php';
        self::assertTrue(mkdir(dirname($config), 0700, true));
        try {
            file_put_contents($config, "<?php return ['panel_languages' => ['es', 'eu']];");
            $middleware = WebAdminUi::forProject($root, '/manage', []);
        } finally {
            unlink($config);
            rmdir(dirname($config));
            rmdir($root . '/App');
            rmdir($root);
        }
        self::assertNotNull($middleware);
        $request = Request::fromInput(
            ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => self::BASE, 'HTTPS' => 'on'],
            cookies: ['ls_wa_lang' => $language]
        );
        return $middleware($request, static fn(): Response => new Response(200, $render()))->body();
    }

    private function context(): WebAdminShellContext
    {
        return new WebAdminShellContext('/manage', 'csrf', '/commerce', moduleNavigation: [
            new WebAdminNavigationItem('commerce', 'Productos', '/commerce', 'commerce.catalog.view'),
            new WebAdminNavigationItem('commerce', 'Categorías', '/commerce/taxonomies', 'commerce.taxonomies.view'),
        ]);
    }

    public function testInquiryLanguageFollowsThePanelAndUsesTheCustomersLocaleOnlyForTheSubject(): void
    {
        $renderer = new CommerceAdminHtmlRenderer();
        $inquiry = [
            'public_id' => 'id', 'contact_name' => 'Ane', 'email' => 'a&b@example.test',
            'phone' => '+34 612 345 678', 'reply_status' => 'sent', 'message' => 'Hola & kaixo',
            'created_at' => '2030-07-01 11:00:00', 'line_count' => 1,
        ];
        foreach ([
            ['es', 'eu', 'Solicitudes', 'Ver solicitud', 'Respuesta enviada', 'Detalle de solicitud',
                'Llamar', 'Responder por correo', 'Asunto', 'Enviar respuesta', 'Última respuesta enviada.'],
            ['eu', 'es', 'Eskaerak', 'Ikusi eskaera', 'Erantzuna bidalita', 'Eskaeraren xehetasunak',
                'Deitu', 'Erantzun posta elektronikoz', 'Gaia', 'Bidali erantzuna', 'Azken erantzuna bidali da.'],
        ] as [$panel, $locale, $title, $open, $sent, $detail, $call, $reply, $label, $submit, $status]) {
            $listing = $this->renderInPanel($panel, fn() => $renderer->inquiries(
                [['locale' => $locale] + $inquiry], $this->context(), self::BASE, 1, false, 'Ane', 'sent', true
            ));
            foreach (['<h1>' . $title . '</h1>', $open, 'value="sent" selected>' . $sent, 'Ane'] as $expected) {
                self::assertStringContainsString($expected, $listing);
            }
            foreach ([
                'es' => 'Respuesta a tu consulta', 'eu' => 'Zure kontsultaren erantzuna',
                'en' => 'Re: Your enquiry', 'fr' => 'Réponse à votre demande',
            ] as $customer => $subject) {
                $html = $this->renderInPanel($panel, fn() => $renderer->inquiryDetail(
                    self::BASE, ['locale' => $customer] + $inquiry, false, $this->context(), 'csrf'
                ));
                foreach ([$detail, $call, $reply, $label, $submit, $status, 'value="' . $subject . '"',
                    'Hola &amp; kaixo', 'a&amp;b@example.test'] as $expected) {
                    self::assertStringContainsString($expected, $html);
                }
            }
        }
    }

    public function testInquiryReplyLocalizesPlainErrorsAndPreservesMachineReadableCodes(): void
    {
        $action = new CommerceAdminInquiryReplyAction(Request::fromInput([
            'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => self::BASE . '/inquiries/reply', 'HTTPS' => 'on',
        ]), []);
        foreach (['eu' => 'Itzuli eta berrikusi gaia eta mezua.', 'es' => 'Vuelve atrás y revisa el asunto'] as $lang => $text) {
            $body = $this->renderInPanel($lang, function () use ($action, $lang): string {
                $response = $action->error(422);
                self::assertSame($lang, $response->headers()['Content-Language']);
                self::assertSame('invalid', $response->headers()['X-Commerce-Error']);
                return $response->body();
            });
            self::assertStringContainsString($text, $body);
        }
    }

    public function testPanelLocaleIsRequestScopedAndIndependentOfProductLanguage(): void
    {
        $renderer = new CommerceAdminHtmlRenderer();
        $render = fn(): string => $renderer->products(self::BASE, [[
            'public_id' => 'p1', 'title' => 'Carga & transporte', 'locale' => 'es',
            'editorial_status' => 'active', 'availability_status' => 'available',
        ]], true, $this->context(), true, 'carga', 2, true);
        $spanish = $render();
        self::assertStringContainsString('<h1>Productos</h1>', $spanish);
        $basque = $this->renderInPanel('eu', $render);
        foreach ([
            '<html lang="eu"', '<h1>Produktuak</h1>', 'aria-label="Produktuen atalak"', 'Katalogoa',
            'Kategoriak', 'Etiketak', 'Atributuak', 'Dendaren ezarpenak', 'Nola erabiltzen da katalogoa?',
            'Editatu Carga &amp; transporte', 'Gaztelania', 'Aktibo', 'Eskuragarri', 'Galdetu',
            '2. orria', 'Aurrekoa', 'Hurrengoa', 'q=carga&amp;page=3', 'locale=es',
        ] as $text) {
            self::assertStringContainsString($text, $basque);
        }
        self::assertStringNotContainsString('¿Cómo funciona el catálogo?', $basque);
        self::assertStringContainsString('<h1>Productos</h1>', $this->renderInPanel('zz', $render));
        self::assertSame($spanish, $render());
    }

    public function testNewProductOnlyExplainsOptionalCategoryWhenItCanBeChosen(): void
    {
        $create = fn(bool $allow): string => (new CommerceAdminHtmlRenderer())->productForm(
            self::BASE, ['es', 'eu'], 'es', 'csrf', $this->context(),
            editor: ['can_manage_categories' => true], canUseTaxonomies: $allow
        );
        $html = $this->renderInPanel('eu', fn() => $create(true));
        foreach ([
            'data-commerce-section="product" data-webadmin-panel="Fitxa"',
            'data-commerce-section="sale" data-webadmin-panel="Salmenta"', 'name="locale" value="es"',
            'name="canonical"', 'Geroago aukeratu', 'Kategoria berria', 'Gorde zirriborroa',
            'kategoria nagusia orain edo geroago hauta dezakezu', 'name="slug"',
        ] as $text) {
            self::assertStringContainsString($text, $html);
        }
        self::assertStringContainsString('puedes elegir la categoría principal ahora o más adelante', $create(true));
        self::assertStringNotContainsString('puedes elegir la categoría principal', $create(false));
    }

    public function testProductEditorLocalizesLabelsButKeepsStoredValuesAndContent(): void
    {
        $item = new LocalizedProduct(
            '10000000-0000-4000-8000-000000000001', null, 'es', 'es', false, 'Carga', 'carga',
            null, null, null, null, ProductEditorialStatus::DRAFT, ProductAvailabilityStatus::RESERVED, null, null, 1
        );
        $html = $this->renderInPanel('eu', fn() => (new CommerceAdminHtmlRenderer())->productForm(
            self::BASE, ['es', 'eu'], 'es', 'csrf', $this->context(), $item, editor: [
                'primary_locale' => 'es', 'can_publish' => true,
                'categories' => [['public_id' => 'c1', 'name' => 'Carga']],
                'media_assets' => [['public_id' => 'm1', 'label' => 'Foto']],
            ], canUseTaxonomies: true, canUseMedia: true
        ));
        foreach ([
            'data-commerce-section="classification" data-webadmin-panel="Sailkapena"',
            'data-commerce-section="images" data-webadmin-panel="Irudiak"', 'name="locale" value="es"',
            'name="slug" value="carga"', 'value="draft" selected>Zirriborroa', 'value="reserved" selected>Erreserbatuta',
            'value="c1">Carga', 'name="roles[m1]"', 'value="cover">Azala', 'value="gallery">Galeria',
            'Gorde sailkapena', 'Gorde irudiak', 'Gorde produktua',
        ] as $text) {
            self::assertStringContainsString($text, $html);
        }
    }

    public function testTaxonomiesAndSettingsUsePanelLabelsWhilePreservingNavigationAndTranslations(): void
    {
        $renderer = new CommerceAdminHtmlRenderer();
        $rows = [['name' => 'Carga', 'locale' => 'es', 'public_id' => 't1', 'translation_status' => 'fallback']];
        foreach ([
            'categories' => ['Kategoriak', 'Kategoria berria', 'Itzultzeko', 'Itzuli Carga · Gaztelania'],
            'tags' => ['Etiketak', 'Etiketa berria', 'Itzultzeko', 'Itzuli Carga · Gaztelania'],
            'attributes' => ['Atributuak', 'Atributu berria', 'value="select">Aukera bakarra', 'name="labels[es]"'],
        ] as $tab => $labels) {
            $heading = array_shift($labels);
            $html = $this->renderInPanel('eu', fn() => $renderer->taxonomies(
                self::BASE, $rows, $rows, 'csrf', true, $this->context(), languages: ['es', 'eu'],
                attributes: [['public_id' => 'a1', 'type' => 'select', 'name' => 'Material']], tab: $tab
            ));
            self::assertStringContainsString('<h1>' . $heading . '</h1>', $html);
            self::assertStringContainsString('aria-current="page">' . $heading . '</a>', $html);
            foreach ($labels as $label) {
                self::assertStringContainsString($label, $html);
            }
        }
        $html = $this->renderInPanel('eu', fn() => $renderer->settings(['public' => ['enabled' => true]], $this->context()));
        self::assertStringContainsString('<h1>Dendaren ezarpenak</h1>', $html);
        self::assertStringContainsString('Katalogo publikoa aktibatuta dago.', $html);
    }
}
