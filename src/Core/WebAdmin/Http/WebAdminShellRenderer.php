<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Http;

use App\Core\WebAdmin\Navigation\WebAdminNavigationBadge;
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;

/** Shared semantic layout for authenticated WebAdmin feature screens. */
final class WebAdminShellRenderer
{
    public function __construct(
        private readonly WebAdminPageDocumentRenderer $documents =
            new WebAdminPageDocumentRenderer()
    ) {
    }

    public function render(
        string $title,
        string $mainHtml,
        WebAdminShellContext $context
    ): string {
        $navigation = $this->navigation($context);
        $logout = $this->logout($context);
        $inspector = $context->inspectorHtml();
        $layoutClass = 'webadminShell-layout'
            . ($inspector !== null
                ? ' webadminShell-layout--withInspector'
                : '');
        $inspectorHtml = $inspector === null
            ? ''
            : '<aside class="webadminShell-inspector" id="webadmin-inspector" '
                . 'aria-label="Herramientas de la p&aacute;gina" '
                . 'data-webadmin-shell-inspector>'
                . '<button class="webadminShell-drawerClose" type="button" '
                . 'data-webadmin-inspector-close>' . WebAdminUi::text('Cerrar herramientas', 'Tresnak itxi') . '</button>'
                . $inspector . '</aside>';
        $inspectorToggle = $inspector === null
            ? ''
            : '<button class="webadminShell-inspectorToggle" type="button" '
                . 'aria-controls="webadmin-inspector" aria-expanded="true" '
                . 'aria-label="' . WebAdminUi::text('Cerrar herramientas', 'Tresnak itxi') . '" '
                . 'data-webadmin-inspector-toggle>'
                . '<span class="webadminShell-toggleIcon" '
                . 'data-webadmin-toggle-icon aria-hidden="true">&rsaquo;</span>'
                . $this->icon('tools')
                . '<span class="webadminShell-visuallyHidden" '
                . 'data-webadmin-toggle-label>' . WebAdminUi::text('Cerrar herramientas', 'Tresnak itxi') . '</span>'
                . '</button>';

        $body = '<a class="webadminShell-skipLink" href="#webadmin-main">'
            . WebAdminUi::text('Saltar al contenido', 'Edukira joan') . '</a>'
            . '<div class="webadminShell" data-webadmin-shell>'
            . '<aside class="webadminShell-sidebar" id="webadmin-navigation">'
            . '<div class="webadminShell-identity">' . $this->brand($context)
            . '<button class="webadminShell-drawerClose" type="button" '
            . 'data-webadmin-sidebar-close aria-label="' . WebAdminUi::text('Cerrar men&uacute;', 'Menua itxi') . '">'
            . $this->icon('close') . '</button></div>'
            . $navigation . '</aside>'
            . '<button class="webadminShell-backdrop" type="button" '
            . 'data-webadmin-shell-backdrop aria-label="' . WebAdminUi::text('Cerrar panel', 'Panela itxi') . '" '
            . 'tabindex="-1" hidden></button>'
            . '<div class="webadminShell-workspace">'
            . '<header class="webadminShell-topbar">'
            . '<button class="webadminShell-menuToggle" type="button" '
            . 'aria-controls="webadmin-navigation" aria-expanded="true" '
            . 'aria-label="' . WebAdminUi::text('Cerrar men&uacute;', 'Menua itxi') . '" data-webadmin-shell-toggle>'
            . '<span class="webadminShell-toggleIcon" '
            . 'data-webadmin-toggle-icon aria-hidden="true">&lsaquo;</span>'
            . $this->icon('menu')
            . '<span class="webadminShell-visuallyHidden" '
            . 'data-webadmin-toggle-label>' . WebAdminUi::text('Cerrar men&uacute;', 'Menua itxi') . '</span></button>'
            . '<div class="webadminShell-heading">'
            . '<p class="webadminShell-eyebrow">' . WebAdminUi::text('Panel de gesti&oacute;n', 'Kudeaketa-panela') . '</p>'
            . '<p class="webadminShell-pageTitle">'
            . $this->escape($title, false) . '</p></div>'
            . WebAdminUi::switcher() . $inspectorToggle . $logout . '</header>'
            . '<div class="' . $layoutClass . '">'
            . '<main class="webadminShell-main" id="webadmin-main">'
            . $mainHtml . '</main>'
            . $inspectorHtml . '</div></div></div>';

        return $this->documents->render(
            $title,
            $body,
            $context->assets(),
            WebAdminUi::language()
        );
    }

    private function brand(WebAdminShellContext $context): string
    {
        $brand = $context->brand;
        $mark = $brand?->logo !== null
            ? '<img class="webadminShell-siteLogo" src="' . $this->escape($brand->logo) . '" alt="">'
            : '<span class="webadminShell-brandMark">' . $this->icon('layers') . '</span>';
        return '<a class="webadminShell-brand" href="' . $this->path($context->basePath(), '') . '">'
            . $mark . '<span>' . $this->escape($brand?->name ?? 'LiquidStack')
            . '<small>' . WebAdminUi::text('Administraci&oacute;n', 'Administrazioa') . '</small></span></a>';
    }

    /**
     * The context already excludes disabled features and unauthorized links.
     * Keep the same destinations in the sidebar and the Blog workspace.
     *
     * @return array<string, WebAdminNavigationItem>
     */
    private function blogSections(WebAdminShellContext $context): array
    {
        $sections = array_fill_keys(['/blog', '/blog/categories', '/blog/settings/presentation'], null);
        foreach ($context->moduleNavigation() as $item) {
            if ($item->module() === 'blog' && array_key_exists($item->suffix(), $sections)) {
                $sections[$item->suffix()] = $item;
            }
        }
        return array_filter($sections);
    }

    public function blogTabs(?WebAdminShellContext $context): string
    {
        if ($context === null || count($sections = $this->blogSections($context)) < 2) {
            return '';
        }
        $active = $this->activeNavigationSuffix($context);
        $html = '<nav class="blogAdminPage__tabs" aria-label="'
            . WebAdminUi::text('Gestión del blog', 'Blogaren kudeaketa') . '">';
        foreach ($sections as $suffix => $item) {
            $label = html_entity_decode($item->label(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $html .= '<a href="' . $this->path($context->basePath(), $suffix) . '"'
                . ($active === $suffix ? ' aria-current="page"' : '') . '>'
                . $this->escape(self::label($label)) . '</a>';
        }
        return $html . '</nav>';
    }

    private function navigation(WebAdminShellContext $context): string
    {
        $activeSuffix = $this->activeNavigationSuffix($context);
        $groupTaxonomies = $this->groupsCommerceTaxonomies($context);
        if ($groupTaxonomies && $activeSuffix === '/commerce/taxonomies') {
            $activeSuffix = '/commerce';
        }
        $groups = ['workspace' => [
            'label' => 'Espacio de trabajo',
            'items' => [$this->navigationLink($context, '', 'Resumen', $activeSuffix)],
        ]];
        if ($context->showUsersLink()) {
            $groups['people'] = ['label' => 'Personas', 'items' => [
                $this->navigationLink($context, '/users', 'Equipo del panel', $activeSuffix),
            ]];
        }
        $sections = $this->blogSections($context);
        $entry = array_key_first($sections);
        if ($entry !== null) {
            $groups['publishing'] = ['label' => 'Blog', 'items' => [
                $this->navigationLink(
                    $context,
                    $entry,
                    count($sections) === 1 ? $sections[$entry]->label() : 'Blog',
                    isset($sections[$activeSuffix]) ? $entry : $activeSuffix,
                    $sections[$entry]->badge,
                    '/blog'
                ),
            ]];
        }
        foreach ($context->moduleNavigation() as $item) {
            if (isset($sections[$item->suffix()])) {
                continue;
            }
            // Built-in authentication and user-management routes are never
            // surfaced through a module-owned capability.
            if ($this->isReservedSuffix($item->suffix())) {
                continue;
            }
            if ($groupTaxonomies && $item->module() === 'commerce' && $item->suffix() === '/commerce/taxonomies') {
                continue;
            }
            [$key, $label] = $this->navigationGroup($item->suffix(), $item->module());
            $groups[$key] ??= ['label' => $label, 'items' => []];
            $groups[$key]['items'][] = $this->navigationLink(
                $context,
                $item->suffix(),
                $item->label(),
                $activeSuffix,
                $item->badge,
                // Project-configured Commerce destinations share its workspace icon.
                $item->module() === 'commerce' && !str_starts_with($item->suffix(), '/commerce/')
                    ? '/commerce' : null
            );
        }
        $html = '<nav class="webadminShell-nav" aria-label="' . WebAdminUi::text('Administraci&oacute;n', 'Administrazioa') . '">';
        foreach (['workspace', 'publishing', 'calendar', 'documents', 'commerce', 'people', 'tools', 'settings'] as $key) {
            if (!isset($groups[$key])) continue;
            $caption = $key === 'workspace'
                || (($key === 'calendar' || $key === 'documents' || ($key === 'publishing' && $entry !== null))
                    && count($groups[$key]['items']) === 1)
                ? 'webadminShell-visuallyHidden' : 'webadminShell-navGroupLabel';
            $html .= '<div class="webadminShell-navGroup">'
                . '<p class="' . $caption . '" id="webadmin-nav-' . $key . '">'
                . self::label($groups[$key]['label']) . '</p>'
                . '<ul class="webadminShell-navList" aria-labelledby="webadmin-nav-' . $key . '">'
                . implode('', $groups[$key]['items']) . '</ul></div>';
        }
        return $html . '<div class="webadminShell-navFooter">'
            . '<a class="webadminShell-navLink" href="/">'
            . $this->icon('external') . '<span>' . WebAdminUi::text('Ir a la web', 'Webgunera joan') . '</span></a>'
            . ($context->brand === null ? '' : '<p class="webadminShell-powered">'
                . $this->icon('layers') . '<span>Powered by <strong>LiquidStack</strong></span></p>')
            . '</div></nav>';
    }

    /** @return array{string,string} */
    private function navigationGroup(string $suffix, string $module): array
    {
        if ($suffix === '/display/calendar') return ['calendar', 'Calendario'];
        if (in_array($suffix, ['/school-documents', '/display/categories', '/display/documents'], true)) return ['documents', 'Documentos'];
        if ($suffix === '/calendar' || str_starts_with($suffix, '/calendar/')) return ['calendar', 'Calendario'];
        if ($module === 'blog' || str_starts_with($suffix, '/blog')) return ['publishing', 'Blog'];
        if ($module === 'commerce') return ['commerce', 'Comercio'];
        if ($module === 'accounts') return ['people', 'Personas'];
        if (in_array($suffix, ['/media', '/forms'], true) || str_starts_with($suffix, '/forms/')) return ['tools', 'Herramientas'];
        if (in_array($suffix, ['/profile', '/editor-preferences'], true) || str_starts_with($suffix, '/settings')) return ['settings', 'Configuraci&oacute;n'];
        return ['tools', 'Herramientas'];
    }

    private function navigationLink(
        WebAdminShellContext $context,
        string $suffix,
        string $label,
        ?string $activeSuffix,
        ?WebAdminNavigationBadge $badge = null,
        ?string $groupRoot = null
    ): string {
        $current = $activeSuffix === $suffix
            ? ' aria-current="page"'
            : '';

        return '<li><a class="webadminShell-navLink" href="'
            . $this->path($context->basePath(), $suffix) . '"'
            . $current
            . (substr_count($groupRoot ?? $suffix, '/') > 1 ? ' data-webadmin-nav-depth="1"' : '')
            . '>' . $this->navigationIcon($groupRoot ?? $suffix)
            . '<span>' . $this->escape(self::label($label), false) . '</span>'
            . ($badge === null ? '' : '<strong class="webadminShell-badge" aria-hidden="true" title="'
                . $this->escape($badge->description) . '">' . $badge->count . '</strong>'
                . '<span class="webadminShell-visuallyHidden">, ' . $this->escape($badge->description) . '</span>')
            . '</a></li>';
    }

    private function navigationIcon(string $suffix): string
    {
        $icon = match (true) {
            $suffix === '' => 'dashboard',
            str_contains($suffix, '/categories'), str_contains($suffix, '/tags'), $suffix === '/rates' => 'tag',
            str_contains($suffix, '/venues') => 'pin',
            str_contains($suffix, '/organizers') => 'people',
            $suffix === '/display/calendar', str_starts_with($suffix, '/calendar') => 'calendar',
            $suffix === '/blog/settings/presentation' => 'type',
            in_array($suffix, ['/school-documents', '/display/categories', '/display/documents'], true) => 'folder',
            $suffix === '/podcast' => 'microphone',
            $suffix === '/schoolpress', str_starts_with($suffix, '/blog') => 'article',
            str_starts_with($suffix, '/media') => 'image',
            str_starts_with($suffix, '/forms') => 'form',
            $suffix === '/social' => 'social',
            str_starts_with($suffix, '/users'), str_starts_with($suffix, '/accounts') => 'people',
            $suffix === '/commerce/inquiries', $suffix === '/communications' => 'inbox',
            $suffix === '/commerce/taxonomies' => 'tag',
            str_starts_with($suffix, '/commerce') => 'bag',
            str_starts_with($suffix, '/profile') => 'profile',
            default => 'settings',
        };
        return $this->icon($icon);
    }

    /** Code-owned decorative paths; no request or module-supplied SVG. */
    private function icon(string $name): string
    {
        $paths = match ($name) {
            'microphone' => '<rect x="9" y="2" width="6" height="13" rx="3"/><path d="M5 10v2a7 7 0 0 0 14 0v-2m-7 9v3m-4 0h8"/>',
            'folder' => '<path d="M3 8V5a1 1 0 0 1 1-1h5l2 3h9a1 1 0 0 1 1 1v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8Zm0 2h18"/>',
            'dashboard' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
            'article' => '<path d="M8 3h9a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M9 7h6M9 11h6M9 15h4M3 3h2v13"/>',
            'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 11h18m-13 4h2m4 0h2m-8 3h2"/>',
            'image' => '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m21 15-5-5L5 21"/>',
            'form' => '<rect x="5" y="3" width="14" height="18" rx="2"/><path d="M9 7h6m-6 5h6m-6 5h3"/>',
            'social' => '<circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="m8.6 10.5 6.8-4m-6.8 7 6.8 4"/>',
            'tag' => '<path d="m20 13-7 7a2 2 0 0 1-3 0l-7-7V3h10l7 7a2 2 0 0 1 0 3Z"/><circle cx="7.5" cy="7.5" r=".7"/>',
            'pin' => '<path d="M19 10c0 5-7 11-7 11S5 15 5 10a7 7 0 0 1 14 0Z"/><circle cx="12" cy="10" r="2.5"/>',
            'people' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2m20 0v-2a4 4 0 0 0-3-3.9M16 3a4 4 0 0 1 0 8"/><circle cx="9" cy="7" r="4"/>',
            'profile' => '<circle cx="12" cy="8" r="4"/><path d="M4 21v-2a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v2"/>',
            'bag' => '<path d="M5 7h14l2 14H3L5 7Zm3 0V6a4 4 0 0 1 8 0v1"/>',
            'external' => '<path d="M14 3h7v7m0-7L10 14M9 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-4"/>',
            'logout' => '<path d="M9 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h4m7-14 5 5-5 5M21 12H9"/>',
            'close' => '<path d="M6 6l12 12M6 18 18 6"/>',
            'tools' => '<path d="M3 6h4m4 0h10M3 12h10m4 0h4M3 18h4m4 0h10"/><circle cx="9" cy="6" r="2"/><circle cx="15" cy="12" r="2"/><circle cx="9" cy="18" r="2"/>',
            'menu' => '<path d="M3 5h18M3 12h18M3 19h18"/>',
            'inbox' => '<path d="M3 5h18v14H3zM3 6l9 7 9-7"/>',
            'type' => '<path d="M5 8V5h14v3M12 5v14M8 19h8"/>',
            'layers' => '<path d="m12 3 10 5-10 5L2 8l10-5Zm-10 9 10 5 10-5M2 16l10 5 10-5"/>',
            default => '<path d="m12 3 2 3 4-1 1 4 3 3-3 3-1 4-4-1-2 3-2-3-4 1-1-4-3-3 3-3 1-4 4 1 2-3Z"/><circle cx="12" cy="12" r="3"/>',
        };
        return '<svg class="webadminShell-navIcon" viewBox="0 0 24 24" fill="none" '
            . 'stroke="currentColor" stroke-width="1.7" stroke-linecap="round" '
            . 'stroke-linejoin="round" aria-hidden="true" focusable="false">' . $paths . '</svg>';
    }

    private static function label(string $label): string
    {
        if (WebAdminUi::language() !== 'eu') return $label;
        return match ($label) {
            'Espacio de trabajo' => 'Lan-eremua', 'Resumen' => 'Laburpena', 'Personas' => 'Pertsonak',
            'Equipo del panel' => 'Paneleko taldea', 'Artículos' => 'Artikuluak', 'Categorías' => 'Kategoriak',
            'Blog' => 'Bloga', 'Configuraci&oacute;n' => 'Ezarpenak', 'Estilo editorial' => 'Argitalpen-estiloa',
            'Calendario' => 'Egutegia', 'Usuarios web y accesos' => 'Webguneko erabiltzaileak eta sarbideak',
            'Herramientas' => 'Tresnak', 'Formularios' => 'Inprimakiak', 'Comunicados' => 'Jakinarazpenak',
            'Comunicaciones' => 'Komunikazioak',
            'Redes sociales' => 'Sare sozialak', 'Documentos' => 'Dokumentuak',
            'Calendarios en la web' => 'Egutegiak webgunean', 'Categorías de documentos' => 'Dokumentuen kategoriak',
            'Documentos en la web' => 'Dokumentuak webgunean',
            'Periódico escolar' => 'Eskolako egunkaria', 'Biblioteca de medios' => 'Multimedia-liburutegia',
            'Mi perfil' => 'Nire profila', 'Comercio' => 'Denda', 'Tarifas' => 'Tarifak', 'Cursos' => 'Ikastaroak',
            default => $label,
        };
    }

    private function logout(WebAdminShellContext $context): string
    {
        $csrf = $context->logoutCsrf();
        if ($csrf === null) {
            return '';
        }

        return '<form class="webadminShell-logout" method="post" action="'
            . $this->path($context->basePath(), '/logout') . '">'
            . '<input type="hidden" name="csrf" value="'
            . $this->escape($csrf) . '">'
            . '<button type="submit" aria-label="' . WebAdminUi::text('Cerrar sesi&oacute;n', 'Saioa itxi') . '">'
            . $this->icon('logout') . '<span class="webadminShell-logoutLabel">'
            . WebAdminUi::text('Cerrar sesi&oacute;n', 'Saioa itxi') . '</span></button></form>';
    }

    private function activeNavigationSuffix(
        WebAdminShellContext $context
    ): ?string
    {
        $activePath = $context->activePath();
        if ($activePath === '') {
            return '';
        }

        $candidates = $context->showUsersLink() ? ['/users'] : [];
        foreach ($context->moduleNavigation() as $item) {
            if (!$this->isReservedSuffix($item->suffix())) {
                $candidates[] = $item->suffix();
            }
        }

        $best = null;
        foreach ($candidates as $candidate) {
            if (
                $activePath !== $candidate
                && !str_starts_with($activePath, $candidate . '/')
            ) {
                continue;
            }
            if ($best === null || strlen($candidate) > strlen($best)) {
                $best = $candidate;
            }
        }

        return $best;
    }

    // Keep the full authorized context for the product tabs. A taxonomy-only viewer needs the direct link.
    private function groupsCommerceTaxonomies(WebAdminShellContext $context): bool
    {
        $visible = [];
        foreach ($context->moduleNavigation() as $item) {
            if ($item->module() === 'commerce') {
                $visible[$item->suffix()] = true;
            }
        }

        return isset($visible['/commerce'], $visible['/commerce/taxonomies']);
    }

    private function isReservedSuffix(string $suffix): bool
    {
        foreach ([
            '/login',
            '/logout',
            '/password',
            '/activate',
            '/action-unavailable',
            '/users',
        ] as $reserved) {
            if ($suffix === $reserved || str_starts_with(
                $suffix,
                $reserved . '/'
            )) {
                return true;
            }
        }

        return false;
    }

    private function path(string $basePath, string $suffix): string
    {
        $path = rtrim($basePath, '/') . $suffix;

        return $this->escape($path === '' ? '/' : $path);
    }

    private function escape(string $value, bool $doubleEncode = true): string
    {
        return htmlspecialchars(
            $value,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8',
            $doubleEncode
        );
    }
}
