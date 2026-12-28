<?php

declare(strict_types=1);

namespace App\Core\Blog\Http;

use App\Core\Blog\Categories\BlogCategoryDraft;
use App\Core\Blog\Categories\BlogCategoryLocalization;
use App\Core\WebAdmin\Http\WebAdminPageAssets;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;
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
        ?WebAdminShellContext $shell = null
    ): string {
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
                        . $edit . '" aria-label="Editar ' . $name . '">Editar</a>'
                    : '<span class="blogAdminPage__readOnly">Solo lectura</span>')
                . '</div></li>';
        }
        $tools = $canEdit
            ? '<div class="webadminActionGroup">'
                . '<a class="webadminAction webadminAction--primary" data-webadmin-dialog-url href="'
                . $this->path($basePath . '/new')
                . '">Crear categor&iacute;a</a>'
                . '<details data-webadmin-dialog>'
                . '<summary class="webadminAction webadminAction--secondary">'
                . 'Asignar categor&iacute;as a un art&iacute;culo</summary>'
                . '<div data-webadmin-dialog-body class="blogAdminPage__assignment">'
                . '<h2>Asignar categor&iacute;as a un art&iacute;culo</h2>'
                . '<form method="get" action="'
                . $this->path($basePath . '/assign') . '">'
                . '<div><label for="category-post">ID p&uacute;blico del art&iacute;culo</label>'
                . '<input id="category-post" name="post" type="text" required></div>'
                . BlogLocaleHtmlRenderer::choices(
                    $localePublicPaths,
                    'category-locale',
                    'Idioma y ruta pública'
                )
                . '<button class="webadminAction webadminAction--primary" '
                . 'type="submit">Gestionar asignaci&oacute;n</button>'
                . '</form></div></details></div>'
            : '';

        return $this->page(
            'Categor&iacute;as del Blog',
            '<article class="blogAdminPage blogAdminPage--categories" '
            . 'aria-labelledby="category-title">'
            . '<h1 id="category-title">Categor&iacute;as del Blog</h1>'
            . $tools
            . ($rows === ''
                ? '<p class="blogAdminPage__empty">No hay categor&iacute;as.</p>'
                : '<ul class="blogAdminPage__posts" role="list" '
                . 'aria-label="Traducciones de categor&iacute;as">' . $rows . '</ul>')
            . $this->back($basePath, true) . '</article>',
            $basePath,
            '/blog/categories',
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
        return $this->page(
            'Crear categor&iacute;a',
            '<article class="blogAdminPage blogAdminPage--categoryForm" data-webadmin-dialog-content '
            . 'aria-labelledby="category-create-title">'
            . '<h1 id="category-create-title">'
            . ($categoryPublicId === null
                ? 'Crear categor&iacute;a'
                : 'A&ntilde;adir idioma a la categor&iacute;a')
            . '</h1><form method="post" action="'
            . $this->path($basePath . '/create') . '">'
            . $this->csrf($csrf)
            . '<input type="hidden" name="category" value="'
            . $this->escape($categoryPublicId ?? '') . '">'
            . BlogLocaleHtmlRenderer::choices(
                array_fill_keys($languages, ''),
                'category-create-locale',
                'Idioma',
                selected: $languages[0] ?? null,
                showPaths: false
            )
            . $this->draftFields(null)
            . '<button class="webadminAction webadminAction--primary" '
            . 'type="submit">Guardar categor&iacute;a</button></form>'
            . $this->back($basePath) . '</article>',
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
            ]) . '">A&ntilde;adir otro idioma</a></p>'
            : '<p role="status">Esta categor&iacute;a ya est&aacute; traducida a '
                . 'todos los idiomas activos.</p>';

        return $this->page(
            'Editar categor&iacute;a',
            '<article class="blogAdminPage blogAdminPage--categoryForm" data-webadmin-dialog-content '
            . 'aria-labelledby="category-edit-title">'
            . '<h1 id="category-edit-title">Editar categor&iacute;a</h1>'
            . '<p>Idioma <strong>' . BlogLocaleHtmlRenderer::badge($category->locale())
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
            . '<button class="webadminAction webadminAction--primary" '
            . 'type="submit">Guardar cambios</button></form>'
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
            . 'type="submit">Eliminar categor&iacute;a en este idioma'
            . '</button></form></div>'
            . $this->back($basePath) . '</article>',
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
        return $this->page(
            'Idiomas de la categor&iacute;a',
            '<article class="blogAdminPage blogAdminPage--categoryForm" aria-labelledby="category-locales-title">'
            . '<h1 id="category-locales-title">Idiomas de la categor&iacute;a</h1>'
            . '<p role="status">Esta categor&iacute;a ya est&aacute; traducida a '
            . 'todos los idiomas activos.</p>'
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
        ?WebAdminShellContext $shell = null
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
            $items = '<li>No hay categor&iacute;as para este idioma.</li>';
        }

        return $this->page(
            'Asignar categor&iacute;as',
            '<article class="blogAdminPage blogAdminPage--categoryForm" aria-labelledby="category-assign-title">'
            . '<h1 id="category-assign-title">Asignar categor&iacute;as</h1>'
            . '<p>Idioma de presentaci&oacute;n: '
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
            . '<legend>Categor&iacute;as del art&iacute;culo</legend><ul>' . $items
            . '</ul></fieldset><button class="webadminAction '
            . 'webadminAction--primary" type="submit">'
            . 'Guardar asignaci&oacute;n</button>'
            . '</form>' . $this->back($basePath) . '</article>',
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
        return $this->page(
            'Operaci&oacute;n completada',
            '<article class="blogAdminPage blogAdminPage--categoryForm" aria-labelledby="category-updated-title">'
            . '<h1 id="category-updated-title">Operaci&oacute;n completada</h1>'
            . '<p role="status">Los cambios se han guardado correctamente.</p>'
            . $this->back($basePath) . '</article>',
            $basePath,
            '/blog/categories',
            $shell
        );
    }

    private function draftFields(
        ?BlogCategoryLocalization $category
    ): string {
        return '<div><label for="category-name">Nombre</label><input '
            . 'id="category-name" name="name" type="text" maxlength="'
            . BlogCategoryDraft::MAX_NAME_BYTES . '" value="'
            . $this->escape($category?->draft()->name() ?? '') . '" required>'
            . '</div><div><label for="category-slug">Slug de la URL</label><input '
            . 'id="category-slug" name="slug" type="text" maxlength="'
            . BlogCategoryDraft::MAX_SLUG_BYTES . '" pattern="[a-z0-9]+'
            . '(?:-[a-z0-9]+)*" value="'
            . $this->escape($category?->draft()->slug() ?? '') . '" required></div>';
    }

    private function csrf(string $csrf): string
    {
        return '<input type="hidden" name="csrf" value="'
            . $this->escape($csrf) . '">';
    }

    private function back(string $basePath, bool $isIndex = false): string
    {
        $categories = $isIndex ? '' : '<a class="webadminAction webadminAction--secondary" '
            . 'data-webadmin-dialog-close href="' . $this->path($basePath) . '">Volver a categor&iacute;as</a>';

        return '<div class="webadminActionGroup">' . $categories
            . '<a data-webadmin-return class="webadminAction webadminAction--secondary" href="'
            . $this->path(substr($basePath, 0, -strlen('/categories')))
            . '">Volver al Blog</a></div>';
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
