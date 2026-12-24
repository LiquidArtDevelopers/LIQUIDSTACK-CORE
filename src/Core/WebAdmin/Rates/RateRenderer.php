<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Rates;

use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;

final class RateRenderer
{
    public function __construct(private readonly WebAdminShellRenderer $shell = new WebAdminShellRenderer())
    {
    }

    public function index(string $path, WebAdminShellContext $shell, array $groups): string
    {
        $count = array_sum(array_column($groups, 'count'));
        $html = '<section class="rateAdmin" data-rates-index><header class="rateAdmin-header"><div>'
            . '<p class="rateAdmin-kicker">Gestión de precios</p><h1>Tarifas</h1>'
            . '<p>' . count($groups) . (count($groups) === 1 ? ' grupo' : ' grupos') . ' · ' . $count
            . ($count === 1 ? ' importe vinculado' : ' importes vinculados') . ' a la web</p></div>'
            . '<label>Buscar tarifa<input type="search" placeholder="Nombre o categoría" data-rates-search autocomplete="off"></label>'
            . '</header><p data-rates-results class="rateAdmin-help" role="status"></p>';
        $categories = [];
        foreach ($groups as $id => $group) {
            $categories[$group['category']][$id] = $group;
        }
        foreach ($categories as $label => $items) {
            $html .= '<section data-rates-category><h2>' . self::e($label) . '</h2><ul class="rateAdmin-grid">';
            foreach ($items as $id => $item) {
                $html .= '<li><a href="' . self::e($path . '?group=' . rawurlencode($id)) . '"><strong>'
                    . self::e($item['label']) . '</strong><span>' . $item['count']
                    . ($item['count'] === 1 ? ' importe' : ' importes')
                    . ($item['revision'] ? ' · Versión ' . $item['revision'] : '') . '</span></a></li>';
            }
            $html .= '</ul></section>';
        }
        return $this->shell->render('Tarifas', $html . '</section>', $shell);
    }

    public function edit(string $path, WebAdminShellContext $shell, array $group, string $csrf, bool $manage): string
    {
        $edit = $manage && !$group['broken'];
        $html = '<section class="rateAdmin"><a class="rateAdmin-back" href="' . self::e($path) . '">← Todas las tarifas</a>'
            . '<header class="rateAdmin-header"><div><p class="rateAdmin-kicker">' . self::e($group['category']) . '</p>'
            . '<h1>' . self::e($group['label']) . '</h1>'
            . '<p>' . ($group['revision'] ? 'Versión ' . $group['revision'] : 'Importes originales') . ' · '
            . count($group['rows']) . (count($group['rows']) === 1 ? ' concepto' : ' conceptos') . '</p></div></header>';
        if ($group['broken']) {
            $html .= '<p class="rateAdmin-notice" role="alert">Falta un importe en una tabla o formulario de origen. Revisa las referencias antes de publicar.</p>';
        } elseif (!$manage) {
            $html .= '<p class="rateAdmin-notice">Solo lectura. Se requieren permisos de gestión y publicación de formularios para modificar los importes.</p>';
        } elseif ($group['stale']) {
            $html .= '<p class="rateAdmin-notice" role="alert">El contenido original ha cambiado. Revisa cada valor anterior y decide si quieres conservarlo o volver al original antes de publicar.</p>';
        }
        $html .= '<form data-rates-editor data-rate-totals="' . self::e(json_encode($group['totals'], JSON_THROW_ON_ERROR))
            . '" action="' . self::e($path . '/save') . '" method="post" autocomplete="off">'
            . '<input type="hidden" name="group" value="' . self::e($group['id']) . '">'
            . '<input type="hidden" name="csrf" value="' . self::e($csrf) . '">'
            . '<input type="hidden" name="version" value="' . self::e($group['version']) . '">'
            . '<p class="rateAdmin-help">Cada importe se aplica en todos los idiomas y lugares vinculados. Usa coma o punto para los céntimos. El valor cero indica que es gratuito.</p>'
            . '<div data-rates-message role="status" tabindex="-1"></div>';
        if ($edit) {
            $html .= '<noscript>Activa JavaScript para revisar los cambios antes de publicarlos.</noscript>';
        }
        $html .= '<ul class="rateAdmin-rows">';
        foreach ($group['rows'] as $key => $row) {
            $previous = $group['stale'] ? ($group['previous'][$key] ?? null) : null;
            $mixed = !$row['overridden'] && $row['mixed'];
            $value = $row['amount'] === null || $mixed ? '' : RateMoney::format($row['amount']);
            $original = $row['base'] === null || $row['mixed'] ? '' : RateMoney::format($row['base']);
            $amounts = [];
            foreach ($row['observed'] as $lang => $prices) {
                $numbers = array_map(static fn(?int $cents): string => $cents === null ? 'Consultar' : RateMoney::format($cents) . ' €', array_unique($prices));
                $amounts[] = strtoupper($lang) . ' ' . implode(' / ', $numbers);
            }
            $originalText = implode(' · ', $amounts);
            $html .= '<li class="rateAdmin-row" data-rate-row><div><label for="price-' . $key . '">' . self::e($row['label']) . '</label>'
                . '<p id="hint-' . $key . '"' . ($mixed ? ' class="rateAdmin-warning"' : '') . '>'
                . ($mixed ? 'Precios distintos. Introduce un importe solo si quieres unificarlos. ' : 'Origen · ')
                . self::e($originalText) . '</p>';
            if ($previous !== null) {
                $html .= '<p class="rateAdmin-warning">Importe anterior · ' . RateMoney::format($previous) . ' €</p>';
            }
            $html .= '</div><div class="rateAdmin-control"><div class="rateAdmin-money">'
                . '<input type="text" inputmode="decimal" maxlength="9" id="price-' . $key . '" aria-describedby="hint-' . $key . ' error-' . $key . '"'
                . ' data-rate="' . $key . '" data-initial="' . $value . '" data-base="' . $original . '" data-origin="' . self::e($originalText) . '"'
                . ($previous !== null ? ' data-previous="' . RateMoney::format($previous) . '"' : '')
                . ($row['overridden'] ? ' data-override' : '') . ($edit ? '' : ' readonly')
                . ' value="' . $value . '" placeholder="' . ($mixed ? 'Varios' : 'Consultar') . '">'
                . '<span aria-hidden="true">€</span></div><p id="error-' . $key . '" class="rateAdmin-warning" data-rate-error></p></div>';
            if ($edit) {
                $html .= '<div class="rateAdmin-options">'
                    . '<button type="button" class="rateAdmin-link" data-rate-undo hidden>Deshacer</button>';
                if ($previous !== null) {
                    $html .= '<button type="button" class="rateAdmin-link" data-rate-keep>Conservar anterior</button>';
                }
                if ($row['overridden'] || $previous !== null) {
                    $html .= '<button type="button" class="rateAdmin-link" data-rate-restore>Usar origen</button>';
                }
                $html .= '</div>';
            }
            $html .= '</li>';
        }
        $html .= '</ul>';
        if ($edit) {
            $html .= '<div class="rateAdmin-actions"><span role="status" data-rate-count>Sin cambios</span>'
                . '<button class="rateAdmin-link" type="reset" disabled>Descartar</button>'
                . '<button class="rateAdmin-primary" type="submit" disabled>Revisar cambios</button></div>'
                . '<dialog aria-labelledby="rate-publish-title"><h2 id="rate-publish-title">Confirmar los importes</h2>'
                . '<p>Se actualizarán las páginas y los formularios vinculados en todos sus idiomas.</p><ul data-rate-summary></ul>'
                . '<p class="rateAdmin-warning" role="alert" data-rate-failure></p><div class="rateAdmin-confirm">'
                . '<button type="button" class="rateAdmin-link" data-rate-cancel>Volver a editar</button>'
                . '<button type="button" class="rateAdmin-primary" data-rate-save>Publicar tarifas</button></div></dialog>';
        }
        $html .= '</form>';
        if ($group['history']) {
            $html .= '<details class="rateAdmin-history"><summary>Últimas publicaciones</summary>';
            foreach (array_reverse($group['history']) as $entry) {
                $html .= '<details><summary>Versión ' . (int) $entry['revision'] . ' · ' . self::e($entry['at']) . '</summary><ul>';
                if (!$entry['values']) {
                    $html .= '<li>Se recuperaron todos los importes de origen.</li>';
                }
                foreach ($entry['values'] as $key => $price) {
                    $html .= '<li>' . self::e($group['rows'][$key]['label'] ?? $key) . ' · ' . RateMoney::format($price) . ' €</li>';
                }
                $html .= '</ul></details>';
            }
            $html .= '</details>';
        }
        return $this->shell->render('Tarifas', $html . '</section>', $shell);
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
