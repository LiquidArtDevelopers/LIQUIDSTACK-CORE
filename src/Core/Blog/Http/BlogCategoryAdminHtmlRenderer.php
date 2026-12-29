<?php

declare(strict_types=1);

namespace App\Core\Blog\Http;

use App\Core\Blog\Admin\BlogAdminCatalogQuery;
use App\Core\Blog\BlogInput;
use App\Core\Blog\BlogPostSummary;
use App\Core\Blog\Categories\BlogCategoryDraft;
use App\Core\Blog\Categories\BlogCategoryLocalization;
use App\Core\WebAdmin\Http\WebAdminContextHelp;
use App\Core\WebAdmin\Http\WebAdminPageAssets;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;
use App\Core\WebAdmin\Http\WebAdminUi;
use InvalidArgumentException;

final class BlogCategoryAdminHtmlRenderer
{
    private readonly WebAdminShellRenderer $shellRenderer;

    public function __construct(?WebAdminShellRenderer $shellRenderer = null)
    {
        $this->shellRenderer = $shellRenderer ?? new WebAdminShellRenderer();
    }

    /** @param list<BlogCategoryLocalization> $categories */
    public function index(
        string $basePath,
        array $categories,
        bool $canEdit,
        array $localePublicPaths = [],
        ?WebAdminShellContext $shell = null,
        bool $canBrowse = false
    ): string {
        $editText = WebAdminUi::text('Editar', 'Editatu');
        $assign = WebAdminUi::text('Asignar categor&iacute;as a un art&iacute;culo', 'Artikulu bati kategoriak esleitu');
        $rows = '';
        foreach ($categories as $category) {
            if (!$category instanceof BlogCategoryLocalization) {
                throw new InvalidArgumentException('Invalid category list.');
            }
            $name = $this->escape($category->draft()->name());
            $edit = $this->query($basePath . '/edit', [
                'category' => $category->categoryPublicId(),
                'locale' => $category->locale(),
            ]);
            $rows .= '<li class="blogAdminPage__post">'
                . '<div class="blogAdminPage__postMain">'
                . '<div class="blogAdminPage__postHeading">'
                . BlogLocaleHtmlRenderer::badge($category->locale())
                . '<h2>' . $name . '</h2></div>'
                . '<code class="blogAdminPage__categorySlug">'
                . $this->escape($category->draft()->slug()) . '</code>'
                . ($canEdit
                    ? '<a class="webadminAction webadminAction--secondary" data-webadmin-dialog-url href="'
                        . $edit . '" aria-label="' . $editText . ' ' . $name . '">' . $editText . '</a>'
                    : '<span class="blogAdminPage__readOnly">' . WebAdminUi::text('Solo lectura', 'Irakurtzeko soilik') . '</span>')
                . '</div></li>';
        }
        $tools = $canEdit
            ? '<div class="webadminActionGroup">'
                . '<a class="webadminAction webadminAction--primary" data-webadmin-dialog-url href="'
                . $this->path($basePath . '/new')
                . '">' . WebAdminUi::text('Crear categor&iacute;a', 'Kategoria sortu') . '</a>'
                . '<details data-webadmin-dialog>'
                . '<summary class="webadminAction webadminAction--secondary">'
                . $assign . '</summary>'
                . '<div data-webadmin-dialog-body class="blogAdminPage__assignment">'
                . '<h2>' . $assign . '</h2>'
                . '<form method="get" action="'
                . $this->path($basePath . '/assign') . '">'
                . ($canBrowse ? $this->searchField() :
                    '<div><label for="category-post">' . WebAdminUi::text('ID p&uacute;blico del art&iacute;culo', 'Artikuluaren ID publikoa')
                    . '</label><input id="category-post" name="post" type="text" required aria-describedby="category-post-help">'
                    . '<p id="category-post-help">' . WebAdminUi::text(
                        'Pide a quien edita el artículo el valor «post» del enlace de edición. Elige el idioma de esa versión.',
                        'Eskatu artikulua editatzen duenari edizioko estekaren «post» balioa. Aukeratu bertsio horren hizkuntza.'
                    ) . '</p></div>')
                . BlogLocaleHtmlRenderer::choices(
                    $localePublicPaths,
                    'category-locale',
                    WebAdminUi::text('Idioma y ruta pública', 'Hizkuntza eta bide publikoa')
                )
                . '<button class="webadminAction webadminAction--primary" '
                . 'type="submit">' . ($canBrowse ? WebAdminUi::text('Buscar artículos', 'Artikuluak bilatu')
                    : WebAdminUi::text('Gestionar asignaci&oacute;n', 'Esleipena kudeatu')) . '</button>'
                . '</form></div></details></div>'
            : '';

        $title = WebAdminUi::text('Categor&iacute;as del Blog', 'Blogeko kategoriak');
        $steps = [
            WebAdminUi::text('Las categorías agrupan artículos por tema. La bandera indica el idioma de cada nombre.',
                'Kategoriek gaiaren arabera biltzen dituzte artikuluak. Banderak izen bakoitzaren hizkuntza adierazten du.'),
        ];
        if ($canEdit) {
            $steps[] = WebAdminUi::text('Crea la categoría en un idioma. Para traducirla, abre Editar y selecciona Añadir otro idioma.',
                'Sortu kategoria hizkuntza batean. Itzultzeko, sakatu Editatu eta aukeratu Beste hizkuntza bat gehitu.');
            $steps[] = $canBrowse
                ? WebAdminUi::text('Para asignarla, busca el artículo, elige la versión del idioma correcto y marca sus categorías.',
                    'Kategoria esleitzeko, bilatu artikulua, aukeratu dagokion hizkuntzako bertsioa eta markatu kategoriak.')
                : WebAdminUi::text('Para asignarla, usa el ID público del artículo y el idioma de la versión que quieres modificar.',
                    'Esleitzeko, erabili artikuluaren ID publikoa eta aldatu nahi duzun bertsioaren hizkuntza.');
        }
        return $this->page(
            $title,
            '<article class="blogAdminPage blogAdminPage--categories" '
            . 'aria-labelledby="category-title">'
            . $this->heading('category-title', $title, WebAdminUi::text('Cómo usar las categorías', 'Kategoriak nola erabili'), $steps)
            . $tools
            . ($rows === ''
                ? '<p class="blogAdminPage__empty">' . WebAdminUi::text('No hay categor&iacute;as.', 'Ez dago kategoriarik.') . '</p>'
                : '<ul class="blogAdminPage__posts" role="list" '
                . 'aria-label="' . WebAdminUi::text('Traducciones de categor&iacute;as', 'Kategorien itzulpenak') . '">' . $rows . '</ul>')
            . $this->back($basePath, true) . '</article>',
            $basePath,
            '/blog/categories',
            $shell
        );
    }

    private function searchField(string $search = ''): string
    {
        return '<input type="hidden" name="pick" value="1"><div><label for="category-search">'
            . WebAdminUi::text('Buscar por título (opcional)', 'Izenburua bilatu (aukerakoa)')
            . '</label><input id="category-search" name="q" type="search" minlength="'
            . BlogAdminCatalogQuery::MIN_SEARCH_CHARACTERS . '" maxlength="' . BlogAdminCatalogQuery::MAX_SEARCH_CHARACTERS
            . '" value="' . $this->escape($search) . '" aria-describedby="category-search-help">'
            . '<small id="category-search-help">' . WebAdminUi::text(
                'Escribe al menos dos caracteres o deja el campo vacío para ver todos los artículos de ese idioma.',
                'Idatzi gutxienez bi karaktere edo utzi eremua hutsik hizkuntza horretako artikulu guztiak ikusteko.'
            ) . '</small></div>';
    }

    /**
     * @param list<BlogPostSummary> $articles Includes at most one overflow row.
     * @param array<string,string> $localePublicPaths
     */
    public function articlePicker(
        string $basePath,
        BlogAdminCatalogQuery $query,
        array $articles,
        array $localePublicPaths,
        WebAdminShellContext $shell
    ): string {
        $action = $basePath . '/assign';
        $title = WebAdminUi::text('Elegir artículo', 'Artikulua aukeratu');
        $items = '';
        foreach (array_slice($articles, 0, $query->pageSize()) as $article) {
            if (!$article instanceof BlogPostSummary || $article->locale() !== $query->locale()) {
                throw new InvalidArgumentException('Invalid category article list.');
            }
            $url = $this->query($action, ['post' => $article->postPublicId(), 'locale' => $article->locale()]);
            $items .= '<li><a href="' . $url . '">' . $this->escape($article->h1()) . '</a>'
                . ($article->slug() === null ? '' : '<code>' . $this->escape($article->slug()) . '</code>')
                . '<small>' . WebAdminUi::text('Actualizado el ', 'Eguneratuta ')
                . $article->updatedAt()->format(WebAdminUi::text('d/m/Y H:i', 'Y/m/d H:i')) . ' UTC</small></li>';
        }
        $page = $query->pageNumber();
        $params = ['pick' => '1'] + $query->queryParameters();
        $nav = '<nav class="webadminActionGroup" aria-label="' . WebAdminUi::text('Páginas de resultados', 'Emaitzen orriak') . '">';
        if ($page > 1) {
            $nav .= '<a class="webadminAction webadminAction--secondary" rel="prev" href="'
                . $this->query($action, $params + ['page' => (string) ($page - 1)]) . '">'
                . WebAdminUi::text('Anterior', 'Aurrekoa') . '</a>';
        }
        $nav .= '<span aria-current="page">' . WebAdminUi::text('Página ' . $page, $page . '. orria') . '</span>';
        if (count($articles) > $query->pageSize() && $query->offset() + $query->pageSize() <= BlogInput::MAX_LIST_OFFSET) {
            $nav .= '<a class="webadminAction webadminAction--secondary" rel="next" href="'
                . $this->query($action, $params + ['page' => (string) ($page + 1)]) . '">'
                . WebAdminUi::text('Siguiente', 'Hurrengoa') . '</a>';
        }
        return $this->page(
            $title,
            '<article class="blogAdminPage blogAdminPage--categoryForm" aria-labelledby="category-search-title">'
            . $this->heading('category-search-title', $title, WebAdminUi::text('Cómo elegir el artículo', 'Artikulua nola aukeratu'), [
                WebAdminUi::text('Elige el idioma y abre el título del artículo. Si hay títulos iguales, comprueba el slug y la fecha.',
                    'Aukeratu hizkuntza eta ireki artikuluaren izenburua. Izenburu berdinak badaude, egiaztatu sluga eta data.'),
                WebAdminUi::text('El ID público identifica el artículo en todos los idiomas. El enlace ya lo incluye y selecciona la versión que has elegido.',
                    'ID publikoak artikulua hizkuntza guztietan identifikatzen du. Estekak IDa dakar eta aukeratu duzun bertsioa irekitzen du.'),
            ])
            . '<form method="get" action="' . $this->path($action) . '">'
            . $this->searchField($query->search() ?? '')
            . BlogLocaleHtmlRenderer::choices($localePublicPaths, 'category-locale',
                WebAdminUi::text('Idioma y ruta pública', 'Hizkuntza eta bide publikoa'), selected: $query->locale())
            . $this->formActions($basePath, WebAdminUi::text('Buscar artículos', 'Artikuluak bilatu')) . '</form>'
            . ($items === '' ? '<p role="status">' . WebAdminUi::text('No hay artículos para esta búsqueda.', 'Ez dago artikulurik bilaketa honetarako.') . '</p>'
                : '<ul class="blogAdminPage__articleChoices">' . $items . '</ul>')
            . $nav . '</nav></article>',
            $basePath,
            '/blog/categories/assign',
            $shell
        );
    }

    /** @param list<string> $languages */
    public function createForm(
        string $basePath,
        string $csrf,
        array $languages,
        ?string $categoryPublicId = null,
        ?WebAdminShellContext $shell = null
    ): string {
        $title = $categoryPublicId === null
            ? WebAdminUi::text('Crear categor&iacute;a', 'Kategoria sortu')
            : WebAdminUi::text('A&ntilde;adir idioma a la categor&iacute;a', 'Kategoriari hizkuntza gehitu');
        return $this->page(
            $title,
            '<article class="blogAdminPage blogAdminPage--categoryForm" data-webadmin-dialog-content '
            . 'aria-labelledby="category-create-title">'
            . $this->categoryHeading('category-create-title', $title)
            . '<form method="post" action="'
            . $this->path($basePath . '/create') . '">'
            . $this->csrf($csrf)
            . '<input type="hidden" name="category" value="'
            . $this->escape($categoryPublicId ?? '') . '">'
            . BlogLocaleHtmlRenderer::choices(
                array_fill_keys($languages, ''),
                'category-create-locale',
                WebAdminUi::text('Idioma', 'Hizkuntza'),
                selected: $languages[0] ?? null,
                showPaths: false
            )
            . $this->draftFields(null)
            . $this->formActions($basePath, WebAdminUi::text('Guardar categor&iacute;a', 'Kategoria gorde'))
            . '</form></article>',
            $basePath,
            '/blog/categories/new',
            $shell
        );
    }

    public function editForm(
        string $basePath,
        string $csrf,
        BlogCategoryLocalization $category,
        bool $canAddLocalization = true,
        ?WebAdminShellContext $shell = null
    ): string {
        $localizationAction = $canAddLocalization
            ? '<p><a class="webadminAction webadminAction--secondary" href="'
                . $this->query($basePath . '/new', [
                'category' => $category->categoryPublicId(),
            ]) . '">' . WebAdminUi::text('A&ntilde;adir otro idioma', 'Beste hizkuntza bat gehitu') . '</a></p>'
            : $this->translatedNotice();

        $title = WebAdminUi::text('Editar categor&iacute;a', 'Kategoria editatu');
        return $this->page(
            $title,
            '<article class="blogAdminPage blogAdminPage--categoryForm" data-webadmin-dialog-content '
            . 'aria-labelledby="category-edit-title">'
            . $this->categoryHeading('category-edit-title', $title)
            . '<p>' . WebAdminUi::text('Idioma', 'Hizkuntza') . ' <strong>' . BlogLocaleHtmlRenderer::badge($category->locale())
            . '</strong></p><form method="post" action="'
            . $this->path($basePath . '/save') . '">'
            . $this->csrf($csrf)
            . '<input type="hidden" name="category" value="'
            . $this->escape($category->categoryPublicId()) . '">'
            . '<input type="hidden" name="locale" value="'
            . $this->escape($category->locale()) . '">'
            . '<input type="hidden" name="lock_version" value="'
            . $category->lockVersion() . '">'
            . $this->draftFields($category)
            . $this->formActions($basePath, WebAdminUi::text('Guardar cambios', 'Aldaketak gorde')) . '</form>'
            . '<div class="webadminActionGroup">' . $localizationAction
            . '<form method="post" action="'
            . $this->path($basePath . '/delete') . '" '
            . 'data-blog-confirm-form '
            . 'data-blog-confirm-action="category-delete" data-blog-title="'
            . $this->escape($category->draft()->name()) . '">'
            . $this->csrf($csrf)
            . '<input type="hidden" name="category" value="'
            . $this->escape($category->categoryPublicId()) . '">'
            . '<input type="hidden" name="locale" value="'
            . $this->escape($category->locale()) . '">'
            . '<input type="hidden" name="lock_version" value="'
            . $category->lockVersion() . '">'
            . '<button class="webadminAction webadminAction--danger" '
            . 'type="submit">' . WebAdminUi::text('Eliminar categor&iacute;a en este idioma', 'Kategoria hizkuntza honetan ezabatu')
            . '</button></form></div></article>',
            $basePath,
            '/blog/categories/edit',
            $shell
        );
    }

    public function localizationsComplete(
        string $basePath,
        ?WebAdminShellContext $shell = null
    ): string
    {
        $title = WebAdminUi::text('Idiomas de la categor&iacute;a', 'Kategoriaren hizkuntzak');
        return $this->page(
            $title,
            '<article class="blogAdminPage blogAdminPage--categoryForm" aria-labelledby="category-locales-title">'
            . '<h1 id="category-locales-title">' . $title . '</h1>'
            . $this->translatedNotice()
            . $this->back($basePath) . '</article>',
            $basePath,
            '/blog/categories/new',
            $shell
        );
    }

    /**
     * @param list<BlogCategoryLocalization> $categories
     * @param list<string> $assignedPublicIds
     */
    public function assignmentForm(
        string $basePath,
        string $csrf,
        string $postPublicId,
        string $locale,
        int $lockVersion,
        int $categoryWorkspaceVersion,
        array $categories,
        array $assignedPublicIds,
        ?WebAdminShellContext $shell = null,
        ?string $articleTitle = null
    ): string {
        $items = '';
        foreach ($categories as $category) {
            if (!$category instanceof BlogCategoryLocalization) {
                throw new InvalidArgumentException('Invalid assignment list.');
            }
            $checked = in_array(
                $category->categoryPublicId(),
                $assignedPublicIds,
                true
            ) ? ' checked' : '';
            $items .= '<li><label><input type="checkbox" name="categories[]" '
                . 'value="' . $this->escape($category->categoryPublicId())
                . '"' . $checked . '> '
                . $this->escape($category->draft()->name()) . '</label></li>';
        }
        if ($items === '') {
            $items = '<li>' . WebAdminUi::text('No hay categor&iacute;as para este idioma.', 'Ez dago kategoriarik hizkuntza honetan.') . '</li>';
        }

        $title = WebAdminUi::text('Asignar categor&iacute;as', 'Kategoriak esleitu');
        return $this->page(
            $title,
            '<article class="blogAdminPage blogAdminPage--categoryForm" aria-labelledby="category-assign-title">'
            . $this->heading('category-assign-title', $title, WebAdminUi::text('Cómo asignar categorías', 'Kategoriak nola esleitu'), [
                WebAdminUi::text('Comprueba el artículo y el idioma. Marca los temas que correspondan y desmarca los que quieras quitar.',
                    'Egiaztatu artikulua eta hizkuntza. Markatu dagozkion gaiak eta kendu gainerakoei marka.'),
                WebAdminUi::text('Guarda la selección. Si falta un tema, crea primero la categoría en este idioma.',
                    'Gorde hautaketa. Gairen bat falta bada, sortu lehenik kategoria hizkuntza honetan.'),
            ])
            . ($articleTitle !== null ? '<h2>' . $this->escape($articleTitle) . '</h2>' : '')
            . '<p>' . WebAdminUi::text('Idioma de presentaci&oacute;n', 'Bertsioaren hizkuntza') . ' '
            . BlogLocaleHtmlRenderer::badge($locale) . '.</p><form method="post" action="'
            . $this->path($basePath . '/assign') . '">'
            . $this->csrf($csrf)
            . '<input type="hidden" name="post" value="'
            . $this->escape($postPublicId) . '">'
            . '<input type="hidden" name="locale" value="'
            . $this->escape($locale) . '">'
            . '<input type="hidden" name="lock_version" value="'
            . $lockVersion . '">'
            . '<input type="hidden" name="category_workspace_version" value="'
            . $categoryWorkspaceVersion . '"><fieldset>'
            . '<legend>' . WebAdminUi::text('Categor&iacute;as del art&iacute;culo', 'Artikuluaren kategoriak') . '</legend><ul>' . $items
            . '</ul></fieldset>'
            . $this->formActions($basePath, WebAdminUi::text('Guardar asignaci&oacute;n', 'Esleipena gorde'))
            . '</form></article>',
            $basePath,
            '/blog/categories/assign',
            $shell
        );
    }

    public function completed(
        string $basePath,
        ?WebAdminShellContext $shell = null
    ): string
    {
        $title = WebAdminUi::text('Operaci&oacute;n completada', 'Eragiketa amaitu da');
        return $this->page(
            $title,
            '<article class="blogAdminPage blogAdminPage--categoryForm" aria-labelledby="category-updated-title">'
            . '<h1 id="category-updated-title">' . $title . '</h1>'
            . '<p role="status">' . WebAdminUi::text('Los cambios se han guardado correctamente.', 'Aldaketak behar bezala gorde dira.') . '</p>'
            . $this->back($basePath) . '</article>',
            $basePath,
            '/blog/categories',
            $shell
        );
    }

    private function draftFields(
        ?BlogCategoryLocalization $category
    ): string {
        return '<div><label for="category-name">' . WebAdminUi::text('Nombre', 'Izena') . '</label><input '
            . 'id="category-name" name="name" type="text" maxlength="'
            . BlogCategoryDraft::MAX_NAME_BYTES . '" value="'
            . $this->escape($category?->draft()->name() ?? '') . '" required>'
            . '</div><div><label for="category-slug">' . WebAdminUi::text('Slug de la URL', 'URLaren sluga') . '</label><input '
            . 'id="category-slug" name="slug" type="text" maxlength="'
            . BlogCategoryDraft::MAX_SLUG_BYTES . '" pattern="[a-z0-9]+'
            . '(?:-[a-z0-9]+)*" aria-describedby="category-slug-hint" value="'
            . $this->escape($category?->draft()->slug() ?? '') . '" required>'
            . '<small id="category-slug-hint">' . WebAdminUi::text(
                'Por ejemplo, salidas-escolares. Usa letras de la a a la z en minúscula, números y guiones.',
                'Adibidez, eskola-irteerak. Erabili a-tik z-ra arteko letra xeheak, zenbakiak eta marratxoak.'
            ) . '</small></div>';
    }

    private function translatedNotice(): string
    {
        return '<p role="status">' . WebAdminUi::text(
            'Esta categor&iacute;a ya est&aacute; traducida a todos los idiomas activos.',
            'Kategoria hau gaitutako hizkuntza guztietara itzulita dago.'
        ) . '</p>';
    }

    private function heading(string $id, string $title, string $help, array $steps): string
    {
        return '<div class="webadminHelpHeading"><h1 id="' . $id . '">' . $title . '</h1>'
            . WebAdminContextHelp::steps($help, $steps) . '</div>';
    }

    private function categoryHeading(string $id, string $title): string
    {
        return $this->heading($id, $title, WebAdminUi::text('Nombre y dirección de la categoría', 'Kategoriaren izena eta helbidea'), [
            WebAdminUi::text('Escribe el nombre que verán los lectores en el idioma elegido. Por ejemplo, Salidas escolares.',
                'Idatzi irakurleek aukeratutako hizkuntzan ikusiko duten izena. Adibidez, Eskola irteerak.'),
            WebAdminUi::text('El slug es la parte de la dirección que identifica la categoría. Separa las palabras con un guion, sin espacios ni tildes.',
                'Sluga kategoria identifikatzen duen helbide zatia da. Bereizi hitzak marratxo batez, zuriunerik eta azenturik gabe.'),
            WebAdminUi::text('Guarda los cambios y asigna la categoría a los artículos de ese idioma.',
                'Gorde aldaketak eta esleitu kategoria hizkuntza horretako artikuluei.'),
        ]);
    }

    private function formActions(string $basePath, string $submit): string
    {
        return '<div class="webadminActionGroup">'
            . '<button class="webadminAction webadminAction--primary" type="submit">' . $submit . '</button>'
            . $this->backLinks($basePath, false) . '</div>';
    }

    private function csrf(string $csrf): string
    {
        return '<input type="hidden" name="csrf" value="'
            . $this->escape($csrf) . '">';
    }

    private function back(string $basePath, bool $isIndex = false): string
    {
        return '<div class="webadminActionGroup">' . $this->backLinks($basePath, $isIndex) . '</div>';
    }

    private function backLinks(string $basePath, bool $isIndex): string
    {
        $categories = $isIndex ? '' : '<a class="webadminAction webadminAction--secondary" '
            . 'data-webadmin-dialog-close href="' . $this->path($basePath) . '">'
            . WebAdminUi::text('Volver a categor&iacute;as', 'Kategorietara itzuli') . '</a>';

        return $categories
            . '<a data-webadmin-return class="webadminAction webadminAction--secondary" href="'
            . $this->path(substr($basePath, 0, -strlen('/categories')))
            . '">' . WebAdminUi::text('Volver al Blog', 'Blogera itzuli') . '</a>';
    }

    private function page(
        string $title,
        string $body,
        string $categoryBasePath,
        string $activePath,
        ?WebAdminShellContext $shell
    ): string
    {
        $shell ??= new WebAdminShellContext(
            basePath: $this->webAdminBasePath($categoryBasePath),
            logoutCsrf: null,
            activePath: $activePath,
            assets: new WebAdminPageAssets([
                '/assets/modules/blog/blog-admin.css',
            ], [
                '/assets/modules/blog/blog-admin-list.js',
            ])
        );

        return $this->shellRenderer->render($title, $body, $shell);
    }

    private function webAdminBasePath(string $categoryBasePath): string
    {
        $normalized = rtrim($categoryBasePath, '/');
        $suffix = '/blog/categories';
        if (!str_ends_with($normalized, $suffix)) {
            throw new InvalidArgumentException(
                'Invalid Blog category administration base path.'
            );
        }

        $basePath = substr($normalized, 0, -strlen($suffix));

        return $basePath === '' ? '/' : $basePath;
    }

    /** @param array<string, string> $values */
    private function query(string $path, array $values): string
    {
        return $this->escape(
            rtrim($path, '/') . '?'
            . http_build_query($values, '', '&', PHP_QUERY_RFC3986)
        );
    }

    private function path(string $path): string
    {
        return $this->escape(rtrim($path, '/'));
    }

    private function escape(string $value): string
    {
        return htmlspecialchars(
            $value,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    }
}
