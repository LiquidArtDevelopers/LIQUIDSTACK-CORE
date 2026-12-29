<?php

declare(strict_types=1);

namespace App\Core\Commerce\Http;

use App\Core\WebAdmin\Http\WebAdminShellContext;

/** Catalogue destinations come from the already authorized navigation. */
final class CommerceAdminWorkspace
{
    private const SECTIONS = [
        'catalog' => ['Catálogo', ''],
        'categories' => ['Categorías', '/taxonomies'],
        'tags' => ['Etiquetas', '/taxonomies?tab=tags'],
        'attributes' => ['Atributos', '/taxonomies?tab=attributes'],
    ];

    public static function header(string $title, string $help, string $actions = ''): string
    {
        return '<header class="commerceHeading"><p class="commerceEyebrow">Contenido · Comercio</p>'
            . '<div class="webadminHelpHeading"><h1>' . $title . '</h1>' . $help . '</div>'
            . ($actions === '' ? '' : '<div class="webadminCommerce-actions">' . $actions . '</div>')
            . '</header>';
    }

    public static function tabs(WebAdminShellContext $context, string $basePath, string $active): string
    {
        $allowed = [];
        foreach ($context->moduleNavigation() as $item) {
            $allowed[$item->suffix()] = true;
        }

        $tabs = [];
        foreach (self::SECTIONS as $key => [$title, $suffix]) {
            $destination = $key === 'catalog' ? '/commerce' : '/commerce/taxonomies';
            if (!isset($allowed[$destination])) {
                continue;
            }
            $href = htmlspecialchars(rtrim($basePath, '/') . $suffix, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $tabs[] = '<a href="' . $href . '"' . ($active === $key ? ' aria-current="page"' : '')
                . '>' . $title . '</a>';
        }

        return count($tabs) > 1
            ? '<nav class="commerceTabs" aria-label="Secciones de Productos">' . implode('', $tabs) . '</nav>'
            : '';
    }
}
