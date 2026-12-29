<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Display;

use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;
use App\Core\WebAdmin\Http\WebAdminUi as Ui;

final class DisplayView
{
    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function select(string $name, string $label, string $current, array $choices): string
    {
        $html = '<label>' . $label . '<select name="' . $name . '">';
        foreach ($choices as $key => $text) {
            $html .= '<option value="' . self::e((string) $key) . '"' . ((string) $key === $current ? ' selected' : '')
                . '>' . self::e($text) . '</option>';
        }
        return $html . '</select></label>';
    }

    public function render(WebAdminShellContext $shell, string $section, string $path, string $csrf, string $version,
        array $catalog, array $rows, array $files, bool $edit, string $message, string $opened, int $status): string
    {
        $calendar = $section === 'calendar';
        [$title, $intro] = match ($section) {
            'categories' => [Ui::text('Categorías de documentos', 'Dokumentuen kategoriak'),
                Ui::text('Agrupa los archivos por tema. Los permisos de acceso se eligen al compartir cada documento.',
                    'Multzokatu fitxategiak gaiaren arabera. Dokumentu bakoitza partekatzean aukeratzen dira sarbide-baimenak.')],
            'calendar' => [Ui::text('Calendarios en la web', 'Egutegiak webgunean'),
                Ui::text('Elige qué eventos aparecen en cada página. Cada idioma tiene su propia dirección.',
                    'Aukeratu orri bakoitzean agertuko diren ekitaldiak. Hizkuntza bakoitzak bere helbidea du.')],
            default => [Ui::text('Documentos en la web', 'Dokumentuak webgunean'),
                Ui::text('Cada bloque utiliza una biblioteca. En el área privada cada persona solo ve los archivos que tiene permiso para consultar.',
                    'Bloke bakoitzak liburutegi bat erabiltzen du. Gune pribatuan, erabiltzaile bakoitzak baimendutako fitxategiak soilik ikusten ditu.')],
        };
        $html = '<div class="waDocs waDisplay"><header><h1>' . $title . '</h1><p>' . $intro . '</p></header>';
        if ($message !== '') $html .= '<p role="' . ($status >= 400 ? 'alert' : 'status') . '">' . $message . '</p>';
        $form = '<form class="waDocs-form" method="post" action="' . self::e($path) . '">'
            . '<input type="hidden" name="version" value="' . self::e($version) . '">'
            . '<input type="hidden" name="csrf" value="' . self::e($csrf) . '">';
        $submit = '<button type="submit" class="webadminAction">' . Ui::text('Guardar cambios', 'Gorde aldaketak') . '</button>';
        $html .= '<section class="waDocs-panel">';
        if ($section === 'categories') {
            if ($edit) {
                $html .= $form . '<input type="hidden" name="create" value="1"><label>' . Ui::text('Nueva categoría', 'Kategoria berria')
                    . '<input name="label" required maxlength="80"></label><label>' . Ui::text('Identificador', 'Identifikatzailea')
                    . '<input name="slug" placeholder="actas-2027" required maxlength="64" pattern="[a-z][a-z0-9\-]{0,63}"></label>'
                    . '<button class="webadminAction">' . Ui::text('Crear categoría', 'Sortu kategoria') . '</button></form>';
            }
            foreach ($catalog as $slug => $name) {
                $html .= '<details><summary><strong>' . self::e($name) . '</strong><span>' . self::e($slug) . '</span><span>'
                    . ($edit ? Ui::text('Editar', 'Editatu') : '') . '</span></summary>';
                if ($edit) $html .= $form . '<input type="hidden" name="slug" value="' . self::e($slug) . '"><label>'
                    . Ui::text('Nombre', 'Izena') . '<input name="label" required maxlength="80" value="' . self::e($name) . '"></label>' . $submit . '</form>';
                $html .= '</details>';
            }
        } else {
            $modes = ['all' => Ui::text('Todas las categorías', 'Kategoria guztiak'),
                'categories' => Ui::text('Alguna de las elegidas', 'Aukeratutako edozein kategoria')];
            $placement = ['all' => Ui::text('Fijos y por fecha', 'Finkoak eta dataren arabera'), 'fixed' => Ui::text('Fijos', 'Finkoak'),
                'dated' => Ui::text('Por fecha', 'Dataren arabera')];
            if (!$calendar) {
                $modes += ['exclude' => Ui::text('Todas salvo las elegidas', 'Guztiak, aukeratutakoak izan ezik'),
                    'file' => Ui::text('Un documento', 'Dokumentu bat')];
            }
            $states = [1 => Ui::text('Visible', 'Ikusgai'), 0 => Ui::text('Oculto', 'Ezkutuan')];
            foreach ($rows as $key => $row) {
                $source = $row['source'];
                $list = $files[$source] ?? [];
                $choices = ['' => Ui::text('Elegir archivo', 'Aukeratu fitxategia')];
                foreach ($list as $file) {
                    $choices[$file['id']] = (($file['title'][Ui::language()] ?? '') ?: ($file['title']['es'] ?: $file['title']['eu']))
                        . ' · ' . ($file['date'] ?: $placement[$file['placement']]);
                }
                $summary = match ($row['mode']) {
                    'file' => $choices[$row['file']] ?? Ui::text('Documento retirado', 'Dokumentu kendua'),
                    'categories', 'exclude' => ($row['mode'] === 'exclude' ? Ui::text('Excepto ', 'Salbu ') : '')
                        . implode(', ', array_map(static fn(string $slug) => $catalog[$slug] ?? $slug, $row['categories'])),
                    default => $modes['all'],
                };
                $origin = $source === 'public' ? Ui::text('Web pública', 'Webgune publikoa') : Ui::text('Área privada', 'Gune pribatua');
                $html .= '<details id="slot-' . $key . '"' . ($opened === $key ? ' open' : '') . '><summary><span><strong>'
                    . self::e($row['label']) . '</strong><small>' . self::e($row['path']) . '</small></span><span>' . self::e($summary)
                    . ($calendar ? '' : '<small>' . $origin . ' · ' . $placement[$row['placement']] . '</small>') . '</span>'
                    . '<b' . (!$row['visible'] ? ' data-hidden' : '') . '>' . $states[(int) $row['visible']] . '</b></summary>';
                $link = '<a href="' . self::e($row['path']) . '" target="_blank" rel="noopener noreferrer">' . Ui::text('Abrir página', 'Ireki orria') . '</a>';
                if (!$edit) {
                    $html .= '<div class="waDocs-form">' . $link . '</div></details>';
                    continue;
                }
                $html .= $form . '<input type="hidden" name="key" value="' . $key . '">'
                    . self::select('visible', Ui::text('Visibilidad', 'Ikusgaitasuna'), (string) (int) $row['visible'], $states)
                    . self::select('mode', Ui::text('Mostrar', 'Erakutsi'), $row['mode'], $modes);
                if (!$calendar) $html .= self::select('placement', Ui::text('Ubicación', 'Kokalekua'), $row['placement'], $placement);
                $html .= '<fieldset class="waDocs-content"><legend>' . Ui::text('Categorías', 'Kategoriak') . '</legend><div class="waDocs-categories">';
                if (!$catalog) $html .= '<p>' . Ui::text('Todavía no hay categorías.', 'Oraindik ez dago kategoriarik.') . '</p>';
                foreach ($catalog as $slug => $label) {
                    $html .= '<label><input type="checkbox" name="categories[]" value="' . self::e((string) $slug)
                        . '"' . (in_array((string) $slug, $row['categories'], true) ? ' checked' : '') . '>' . self::e($label) . '</label>';
                }
                $html .= '</div></fieldset>';
                if (!$calendar) {
                    $html .= '<div class="waDisplay-file">' . self::select('file', Ui::text('Documento', 'Dokumentua'), $row['file'], $choices) . '</div>';
                    $matching = ResourceSettings::filter($row, $list);
                    $html .= '<div class="waDisplay-sample"><strong>' . Ui::text('Documentos con el filtro guardado', 'Gordetako iragazkiari dagozkion dokumentuak')
                        . ' (' . count($matching) . ')</strong>';
                    foreach ($matching as $file) $html .= '<p>' . self::e($choices[$file['id']]) . '</p>';
                    $html .= '</div>';
                }
                $html .= '<div class="waDocs-bar">' . $link . $submit . '</div></form></details>';
            }
        }
        return (new WebAdminShellRenderer())->render($title, $html . '</section></div>', $shell);
    }
}
