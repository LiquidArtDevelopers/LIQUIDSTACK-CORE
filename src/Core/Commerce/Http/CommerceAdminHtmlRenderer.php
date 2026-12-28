<?php

declare(strict_types=1);

namespace App\Core\Commerce\Http;

use App\Core\Commerce\CommerceMediaLimits;
use App\Core\Commerce\LocalizedProduct;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;

final class CommerceAdminHtmlRenderer
{
    public function __construct(
        private readonly WebAdminShellRenderer $shell =
            new WebAdminShellRenderer()
    ) {
    }

    private const ATTRIBUTE_TYPES = [
        'text' => 'Texto localizado', 'number' => 'Número', 'boolean' => 'Sí/No',
        'select' => 'Selección única', 'multiselect' => 'Selección múltiple', 'date' => 'Fecha',
    ];
    private const EDITORIAL = [
        'draft' => 'Borrador', 'active' => 'Activo',
        'inactive' => 'Inactivo', 'archived' => 'Archivado',
    ];
    private const AVAILABILITY = [
        'available' => 'Disponible', 'reserved' => 'Reservado',
        'sold' => 'Vendido', 'unavailable' => 'No disponible',
    ];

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
        $rows = '';
        $adminBase = (string) preg_replace('#/commerce\z#', '', rtrim($basePath, '/'));
        foreach ($products as $product) {
            $id = $this->scalar($product['public_id'] ?? null);
            $title = $this->escape($this->scalar($product['title'] ?? null, 'Sin título'));
            $sku = $this->escape($this->scalar($product['sku'] ?? null, '—'));
            $locale = $this->scalar($product['locale'] ?? null);
            $price = ($product['price_minor'] ?? null) === null
                ? 'A consultar'
                : $this->money((int) $product['price_minor'], $this->scalar($product['currency'] ?? null, 'EUR'));
            $action = $canEdit
                ? '<a class="webadminAction webadminAction--compact" data-webadmin-dialog-url href="'
                    . $this->path($basePath, '/products/edit')
                    . '?product=' . rawurlencode($id) . '&amp;locale=' . rawurlencode($locale)
                    . '" aria-label="Editar ' . $title . '">' . $this->icon('edit') . 'Editar</a>'
                : '<span>Solo lectura</span>';
            $cover = $this->thumbnail($adminBase, $this->scalar($product['cover_id'] ?? null), $product);
            $rows .= '<tr><th scope="row"><div class="webadminCommerce-product">'
                . ($cover !== '' ? $cover : '<span class="webadminCommerce-placeholder">' . $this->icon('image') . '</span>')
                . '<div>' . $title . '<small>SKU ' . $sku . '</small></div></div></th>'
                . $this->cell('Idioma', $this->language($locale))
                . $this->cell('Estado', $this->badge($this->scalar($product['editorial_status'] ?? null)))
                . $this->cell('Disponibilidad', $this->badge($this->scalar($product['availability_status'] ?? null)))
                . $this->cell('Precio', $price)
                . '<td class="webadminCommerce-action">' . $action . '</td></tr>';
        }
        $actions = $canSettings
            ? '<a class="webadminAction" data-webadmin-dialog-url href="' . $this->path($basePath, '/settings') . '">' . $this->icon('settings') . 'Ajustes del comercio</a>'
            : '';
        if ($canEdit) {
            $actions .= '<a class="webadminAction webadminAction--primary" data-webadmin-dialog-url href="'
                . $this->path($basePath, '/products/new')
                . '">' . $this->icon('add') . 'Añadir producto</a>';
        }
        $path = $this->path($basePath, '');
        $main = '<article class="webadminCommerce"><header><h1>Productos</h1>'
            . ($actions !== '' ? '<div class="webadminCommerce-actions">' . $actions . '</div>' : '')
            . '</header><form class="webadminCommerce-search" role="search" method="get" action="' . $path . '">'
            . '<label class="webadminShell-visuallyHidden" for="commerce-search">Buscar por título o SKU</label>'
            . '<input type="search" id="commerce-search" name="q" maxlength="240" '
            . 'placeholder="Título o SKU" value="' . $this->escape($search) . '">'
            . '<button class="webadminAction" type="submit">' . $this->icon('search') . 'Buscar</button>'
            . ($search === '' ? '' : '<a class="webadminAction" href="' . $path . '">Limpiar búsqueda</a>') . '</form>';
        $main .= $rows !== ''
            ? '<table aria-label="Productos"><thead><tr><th scope="col">Producto</th><th scope="col">Idioma</th>'
                . '<th scope="col">Estado</th><th scope="col">Disponibilidad</th><th scope="col">Precio</th>'
                . '<th scope="col">Acciones</th></tr></thead><tbody>' . $rows . '</tbody></table>'
            : '<p class="webadminCommerce-empty">' . ($page > 1 ? 'No hay productos en esta página.'
                : ($search === '' ? 'Aún no hay productos.' : 'No hay productos que coincidan con tu búsqueda.')) . '</p>';
        $main .= $this->pagination($path, $page, $hasNext, $search) . '</article>';

        return $this->shell->render('Productos', $main, $context);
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
            'eu' => 'Euskera', 'es' => 'Español', 'en' => 'Inglés', 'fr' => 'Francés',
            'de' => 'Alemán', 'ca' => 'Catalán', 'gl' => 'Gallego', 'pt' => 'Portugués',
            'it' => 'Italiano', '' => '—',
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
            . (self::EDITORIAL[$state] ?? self::AVAILABILITY[$state] ?? 'Sin definir') . '</span>';
    }

    /** The label duplicates the column heading for narrow layouts only. */
    private function cell(string $label, string $html): string
    {
        return '<td><span class="webadminCommerce-key" aria-hidden="true">'
            . $this->escape($label) . '</span>' . $html . '</td>';
    }

    private function pagination(string $path, int $page, bool $hasNext, string $search = ''): string
    {
        if ($page === 1 && !$hasNext) {
            return '';
        }
        $url = $path . '?' . ($search === '' ? '' : 'q=' . rawurlencode($search) . '&amp;') . 'page=';
        return '<nav class="webadminCommerce-actions" aria-label="Paginación">'
            . ($page > 1 ? '<a class="webadminAction" rel="prev" href="' . $url . ($page - 1) . '">Anterior</a>' : '')
            . '<span aria-current="page">Página ' . $page . '</span>'
            . ($hasNext && $page < 999999
                ? '<a class="webadminAction" rel="next" href="' . $url . ($page + 1) . '">Siguiente</a>' : '')
            . '</nav>';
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
        bool $canUseMedia = false
    ): string {
        $editing = $product instanceof LocalizedProduct;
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
                    . rawurlencode($product->publicId()) . '&amp;locale='
                    . rawurlencode($language);
                $localeLinks .= $language === $locale
                    ? '<strong aria-current="page">' . $this->language($language) . '</strong>'
                    : '<a class="webadminAction" href="' . $href . '">' . $this->language($language) . '</a>';
            }
            $localeControl .= '<nav class="webadminCommerce-languages" aria-label="Idioma del producto">'
                . $localeLinks . '</nav>'
                . (count($languages) > 1 ? '<p>Guarda los cambios antes de cambiar de idioma.</p>' : '');
        } else {
            $localeControl .= '<p id="commerce-primary-locale">El producto se guardará como borrador en <strong>'
                . $this->language($primaryLocale) . '</strong>. Solo se mostrará cuando lo actives.'
                . (count($languages) > 1 ? ' Hasta que añadas las traducciones, los demás idiomas mostrarán el texto original.' : '')
                . '</p>';
        }
        $price = $product?->price();
        $priceValue = $price === null
            ? ''
            : number_format($price->minorUnits() / 100, 2, '.', '');
        $hidden = '<input type="hidden" name="csrf" value="' . $this->escape($csrf) . '">';
        if ($editing) {
            $hidden .= '<input type="hidden" name="product" value="'
                . $this->escape($product->publicId()) . '"><input type="hidden" '
                . 'name="lock_version" value="' . $product->lockVersion() . '">';
        }
        $status = $editing ? $product->editorialStatus()->value : 'draft';
        $availability = $editing ? $product->availabilityStatus()->value : 'available';
        $stateFields = $editing
            ? '<div class="webadminCommerce-fields">'
                . $this->select('status', 'Estado editorial', self::EDITORIAL, $status)
                . $this->select('availability', 'Disponibilidad', self::AVAILABILITY, $availability)
                . '</div><p>Al archivar un producto, deja de aparecer en el catálogo y conserva sus datos.</p>'
            : '';
        $error = $failed
            ? '<p role="alert">No se pudo guardar. Revisa los datos, la versión y las categorías requeridas para activar.</p>'
            : '';
        $main = '<article class="webadminCommerce webadminCommerce--editor" data-webadmin-dialog-content data-webadmin-switch="Secciones del producto"><header><h1>'
            . ($editing ? 'Editar producto' : 'Nuevo producto') . '</h1>'
            . '<a class="webadminAction" data-webadmin-return href="' . $this->path($basePath, '') . '">Volver a productos</a></header>'
            . $error . '<form data-webadmin-panel-group method="post" action="' . $action . '">' . $hidden
            . '<div data-webadmin-panel="Ficha">' . $localeControl
            . '<fieldset><legend class="webadminShell-visuallyHidden">Ficha del producto</legend><div class="webadminCommerce-fields">'
            . $this->input('title', 'Título', $product?->title() ?? '', true)
            . '<p><label>Dirección web (slug) <input name="slug" value="' . $this->escape($product?->slug() ?? '')
            . '" required pattern="[a-z0-9]+(?:-[a-z0-9]+)*" aria-describedby="commerce-slug-help"></label>'
            . '<small id="commerce-slug-help">Usa minúsculas, números y guiones.</small></p></div>'
            . (!$editing ? $this->input('sku', 'Referencia (SKU)', '') : '')
            . '<details class="webadminCommerce-copy"><summary>Resumen y descripción</summary><p><label>Resumen <textarea name="summary" maxlength="2000">'
            . $this->escape($product?->summary() ?? '') . '</textarea></label></p>'
            . '<p><label>Descripción <textarea name="description" maxlength="200000" rows="6">'
            . $this->escape($product?->description() ?? '') . '</textarea></label></p></details></fieldset></div>'
            . '<fieldset data-webadmin-panel="Venta"><legend>Datos comerciales</legend><div class="webadminCommerce-fields webadminCommerce-pricing">'
            . ($editing
                ? '<p><label>Referencia (SKU) <input name="sku" value="'
                    . $this->escape($product?->sku() ?? '') . '" readonly></label></p>'
                : '')
            . '<p><label>Precio <input name="price" value="' . $priceValue
            . '" pattern="(?:0|[1-9][0-9]{0,10})(?:\.[0-9]{1,2})?" placeholder="1250.00" inputmode="decimal"'
            . ' aria-describedby="commerce-price-help"></label>'
            . '<small id="commerce-price-help">Vacío si es a consultar. Usa punto decimal.</small></p>'
            . $this->input('currency', 'Moneda (ISO)', $price?->currency() ?? 'EUR', true, '[A-Z]{3}')
            . '</div>' . $stateFields . '</fieldset><div class="webadminCommerce-actions">'
            . '<button class="webadminAction webadminAction--primary" type="submit">'
            . ($editing ? 'Guardar producto' : 'Guardar borrador') . '</button>'
            . '<a class="webadminAction" data-webadmin-dialog-close href="' . $this->path($basePath, '') . '">Cancelar</a></div></form>';
        if ($editing && $canUseTaxonomies) {
            $main .= '<div data-webadmin-panel="Clasificación">' . $this->productTaxonomyEditor(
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
            $main .= '<div data-webadmin-panel="Imágenes">' . $this->productMediaEditor(
                $basePath,
                $csrf,
                $product,
                $editor
            ) . '</div>';
        }

        return $this->shell->render(
            $editing ? 'Editar producto' : 'Nuevo producto',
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
        array $attributes = []
    ): string {
        $categoryRows = '';
        $categoryOptions = '';
        $parentNames = [];
        foreach ($categories as $category) {
            if (($category['locale'] ?? null) !== $primaryLocale) {
                continue;
            }
            $name = $this->scalar($category['name'] ?? null, 'Sin nombre');
            $id = $this->scalar($category['public_id'] ?? null);
            $parentNames[$id] = $name;
            $categoryOptions .= '<option value="' . $this->escape($id) . '">'
                . $this->escape($name) . '</option>';
        }
        $parentOptions = '<option value="">Sin categor&iacute;a superior</option>' . $categoryOptions;
        foreach ($categories as $category) {
            $name = $this->scalar($category['name'] ?? null, 'Sin nombre');
            $id = $this->scalar($category['public_id'] ?? null);
            $locale = $this->scalar($category['locale'] ?? null);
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
                    . $this->input('name', 'Nombre', $name, true)
                    . $this->input('slug', 'Dirección web (slug)', $this->scalar($category['slug'] ?? null), true, '[a-z0-9]+(?:-[a-z0-9]+)*')
                    . '<button type="submit">Guardar traducci&oacute;n</button></form>';
                if ($locale === $primaryLocale) {
                    $options = str_replace(
                        'value="' . $this->escape($parentId) . '"',
                        'value="' . $this->escape($parentId) . '" selected',
                        $parentOptions
                    );
                    $edit .= '<details class="webadminCommerce-secondary"><summary>Jerarquía y orden</summary>'
                        . '<form method="post" action="'
                        . $this->path($basePath, '/taxonomies/categories/parent/save')
                        . '">' . $this->token($csrf)
                        . '<input type="hidden" name="category" value="' . $this->escape($id) . '">'
                        . '<input type="hidden" name="lock_version" value="'
                        . (int) ($category['lock_version'] ?? 0) . '">'
                        . '<p><label>Categoría superior <select name="parent">' . $options
                        . '</select></label></p><button type="submit">Guardar jerarqu&iacute;a</button></form>';
                    $edit .= '<form method="post" action="'
                        . $this->path($basePath, '/taxonomies/categories/order/save')
                        . '">' . $this->token($csrf)
                        . '<input type="hidden" name="category" value="' . $this->escape($id) . '">'
                        . '<input type="hidden" name="lock_version" value="'
                        . (int) ($category['lock_version'] ?? 0) . '">'
                        . '<p><label>Orden <input type="number" min="0" max="10000" '
                        . 'name="sort_order" value="' . (int) ($category['sort_order'] ?? 0)
                        . '" required></label></p><button type="submit">Guardar orden</button></form></details>';
                }
            }
            $categoryRows .= '<tr><th scope="row">' . $this->escape($name) . '</th>'
                . $this->cell('Idioma', $this->language($locale))
                . $this->cell('Dirección web', $this->escape($this->scalar($category['slug'] ?? null)))
                . $this->cell('Superior', $parentId === '' ? '—' : $this->escape($parentNames[$parentId] ?? 'Anidada'))
                . $this->taxonomyEditor($name, $locale, $edit) . '</tr>';
        }
        $tagRows = '';
        foreach ($tags as $tag) {
            $id = $this->scalar($tag['public_id'] ?? null);
            $locale = $this->scalar($tag['locale'] ?? null);
            $name = $this->scalar($tag['name'] ?? null, 'Sin nombre');
            $edit = $canEdit
                ? '<form method="post" action="'
                    . $this->path($basePath, '/taxonomies/tags/localization/save')
                    . '">' . $this->token($csrf)
                    . '<input type="hidden" name="tag" value="' . $this->escape($id) . '">'
                    . '<input type="hidden" name="locale" value="' . $this->escape($locale) . '">'
                    . $this->input('name', 'Nombre', $name, true)
                    . $this->input('slug', 'Dirección web (slug)', $this->scalar($tag['slug'] ?? null), true, '[a-z0-9]+(?:-[a-z0-9]+)*')
                    . '<button type="submit">Guardar traducci&oacute;n</button></form>'
                : '';
            $tagRows .= '<tr><th scope="row">' . $this->escape($name) . '</th>'
                . $this->cell('Idioma', $this->language($locale))
                . $this->cell('Dirección web', $this->escape($this->scalar($tag['slug'] ?? null)))
                . $this->taxonomyEditor($name, $locale, $edit) . '</tr>';
        }
        $categoryForm = $tagForm = $attributeForm = '';
        if ($canEdit) {
            $fields = $this->token($csrf)
                . $this->input('name', 'Nombre', '', true)
                . $this->input('slug', 'Dirección web (slug)', '', true, '[a-z0-9]+(?:-[a-z0-9]+)*');
            $categoryForm = $this->taxonomyDialog('Nueva categoría', '<form method="post" action="'
                . $this->path($basePath, '/taxonomies/categories/create') . '">' . $fields
                . '<p><label>Categoría superior <select name="parent">' . $parentOptions
                . '</select></label></p><button type="submit">Crear categoría</button></form>');
            $tagForm = $this->taxonomyDialog('Nueva etiqueta', '<form method="post" action="'
                . $this->path($basePath, '/taxonomies/tags/create') . '">' . $fields
                . '<button type="submit">Crear etiqueta</button></form>');
            $attributeForm = $this->attributeCreateForm($basePath, $csrf, $categoryOptions);
        }
        $title = 'Categorías y atributos';
        $actions = $canEdit ? ['Edición'] : [];
        $main = '<article class="webadminCommerce webadminCommerce--editor webadminCommerce--taxonomy" data-webadmin-switch="Organizar el catálogo">'
            . '<header><h1>' . $title . '</h1></header>'
            . ($failed ? '<p role="alert">No se pudo completar la operación.</p>' : '')
            . $this->taxonomySection('Categorías', 'Aún no hay categorías.', $categoryForm, $categoryRows,
                ['Nombre', 'Idioma', 'Dirección web', 'Superior', ...$actions])
            . $this->taxonomySection('Etiquetas', 'Aún no hay etiquetas.', $tagForm, $tagRows,
                ['Nombre', 'Idioma', 'Dirección web', ...$actions])
            . $this->taxonomySection('Atributos', 'Aún no hay atributos.', $attributeForm, $this->attributeRows($attributes, $basePath, $csrf, $languages, $canEdit),
                ['Nombre', 'Código', 'Tipo', 'Opciones', ...$actions])
            . '</article>';

        return $this->shell->render($title, $main, $context);
    }

    private function taxonomyEditor(string $name, string $locale, string $forms): string
    {
        if ($forms === '') {
            return '';
        }
        return '<td class="webadminCommerce-action">'
            . $this->taxonomyDialog('Editar ' . $this->escape($name) . ' · ' . $this->language($locale), $forms, 'Editar')
            . '</td>';
    }

    /** The title may contain escaped product vocabulary. Keep native details without JS. */
    private function taxonomyDialog(string $title, string $forms, ?string $compact = null): string
    {
        $style = $compact === null ? 'primary' : 'compact';
        return '<details data-webadmin-dialog><summary class="webadminAction webadminAction--' . $style . '">'
            . $this->icon($compact === 'Editar' ? 'edit' : 'add')
            . ($compact === null ? $title : $compact . '<span class="webadminShell-visuallyHidden"> · ' . $title . '</span>')
            . '</summary><div data-webadmin-dialog-body><h2>' . $title . '</h2>'
            . $forms . '</div></details>';
    }

    /** @param list<string> $columns */
    private function taxonomySection(string $title, string $empty, string $forms, string $rows, array $columns): string
    {
        $section = '<section data-webadmin-panel="' . $title . '"><header><h2>' . $title . '</h2>' . $forms . '</header>';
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
        bool $hasNext = false
    ): string {
        $rows = '';
        foreach ($inquiries as $inquiry) {
            $id = $this->scalar($inquiry['public_id'] ?? null);
            $email = $this->escape($this->scalar($inquiry['email'] ?? null));
            $contact = $this->escape($this->scalar($inquiry['contact_name'] ?? null, 'Sin nombre'));
            $href = $this->path($basePath, '/inquiries/detail') . '?inquiry=' . rawurlencode($id);
            $rows .= '<tr><th scope="row">' . $contact . '</th>'
                . $this->cell('Correo', '<a href="mailto:' . $email . '">' . $email . '</a>')
                . $this->cell('Idioma', $this->language($this->scalar($inquiry['locale'] ?? null)))
                . $this->cell('Productos', (string) (int) ($inquiry['line_count'] ?? 0))
                . $this->cell('Fecha UTC', $this->date($this->scalar($inquiry['created_at'] ?? null)))
                . '<td class="webadminCommerce-action"><a class="webadminAction webadminAction--compact" data-webadmin-dialog-url href="'
                . $href . '" aria-label="Ver solicitud de ' . $contact . '">Ver solicitud</a></td></tr>';
        }
        $main = '<article class="webadminCommerce"><header><h1>Solicitudes</h1><p>Consulta de solo lectura.</p></header>';
        $main .= $rows !== ''
            ? '<table aria-label="Solicitudes"><thead><tr><th scope="col">Contacto</th><th scope="col">Correo</th>'
                . '<th scope="col">Idioma</th><th scope="col">Productos</th><th scope="col">Fecha UTC</th>'
                . '<th scope="col">Acciones</th></tr></thead><tbody>' . $rows . '</tbody></table>'
            : '<p class="webadminCommerce-empty">' . ($page > 1 ? 'No hay solicitudes en esta página.' : 'Aún no hay solicitudes.') . '</p>';
        $main .= $this->pagination($this->path($basePath, '/inquiries'), $page, $hasNext) . '</article>';

        return $this->shell->render('Solicitudes', $main, $context);
    }

    private function date(string $timestamp): string
    {
        if (preg_match('/\A(\d{4})-(\d\d)-(\d\d) (\d\d:\d\d:\d\d)(?:\.\d{1,6})?\z/', $timestamp, $parts) !== 1) {
            return $this->escape($timestamp);
        }
        return '<time datetime="' . str_replace(' ', 'T', $timestamp) . 'Z">'
            . $parts[3] . '/' . $parts[2] . '/' . $parts[1] . ' ' . $parts[4] . '</time>';
    }

    /** @param array<string, mixed> $inquiry */
    public function inquiryDetail(
        string $basePath,
        array $inquiry,
        bool $canViewMedia,
        WebAdminShellContext $context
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
                . $this->cell('Dirección web', $link)
                . $this->cell('Precio', $price)
                . $this->cell('Disponibilidad', $this->badge($this->scalar($line['availability_status'] ?? null)))
                . $this->cell('Cantidad', (string) (int) ($line['quantity'] ?? 0)) . '</tr>';
        }
        $phone = $this->scalar($inquiry['phone'] ?? null, '—');
        $message = $this->scalar($inquiry['message'] ?? null, 'Sin mensaje.');
        $main = '<article class="webadminCommerce" data-webadmin-dialog-content><header><h1>Detalle de solicitud</h1>'
            . '<a class="webadminAction" data-webadmin-return href="' . $this->path($basePath, '/inquiries') . '">Volver a solicitudes</a></header>'
            . '<dl><dt>Contacto</dt><dd>'
            . $this->escape($this->scalar($inquiry['contact_name'] ?? null))
            . '</dd><dt>Correo</dt><dd><a href="mailto:'
            . $this->escape($this->scalar($inquiry['email'] ?? null)) . '">'
            . $this->escape($this->scalar($inquiry['email'] ?? null))
            . '</a></dd><dt>Teléfono</dt><dd>' . $this->escape($phone)
            . '</dd><dt>Idioma</dt><dd>' . $this->language($this->scalar($inquiry['locale'] ?? null))
            . '</dd><dt>Fecha UTC</dt><dd>' . $this->date($this->scalar($inquiry['created_at'] ?? null))
            . '</dd><dt>Consentimiento</dt><dd>Versión de privacidad '
            . $this->escape($this->scalar($inquiry['privacy_version'] ?? null))
            . '</dd><dt>Mensaje</dt><dd>' . nl2br($this->escape($message)) . '</dd></dl>'
            . '<section><h2>Productos solicitados</h2><p>Precios y disponibilidad en el momento de la solicitud.</p>'
            . ($lines === '' ? '<p>La solicitud no contiene productos.</p>'
                : '<table aria-label="Productos solicitados"><thead><tr>'
                    . '<th scope="col">Producto</th><th scope="col">Dirección web</th><th scope="col">Precio</th>'
                    . '<th scope="col">Disponibilidad</th><th scope="col">Cantidad</th></tr></thead><tbody>'
                    . $lines . '</tbody></table>') . '</section></article>';

        return $this->shell->render('Detalle de solicitud', $main, $context);
    }

    /** @param array<string, mixed> $config */
    public function settings(array $config, WebAdminShellContext $context): string
    {
        $public = is_array($config['public'] ?? null)
            && ($config['public']['enabled'] ?? false) === true;
        $main = '<article class="webadminCommerce" data-webadmin-dialog-content><header><h1>Ajustes del comercio</h1></header>'
            . '<p>La configuración de la tienda es de solo lectura.</p>'
            . '<section><h2>Modo de venta</h2>'
            . '<p><strong>Solicitar informaci&oacute;n:</strong> activo. El cliente envía su lista de interés como consulta.</p>'
            . '<p><strong>Venta online:</strong> no disponible. El catálogo no acepta pagos.</p>'
            . '</section><section><h2>Publicación</h2><p>Catálogo público '
            . ($public ? 'activado' : 'desactivado') . '.</p></section></article>';

        return $this->shell->render('Ajustes de Commerce', $main, $context);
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
        $categoryOptions = '';
        $canonicalOptions = '<option value="">Selecciona una categor&iacute;a</option>';
        foreach ($categories as $category) {
            if (!is_array($category)) {
                continue;
            }
            $id = $this->scalar($category['public_id'] ?? null);
            $name = $this->scalar($category['name'] ?? null, 'Sin nombre');
            $categoryOptions .= '<option value="' . $this->escape($id) . '"'
                . (in_array($id, $selectedCategories, true) ? ' selected' : '')
                . '>' . $this->escape($name) . '</option>';
            $canonicalOptions .= '<option value="' . $this->escape($id) . '"'
                . ($id === $canonical ? ' selected' : '') . '>'
                . $this->escape($name) . '</option>';
        }
        $tags = is_array($editor['tags'] ?? null) ? $editor['tags'] : [];
        $selectedTags = is_array($editor['selected_tags'] ?? null)
            ? $editor['selected_tags'] : [];
        $tagOptions = '';
        foreach ($tags as $tag) {
            if (!is_array($tag)) {
                continue;
            }
            $id = $this->scalar($tag['public_id'] ?? null);
            $tagOptions .= '<option value="' . $this->escape($id) . '"'
                . (in_array($id, $selectedTags, true) ? ' selected' : '')
                . '>' . $this->escape($this->scalar($tag['name'] ?? null, 'Sin nombre'))
                . '</option>';
        }
        if ($categoryOptions === '') {
            return '<section><h2>Familias y etiquetas</h2><p>Crea al menos una categor&iacute;a antes de activar el producto.</p></section>';
        }

        return '<section><h2>Familias y etiquetas</h2><form method="post" action="'
            . $this->path($basePath, '/products/taxonomies/save') . '">'
            . $this->token($csrf)
            . '<input type="hidden" name="product" value="'
            . $this->escape($product->publicId()) . '">'
            . '<p><label>Categor&iacute;as <select name="categories[]" multiple size="3" required>'
            . $categoryOptions . '</select></label></p>'
            . '<p><label>Categor&iacute;a can&oacute;nica <select name="canonical" required>'
            . $canonicalOptions . '</select></label></p>'
            . '<p>La categor&iacute;a can&oacute;nica construye la URL p&uacute;blica anidada.</p>'
            . '<p><label>Etiquetas <select name="tags[]" multiple size="3">'
            . $tagOptions . '</select></label></p>'
            . '<button type="submit">Guardar familias y etiquetas</button></form></section>';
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
            $forms .= '<form method="post" action="'
                . $this->path($basePath, '/products/attributes/save') . '">'
                . $this->token($csrf)
                . '<input type="hidden" name="product" value="'
                . $this->escape($product->publicId()) . '">'
                . '<input type="hidden" name="attribute" value="'
                . $this->escape($id) . '">'
                . '<input type="hidden" name="locale" value="'
                . $this->escape($product->requestedLocale()) . '">'
                . '<h3>' . $this->escape($this->scalar($attribute['name'] ?? null, $id))
                . '</h3>' . $field
                . '<button type="submit">Guardar caracter&iacute;stica</button></form>';
        }

        return '<section><h2>Caracter&iacute;sticas</h2>'
            . ($forms === ''
                ? '<p>No hay definiciones aplicables a las familias asignadas.</p>'
                : $forms)
            . '</section>';
    }

    /** @param array<string, mixed> $attribute @param array<string, mixed> $stored */
    private function attributeValueField(array $attribute, array $stored): string
    {
        $type = $this->scalar($attribute['type'] ?? null);
        $unit = $this->scalar($attribute['unit'] ?? null);
        if ($type === 'text') {
            return $this->input('value', 'Valor', $this->scalar($stored['text_value'] ?? null), true);
        }
        if ($type === 'number') {
            return '<p><label>Valor' . ($unit === '' ? '' : ' (' . $this->escape($unit) . ')')
                . ' <input type="number" step="0.000001" name="value" required value="'
                . $this->escape($this->scalar($stored['number_value'] ?? null)) . '"></label></p>';
        }
        if ($type === 'boolean') {
            $selected = in_array($stored['boolean_value'] ?? null, [1, '1'], true) ? '1' : '0';
            return $this->select('value', 'Valor', ['1' => 'S&iacute;', '0' => 'No'], $selected);
        }
        if ($type === 'date') {
            return '<p><label>Valor <input type="date" name="value" required value="'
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
            return '<p>A&ntilde;ade opciones a esta definici&oacute;n antes de asignarla.</p>';
        }

        return '<p><label>Valor <select name="value' . ($type === 'multiselect' ? '[]' : '')
            . '"' . ($type === 'multiselect' ? ' multiple' : '')
            . ' required>' . $options . '</select></label></p>';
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
        $roles = ['none' => 'No usar', 'cover' => 'Portada', 'gallery' => 'Galería'];
        if ($product->requestedLocale() !== $primaryLocale) {
            $forms = '';
            foreach ($assigned as $media) {
                if (!is_array($media) || !is_string($media['public_id'] ?? null)) {
                    continue;
                }
                $id = $media['public_id'];
                $forms .= '<form method="post" action="'
                    . $this->path($basePath, '/products/media/localization/save')
                    . '">' . $this->token($csrf)
                    . '<input type="hidden" name="product" value="'
                    . $this->escape($product->publicId()) . '">'
                    . '<input type="hidden" name="media" value="'
                    . $this->escape($id) . '">'
                    . '<input type="hidden" name="locale" value="'
                    . $this->escape($product->requestedLocale()) . '">'
                    . '<h3>' . $this->thumbnail((string) $adminBase, $id, $assets[$id] ?? [])
                    . ($roles[$media['role'] ?? ''] ?? 'Imagen')
                    . ' &middot; ' . $this->escape($this->scalar($assets[$id]['label'] ?? null, $id)) . '</h3>'
                    . $this->input(
                        'alt_text',
                        'Texto alternativo',
                        $this->scalar($media['alt_text'] ?? null),
                        true
                    )
                    . '<p><label>Pie de imagen <textarea name="caption" maxlength="2000">'
                    . $this->escape($this->scalar($media['caption'] ?? null))
                    . '</textarea></label></p><p>Estado: '
                    . (($media['translation_status'] ?? null) === 'translated' ? 'Traducido' : 'Texto original')
                    . '</p><button type="submit">Guardar texto localizado</button></form>';
            }

            return '<section><h2>Textos de portada y galería</h2><p>Selecciona las imágenes en el idioma principal. Aquí editas el texto alternativo y el pie de foto en '
                . $this->language($product->requestedLocale()) . '.</p>'
                . ($forms === '' ? '<p>Este producto no tiene medios asignados.</p>' : $forms)
                . '</section>';
        }
        $assetRows = '';
        $otherRows = '';
        // Keep the public gallery order and include only assets available in the private library.
        $gallery = array_replace(array_intersect_key($byId, $assets), $assets);
        foreach ($gallery as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            $id = $this->scalar($asset['public_id'] ?? null);
            $label = $this->scalar($asset['label'] ?? null, $id);
            $stored = is_array($byId[$id] ?? null) ? $byId[$id] : [];
            $role = $this->scalar($stored['role'] ?? null, 'none');
            $row = '<details><summary>' . $this->thumbnail((string) $adminBase, $id, $asset)
                . $this->escape($label)
                . ($role !== 'none' ? ' <span class="webadminCommerce-badge webadminCommerce-badge--success">'
                    . ($roles[$role] ?? 'Imagen') . '</span>' : '')
                . '</summary><fieldset><legend class="webadminShell-visuallyHidden">' . $this->escape($label) . '</legend>'
                . $this->select('roles[' . $id . ']', 'Uso', $roles, $role)
                . $this->input(
                    'alts[' . $id . ']',
                    'Texto alternativo',
                    $this->scalar($stored['alt_text'] ?? null)
                )
                . '<p><label>Pie de imagen <textarea name="captions['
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
            $assetRows .= '<details><summary>Añadir imágenes de la biblioteca</summary>'
                . $otherRows . '</details>';
        }
        if ($assets === []) {
            return '<section><h2>Medios</h2><p>No hay im&aacute;genes disponibles. '
                . '<a class="webadminAction" href="' . $this->escape((string) $adminBase . '/media')
                . '">Abrir la biblioteca de medios</a>.</p></section>';
        }

        return '<section><h2>Portada y galería</h2><p>Elige una portada y hasta ' . CommerceMediaLimits::GALLERY
            . ' imágenes de galería. Escribe un texto alternativo para cada imagen que uses. '
            . '<a class="webadminAction" href="' . $this->escape((string) $adminBase . '/media') . '">Abrir la biblioteca de medios</a>.</p>'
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
            . '<button class="webadminAction webadminAction--primary" type="submit">Guardar imágenes</button></form></section>';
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
        return $this->taxonomyDialog('Nuevo atributo', '<form method="post" action="'
            . $this->path($basePath, '/taxonomies/attributes/create') . '">'
            . $this->token($csrf)
            . $this->input('code', 'C&oacute;digo', '', true, '[a-z][a-z0-9_]{0,63}')
            . $this->input('name', 'Nombre', '', true)
            . $this->select('type', 'Tipo', self::ATTRIBUTE_TYPES, 'text')
            . '<p><label>Categoría opcional <select name="category">'
            . '<option value="">Sin categoría asignada</option>'
            . $categoryOptions . '</select></label></p>'
            . '<details class="webadminCommerce-secondary"><summary>Unidad, filtros y orden</summary><div>'
            . $this->input('unit', 'Unidad', '')
            . $this->select('filterable', 'Usable como filtro', ['0' => 'No', '1' => 'S&iacute;'], '0')
            . '<p><label>Orden <input type="number" min="0" max="10000" name="sort_order" value="0" required></label></p>'
            . '</div></details><button type="submit">Crear atributo</button></form>');
    }

    /** @param array<string, mixed> $attribute @param list<string> $languages */
    private function optionDialog(string $basePath, string $csrf, array $attribute, array $languages): string
    {
        if (!in_array($attribute['type'] ?? null, ['select', 'multiselect'], true)) {
            return '';
        }
        $labels = '';
        foreach ($languages as $index => $locale) {
            $labels .= '<p><label>Etiqueta ' . $this->language($locale)
                . ' <input name="labels[' . $this->escape($locale) . ']" maxlength="180"'
                . ($index === 0 ? ' required' : '') . '></label></p>';
        }
        $title = 'Nueva opción para ' . $this->escape($this->scalar($attribute['name'] ?? null, 'atributo'));
        return $this->taxonomyDialog($title, '<form method="post" action="'
            . $this->path($basePath, '/taxonomies/attributes/options/create') . '">'
            . $this->token($csrf)
            . '<input type="hidden" name="attribute" value="'
            . $this->escape($this->scalar($attribute['public_id'] ?? null)) . '">'
            . $this->input('code', 'C&oacute;digo', '', true, '[a-z][a-z0-9_]{0,63}')
            . '<p><label>Orden <input type="number" min="0" max="10000" name="sort_order" value="0" required></label></p>'
            . $labels . '<button type="submit">Añadir opción</button></form>', 'Opción');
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
                . $this->cell('Código', $this->escape($this->scalar($attribute['code'] ?? null)))
                . $this->cell('Tipo', self::ATTRIBUTE_TYPES[$type] ?? $this->escape($type))
                . $this->cell('Opciones', $options === [] ? '—' : $this->escape(implode(', ', $options)))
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
    private function select(string $name, string $label, array $options, string $selected): string
    {
        $html = '<p><label>' . $label . ' <select name="' . $name . '">';
        foreach ($options as $value => $copy) {
            $value = (string) $value;
            $html .= '<option value="' . $this->escape($value) . '"'
                . ($value === $selected ? ' selected' : '') . '>' . $copy . '</option>';
        }
        return $html . '</select></label></p>';
    }

    private function input(string $name, string $label, string $value, bool $required = false, ?string $pattern = null): string
    {
        return '<p><label>' . $label . ' <input name="' . $name . '" value="'
            . $this->escape($value) . '"' . ($required ? ' required' : '')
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
