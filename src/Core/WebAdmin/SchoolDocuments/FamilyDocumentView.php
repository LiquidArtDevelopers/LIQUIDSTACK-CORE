<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\SchoolDocuments;

use App\Core\WebAdmin\Http\WebAdminUi as Ui;
use App\Core\WebAdmin\SchoolDocuments\SchoolDocumentView as View;

/** Never expose an account download URL to the person administering uploads. */
final class FamilyDocumentView
{
    private const PAGE_SIZE = 10;

    public function render(string $path, string $common, FamilyDocumentStore $store, array $records,
        int $year, int $page, bool $write, array $labels, array $input): string
    {
        $items = array_values(array_filter($records, static fn(array $r): bool => $r['year'] === $year));
        usort($items, static fn(array $a, array $b) => [$b['saved'], $b['id']] <=> [$a['saved'], $a['id']]);
        $pages = max(1, (int) ceil(count($items) / self::PAGE_SIZE));
        $page = min($pages, $page);
        $html = '';
        if ($write) {
            $new = ($input['id'] ?? '') === 'new' ? $input : [];
            $button = Ui::text('Subir documento', 'Igo dokumentua');
            $html = View::dialog($button, $button, $this->form($path, $common, $store, $labels, null, $new), 'primary', (bool) $new);
        }
        $html .= '</div>';
        if (!$items) $html .= '<div class="waDocs-empty">' . View::icon() . '<h3>'
            . Ui::text('Sin documentos privados', 'Ez dago dokumentu pribaturik') . '</h3><p>'
            . Ui::text('Los PDF compartidos aparecerán aquí con su fecha y sus destinatarios.',
                'Partekatutako PDFak hemen agertuko dira, datarekin eta hartzaileekin.') . '</p></div>';

        foreach (array_slice($items, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE) as $row) {
            $name = $row['title'][Ui::language()];
            $label = $row['type'] === 'timetable' ? Ui::text('Horario', 'Ordutegia') . ' · ' . $name : $name;
            $target = $row['audience'] ?? null;
            $tags = $target ? array_map(static fn(string $key) => $labels[$key] ?? Ui::text('Categoría', 'Kategoria'), $target['categories'])
                : [Ui::text('Todas las cuentas', 'Kontu guztiak')];
            $html .= '<article class="waDocs-row">' . View::icon() . '<div><h3>' . View::escape($label) . '</h3><p>'
                . View::meta($row) . '</p></div><div class="waDocs-tags">';
            foreach (array_unique($tags) as $tag) $html .= '<span>' . View::escape($tag) . '</span>';
            $html .= '</div>';
            if ($write) {
                $fields = $common;
                foreach (['id', 'version', 'type', 'level'] as $field) $fields .= View::hidden($field, $row[$field]);
                $edit = ($input['id'] ?? '') === $row['id'] ? $input : [];
                $html .= '<div class="waDocs-actions">';
                if ($store->audience) {
                    $access = $edit && !isset($edit['title_eu']);
                    $html .= View::dialog(Ui::text('Acceso', 'Sarbidea'), $label,
                        '<form method="post" class="waDocs-form" action="' . $path . '/family-access">'
                        . $fields . View::hidden('confirm', '1') . $this->choices($labels, $access ? $edit : [
                            'scope' => $target ? 'categories' : 'all', 'categories' => $target['categories'] ?? [],
                        ]) . '<p>' . Ui::text('Se actualizarán los accesos y dejarán de funcionar los enlaces anteriores.',
                            'Sarbideak eguneratuko dira eta aurreko estekek ez dute funtzionatuko.') . '</p>'
                        . View::submit(Ui::text('Actualizar acceso', 'Eguneratu sarbidea')) . '</form>', 'secondary', $access);
                }
                $html .= View::dialog(Ui::text('Sustituir PDF', 'Ordeztu PDFa'), $label,
                    $this->form($path, $fields, $store, $labels, $row, $edit), 'secondary', isset($edit['title_eu']))
                    . View::withdraw($path . '/family-remove', $fields, $label, false) . '</div>';
            }
            $html .= '</article>';
        }
        if ($pages > 1) {
            $url = $path . '?year=' . $year . '&amp;view=private&amp;page=';
            $html .= '<nav class="waDocs-pages" aria-label="' . Ui::text('Páginas de documentos', 'Dokumentuen orriak') . '">';
            if ($page > 1) $html .= '<a class="webadminAction" href="' . $url . ($page - 1) . '">' . Ui::text('Anterior', 'Aurrekoa') . '</a>';
            $html .= '<span>' . $page . ' / ' . $pages . '</span>';
            if ($page < $pages) $html .= '<a class="webadminAction" href="' . $url . ($page + 1) . '">' . Ui::text('Siguiente', 'Hurrengoa') . '</a>';
            $html .= '</nav>';
        }
        return $html;
    }

    private function form(string $path, string $fields, FamilyDocumentStore $store, array $labels, ?array $row, array $input): string
    {
        $html = '<form method="post" class="waDocs-form" action="' . $path . '/family-save" enctype="multipart/form-data">' . $fields;
        if (!$row) {
            $html .= View::hidden('id', 'new') . View::hidden('version', 'initial');
            if ($store->levels) {
                $html .= '<div class="waDocs-pair"><label>' . Ui::text('Tipo', 'Mota') . '<select name="type">'
                    . '<option value="document">' . Ui::text('Documento', 'Dokumentua') . '</option>'
                    . '<option value="timetable"' . (($input['type'] ?? '') === 'timetable' ? ' selected' : '') . '>'
                    . Ui::text('Horario', 'Ordutegia') . '</option></select></label>'
                    . '<label>' . Ui::text('Nivel del contenido', 'Edukiaren maila') . '<select name="level" required>';
                if ($store->audience) $html .= '<option value="general">' . Ui::text('Sin nivel', 'Mailarik gabe') . '</option>';
                foreach ($store->levels as $level) {
                    $html .= '<option value="' . $level . '"' . (($input['level'] ?? '') === $level ? ' selected' : '') . '>'
                        . strtoupper($level) . '</option>';
                }
                $html .= '</select></label></div><p>' . Ui::text('El nivel da nombre al horario. Elige quién puede verlo más abajo.',
                    'Mailak ematen dio izena ordutegiari. Aukeratu behean nork ikus dezakeen.') . '</p>';
            } else {
                $html .= View::hidden('type', 'document') . View::hidden('level', 'general');
            }
        }
        if (($row['type'] ?? '') === 'timetable') {
            $html .= View::hidden('title_eu', '') . View::hidden('title_es', '');
        } else {
            $html .= '<fieldset class="waDocs-titles"><legend>' . Ui::text('Título en al menos un idioma', 'Izenburua hizkuntza batean gutxienez')
                . '</legend><div class="waDocs-pair">';
            foreach (['eu' => 'Euskara', 'es' => 'Castellano'] as $lang => $text) {
                $html .= '<label>' . $text . '<input name="title_' . $lang . '" maxlength="120" type="text" value="'
                    . View::escape($input['title_' . $lang] ?? $row['title'][$lang] ?? '') . '"></label>';
            }
            $html .= '</div></fieldset>';
        }
        $html .= View::upload('pdf-' . ($row['id'] ?? 'new'));
        if ($store->audience) {
            $html .= $row ? View::hidden('scope', 'keep') . '<p>' . Ui::text('Se mantienen los mismos destinatarios.',
                'Hartzaileak ez dira aldatuko.') . '</p>' : $this->choices($labels, $input);
        }
        return $html . View::submit($row ? Ui::text('Sustituir PDF', 'Ordeztu PDFa')
            : Ui::text('Compartir en el área privada', 'Partekatu gune pribatuan')) . '</form>';
    }

    private function choices(array $labels, array $values): string
    {
        $scope = $values['scope'] ?? '';
        $html = '<fieldset class="waDocs-audience"><legend>' . Ui::text('¿Quién puede verlo?', 'Nork ikus dezake?') . '</legend>'
            . '<label class="waDocs-choice"><input type="radio" name="scope" value="all" required'
            . ($scope === 'all' ? ' checked' : '') . '>' . Ui::text('Todas las cuentas con acceso', 'Sarbidea duten kontu guztiek') . '</label>';
        if ($labels) {
            $html .= '<label class="waDocs-choice"><input type="radio" name="scope" value="categories" required'
                . ($scope === 'categories' ? ' checked' : '') . '>' . Ui::text('Por categorías', 'Kategoriaren arabera') . '</label>'
                . '<div class="waDocs-categories"><p>' . Ui::text('Incluye las cuentas actuales de cualquiera de las categorías elegidas.',
                    'Hautatutako kategorietako batean dauden kontuak hartzen ditu barne.') . '</p>';
            foreach ($labels as $key => $label) {
                $html .= '<label class="waDocs-choice"><input type="checkbox" name="categories[]" value="' . View::escape($key)
                    . '"' . (in_array($key, $values['categories'] ?? [], true) ? ' checked' : '') . '>' . View::escape($label) . '</label>';
            }
            $html .= '</div>';
        }
        return $html . '</fieldset>';
    }
}
