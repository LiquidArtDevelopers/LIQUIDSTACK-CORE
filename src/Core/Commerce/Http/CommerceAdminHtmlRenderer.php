<?php

declare(strict_types=1);

namespace App\Core\Commerce\Http;

use App\Core\Commerce\CommerceMediaLimits;
use App\Core\Commerce\LocalizedProduct;
use App\Core\WebAdmin\Http\WebAdminContextHelp;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;
use App\Core\WebAdmin\Http\WebAdminUi;
use App\Core\WebAdmin\Profile\WebAdminPublicProfile;

final class CommerceAdminHtmlRenderer
{
    public function __construct(
        private readonly WebAdminShellRenderer $shell =
            new WebAdminShellRenderer()
    ) {
    }

    /** @return array<string,string> */
    private static function attributeTypes(): array
    {
        return [
            'text' => WebAdminUi::text('Texto localizado', 'Testu itzulgarria'),
            'number' => WebAdminUi::text('Número', 'Zenbakia'),
            'boolean' => WebAdminUi::text('Sí/No', 'Bai/Ez'),
            'select' => WebAdminUi::text('Selección única', 'Aukera bakarra'),
            'multiselect' => WebAdminUi::text('Selección múltiple', 'Hainbat aukera'),
            'date' => WebAdminUi::text('Fecha', 'Data'),
        ];
    }

    /** @return array<string,string> */
    private static function editorial(): array
    {
        return [
            'draft' => WebAdminUi::text('Borrador', 'Zirriborroa'),
            'active' => WebAdminUi::text('Activo', 'Aktibo'),
            'inactive' => WebAdminUi::text('Inactivo', 'Inaktibo'),
            'archived' => WebAdminUi::text('Archivado', 'Artxibatuta'),
        ];
    }

    /** @return array<string,string> */
    private static function availability(): array
    {
        return [
            'available' => WebAdminUi::text('Disponible', 'Eskuragarri'),
            'reserved' => WebAdminUi::text('Reservado', 'Erreserbatuta'),
            'sold' => WebAdminUi::text('Vendido', 'Salduta'),
            'unavailable' => WebAdminUi::text('No disponible', 'Ez dago eskuragarri'),
        ];
    }

    /** @param list<array<string, mixed>> $products */
    public function products(
        string $basePath,
        array $products,
        bool $canEdit,
        WebAdminShellContext $context,
        bool $canSettings = false,
        string $search = '',
        int $page = 1,
        bool $hasNext = false
    ): string {
        $filters = $this->catalogFilters($search, $page);
        $rows = '';
        $adminBase = (string) preg_replace('#/commerce\z#', '', rtrim($basePath, '/'));
        foreach ($products as $product) {
            $id = $this->scalar($product['public_id'] ?? null);
            $title = $this->escape($this->scalar($product['title'] ?? null, WebAdminUi::text('Sin título', 'Izenbururik gabe')));
            $sku = $this->escape($this->scalar($product['sku'] ?? null, '—'));
            $locale = $this->scalar($product['locale'] ?? null);
            $price = ($product['price_minor'] ?? null) === null
                ? WebAdminUi::text('A consultar', 'Galdetu')
                : $this->money((int) $product['price_minor'], $this->scalar($product['currency'] ?? null, 'EUR'));
            $action = $canEdit
                ? '<a class="webadminAction webadminAction--compact" data-webadmin-dialog-url href="'
                    . $this->path($basePath, '/products/edit')
                    . '?product=' . rawurlencode($id) . '&amp;locale=' . rawurlencode($locale)
                    . ($filters === '' ? '' : '&amp;' . $filters)
                    . '" aria-label="' . WebAdminUi::text('Editar ', 'Editatu ') . $title . '">'
                    . $this->icon('edit') . WebAdminUi::text('Editar', 'Editatu') . '</a>'
                : '<span>' . WebAdminUi::text('Solo lectura', 'Irakurtzeko soilik') . '</span>';
            $cover = $this->thumbnail($adminBase, $this->scalar($product['cover_id'] ?? null), $product);
            $rows .= '<tr><th scope="row"><div class="webadminCommerce-product">'
                . ($cover !== '' ? $cover : '<span class="webadminCommerce-placeholder">' . $this->icon('image') . '</span>')
                . '<div>' . $title . ($sku === '—' ? '' : '<small>SKU ' . $sku . '</small>') . '</div></div></th>'
                . $this->cell(WebAdminUi::text('Idioma', 'Hizkuntza'), $this->language($locale))
                . $this->cell(WebAdminUi::text('Estado', 'Egoera'), $this->badge($this->scalar($product['editorial_status'] ?? null)))
                . $this->cell(WebAdminUi::text('Disponibilidad', 'Eskuragarritasuna'), $this->badge($this->scalar($product['availability_status'] ?? null)))
                . $this->cell(WebAdminUi::text('Precio', 'Prezioa'), $price)
                . '<td class="webadminCommerce-action">' . $action . '</td></tr>';
        }
        $actions = $canSettings
            ? '<a class="webadminAction" data-webadmin-dialog-url href="' . $this->path($basePath, '/settings') . '">' . $this->icon('settings') . WebAdminUi::text('Ajustes del comercio', 'Dendaren ezarpenak') . '</a>'
            : '';
        if ($canEdit) {
            $actions .= '<a class="webadminAction webadminAction--primary" data-webadmin-dialog-url href="'
                . $this->path($basePath, '/products/new')
                . '">' . $this->icon('add') . WebAdminUi::text('Añadir producto', 'Produktua gehitu') . '</a>';
        }
        $path = $this->path($basePath, '');
        $help = WebAdminContextHelp::steps(WebAdminUi::text('¿Cómo funciona el catálogo?', 'Nola erabiltzen da katalogoa?'), $canEdit ? [
                WebAdminUi::text('Busca por nombre o referencia. El estado indica si la ficha está activa.',
                    'Bilatu izenaren edo erreferentziaren arabera. Egoerak fitxa aktibo dagoen adierazten du.'),
                WebAdminUi::text('Para consultar los detalles de venta o retirar un producto, abre Editar y entra en Venta.',
                    'Salmentaren xehetasunak ikusteko edo produktu bat kentzeko, sakatu «Editatu» eta ireki «Salmenta».'),
                WebAdminUi::text('Archivar oculta el producto sin borrar su ficha. Puedes recuperarlo desde esta misma lista.',
                    'Produktua artxibatzean, ezkutatu egiten da eta fitxa gordetzen da. Zerrenda honetatik berreskura dezakezu.'),
            ] : [
                WebAdminUi::text('Busca un producto por nombre o referencia. Para ver todos los productos, limpia la búsqueda.',
                    'Bilatu produktu bat izenaren edo erreferentziaren arabera. Produktu guztiak ikusteko, garbitu bilaketa.'),
                WebAdminUi::text('Consulta su estado, disponibilidad y precio. «A consultar» indica que no se ha fijado un precio.',
                    'Ikusi produktuaren egoera, eskuragarritasuna eta prezioa. «Galdetu» agertzen bada, prezioa zehaztu gabe dago.'),
                WebAdminUi::text('Tu acceso es de solo lectura. Si necesitas hacer cambios, pide permiso a quien administra el catálogo.',
                    'Irakurtzeko baimena baino ez duzu. Aldaketak egiteko, eskatu baimena katalogoaren administratzaileari.'),
            ]);
        $main = '<article class="webadminCommerce commerceWorkspace" data-commerce-list>'
            . CommerceAdminWorkspace::header(WebAdminUi::text('Productos', 'Produktuak'), $help, $actions)
            . CommerceAdminWorkspace::tabs($context, $basePath, 'catalog')
            . '<div class="commercePanel"><form class="webadminCommerce-search" role="search" method="get" action="' . $path . '">'
            . '<label class="webadminShell-visuallyHidden" for="commerce-search">' . WebAdminUi::text('Buscar por título o SKU', 'Bilatu izenburuaren edo SKUaren arabera') . '</label>'
            . '<input type="search" id="commerce-search" name="q" maxlength="240" '
            . 'placeholder="' . WebAdminUi::text('Nombre o referencia', 'Izena edo erreferentzia') . '" value="' . $this->escape($search) . '">'
            . '<button class="webadminAction" type="submit">' . $this->icon('search') . WebAdminUi::text('Buscar', 'Bilatu') . '</button>'
            . ($search === '' ? '' : '<a class="webadminAction" href="' . $path . '">' . WebAdminUi::text('Limpiar búsqueda', 'Garbitu bilaketa') . '</a>') . '</form>';
        $main .= $rows !== ''
            ? '<table aria-label="' . WebAdminUi::text('Productos', 'Produktuak') . '"><thead><tr>'
                . '<th scope="col">' . WebAdminUi::text('Producto', 'Produktua') . '</th>'
                . '<th scope="col">' . WebAdminUi::text('Idioma', 'Hizkuntza') . '</th>'
                . '<th scope="col">' . WebAdminUi::text('Estado', 'Egoera') . '</th>'
                . '<th scope="col">' . WebAdminUi::text('Disponibilidad', 'Eskuragarritasuna') . '</th>'
                . '<th scope="col">' . WebAdminUi::text('Precio', 'Prezioa') . '</th>'
                . '<th scope="col">' . WebAdminUi::text('Acciones', 'Ekintzak') . '</th></tr></thead><tbody>' . $rows . '</tbody></table>'
            : '<p class="webadminCommerce-empty">' . match (true) {
                $page > 1 => WebAdminUi::text('No hay productos en esta página.', 'Orri honetan ez dago produkturik.'),
                $search !== '' => WebAdminUi::text('No hay productos que coincidan con tu búsqueda.',
                    'Ez da bilaketarekin bat datorren produkturik aurkitu.'),
                default => WebAdminUi::text('Aún no hay productos.', 'Oraindik ez dago produkturik.'),
            } . '</p>';
        $main .= $this->pagination($path, $page, $hasNext, $search) . '</div></article>';

        return $this->shell->render(WebAdminUi::text('Productos', 'Produktuak'), $main, $context);
    }

    private function icon(string $action): string
    {
        $path = match ($action) {
            'edit' => 'M15 5l4 4M4 20l5-1L21 7a2 2 0 0 0 0-3l-1-1a2 2 0 0 0-3 0L5 15z',
            'search' => 'M18 10a8 8 0 1 1-16 0 8 8 0 1 1 16 0M16 16l6 6',
            'settings' => 'M3 7h3m5 0h10M3 17h10m5 0h3M11 7a2.5 2.5 0 1 1-5 0 2.5 2.5 0 1 1 5 0M18 17a2.5 2.5 0 1 1-5 0 2.5 2.5 0 1 1 5 0',
            'image' => 'M3 4h18v16H3zM3 16l5-5 5 5 3-3 5 5M15 9h.1',
            'add' => 'M12 4v16M4 12h16',
        };
        return '<svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor"'
            . ' stroke-linecap="round" stroke-linejoin="round" stroke-width="2"><path d="' . $path . '"/></svg>';
    }

    private function language(string $locale): string
    {
        return match (strtolower($locale)) {
            'eu' => WebAdminUi::text('Euskera', 'Euskara'),
            'es' => WebAdminUi::text('Español', 'Gaztelania'),
            'en' => WebAdminUi::text('Inglés', 'Ingelesa'),
            'fr' => WebAdminUi::text('Francés', 'Frantsesa'),
            'de' => WebAdminUi::text('Alemán', 'Alemana'),
            'ca' => WebAdminUi::text('Catalán', 'Katalana'),
            'gl' => WebAdminUi::text('Gallego', 'Galiziera'),
            'pt' => WebAdminUi::text('Portugués', 'Portugesa'),
            'it' => WebAdminUi::text('Italiano', 'Italiera'),
            '' => '—',
            default => $this->escape(strtoupper($locale)),
        };
    }

    private function badge(string $state): string
    {
        $tone = match ($state) {
            'active', 'available' => 'success',
            'reserved', 'draft' => 'pending',
            default => 'neutral',
        };
        return '<span class="webadminCommerce-badge webadminCommerce-badge--' . $tone . '">'
            . (self::editorial()[$state] ?? self::availability()[$state] ?? WebAdminUi::text('Sin definir', 'Zehaztu gabe')) . '</span>';
    }

    /** The label duplicates the column heading for narrow layouts only. */
    private function cell(string $label, string $html): string
    {
        return '<td><span class="webadminCommerce-key" aria-hidden="true">'
            . $this->escape($label) . '</span>' . $html . '</td>';
    }

    private function pagination(
        string $path,
        int $page,
        bool $hasNext,
        string $search = '',
        string $status = ''
    ): string {
        if ($page === 1 && !$hasNext) {
            return '';
        }
        $url = $path . '?' . ($search === '' ? '' : 'q=' . rawurlencode($search) . '&amp;')
            . ($status === '' ? '' : 'status=' . rawurlencode($status) . '&amp;') . 'page=';
        return '<nav class="webadminCommerce-actions" aria-label="' . WebAdminUi::text('Paginación', 'Orriak') . '">'
            . ($page > 1 ? '<a class="webadminAction" rel="prev" href="' . $url . ($page - 1) . '">' . WebAdminUi::text('Anterior', 'Aurrekoa') . '</a>' : '')
            . '<span aria-current="page">' . WebAdminUi::text('Página ' . $page, $page . '. orria') . '</span>'
            . ($hasNext && $page < 999999
                ? '<a class="webadminAction" rel="next" href="' . $url . ($page + 1) . '">' . WebAdminUi::text('Siguiente', 'Hurrengoa') . '</a>' : '')
            . '</nav>';
    }

    private function catalogFilters(string $search, int $page): string
    {
        return http_build_query([
            'q' => $search === '' ? null : $search,
            'page' => $page > 1 ? $page : null,
        ], '', '&amp;', PHP_QUERY_RFC3986);
    }

    /** @param list<string> $languages @param array<string, mixed> $editor */
    public function productForm(
        string $basePath,
        array $languages,
        string $primaryLocale,
        string $csrf,
        WebAdminShellContext $context,
        ?LocalizedProduct $product = null,
        bool $failed = false,
        array $editor = [],
        bool $canUseTaxonomies = false,
        bool $canUseMedia = false,
        string $search = '',
        int $page = 1
    ): string {
        $editing = $product instanceof LocalizedProduct;
        $filters = $this->catalogFilters($search, $page);
        $catalog = $this->path($basePath, '') . ($filters === '' ? '' : '?' . $filters);
        $action = $this->path(
            $basePath,
            $editing ? '/products/save' : '/products/create'
        );
        $locale = $editing ? $product->requestedLocale() : $primaryLocale;
        $localeControl = '<input type="hidden" name="locale" value="'
            . $this->escape($locale) . '">';
        if ($editing) {
            $localeLinks = '';
            foreach ($languages as $language) {
                $href = $this->path($basePath, '/products/edit') . '?product='
                    . rawurlencode($product->publicId()) . '&amp;locale=' . rawurlencode($language)
                    . ($filters === '' ? '' : '&amp;' . $filters);
                $localeLinks .= $language === $locale
                    ? '<strong aria-current="page">' . $this->language($language) . '</strong>'
                    : '<a class="webadminAction" href="' . $href . '">' . $this->language($language) . '</a>';
            }
            $localeControl .= count($languages) > 1
                ? '<nav class="webadminCommerce-languages" aria-label="' . WebAdminUi::text('Idioma del producto', 'Produktuaren hizkuntza') . '">' . $localeLinks
                    . WebAdminContextHelp::steps(WebAdminUi::text('¿Qué cambia al elegir otro idioma?', 'Zer aldatzen da beste hizkuntza bat aukeratzean?'), [
                        WebAdminUi::text('Guarda el texto actual antes de cambiar de idioma.', 'Gorde uneko testua hizkuntza aldatu aurretik.'),
                        WebAdminUi::text('El nombre, la dirección y los textos de las imágenes se traducen por separado.',
                            'Izena, web-helbidea eta irudien testuak bereizita itzultzen dira.'),
                        WebAdminUi::text('Precio, disponibilidad y publicación afectan a todos los idiomas.',
                            'Prezioa, eskuragarritasuna eta argitalpen-egoera berdinak dira hizkuntza guztietan.'),
                    ]) . '</nav>'
                : '';
            if ($product->isFallback()) {
                $localeControl .= '<p>' . WebAdminUi::text('Estás viendo el texto original. Modifícalo para añadir la traducción.',
                    'Jatorrizko testua ikusten ari zara. Aldatu itzulpena gehitzeko.') . '</p>';
            }
        } else {
            $localeControl .= '<p id="commerce-primary-locale">'
                . WebAdminUi::text('Se guardará un borrador en ', 'Zirriborroaren hizkuntza · ') . '<strong>'
                . $this->language($primaryLocale) . '</strong>.</p>';
        }
        $price = $product?->price();
        $priceValue = $price === null ? '' : number_format($price->minorUnits() / 100, 2, '.', '');
        $hidden = $this->token($csrf);
        $statusFields = '';
        if ($editing) {
            $hidden .= '<input type="hidden" name="product" value="'
                . $this->escape($product->publicId()) . '"><input type="hidden" '
                . 'name="lock_version" value="' . $product->lockVersion() . '">';
            $status = $product->editorialStatus()->value;
            $allowed = self::editorial();
            if (!($editor['can_publish'] ?? false) && $status !== 'active') {
                unset($allowed['active']);
            }
            if (!($editor['can_archive'] ?? false) && $status !== 'archived') {
                unset($allowed['archived']);
            }
            $restricted = ($status === 'active' && !($editor['can_publish'] ?? false))
                || ($status === 'archived' && !($editor['can_archive'] ?? false));
            $visible = ($editor['public_enabled'] ?? false) === true;
            $statusFields = '<div class="webadminCommerce-fields">'
                . $this->select('status', WebAdminUi::text('Publicación', 'Argitalpena'), $allowed, $status)
                . $this->select('availability', WebAdminUi::text('Disponibilidad', 'Eskuragarritasuna'), self::availability(), $product->availabilityStatus()->value)
                . '</div><div class="webadminHelpHeading"><p data-commerce-visibility'
                . ($visible ? '' : ' data-store-closed')
                . ($restricted ? ' data-restricted="' . $status . '"' : '') . ' aria-live="polite">'
                . ($status !== 'active' ? WebAdminUi::text('Fuera del catálogo.', 'Katalogotik kanpo.')
                    : ($visible ? WebAdminUi::text('Visible en el catálogo.', 'Katalogoan ikusgai.')
                        : WebAdminUi::text('Producto activo. El catálogo público está desactivado.', 'Produktua aktibo dago. Katalogo publikoa desaktibatuta dago.')))
                . '</p>' . WebAdminContextHelp::steps(WebAdminUi::text('¿Cómo publico o retiro un producto?', 'Nola argitaratu edo kendu produktu bat?'), [
                    WebAdminUi::text('Guarda la categoría principal antes de publicar. Selecciona Activo y guarda el producto.',
                        'Gorde kategoria nagusia argitaratu aurretik. Hautatu «Aktibo» eta gorde produktua.'),
                    WebAdminUi::text('Disponible y Reservado admiten consultas. Si ya se vendió, selecciona Vendido y retíralo del catálogo.',
                        '«Eskuragarri» eta «Erreserbatuta» egoeretan kontsultak jaso daitezke. Produktua saldu bada, hautatu «Salduta» eta kendu katalogotik.'),
                    WebAdminUi::text('Inactivo lo oculta temporalmente. Archivado lo retira y conserva los datos para recuperarlo.',
                        '«Inaktibo» aukerak aldi baterako ezkutatzen du. «Artxibatuta» aukerak katalogotik kentzen du, eta datuak gordetzen ditu berreskuratu ahal izateko.'),
                    WebAdminUi::text('Para recuperarlo, elige Disponible o Reservado y vuelve a activar el producto.',
                        'Berreskuratzeko, hautatu «Eskuragarri» edo «Erreserbatuta» eta aktibatu berriro produktua.'),
                ]) . '</div>';
        }
        $error = $failed
            ? '<p role="alert">' . WebAdminUi::text('No se pudo guardar. Revisa los datos y la categoría principal.', 'Ezin izan da gorde. Egiaztatu datuak eta kategoria nagusia.') . '</p>'
            : '';
        $heading = $editing ? $this->escape($product->title()) : WebAdminUi::text('Nuevo producto', 'Produktu berria');
        $categoryPicker = !$editing && $canUseTaxonomies ? $this->categoryPicker($editor, false) : '';
        $help = WebAdminContextHelp::steps($editing
            ? WebAdminUi::text('¿Cómo edito este producto?', 'Nola editatu produktu hau?')
            : WebAdminUi::text('¿Cómo añado un producto?', 'Nola gehitu produktu bat?'), [
            WebAdminUi::text('Escribe el nombre. La dirección web se genera a partir de él y puedes ajustarla. La referencia interna es opcional.',
                'Idatzi izena. Izenetik abiatuta sortzen da web-helbidea, eta egokitu egin dezakezu. Barne-erreferentzia aukerakoa da.'),
            WebAdminUi::text('En Venta puedes dejar el precio vacío para que se muestre «A consultar».',
                '«Salmenta» atalean prezioa hutsik utz dezakezu «Galdetu» ager dadin.'),
            ...($categoryPicker !== '' ? [WebAdminUi::text(
                'En Venta puedes elegir la categoría principal ahora o más adelante. Solo es obligatoria para publicar.',
                '«Salmenta» atalean kategoria nagusia orain edo geroago hauta dezakezu. Argitaratzeko soilik da nahitaezkoa.'
            )] : []),
            ...(!$editing ? [WebAdminUi::text(
                'Guarda el borrador. Después podrás añadir imágenes según tus permisos.',
                'Gorde zirriborroa. Ondoren, irudiak gehitu ahal izango dituzu, horretarako baimena baduzu.'
            )] : []),
            WebAdminUi::text('Cada sección se guarda por separado. Publica el producto desde Venta cuando esté listo.',
                'Atal bakoitza bereizita gordetzen da. Produktua prest dagoenean, argitaratu «Salmenta» ataletik.'),
        ]);
        $main = '<article class="webadminCommerce webadminCommerce--editor" data-commerce-product="'
            . ($editing ? 'edit' : 'new') . '" data-webadmin-dialog-content data-webadmin-switch="' . WebAdminUi::text('Secciones del producto', 'Produktuaren atalak') . '">'
            . '<header><div class="webadminHelpHeading"><h1>' . $heading . '</h1>' . $help
            . ($editing ? $this->badge($status) : '') . '</div>'
            . '<a class="webadminAction" data-webadmin-return href="' . $catalog . '">' . WebAdminUi::text('Volver a productos', 'Itzuli produktuetara') . '</a></header>'
            . $error . '<form data-webadmin-panel-group method="post" action="' . $action . '">' . $hidden
            . ($editing && $restricted
                ? '<p data-commerce-restricted>' . WebAdminUi::text(
                    'Necesitas permiso para guardar la ficha con su estado actual. '
                        . 'Consulta con un administrador antes de cambiar la publicación en Venta.',
                    'Fitxa egungo egoeran gordetzeko baimena behar duzu. '
                        . 'Hitz egin administratzaile batekin «Salmenta» atalean argitalpen-egoera aldatu aurretik.'
                ) . '</p>' : '')
            . '<div data-commerce-section="product" data-webadmin-panel="' . WebAdminUi::text('Ficha', 'Fitxa') . '">' . $localeControl
            . '<fieldset><legend class="webadminShell-visuallyHidden">' . WebAdminUi::text('Ficha del producto', 'Produktuaren fitxa') . '</legend><div class="webadminCommerce-fields">'
            . $this->input('title', WebAdminUi::text('Nombre del producto', 'Produktuaren izena'), $product?->title() ?? '', true)
            . (!$editing ? $this->input('sku', WebAdminUi::text('Referencia (SKU) ', 'Erreferentzia (SKU) ')
                . '<span class="commerceOptional">' . WebAdminUi::text('Opcional', 'Aukerakoa') . '</span>', '') : '')
            . '</div><details class="webadminCommerce-copy" data-commerce-address open><summary>' . WebAdminUi::text('Dirección web', 'Web-helbidea') . '</summary>'
            . '<p><label>' . WebAdminUi::text('Dirección web (slug) ', 'Web-helbidea (slug) ') . '<input name="slug" value="' . $this->escape($product?->slug() ?? '')
            . '" required maxlength="180" pattern="[a-z0-9]+(?:-[a-z0-9]+)*" aria-describedby="commerce-slug-help"></label>'
            . '<small id="commerce-slug-help">' . WebAdminUi::text('Puedes personalizar la dirección o borrarla para usar el nombre del producto.',
                'Helbidea egokitu edo ezabatu dezakezu produktuaren izena erabiltzeko.')
            . ($editing ? WebAdminUi::text(' Cambiarla puede afectar a los enlaces guardados.',
                ' Aldatuz gero, gordetako estekek funtzionatzeari utz diezaiokete.') : '') . '</small></p></details>'
            . '<details class="webadminCommerce-copy"><summary>' . WebAdminUi::text('Resumen y descripción', 'Laburpena eta deskribapena')
            . '</summary><p><label>' . WebAdminUi::text('Resumen ', 'Laburpena ') . '<textarea name="summary" maxlength="2000">'
            . $this->escape($product?->summary() ?? '') . '</textarea></label></p>'
            . '<p><label>' . WebAdminUi::text('Descripción ', 'Deskribapena ') . '<textarea name="description" maxlength="200000" rows="6">'
            . $this->escape($product?->description() ?? '') . '</textarea></label></p></details></fieldset></div>'
            . '<fieldset data-commerce-section="sale" data-webadmin-panel="' . WebAdminUi::text('Venta', 'Salmenta') . '">'
            . '<legend class="webadminShell-visuallyHidden">' . WebAdminUi::text('Datos comerciales', 'Salmenta-datuak') . '</legend>'
            . $statusFields
            . $categoryPicker
            . '<div class="webadminCommerce-fields webadminCommerce-pricing">'
            . ($editing ? '<p><label>' . WebAdminUi::text('Referencia (SKU) ', 'Erreferentzia (SKU) ') . '<input name="sku" value="'
                . $this->escape($product?->sku() ?? '') . '" readonly></label></p>' : '')
            . '<p><label>' . WebAdminUi::text('Precio ', 'Prezioa ') . '<input name="price" value="' . $priceValue
            . '" pattern="(?:0|[1-9][0-9]{0,10})(?:\.[0-9]{1,2})?" placeholder="' . WebAdminUi::text('A consultar', 'Galdetu') . '" inputmode="decimal"'
            . ' aria-describedby="commerce-price-help"></label>'
            . '<small id="commerce-price-help">' . WebAdminUi::text('Vacío si es a consultar.', 'Utzi hutsik prezioa galdetu behar bada.') . '</small></p>'
            . $this->input('currency', WebAdminUi::text('Moneda', 'Moneta'), $price?->currency() ?? 'EUR', true, '[A-Z]{3}')
            . '</div><div class="webadminHelpHeading">' . WebAdminUi::text('Precio y moneda', 'Prezioa eta moneta')
            . WebAdminContextHelp::steps(WebAdminUi::text('¿Cómo se indica el precio?', 'Nola adierazi prezioa?'), [
                WebAdminUi::text('Escribe el importe sin el símbolo de moneda. Puedes usar coma o punto para los decimales, por ejemplo 12500,50.',
                    'Idatzi zenbatekoa monetaren ikurrik gabe. Hamartarrak bereizteko koma edo puntua erabil dezakezu, adibidez 12500,50.'),
                WebAdminUi::text('Usa el código de tres letras de la moneda, por ejemplo EUR para euros.',
                    'Erabili monetaren hiru letrako kodea, adibidez EUR euroetarako.'),
                WebAdminUi::text('Un precio de cero se muestra como cero. Deja el campo en blanco si prefieres recibir consultas.',
                    'Zero idatziz gero, zero agertuko da. Kontsultak jasotzeko, utzi eremua hutsik.'),
            ]) . '</div></fieldset><div class="webadminCommerce-actions">'
            . '<button class="webadminAction webadminAction--primary" type="submit">'
            . ($editing ? WebAdminUi::text('Guardar producto', 'Gorde produktua') : WebAdminUi::text('Guardar borrador', 'Gorde zirriborroa')) . '</button>'
            . '<a class="webadminAction" data-webadmin-dialog-close href="' . $catalog . '">' . WebAdminUi::text('Cancelar', 'Utzi') . '</a></div></form>';
        if ($editing && $canUseTaxonomies) {
            $main .= '<div data-commerce-section="classification" data-webadmin-panel="'
                . WebAdminUi::text('Clasificación', 'Sailkapena') . '">'
                . $this->productTaxonomyEditor(
                    $basePath,
                    $csrf,
                    $product,
                    $editor
                );
            $main .= $this->productAttributeEditors(
                $basePath,
                $csrf,
                $product,
                $editor
            ) . '</div>';
        }
        if ($editing && $canUseMedia) {
            $main .= '<div data-commerce-section="images" data-webadmin-panel="'
                . WebAdminUi::text('Imágenes', 'Irudiak') . '">'
                . $this->productMediaEditor(
                    $basePath,
                    $csrf,
                    $product,
                    $editor
                ) . '</div>';
        }

        if ($canUseTaxonomies && ($editor['can_manage_categories'] ?? false)) {
            $main .= $this->quickCategoryDialog($basePath, $csrf, $primaryLocale);
        }
        return $this->shell->render(
            $editing ? WebAdminUi::text('Editar producto', 'Produktua editatu') : WebAdminUi::text('Nuevo producto', 'Produktu berria'),
            $main . '</article>',
            $context
        );
    }

    /**
     * @param list<array<string, mixed>> $categories
     * @param list<array<string, mixed>> $tags
     * @param list<string> $languages
     * @param list<array<string, mixed>> $attributes
     */
    public function taxonomies(
        string $basePath,
        array $categories,
        array $tags,
        string $csrf,
        bool $canEdit,
        WebAdminShellContext $context,
        bool $failed = false,
        array $languages = [],
        string $primaryLocale = 'es',
        array $attributes = [],
        string $tab = 'categories'
    ): string {
        $categoryRows = '';
        $categoryOptions = '';
        $parentNames = [];
        $children = [];
        foreach ($categories as $category) {
            if (($category['locale'] ?? null) !== $primaryLocale) {
                continue;
            }
            $name = $this->scalar($category['name'] ?? null, WebAdminUi::text('Sin nombre', 'Izenik gabe'));
            $id = $this->scalar($category['public_id'] ?? null);
            $parentNames[$id] = $name;
            $children[$this->scalar($category['parent_public_id'] ?? null)][] = $id;
            $categoryOptions .= '<option value="' . $this->escape($id) . '">'
                . $this->escape($name) . '</option>';
        }
        $parentOptions = '<option value="">' . WebAdminUi::text('Sin categor&iacute;a superior', 'Goragoko kategoriarik gabe') . '</option>' . $categoryOptions;
        foreach ($this->groupedTaxonomies($tab === 'categories' ? $categories : [], $primaryLocale) as $category) {
            $name = $this->scalar($category['name'] ?? null, WebAdminUi::text('Sin nombre', 'Izenik gabe'));
            $id = $this->scalar($category['public_id'] ?? null);
            $locale = $this->scalar($category['locale'] ?? null);
            $fallback = ($category['translation_status'] ?? null) === 'fallback';
            $parentId = $this->scalar($category['parent_public_id'] ?? null);
            $edit = '';
            if ($canEdit) {
                $edit = '<form method="post" action="'
                    . $this->path($basePath, '/taxonomies/categories/localization/save')
                    . '">' . $this->token($csrf)
                    . '<input type="hidden" name="category" value="' . $this->escape($id) . '">'
                    . '<input type="hidden" name="locale" value="' . $this->escape($locale) . '">'
                    . '<input type="hidden" name="lock_version" value="'
                    . (int) ($category['lock_version'] ?? 0) . '">'
                    . $this->input('name', WebAdminUi::text('Nombre', 'Izena'), $name, true)
                    . $this->input('slug', WebAdminUi::text('Dirección web (slug)', 'Web-helbidea (slug)'), $this->scalar($category['slug'] ?? null), true, '[a-z0-9]+(?:-[a-z0-9]+)*')
                    . '<button type="submit">' . WebAdminUi::text('Guardar traducci&oacute;n', 'Gorde itzulpena') . '</button></form>';
                if ($locale === $primaryLocale) {
                    $options = $this->parentCategoryOptions($parentNames, $children, $id, $parentId);
                    $edit .= '<details class="webadminCommerce-secondary"><summary>' . WebAdminUi::text('Jerarquía y orden', 'Hierarkia eta ordena') . '</summary>'
                        . '<form method="post" action="'
                        . $this->path($basePath, '/taxonomies/categories/parent/save')
                        . '">' . $this->token($csrf)
                        . '<input type="hidden" name="category" value="' . $this->escape($id) . '">'
                        . '<input type="hidden" name="lock_version" value="'
                        . (int) ($category['lock_version'] ?? 0) . '">'
                        . '<p><label>' . WebAdminUi::text('Categoría superior ', 'Goragoko kategoria ') . '<select name="parent">' . $options
                        . '</select></label></p><button type="submit">' . WebAdminUi::text('Guardar jerarqu&iacute;a', 'Gorde hierarkia') . '</button></form>';
                    $edit .= '<form method="post" action="'
                        . $this->path($basePath, '/taxonomies/categories/order/save')
                        . '">' . $this->token($csrf)
                        . '<input type="hidden" name="category" value="' . $this->escape($id) . '">'
                        . '<input type="hidden" name="lock_version" value="'
                        . (int) ($category['lock_version'] ?? 0) . '">'
                        . '<p><label>' . WebAdminUi::text('Orden ', 'Ordena ') . '<input type="number" min="0" max="10000" '
                        . 'name="sort_order" value="' . (int) ($category['sort_order'] ?? 0)
                        . '" required></label></p><button type="submit">' . WebAdminUi::text('Guardar orden', 'Gorde ordena') . '</button></form></details>';
                }
            }
            $categoryRows .= '<tr>' . $this->taxonomyName($name, $fallback)
                . $this->cell(WebAdminUi::text('Idioma', 'Hizkuntza'), $this->language($locale))
                . $this->cell(WebAdminUi::text('Dirección web', 'Web-helbidea'), $this->escape($this->scalar($category['slug'] ?? null)))
                . $this->cell(WebAdminUi::text('Superior', 'Goragoko kategoria'), $parentId === '' ? '—' : $this->escape($parentNames[$parentId] ?? WebAdminUi::text('Anidada', 'Azpikategoria')))
                . $this->taxonomyEditor($name, $locale, $edit, $fallback) . '</tr>';
        }
        $tagRows = '';
        foreach ($this->groupedTaxonomies($tab === 'tags' ? $tags : [], $primaryLocale) as $tag) {
            $id = $this->scalar($tag['public_id'] ?? null);
            $locale = $this->scalar($tag['locale'] ?? null);
            $fallback = ($tag['translation_status'] ?? null) === 'fallback';
            $name = $this->scalar($tag['name'] ?? null, WebAdminUi::text('Sin nombre', 'Izenik gabe'));
            $edit = $canEdit
                ? '<form method="post" action="'
                    . $this->path($basePath, '/taxonomies/tags/localization/save')
                    . '">' . $this->token($csrf)
                    . '<input type="hidden" name="tag" value="' . $this->escape($id) . '">'
                    . '<input type="hidden" name="locale" value="' . $this->escape($locale) . '">'
                    . $this->input('name', WebAdminUi::text('Nombre', 'Izena'), $name, true)
                    . $this->input('slug', WebAdminUi::text('Dirección web (slug)', 'Web-helbidea (slug)'), $this->scalar($tag['slug'] ?? null), true, '[a-z0-9]+(?:-[a-z0-9]+)*')
                    . '<button type="submit">' . WebAdminUi::text('Guardar traducci&oacute;n', 'Gorde itzulpena') . '</button></form>'
                : '';
            $tagRows .= '<tr>' . $this->taxonomyName($name, $fallback)
                . $this->cell(WebAdminUi::text('Idioma', 'Hizkuntza'), $this->language($locale))
                . $this->cell(WebAdminUi::text('Dirección web', 'Web-helbidea'), $this->escape($this->scalar($tag['slug'] ?? null)))
                . $this->taxonomyEditor($name, $locale, $edit, $fallback) . '</tr>';
        }
        $fields = $this->taxonomyNameFields($csrf);
        $termColumns = [
            WebAdminUi::text('Nombre', 'Izena'), WebAdminUi::text('Idioma', 'Hizkuntza'),
            WebAdminUi::text('Dirección web', 'Web-helbidea'),
        ];
        $actions = $canEdit ? [WebAdminUi::text('Edición', 'Edizioa')] : [];
        [$title, $empty, $form, $rows, $columns] = match ($tab) {
            'tags' => [
                WebAdminUi::text('Etiquetas', 'Etiketak'), WebAdminUi::text('Aún no hay etiquetas.', 'Oraindik ez dago etiketarik.'),
                $canEdit ? $this->taxonomyDialog(WebAdminUi::text('Nueva etiqueta', 'Etiketa berria'), '<form method="post" action="'
                    . $this->path($basePath, '/taxonomies/tags/create') . '">' . $fields
                    . '<button type="submit">' . WebAdminUi::text('Crear etiqueta', 'Sortu etiketa') . '</button></form>') : '',
                $tagRows, [...$termColumns, ...$actions],
            ],
            'attributes' => [
                WebAdminUi::text('Atributos', 'Atributuak'), WebAdminUi::text('Aún no hay atributos.', 'Oraindik ez dago atributurik.'),
                $canEdit ? $this->attributeCreateForm($basePath, $csrf, $categoryOptions) : '',
                $this->attributeRows($attributes, $basePath, $csrf, $languages, $canEdit),
                [WebAdminUi::text('Nombre', 'Izena'), WebAdminUi::text('Código', 'Kodea'),
                    WebAdminUi::text('Tipo', 'Mota'), WebAdminUi::text('Opciones', 'Aukerak'), ...$actions],
            ],
            default => [
                WebAdminUi::text('Categorías', 'Kategoriak'), WebAdminUi::text('Aún no hay categorías.', 'Oraindik ez dago kategoriarik.'),
                $canEdit ? $this->taxonomyDialog(WebAdminUi::text('Nueva categoría', 'Kategoria berria'), '<form method="post" action="'
                    . $this->path($basePath, '/taxonomies/categories/create') . '">' . $fields
                    . '<p><label>' . WebAdminUi::text('Categoría superior ', 'Goragoko kategoria ') . '<select name="parent">' . $parentOptions
                    . '</select></label></p><button type="submit">' . WebAdminUi::text('Crear categoría', 'Sortu kategoria') . '</button></form>') : '',
                $categoryRows, [...$termColumns, WebAdminUi::text('Superior', 'Goragoko kategoria'), ...$actions],
            ],
        };
        $help = WebAdminContextHelp::steps(WebAdminUi::text('¿Cómo organizo el catálogo?', 'Nola antolatu katalogoa?'), [
            WebAdminUi::text('Las categorías definen dónde aparecen los productos. Puedes colocar una dentro de otra.',
                'Kategoriek zehazten dute produktuak non agertzen diren. Kategoria bat beste baten barruan jar dezakezu.'),
            WebAdminUi::text('Usa etiquetas para agrupar productos de distintas categorías sin cambiar su dirección.',
                'Erabili etiketak kategoria desberdinetako produktuak biltzeko, haien web-helbidea aldatu gabe.'),
            WebAdminUi::text('Los atributos describen características como una medida o un material. Después puedes rellenarlos en la ficha.',
                'Atributuek ezaugarriak deskribatzen dituzte, hala nola neurriak edo materialak. Ondoren, produktuaren fitxan bete ditzakezu.'),
        ]);
        $main = '<article class="webadminCommerce commerceWorkspace webadminCommerce--editor webadminCommerce--taxonomy">'
            . CommerceAdminWorkspace::header($title, $help, $form)
            . CommerceAdminWorkspace::tabs($context, $basePath, $tab)
            . ($failed ? '<p role="alert">' . WebAdminUi::text('No se pudo completar la operación.', 'Ezin izan da eragiketa burutu.') . '</p>' : '')
            . $this->taxonomySection($title, $empty, $rows, $columns)
            . '</article>';

        return $this->shell->render($title, $main, $context);
    }

    private function taxonomyNameFields(string $csrf): string
    {
        return $this->token($csrf)
            . $this->input('name', WebAdminUi::text('Nombre', 'Izena'), '', true)
            . '<details class="webadminCommerce-secondary" data-commerce-auto open><summary>' . WebAdminUi::text('Dirección web', 'Web-helbidea') . '</summary>'
            . $this->input('slug', WebAdminUi::text('Dirección web (slug)', 'Web-helbidea (slug)'), '', true, '[a-z0-9]+(?:-[a-z0-9]+)*')
            . '</details>';
    }

    /**
     * @param array<string, string> $names
     * @param array<string, list<string>> $children
     */
    private function parentCategoryOptions(array $names, array $children, string $id, string $parent): string
    {
        // Moving a branch under any of its own nodes would introduce a cycle.
        $excluded = [];
        $pending = [$id];
        while ($pending !== []) {
            $node = array_pop($pending);
            if (isset($excluded[$node])) {
                continue;
            }
            $excluded[$node] = true;
            foreach ($children[$node] ?? [] as $child) {
                $pending[] = $child;
            }
        }

        $options = '<option value="">' . WebAdminUi::text('Sin categor&iacute;a superior', 'Goragoko kategoriarik gabe') . '</option>';
        foreach ($names as $candidate => $name) {
            if (!isset($excluded[$candidate])) {
                $options .= '<option value="' . $this->escape((string) $candidate) . '"'
                    . ((string) $candidate === $parent ? ' selected' : '') . '>' . $this->escape($name) . '</option>';
            }
        }

        return $options;
    }

    /**
     * Keep each term in its original position, followed by its translations.
     * @param list<array<string, mixed>> $rows
     * @return iterable<array<string, mixed>>
     */
    private function groupedTaxonomies(array $rows, string $primaryLocale): iterable
    {
        $groups = [];
        foreach ($rows as $row) {
            $id = $this->scalar($row['public_id'] ?? null);
            $groups[$id] ??= [];
            if (($row['locale'] ?? null) === $primaryLocale) {
                array_unshift($groups[$id], $row);
            } else {
                $groups[$id][] = $row;
            }
        }
        foreach ($groups as $translations) {
            yield from $translations;
        }
    }

    private function taxonomyName(string $name, bool $fallback): string
    {
        return '<th scope="row">' . $this->escape($name)
            . ($fallback ? ' <span class="webadminCommerce-badge webadminCommerce-badge--pending">' . WebAdminUi::text('Por traducir', 'Itzultzeko') . '</span>' : '')
            . '</th>';
    }

    private function taxonomyEditor(string $name, string $locale, string $forms, bool $fallback): string
    {
        if ($forms === '') {
            return '';
        }
        $action = $fallback ? WebAdminUi::text('Traducir', 'Itzuli') : WebAdminUi::text('Editar', 'Editatu');
        return '<td class="webadminCommerce-action">'
            . $this->taxonomyDialog($action . ' ' . $this->escape($name) . ' · ' . $this->language($locale), $forms, $action)
            . '</td>';
    }

    /** The title may contain escaped product vocabulary. Keep native details without JS. */
    private function taxonomyDialog(string $title, string $forms, ?string $compact = null): string
    {
        $style = $compact === null ? 'primary' : 'compact';
        $editing = $compact !== null && str_starts_with($title, $compact . ' ');
        $detail = $editing ? substr($title, strlen($compact)) : ' · ' . $title;
        return '<details data-webadmin-dialog><summary class="webadminAction webadminAction--' . $style . '">'
            . $this->icon($editing ? 'edit' : 'add')
            . ($compact === null ? $title : $compact . '<span class="webadminShell-visuallyHidden">' . $detail . '</span>')
            . '</summary><div data-webadmin-dialog-body><h2>' . $title . '</h2>'
            . $forms . '</div></details>';
    }

    /** @param list<string> $columns */
    private function taxonomySection(string $title, string $empty, string $rows, array $columns): string
    {
        $section = '<section class="commercePanel" aria-label="' . $title . '" data-webadmin-panel="' . $title . '">';
        if ($rows === '') {
            return $section . '<p>' . $empty . '</p></section>';
        }
        $section .= '<table aria-label="' . $title . '"><thead><tr>';
        foreach ($columns as $label) {
            $section .= '<th scope="col">' . $label . '</th>';
        }
        return $section . '</tr></thead><tbody>' . $rows . '</tbody></table></section>';
    }

    /** @param list<array<string, mixed>> $inquiries */
    public function inquiries(
        array $inquiries,
        WebAdminShellContext $context,
        string $basePath = '/admin/commerce',
        int $page = 1,
        bool $hasNext = false,
        string $search = '',
        string $status = '',
        bool $canSeeReplies = false,
        ?WebAdminPublicProfile $viewerProfile = null
    ): string {
        $path = $this->path($basePath, '/inquiries');
        $title = WebAdminUi::text('Solicitudes', 'Eskaerak');
        $language = WebAdminUi::text('Idioma', 'Hizkuntza');
        $products = WebAdminUi::text('Productos', 'Produktuak');
        $date = WebAdminUi::text('Fecha', 'Data');
        $reply = WebAdminUi::text('Respuesta por correo', 'Erantzuna posta bidez');
        $status = $canSeeReplies ? $status : '';
        $filtered = $status !== '' || $search !== '';
        $rows = '';
        foreach ($inquiries as $inquiry) {
            $id = $this->scalar($inquiry['public_id'] ?? null);
            $email = $this->escape($this->scalar($inquiry['email'] ?? null));
            $contact = $this->escape($this->scalar($inquiry['contact_name'] ?? null, WebAdminUi::text('Sin nombre', 'Izenik gabe')));
            $href = $path . '/detail?inquiry=' . rawurlencode($id);
            $rows .= '<tr><th scope="row">' . $contact . '<small>' . $email . '</small></th>'
                . $this->cell($language, $this->language($this->scalar($inquiry['locale'] ?? null)))
                . $this->cell($products, (string) (int) ($inquiry['line_count'] ?? 0))
                . $this->cell($date, $this->date($this->scalar($inquiry['created_at'] ?? null), $viewerProfile))
                . ($canSeeReplies ? $this->cell($reply, $this->replyBadge($id, $this->scalar($inquiry['reply_status'] ?? null))) : '')
                . '<td class="webadminCommerce-action"><a class="webadminAction webadminAction--compact" data-webadmin-dialog-url href="'
                . $href . '" aria-label="' . WebAdminUi::text('Ver solicitud de ', 'Ikusi eskaera · ') . $contact . '">'
                . WebAdminUi::text('Ver solicitud', 'Ikusi eskaera') . '</a></td></tr>';
        }
        $steps = [
            WebAdminUi::text('Busca por nombre, correo, teléfono, producto o referencia.', 'Bilatu izenaren, helbide elektronikoaren, telefonoaren, produktuaren edo erreferentziaren arabera.'),
            WebAdminUi::text('Abre la solicitud para leer el mensaje y elegir cómo contactar.', 'Ireki eskaera mezua irakurtzeko eta harremanetan nola jarri aukeratzeko.'),
        ];
        $filter = '';
        if ($canSeeReplies) {
            $steps[] = WebAdminUi::text(
                'El estado corresponde al último correo enviado desde aquí. Las llamadas y los mensajes de WhatsApp no cambian ese estado.',
                'Egoerak hemendik bidalitako azken mezu elektronikoari egiten dio erreferentzia. Deiek eta WhatsApp mezuek ez dute egoera hori aldatzen.'
            );
            $filter = '<label class="webadminShell-visuallyHidden" for="commerce-reply-filter">' . $reply . '</label>'
                . '<select id="commerce-reply-filter" name="status">';
            foreach ([
                '' => WebAdminUi::text('Todos los estados', 'Egoera guztiak'),
                'unanswered' => WebAdminUi::text('Sin respuesta por correo', 'Posta bidez erantzun gabe'),
                'pending' => WebAdminUi::text('En cola o enviando', 'Ilaran edo bidaltzen'),
                'sent' => WebAdminUi::text('Respuesta enviada', 'Erantzuna bidalita'),
                'failed' => WebAdminUi::text('Error de envío', 'Errorea bidaltzean'),
            ] as $value => $label) {
                $filter .= '<option value="' . $value . '"' . ($status === $value ? ' selected' : '') . '>' . $label . '</option>';
            }
            $filter .= '</select>';
        }
        $steps[] = WebAdminUi::text('Esta lista es de consulta. No confirma reservas ni pagos.', 'Zerrenda hau kontsultarako da. Ez du erreserbarik edo ordainketarik baieztatzen.');
        $help = WebAdminContextHelp::steps(WebAdminUi::text('¿Cómo atiendo una solicitud?', 'Nola erantzun eskaera bati?'), $steps);
        $main = '<article class="webadminCommerce commerceWorkspace" data-commerce-inquiries>'
            . CommerceAdminWorkspace::header($title, $help) . '<div class="commercePanel">'
            . '<form class="webadminCommerce-search" role="search" method="get" action="' . $path . '">'
            . '<label class="webadminShell-visuallyHidden" for="commerce-search">' . $steps[0] . '</label>'
            . '<input type="search" id="commerce-search" name="q" maxlength="240" placeholder="'
            . WebAdminUi::text('Contacto, producto o referencia', 'Kontaktua, produktua edo erreferentzia')
            . '" value="' . $this->escape($search) . '">' . $filter
            . '<button class="webadminAction" type="submit">' . $this->icon('search') . WebAdminUi::text('Buscar', 'Bilatu') . '</button>'
            . ($filtered ? '<a class="webadminAction" href="' . $path . '">' . WebAdminUi::text('Limpiar filtros', 'Garbitu iragazkiak') . '</a>' : '') . '</form>';
        $main .= $rows !== ''
            ? '<table aria-label="' . $title . '"><thead><tr><th scope="col">' . WebAdminUi::text('Contacto', 'Kontaktua') . '</th>'
                . '<th scope="col">' . $language . '</th><th scope="col">' . $products . '</th><th scope="col">' . $date . '</th>'
                . ($canSeeReplies ? '<th scope="col">' . $reply . '</th>' : '')
                . '<th scope="col">' . WebAdminUi::text('Acciones', 'Ekintzak') . '</th></tr></thead><tbody>' . $rows . '</tbody></table>'
            : '<p class="webadminCommerce-empty">' . match (true) {
                $page > 1 => WebAdminUi::text('No hay solicitudes en esta página.', 'Ez dago eskaerarik orri honetan.'),
                $filtered => WebAdminUi::text('No hay solicitudes con estos filtros.', 'Ez dago eskaerarik iragazki hauekin.'),
                default => WebAdminUi::text('Aún no hay solicitudes.', 'Oraindik ez dago eskaerarik.'),
            } . '</p>';
        $main .= $this->pagination($path, $page, $hasNext, $search, $status) . '</div></article>';

        return $this->shell->render($title, $main, $context);
    }

    private function replyBadge(string $id, string $state): string
    {
        [$tone, $label] = match ($state) {
            'pending' => ['pending', WebAdminUi::text('En cola', 'Ilaran')],
            'processing' => ['pending', WebAdminUi::text('Enviando', 'Bidaltzen')],
            'sent' => ['success', WebAdminUi::text('Enviada', 'Bidalita')],
            'failed' => ['failed', WebAdminUi::text('Error de envío', 'Errorea bidaltzean')],
            default => ['neutral', WebAdminUi::text('Sin responder', 'Erantzun gabe')],
        };
        return '<span data-commerce-reply-status="' . $this->escape($id)
            . '" class="webadminCommerce-badge webadminCommerce-badge--' . $tone . '">' . $label . '</span>';
    }

    private function date(string $timestamp, ?WebAdminPublicProfile $viewerProfile): string
    {
        if (preg_match('/\A\d{4}-\d\d-\d\d \d\d:\d\d:\d\d(?:\.\d{1,6})?\z/', $timestamp) !== 1) {
            return $this->escape($timestamp);
        }
        $date = \DateTimeImmutable::createFromFormat(
            str_contains($timestamp, '.') ? 'Y-m-d H:i:s.u' : 'Y-m-d H:i:s', $timestamp, new \DateTimeZone('UTC')
        );
        if (!$date || \DateTimeImmutable::getLastErrors()) {
            return $this->escape($timestamp);
        }
        $zone = $viewerProfile?->timeZone()->value() ?? 'UTC';
        return '<time datetime="' . str_replace(' ', 'T', $timestamp) . 'Z">'
            . $date->setTimezone(new \DateTimeZone($zone))->format('d/m/Y H:i:s') . ' <small>' . $zone . '</small></time>';
    }

    /** @param array<string, mixed> $inquiry */
    public function inquiryDetail(
        string $basePath,
        array $inquiry,
        bool $canViewMedia,
        WebAdminShellContext $context,
        ?string $replyCsrf = null,
        ?string $phoneRegion = null,
        ?WebAdminPublicProfile $viewerProfile = null
    ): string {
        $lines = '';
        $adminBase = (string) preg_replace('#/commerce\z#', '', rtrim($basePath, '/'));
        foreach ((array) ($inquiry['lines'] ?? []) as $line) {
            if (!is_array($line)) {
                continue;
            }
            $media = '';
            $mediaId = $line['cover_media_public_id'] ?? null;
            $width = $line['cover_thumbnail_width'] ?? null;
            if ($canViewMedia
                && is_string($mediaId)
                && $mediaId !== ''
                && (is_int($width) || is_string($width))
                && (int) $width > 0
            ) {
                $src = $adminBase . '/media/file?' . http_build_query([
                    'asset' => $mediaId,
                    'width' => (string) (int) $width,
                ], '', '&', PHP_QUERY_RFC3986);
                $media = '<img src="' . $this->escape($src)
                    . '" alt="" width="160" loading="lazy">';
            }
            $price = ($line['unit_price_minor'] ?? null) === null
                ? '&mdash;'
                : $this->money(
                    (int) $line['unit_price_minor'],
                    $this->scalar($line['currency'] ?? null, 'EUR')
                );
            $path = $this->scalar($line['public_path'] ?? null);
            $link = $this->escape($path);
            if (preg_match('#\A/(?![/\\\\])#', $path) === 1) {
                $link = '<a href="' . $link . '">' . $link . '</a>';
            }
            $lines .= '<tr><th scope="row">' . $media
                . $this->escape($this->scalar($line['title'] ?? null))
                . '<small>SKU ' . $this->escape($this->scalar($line['sku'] ?? null, '—')) . '</small></th>'
                . $this->cell(WebAdminUi::text('Dirección web', 'Web-helbidea'), $link)
                . $this->cell(WebAdminUi::text('Precio', 'Prezioa'), $price)
                . $this->cell(WebAdminUi::text('Disponibilidad', 'Erabilgarritasuna'), $this->badge($this->scalar($line['availability_status'] ?? null)))
                . $this->cell(WebAdminUi::text('Cantidad', 'Kopurua'), (string) (int) ($line['quantity'] ?? 0)) . '</tr>';
        }
        $phone = $this->scalar($inquiry['phone'] ?? null);
        $email = $this->scalar($inquiry['email'] ?? null);
        $locale = $this->scalar($inquiry['locale'] ?? null);
        $name = $this->scalar($inquiry['contact_name'] ?? null, WebAdminUi::text('Sin nombre', 'Izenik gabe'));
        $message = $this->scalar($inquiry['message'] ?? null, WebAdminUi::text('Sin mensaje.', 'Mezurik gabe.'));
        $main = '<article class="webadminCommerce commerceInquiry" data-webadmin-dialog-content><header><h1>' . WebAdminUi::text('Detalle de solicitud', 'Eskaeraren xehetasunak') . '</h1>'
            . '<a class="webadminAction" data-webadmin-return href="' . $this->path($basePath, '/inquiries') . '">' . WebAdminUi::text('Volver a solicitudes', 'Itzuli eskaeretara') . '</a></header>'
            . '<section class="commerceContact"><h2>' . $this->escape($name) . '</h2>'
            . '<p>' . $this->escape($email) . ($phone !== '' ? ' · ' . $this->escape($phone) : '') . '</p>'
            . '<p>' . $this->language($locale) . ' · ' . $this->date($this->scalar($inquiry['created_at'] ?? null), $viewerProfile) . '</p>'
            . CommerceInquiryContactRenderer::render(
                $basePath, $this->scalar($inquiry['public_id'] ?? null), $email, $phone, $locale, $phoneRegion,
                $replyCsrf, $this->scalar($inquiry['reply_status'] ?? null)
            )
            . '</section><section class="commerceMessage"><h2>' . WebAdminUi::text('Mensaje', 'Mezua') . '</h2><p>'
            . nl2br($this->escape($message)) . '</p></section>'
            . '<section><h2>' . WebAdminUi::text('Productos solicitados', 'Eskatutako produktuak') . '</h2><p>' . WebAdminUi::text('Precios y disponibilidad en el momento de la solicitud.', 'Prezioak eta erabilgarritasuna eskaera egin zen unean.') . '</p>'
            . ($lines === '' ? '<p>' . WebAdminUi::text('La solicitud no contiene productos.', 'Eskaerak ez du produkturik.') . '</p>'
                : '<table aria-label="' . WebAdminUi::text('Productos solicitados', 'Eskatutako produktuak') . '"><thead><tr>'
                    . '<th scope="col">' . WebAdminUi::text('Producto', 'Produktua') . '</th><th scope="col">' . WebAdminUi::text('Dirección web', 'Web-helbidea') . '</th><th scope="col">' . WebAdminUi::text('Precio', 'Prezioa') . '</th>'
                    . '<th scope="col">' . WebAdminUi::text('Disponibilidad', 'Erabilgarritasuna') . '</th><th scope="col">' . WebAdminUi::text('Cantidad', 'Kopurua') . '</th></tr></thead><tbody>'
                    . $lines . '</tbody></table>') . '</section>'
            . '<details class="commercePrivacy"><summary>' . WebAdminUi::text('Consentimiento', 'Baimena') . '</summary><p>' . WebAdminUi::text('Versión de privacidad ', 'Pribatutasun-bertsioa ')
            . $this->escape($this->scalar($inquiry['privacy_version'] ?? null)) . '</p></details></article>';

        return $this->shell->render(WebAdminUi::text('Detalle de solicitud', 'Eskaeraren xehetasunak'), $main, $context);
    }

    /** @param array<string, mixed> $config */
    public function settings(array $config, WebAdminShellContext $context): string
    {
        $public = is_array($config['public'] ?? null)
            && ($config['public']['enabled'] ?? false) === true;
        $main = '<article class="webadminCommerce" data-webadmin-dialog-content><header><h1>' . WebAdminUi::text('Ajustes del comercio', 'Dendaren ezarpenak') . '</h1></header>'
            . '<p>' . WebAdminUi::text('La configuración de la tienda es de solo lectura.', 'Dendaren ezarpenak ikusteko soilik dira.') . '</p>'
            . '<section><h2>' . WebAdminUi::text('Modo de venta', 'Salmenta modua') . '</h2>'
            . '<p><strong>' . WebAdminUi::text('Solicitar informaci&oacute;n:', 'Informazioa eskatzea ·') . '</strong>'
            . WebAdminUi::text(' activo. El cliente envía su lista de interés como consulta.', ' aktibatuta. Bezeroak interesatzen zaizkion produktuen zerrenda bidaltzen du kontsulta egiteko.') . '</p>'
            . '<p><strong>' . WebAdminUi::text('Venta online:', 'Lineako salmenta ·') . '</strong>'
            . WebAdminUi::text(' no disponible. El catálogo no acepta pagos.', ' ez dago erabilgarri. Katalogoak ez du ordainketarik onartzen.') . '</p>'
            . '</section><section><h2>' . WebAdminUi::text('Publicación', 'Argitalpena') . '</h2><p>'
            . ($public ? WebAdminUi::text('Catálogo público activado.', 'Katalogo publikoa aktibatuta dago.')
                : WebAdminUi::text('Catálogo público desactivado.', 'Katalogo publikoa desaktibatuta dago.'))
            . '</p></section></article>';

        return $this->shell->render(WebAdminUi::text('Ajustes de Commerce', 'Dendaren ezarpenak'), $main, $context);
    }

    /** @param array<string, mixed> $editor */
    private function productTaxonomyEditor(
        string $basePath,
        string $csrf,
        LocalizedProduct $product,
        array $editor
    ): string {
        $categories = is_array($editor['categories'] ?? null)
            ? $editor['categories'] : [];
        $selectedCategories = is_array($editor['selected_categories'] ?? null)
            ? $editor['selected_categories'] : [];
        $canonical = is_string($editor['canonical_category'] ?? null)
            ? $editor['canonical_category'] : '';
        $availableTags = is_array($editor['tags'] ?? null) ? $editor['tags'] : [];
        $selectedTags = is_array($editor['selected_tags'] ?? null) ? $editor['selected_tags'] : [];
        // The form replaces all assignments, even when the localized choices are incomplete.
        $categoryIds = array_column($categories, 'public_id');
        if (($canonical !== '' && !in_array($canonical, $categoryIds, true))
            || array_diff($selectedCategories, $categoryIds) !== []
            || array_diff($selectedTags, array_column($availableTags, 'public_id')) !== []
        ) {
            return '<section><h2>' . WebAdminUi::text('Clasificación', 'Sailkapena') . '</h2><p role="status">'
                . WebAdminUi::text(
                    'Faltan categorías o etiquetas ya asignadas. '
                        . 'Para conservarlas, la clasificación está bloqueada. Vuelve a abrir la ficha. '
                        . 'Si el problema continúa, avisa a un administrador.',
                    'Esleitutako kategoria edo etiketa batzuk falta dira. '
                        . 'Ez galtzeko, sailkapena blokeatu da. Ireki berriro fitxa. '
                        . 'Arazoak jarraitzen badu, jakinarazi administratzaile bati.'
                ) . '</p></section>';
        }
        $extra = '';
        foreach ($categories as $category) {
            $id = $this->scalar($category['public_id'] ?? null);
            $extra .= $this->choice('categories', $id, $this->escape($this->scalar($category['name'] ?? null, WebAdminUi::text('Sin nombre', 'Izenik gabe'))),
                $id !== $canonical && in_array($id, $selectedCategories, true));
        }
        $tags = '';
        foreach ($availableTags as $tag) {
            if (!is_array($tag)) {
                continue;
            }
            $id = $this->scalar($tag['public_id'] ?? null);
            $tags .= $this->choice('tags', $id, $this->escape($this->scalar($tag['name'] ?? null, WebAdminUi::text('Sin nombre', 'Izenik gabe'))),
                in_array($id, $selectedTags, true));
        }
        if ($categories === [] && !($editor['can_manage_categories'] ?? false)) {
            return '<section><h2>' . WebAdminUi::text('Categoría principal', 'Kategoria nagusia') . '</h2>'
                . '<p>' . WebAdminUi::text('Pide a un administrador que cree una categoría para poder publicar.',
                    'Argitaratu ahal izateko, eskatu administratzaile bati kategoria bat sortzeko.') . '</p></section>';
        }

        return '<section><div class="webadminHelpHeading"><h2>' . WebAdminUi::text('Clasificación', 'Sailkapena') . '</h2>'
            . WebAdminContextHelp::steps(WebAdminUi::text('¿Qué categoría elijo?', 'Zer kategoria aukeratu?'), [
                WebAdminUi::text('La categoría principal determina la dirección pública. El producto aparecerá en ella automáticamente.',
                    'Kategoria nagusiak helbide publikoa zehazten du. Produktua bertan agertuko da automatikoki.'),
                WebAdminUi::text('Usa otras categorías si también debe aparecer en otros listados.',
                    'Beste zerrenda batzuetan ere agertu behar badu, hautatu beste kategoria batzuk.'),
                WebAdminUi::text('Las etiquetas sirven para agrupar productos con algo en común. Son opcionales.',
                    'Antzeko produktuak multzokatzeko balio dute etiketek. Aukerakoak dira.'),
            ]) . '</div><form method="post" action="'
            . $this->path($basePath, '/products/taxonomies/save') . '">'
            . $this->token($csrf)
            . '<input type="hidden" name="product" value="' . $this->escape($product->publicId()) . '">'
            . '<input type="hidden" name="locale" value="' . $this->escape($product->requestedLocale()) . '">'
            . '<input type="hidden" name="lock_version" value="' . $product->lockVersion() . '">'
            . $this->categoryPicker($editor, true)
            . '<details class="webadminCommerce-copy" data-commerce-extras'
            . (count($categories) > 1 ? '' : ' hidden') . '><summary>' . WebAdminUi::text('Otras categorías', 'Beste kategoria batzuk') . '</summary>'
            . '<div class="commerceChoices">' . $extra . '</div></details>'
            . ($tags === '' ? '' : '<details class="webadminCommerce-copy"><summary>' . WebAdminUi::text('Etiquetas', 'Etiketak') . '</summary>'
                . '<div class="commerceChoices">' . $tags . '</div></details>')
            . '<button class="webadminAction webadminAction--primary" type="submit">' . WebAdminUi::text('Guardar clasificación', 'Gorde sailkapena') . '</button></form></section>';
    }

    /** @param array<string,mixed> $editor */
    private function categoryPicker(array $editor, bool $required): string
    {
        $canCreate = (bool) ($editor['can_manage_categories'] ?? false);
        if (!$required && empty($editor['categories']) && !$canCreate) {
            return '';
        }
        $options = '<option value="">' . ($required ? WebAdminUi::text('Elige una categoría', 'Hautatu kategoria bat') : WebAdminUi::text('Elegir más adelante', 'Geroago aukeratu')) . '</option>';
        foreach ($editor['categories'] ?? [] as $category) {
            $id = $this->scalar($category['public_id'] ?? null);
            $options .= '<option value="' . $this->escape($id) . '"'
                . ($id === ($editor['canonical_category'] ?? null) ? ' selected' : '') . '>'
                . $this->escape($this->scalar($category['name'] ?? null, WebAdminUi::text('Sin nombre', 'Izenik gabe'))) . '</option>';
        }

        return '<div class="commerceCategoryPicker"><label>' . WebAdminUi::text('Categoría principal', 'Kategoria nagusia')
            . ($required ? '' : ' <span class="commerceOptional">' . WebAdminUi::text('Opcional', 'Aukerakoa') . '</span>')
            . ' <select name="canonical"' . ($required ? ' required' : '') . '>' . $options . '</select></label>'
            . ($canCreate ? '<button type="button" class="webadminAction" data-commerce-add-category hidden aria-haspopup="dialog">'
                . $this->icon('add') . WebAdminUi::text('Nueva categoría', 'Kategoria berria') . '</button>' : '') . '</div>';
    }

    private function quickCategoryDialog(string $basePath, string $csrf, string $locale): string
    {
        // A sibling of the product form so the category has its own submit and CSRF validation.
        return '<dialog class="webadminDialog commerceQuickCategory" aria-label="' . WebAdminUi::text('Nueva categoría', 'Kategoria berria') . '">'
            . '<form method="post" action="' . $this->path($basePath, '/taxonomies/categories/create') . '">'
            . '<h2 tabindex="-1" autofocus>' . WebAdminUi::text('Nueva categoría', 'Kategoria berria') . '</h2><p>'
            . sprintf(WebAdminUi::text(
                'Se creará en %s y quedará seleccionada en esta ficha.',
                'Kategoria sortu eta fitxa honetan hautatuko da. Hizkuntza · %s.'
            ), $this->language($locale)) . '</p>'
            . $this->taxonomyNameFields($csrf)
            . '<input type="hidden" name="parent" value="">'
            . '<div class="webadminCommerce-actions"><button type="button" class="webadminAction" data-commerce-cancel-category>' . WebAdminUi::text('Cancelar', 'Utzi') . '</button>'
            . '<button type="submit" class="webadminAction webadminAction--primary">' . WebAdminUi::text('Crear y seleccionar', 'Sortu eta hautatu') . '</button>'
            . '</div></form></dialog>';
    }

    private function choice(string $field, string $id, string $label, bool $checked): string
    {
        return '<label><input type="checkbox" name="' . $field . '[]" value="' . $this->escape($id) . '"'
            . ($checked ? ' checked' : '') . '>' . $label . '</label>';
    }

    /** @param array<string, mixed> $editor */
    private function productAttributeEditors(
        string $basePath,
        string $csrf,
        LocalizedProduct $product,
        array $editor
    ): string {
        $attributes = is_array($editor['attributes'] ?? null)
            ? $editor['attributes'] : [];
        $values = is_array($editor['attribute_values'] ?? null)
            ? $editor['attribute_values'] : [];
        $selectedCategories = is_array($editor['selected_categories'] ?? null)
            ? $editor['selected_categories'] : [];
        $forms = '';
        foreach ($attributes as $attribute) {
            if (!is_array($attribute)) {
                continue;
            }
            $category = $attribute['category_public_id'] ?? null;
            if (is_string($category)
                && $category !== ''
                && !in_array($category, $selectedCategories, true)
            ) {
                continue;
            }
            $id = $this->scalar($attribute['public_id'] ?? null);
            $type = $this->scalar($attribute['type'] ?? null);
            $storageLocale = $type === 'text' ? $product->requestedLocale() : '';
            $stored = $values[$id . ':' . $storageLocale] ?? [];
            $stored = is_array($stored) ? $stored : [];
            $field = $this->attributeValueField($attribute, $stored);
            if ($field === '') {
                continue;
            }
            $heading = '<h3>' . $this->escape($this->scalar($attribute['name'] ?? null, $id)) . '</h3>';
            if ($field === null) {
                $forms .= $heading . (($editor['can_manage_categories'] ?? false)
                    ? '<p>' . WebAdminUi::text('Esta característica aún no tiene opciones. Abre Atributos y pulsa «Opción» para añadir una.',
                        'Ezaugarri honek oraindik ez du aukerarik. Ireki «Atributuak» eta sakatu «Aukera» bat gehitzeko.') . '</p>'
                        . '<a class="webadminAction" href="' . $this->path($basePath, '/taxonomies?tab=attributes')
                        . '">' . WebAdminUi::text('Gestionar atributos', 'Kudeatu atributuak') . '</a>'
                    : '<p>' . WebAdminUi::text('Esta característica aún no tiene opciones. Pide a un administrador que las añada.',
                        'Ezaugarri honek oraindik ez du aukerarik. Eskatu administratzaile bati aukerak gehitzeko.') . '</p>');
                continue;
            }
            $forms .= '<form method="post" action="'
                . $this->path($basePath, '/products/attributes/save') . '">'
                . $this->token($csrf)
                . '<input type="hidden" name="product" value="'
                . $this->escape($product->publicId()) . '">'
                . '<input type="hidden" name="attribute" value="'
                . $this->escape($id) . '">'
                . '<input type="hidden" name="locale" value="'
                . $this->escape($product->requestedLocale()) . '">'
                . $heading . $field
                . '<button type="submit">' . WebAdminUi::text('Guardar caracter&iacute;stica', 'Gorde ezaugarria') . '</button></form>';
        }

        return $forms === '' ? '' : '<section><h2>' . WebAdminUi::text('Características', 'Ezaugarriak') . '</h2>' . $forms . '</section>';
    }

    /**
     * @param array<string, mixed> $attribute
     * @param array<string, mixed> $stored
     * @return string|null Null means a selection needs options before it can be edited.
     */
    private function attributeValueField(array $attribute, array $stored): ?string
    {
        $type = $this->scalar($attribute['type'] ?? null);
        $unit = $this->scalar($attribute['unit'] ?? null);
        if ($type === 'text') {
            return $this->input('value', WebAdminUi::text('Valor', 'Balioa'), $this->scalar($stored['text_value'] ?? null), true);
        }
        if ($type === 'number') {
            return '<p><label>' . WebAdminUi::text('Valor', 'Balioa') . ($unit === '' ? '' : ' (' . $this->escape($unit) . ')')
                . ' <input type="number" step="0.000001" name="value" required value="'
                . $this->escape($this->scalar($stored['number_value'] ?? null)) . '"></label></p>';
        }
        if ($type === 'boolean') {
            $selected = isset($stored['boolean_value']) ? (string) (int) $stored['boolean_value'] : '';
            return $this->select('value', WebAdminUi::text('Valor', 'Balioa'), [
                '' => WebAdminUi::text('Elige una opción', 'Hautatu aukera bat'),
                '1' => WebAdminUi::text('Sí', 'Bai'),
                '0' => WebAdminUi::text('No', 'Ez'),
            ], $selected, true);
        }
        if ($type === 'date') {
            return '<p><label>' . WebAdminUi::text('Valor ', 'Balioa ') . '<input type="date" name="value" required value="'
                . $this->escape($this->scalar($stored['date_value'] ?? null)) . '"></label></p>';
        }
        if (!in_array($type, ['select', 'multiselect'], true)) {
            return '';
        }
        $selected = is_array($stored['option_public_ids'] ?? null)
            ? $stored['option_public_ids'] : [];
        $options = '';
        foreach ((array) ($attribute['options'] ?? []) as $option) {
            if (!is_array($option)) {
                continue;
            }
            $id = $this->scalar($option['public_id'] ?? null);
            $options .= '<option value="' . $this->escape($id) . '"'
                . (in_array($id, $selected, true) ? ' selected' : '') . '>'
                . $this->escape($this->scalar($option['label'] ?? null, $id))
                . '</option>';
        }
        if ($options === '') {
            return null;
        }

        return $type === 'multiselect'
            ? '<p><label>' . WebAdminUi::text('Valores ', 'Balioak ') . '<select name="value[]" multiple required>' . $options . '</select></label></p>'
            : '<p><label>' . WebAdminUi::text('Valor ', 'Balioa ') . '<select name="value" required><option value="">' . WebAdminUi::text('Elige una opción', 'Hautatu aukera bat') . '</option>'
                . $options . '</select></label></p>';
    }

    /** @param array<string, mixed> $editor */
    private function productMediaEditor(
        string $basePath,
        string $csrf,
        LocalizedProduct $product,
        array $editor
    ): string {
        $assets = is_array($editor['media_assets'] ?? null)
            ? $editor['media_assets'] : [];
        $assigned = is_array($editor['product_media'] ?? null)
            ? $editor['product_media'] : [];
        $primaryLocale = $this->scalar($editor['primary_locale'] ?? null);
        $byId = [];
        foreach ($assigned as $media) {
            if (!is_array($media) || !is_string($media['public_id'] ?? null)) {
                continue;
            }
            $byId[$media['public_id']] = $media;
        }
        $adminBase = preg_replace('#/commerce\z#', '', rtrim($basePath, '/'));
        $assets = array_column($assets, null, 'public_id');
        $roles = ['none' => WebAdminUi::text('No usar', 'Ez erabili'), 'cover' => WebAdminUi::text('Portada', 'Azala'), 'gallery' => WebAdminUi::text('Galería', 'Galeria')];
        if ($product->requestedLocale() !== $primaryLocale) {
            $forms = '';
            foreach ($assigned as $media) {
                if (!is_array($media) || !is_string($media['public_id'] ?? null)) {
                    continue;
                }
                $id = $media['public_id'];
                $forms .= '<details class="commercePhoto"><summary>' . $this->thumbnail((string) $adminBase, $id, $assets[$id] ?? [])
                    . '<span>' . ($roles[$media['role'] ?? ''] ?? WebAdminUi::text('Imagen', 'Irudia'))
                    . ' &middot; ' . $this->escape($this->scalar($assets[$id]['label'] ?? null, $id)) . '</span>'
                    . '<span class="webadminCommerce-badge">'
                    . (($media['translation_status'] ?? null) === 'translated' ? WebAdminUi::text('Traducido', 'Itzulita') : WebAdminUi::text('Texto original', 'Jatorrizko testua'))
                    . '</span></summary><form method="post" action="'
                    . $this->path($basePath, '/products/media/localization/save')
                    . '">' . $this->token($csrf)
                    . '<input type="hidden" name="product" value="'
                    . $this->escape($product->publicId()) . '">'
                    . (!empty($editor['versioned_media'])
                        ? '<input type="hidden" name="lock_version" value="' . $product->lockVersion() . '">' : '')
                    . '<input type="hidden" name="media" value="'
                    . $this->escape($id) . '">'
                    . '<input type="hidden" name="locale" value="'
                    . $this->escape($product->requestedLocale()) . '">'
                    . $this->input(
                        'alt_text',
                        WebAdminUi::text('Texto alternativo', 'Ordezko testua'),
                        $this->scalar($media['alt_text'] ?? null),
                        true
                    )
                    . '<p><label>' . WebAdminUi::text('Pie de imagen ', 'Irudi-oina ') . '<textarea name="caption" maxlength="2000">'
                    . $this->escape($this->scalar($media['caption'] ?? null))
                    . '</textarea></label></p><button type="submit">' . WebAdminUi::text('Guardar traducción', 'Gorde itzulpena') . '</button></form></details>';
            }

            return '<section><div class="webadminHelpHeading"><h2>' . WebAdminUi::text('Imágenes en ', 'Irudiak · ')
                . $this->language($product->requestedLocale()) . '</h2>'
                . WebAdminContextHelp::steps(WebAdminUi::text('¿Cómo traduzco las imágenes?', 'Nola itzuli irudien testuak?'), [
                    WebAdminUi::text('La portada y la galería se eligen en el idioma principal y se mantienen en todos los idiomas.',
                        'Azala eta galeria hizkuntza nagusian aukeratzen dira eta berdinak dira hizkuntza guztietan.'),
                    WebAdminUi::text('Abre una imagen, traduce el texto alternativo y el pie de foto si lo tiene. Guarda antes de abrir la siguiente.',
                        'Ireki irudi bat eta itzuli ordezko testua eta irudi-oina, halakorik badu. Gorde hurrengoa ireki aurretik.'),
                ]) . '</div>'
                . ($forms === '' ? '<p>' . WebAdminUi::text('Este producto no tiene medios asignados.', 'Produktu honek ez du irudirik esleituta.') . '</p>' : $forms)
                . '</section>';
        }
        // Missing assignments would otherwise be submitted as removals, including their translations.
        if (array_diff_key($byId, $assets) !== []) {
            return '<section><h2>' . WebAdminUi::text('Portada y galería', 'Azala eta galeria') . '</h2><p role="status">'
                . WebAdminUi::text(
                    'Hay imágenes asignadas que no están disponibles. '
                        . 'Para conservarlas y mantener sus traducciones, la galería está bloqueada. '
                        . 'Revisa la biblioteca y vuelve a abrir la ficha. Si sigue igual, avisa a un administrador.',
                    'Esleitutako irudi batzuk ez daude erabilgarri. '
                        . 'Irudiak eta haien itzulpenak ez galtzeko, galeria blokeatu da. '
                        . 'Egiaztatu liburutegia eta ireki berriro fitxa. Arazoak jarraitzen badu, jakinarazi administratzaile bati.'
                ) . '</p>'
                . '<a class="webadminAction" href="' . $this->escape((string) $adminBase . '/media')
                . '">' . WebAdminUi::text('Abrir la biblioteca de medios', 'Ireki multimedia-liburutegia') . '</a></section>';
        }
        $assetRows = '';
        $otherRows = '';
        // Keep the public gallery order ahead of unassigned assets.
        $gallery = array_replace($byId, $assets);
        foreach ($gallery as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            $id = $this->scalar($asset['public_id'] ?? null);
            $label = $this->scalar($asset['label'] ?? null, $id);
            $stored = is_array($byId[$id] ?? null) ? $byId[$id] : [];
            $role = $this->scalar($stored['role'] ?? null, 'none');
            $row = '<details class="commercePhoto"><summary>' . $this->thumbnail((string) $adminBase, $id, $asset)
                . '<span>' . $this->escape($label) . '</span>'
                . ($role !== 'none' ? ' <span class="webadminCommerce-badge webadminCommerce-badge--success">'
                    . ($roles[$role] ?? WebAdminUi::text('Imagen', 'Irudia')) . '</span>' : '')
                . '</summary><fieldset><legend class="webadminShell-visuallyHidden">' . $this->escape($label) . '</legend>'
                . $this->select('roles[' . $id . ']', WebAdminUi::text('Uso', 'Erabilera'), $roles, $role)
                . $this->input(
                    'alts[' . $id . ']',
                    WebAdminUi::text('Texto alternativo', 'Ordezko testua'),
                    $this->scalar($stored['alt_text'] ?? null)
                )
                . '<p><label>' . WebAdminUi::text('Pie de imagen ', 'Irudi-oina ') . '<textarea name="captions['
                . $this->escape($id) . ']" maxlength="2000">'
                . $this->escape($this->scalar($stored['caption'] ?? null))
                . '</textarea></label></p></fieldset></details>';
            if ($role === 'none') {
                $otherRows .= $row;
            } else {
                $assetRows .= $row;
            }
        }
        if ($otherRows !== '') {
            $assetRows .= '<details data-commerce-library><summary>' . WebAdminUi::text('Añadir imágenes de la biblioteca', 'Gehitu liburutegiko irudiak') . '</summary>'
                . $otherRows . '</details>';
        }
        if ($assets === []) {
            return '<section><h2>' . WebAdminUi::text('Medios', 'Multimedia') . '</h2><p>' . WebAdminUi::text('No hay im&aacute;genes disponibles. ', 'Ez dago irudirik erabilgarri. ')
                . '<a class="webadminAction" href="' . $this->escape((string) $adminBase . '/media')
                . '">' . WebAdminUi::text('Abrir la biblioteca de medios', 'Ireki multimedia-liburutegia') . '</a>.</p></section>';
        }

        return '<section data-commerce-images="' . CommerceMediaLimits::GALLERY . '"><div class="webadminHelpHeading"><h2>' . WebAdminUi::text('Portada y galería', 'Azala eta galeria') . '</h2>'
            . WebAdminContextHelp::steps(WebAdminUi::text('¿Cómo añado o retiro imágenes?', 'Nola gehitu edo kendu irudiak?'), [
                sprintf(WebAdminUi::text(
                    'Abre una imagen y elige su uso. Puedes asignar una portada y hasta %d fotos de galería.',
                    'Ireki irudi bat eta hautatu erabilera. Azalerako irudi bat eta galeriarako gehienez %d irudi hauta ditzakezu.'
                ), CommerceMediaLimits::GALLERY),
                WebAdminUi::text('Describe cada foto en el texto alternativo. El pie de imagen es opcional.',
                    'Deskribatu irudi bakoitza ordezko testuan. Irudi-oina aukerakoa da.'),
                WebAdminUi::text('Elige «No usar» y guarda para quitar la foto de esta ficha. Se conserva en la biblioteca.',
                    'Hautatu «Ez erabili» eta gorde irudia fitxa honetatik kentzeko. Irudiak liburutegian jarraituko du.'),
                WebAdminUi::text('Si necesitas una foto nueva, guárdala primero en la biblioteca de medios.',
                    'Irudi berri bat behar baduzu, gorde lehenik multimedia-liburutegian.'),
            ]) . '</div><a class="webadminAction" href="' . $this->escape((string) $adminBase . '/media') . '">' . WebAdminUi::text('Abrir la biblioteca de medios', 'Ireki multimedia-liburutegia') . '</a>'
            . '<form method="post" action="'
            . $this->path($basePath, '/products/media/save') . '">'
            . $this->token($csrf)
            . '<input type="hidden" name="product" value="'
            . $this->escape($product->publicId()) . '">'
            . '<input type="hidden" name="lock_version" value="'
            . $product->lockVersion() . '">'
            . '<input type="hidden" name="locale" value="'
            . $this->escape($product->requestedLocale()) . '">'
            . $assetRows
            . '<button class="webadminAction webadminAction--primary" type="submit">' . WebAdminUi::text('Guardar imágenes', 'Gorde irudiak') . '</button></form></section>';
    }

    /** @param array<string, mixed> $asset */
    private function thumbnail(string $adminBase, string $id, array $asset): string
    {
        $width = (int) ($asset['thumbnail_width'] ?? 0);
        if ($width < 1) {
            return '';
        }
        $url = $adminBase . '/media/file?asset=' . rawurlencode($id) . '&width=' . $width;
        return '<img src="' . $this->escape($url) . '" alt="" width="80" height="64" loading="lazy">';
    }

    private function attributeCreateForm(string $basePath, string $csrf, string $categoryOptions): string
    {
        return $this->taxonomyDialog(WebAdminUi::text('Nuevo atributo', 'Atributu berria'), '<form method="post" action="'
            . $this->path($basePath, '/taxonomies/attributes/create') . '">'
            . $this->token($csrf)
            . $this->input('name', WebAdminUi::text('Nombre', 'Izena'), '', true)
            . '<div class="commerceType"><div class="webadminHelpHeading"><label for="commerce-type">' . WebAdminUi::text('Tipo', 'Mota') . '</label>'
            . WebAdminContextHelp::steps(WebAdminUi::text('¿Qué tipo de atributo necesito?', 'Zer atributu mota behar dut?'), [
                WebAdminUi::text('Usa Texto para una descripción que se pueda traducir. Para una medida, elige Número e indica la unidad.',
                    'Itzul daitekeen deskribapen baterako, erabili «Testu itzulgarria». Neurri baterako, hautatu «Zenbakia» eta adierazi unitatea.'),
                WebAdminUi::text('Usa Sí/No para una condición y Fecha para un día concreto.',
                    'Erabili «Bai/Ez» baldintza baterako eta «Data» egun jakin baterako.'),
                WebAdminUi::text('Para ofrecer una lista, elige Selección única o múltiple. Después de crear el atributo, pulsa Opción para añadir cada valor.',
                    'Zerrenda bat eskaintzeko, hautatu «Aukera bakarra» edo «Hainbat aukera». Atributua sortu ondoren, sakatu «Aukera» balio bakoitza gehitzeko.'),
                WebAdminUi::text('Si lo vinculas a una categoría, solo se mostrará en las fichas de esa categoría.',
                    'Kategoria bati lotuz gero, kategoria horretako fitxetan baino ez da agertuko.'),
                WebAdminUi::text('El código se genera al escribir el nombre. Solo tienes que cambiarlo si ya existe.',
                    'Kodea izena idaztean sortzen da. Lehendik badago bakarrik aldatu behar duzu.'),
            ]) . '</div>'
            . '<select id="commerce-type" name="type">' . $this->options(self::attributeTypes(), 'text') . '</select></div>'
            . '<p><label>' . WebAdminUi::text('Categoría opcional ', 'Kategoria (aukerakoa) ') . '<select name="category">'
            . '<option value="">' . WebAdminUi::text('Sin categoría asignada', 'Kategoriarik gabe') . '</option>'
            . $categoryOptions . '</select></label></p>'
            . '<details class="webadminCommerce-secondary" data-commerce-auto open><summary>'
            . WebAdminUi::text('Unidad, filtros, orden y código', 'Unitatea, iragazkiak, ordena eta kodea') . '</summary><div>'
            . $this->input('code', WebAdminUi::text('Código interno', 'Barne-kodea'), '', true, '[a-z][a-z0-9_]{0,63}')
            . $this->input('unit', WebAdminUi::text('Unidad', 'Unitatea'), '')
            . $this->select('filterable', WebAdminUi::text('Usable como filtro', 'Iragazki gisa erabil daiteke'), ['0' => WebAdminUi::text('No', 'Ez'), '1' => WebAdminUi::text('S&iacute;', 'Bai')], '0')
            . '<p><label>' . WebAdminUi::text('Orden ', 'Ordena ') . '<input type="number" min="0" max="10000" name="sort_order" value="0" required></label></p>'
            . '</div></details><button type="submit">' . WebAdminUi::text('Crear atributo', 'Sortu atributua') . '</button></form>');
    }

    /** @param array<string, mixed> $attribute @param list<string> $languages */
    private function optionDialog(string $basePath, string $csrf, array $attribute, array $languages): string
    {
        if (!in_array($attribute['type'] ?? null, ['select', 'multiselect'], true)) {
            return '';
        }
        $labels = '';
        foreach ($languages as $index => $locale) {
            $labels .= '<p><label>' . WebAdminUi::text('Etiqueta ', 'Etiketa ') . $this->language($locale)
                . ' <input name="labels[' . $this->escape($locale) . ']" maxlength="180"'
                . ($index === 0 ? ' required' : '') . '></label></p>';
        }
        $title = WebAdminUi::text('Nueva opción para ', 'Aukera berria · ')
            . $this->escape($this->scalar($attribute['name'] ?? null, WebAdminUi::text('atributo', 'atributua')));
        return $this->taxonomyDialog($title, '<form method="post" action="'
            . $this->path($basePath, '/taxonomies/attributes/options/create') . '">'
            . $this->token($csrf)
            . '<input type="hidden" name="attribute" value="'
            . $this->escape($this->scalar($attribute['public_id'] ?? null)) . '">'
            . $labels . '<details class="webadminCommerce-secondary" data-commerce-auto open><summary>' . WebAdminUi::text('Orden y código', 'Ordena eta kodea') . '</summary><div>'
            . '<p><label>' . WebAdminUi::text('Orden ', 'Ordena ') . '<input type="number" min="0" max="10000" name="sort_order" value="0" required></label></p>'
            . $this->input('code', WebAdminUi::text('Código interno', 'Barne-kodea'), '', true, '[a-z][a-z0-9_]{0,63}')
            . '</div></details><button type="submit">' . WebAdminUi::text('Añadir opción', 'Gehitu aukera') . '</button></form>', WebAdminUi::text('Opción', 'Aukera'));
    }

    /** @param list<array<string, mixed>> $attributes @param list<string> $languages */
    private function attributeRows(
        array $attributes,
        string $basePath,
        string $csrf,
        array $languages,
        bool $canEdit
    ): string {
        $rows = '';
        foreach ($attributes as $attribute) {
            if (!is_array($attribute)) {
                continue;
            }
            $options = [];
            foreach ((array) ($attribute['options'] ?? []) as $option) {
                if (is_array($option)) {
                    $options[] = $this->scalar($option['label'] ?? null, $this->scalar($option['code'] ?? null));
                }
            }
            $type = $this->scalar($attribute['type'] ?? null);
            $rows .= '<tr><th scope="row">' . $this->escape($this->scalar($attribute['name'] ?? null)) . '</th>'
                . $this->cell(WebAdminUi::text('Código', 'Kodea'), $this->escape($this->scalar($attribute['code'] ?? null)))
                . $this->cell(WebAdminUi::text('Tipo', 'Mota'), self::attributeTypes()[$type] ?? $this->escape($type))
                . $this->cell(WebAdminUi::text('Opciones', 'Aukerak'), $options === [] ? '—' : $this->escape(implode(', ', $options)))
                . ($canEdit ? '<td class="webadminCommerce-action">'
                    . $this->optionDialog($basePath, $csrf, $attribute, $languages) . '</td>' : '') . '</tr>';
        }
        return $rows;
    }

    private function token(string $csrf): string
    {
        return '<input type="hidden" name="csrf" value="'
            . $this->escape($csrf) . '">';
    }

    /** @param array<string, string> $options */
    private function select(string $name, string $label, array $options, string $selected, bool $required = false): string
    {
        return '<p><label>' . $label . ' <select name="' . $name . '"' . ($required ? ' required' : '') . '>'
            . $this->options($options, $selected) . '</select></label></p>';
    }

    /** @param array<string|int, string> $options */
    private function options(array $options, string $selected): string
    {
        $html = '';
        foreach ($options as $value => $copy) {
            $value = (string) $value;
            $html .= '<option value="' . $this->escape($value) . '"'
                . ($value === $selected ? ' selected' : '') . '>' . $copy . '</option>';
        }
        return $html;
    }

    private function input(string $name, string $label, string $value, bool $required = false, ?string $pattern = null): string
    {
        return '<p><label>' . $label . ' <input name="' . $name . '" value="'
            . $this->escape($value) . '"' . ($required ? ' required' : '')
            . (in_array($name, ['slug', 'name'], true) ? ' maxlength="180"' : '')
            . ($pattern === null ? '' : ' pattern="' . $this->escape($pattern) . '"')
            . '></label></p>';
    }

    private function money(int $minor, string $currency): string
    {
        return $this->escape(number_format($minor / 100, 2, ',', '.') . ' ' . $currency);
    }

    private function scalar(mixed $value, string $fallback = ''): string
    {
        return is_string($value) && $value !== '' ? $value : $fallback;
    }

    private function path(string $basePath, string $suffix): string
    {
        return $this->escape(rtrim($basePath, '/') . $suffix);
    }

    private function escape(string $value, bool $doubleEncode = true): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', $doubleEncode);
    }
}
