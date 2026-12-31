<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\SchoolDocuments;

use App\Core\WebAdmin\Http\WebAdminUi as Ui;
use App\Core\WebAdmin\SchoolDocuments\SchoolDocumentView as View;
use DateTimeImmutable;
use DateTimeZone;

/** Never expose an account download URL to the person administering uploads. */
final class FamilyDocumentView
{
    private const PAGE_SIZE = 10;

    /** A null type retains the legacy document and timetable form. */
    public function __construct(private readonly bool $public = false, private readonly ?string $type = null, private readonly array $people = [], private readonly array $filter = [])
    {
    }

    public function render(string $path, string $common, FamilyDocumentStore $store, array $records,
        int $year, int $page, bool $write, array $labels, array $input): string
    {
        $items = $this->type === 'document' ? $records
            : array_values(array_filter($records, static fn(array $r): bool => $r['year'] === $year));
        usort($items, static fn(array $a, array $b) => [$b['saved'], $b['id']] <=> [$a['saved'], $a['id']]);
        $all = $items;
        $query = $this->filter['search'] ?? '';
        $where = $this->filter['placement'] ?? '';
        if ($this->type === 'document' && ($query !== '' || $where !== '')) {
            $items = array_values(array_filter($items, static function ($row) use ($query, $where) {
                $placement = isset($row['audience']) ? 'personal' : ($row['placement'] ?? 'fixed');
                return (!$where || $where === $placement) && ($query === '' ||
                    mb_stripos(implode(' ', $row['title']) . ' ' . ($row['date'] ?? ''), $query) !== false);
            }));
        }
        $pages = max(1, (int) ceil(count($items) / self::PAGE_SIZE));
        $page = max(1, min($pages, $page));
        $prefix = $this->public ? 'library-' : 'family-';
        $action = $input['_action'] ?? '';
        $index = array_search($input['id'] ?? '', array_column($items, 'id'), true);
        if ($index !== false) $page = 1 + intdiv($index, self::PAGE_SIZE);
        $html = '';
        if ($write && $this->type === 'timetable' && !$store->timetableLevels) {
            $html = '<p role="alert">' . Ui::text('Revisa los niveles configurados para subir horarios nuevos.',
                'Berrikusi ordutegi berriak igotzeko konfiguratutako mailak.') . '</p>';
        } elseif ($write) {
            $new = ($input['id'] ?? '') === 'new' && $action === $prefix . 'save' ? $input : [];
            $button = $this->type === 'timetable' ? Ui::text('Subir horario', 'Igo ordutegia')
                : Ui::text('Subir documento', 'Igo dokumentua');
            $html = View::dialog($button, $button, $this->form($path . '/' . $prefix . 'save',
                $common . View::hidden('year', (string) $year), $store, $labels, null, $new), 'primary', (bool) $new);
        }
        if ($write && $this->people && $this->type === 'document') {
            $html .= $this->preview($store, $all);
        }
        $html .= '</div>';
        if ($this->type === 'document' && $all) {
            $html .= '<form class="waDocs-filter" method="get" action="' . $path . '">' . View::hidden('view', $this->public ? 'public' : 'private')
                . '<input type="search" name="search" maxlength="75" aria-label="' . Ui::text('Buscar', 'Bilatu') . '" placeholder="'
                . Ui::text('Título o fecha', 'Izenburua edo data') . '" value="' . View::escape($query) . '"><select name="placement" aria-label="' . Ui::text('Ubicación','Kokapena') . '">';
            foreach (self::sections() as $key => $text) {
                if ($this->public && $key === 'personal') continue;
                $html .= '<option value="' . $key . '"' . ($where === $key ? ' selected' : '') . '>' . $text . '</option>';
            }
            $html .= '</select><button class="webadminAction">' . Ui::text('Buscar','Bilatu') . '</button></form>';
        }
        if (!$items && $this->type === 'timetable') {
            return $html . '<div class="waDocs-empty">' . View::icon() . '<h3>'
                . Ui::text('Sin horarios para este curso', 'Ez dago ikasturte honetako ordutegirik') . '</h3><p>'
                . Ui::text('Aquí aparecerán los horarios de cada nivel y sus destinatarios.',
                    'Hemen agertuko dira maila bakoitzeko ordutegiak eta hartzaileak.') . '</p></div>';
        }
        if (!$items) $html .= '<div class="waDocs-empty">' . View::icon() . '<h3>'
            . ($this->public ? Ui::text('Sin documentos públicos', 'Ez dago dokumentu publikorik')
                : Ui::text('Sin documentos privados', 'Ez dago dokumentu pribaturik')) . '</h3><p>'
            . ($this->public ? Ui::text('Aquí aparecerán los PDF publicados en la biblioteca.',
                'Liburutegian argitaratutako PDFak hemen agertuko dira.')
                : Ui::text('Los PDF compartidos aparecerán aquí con su fecha y sus destinatarios.',
                'Partekatutako PDFak hemen agertuko dira, datarekin eta hartzaileekin.')) . '</p></div>';

        foreach (array_slice($items, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE) as $row) {
            $name = $row['title'][Ui::language()];
            $label = $row['type'] === 'timetable' ? Ui::text('Horario', 'Ordutegia') . ' · ' . $name : $name;
            $target = $row['audience'] ?? null;
            $html .= '<article class="waDocs-row">' . View::icon() . '<div><h3>' . View::escape($label) . '</h3>'
                . $this->metadata($row);
            if (!empty($row['categories'])) {
                $content = $store->documentCategories();
                $slugs = array_map(static fn(string $slug) => $content[$slug] ?? $slug, $row['categories']);
                $html .= '<p class="waDocs-meta">' . View::escape(implode(' · ', $slugs)) . '</p>';
            }
            $html .= '</div>';
            if (!$this->public) {
                $tags = $target ? array_map(static fn(string $key) => $labels[$key] ?? Ui::text('Categoría', 'Kategoria'), $target['categories'])
                    : [Ui::text('Todas las cuentas', 'Kontu guztiak')];
                if (!empty($target['individual'])) $tags[] = Ui::text('Individual', 'Banakakoa');
                if (!empty($row['denied'])) $tags[] = Ui::text('Con excepciones', 'Salbuespenekin');
                $html .= '<div class="waDocs-tags">';
                foreach (array_unique($tags) as $tag) $html .= '<span>' . View::escape($tag) . '</span>';
                $html .= '</div>';
            }
            if ($write || $this->public) $html .= '<div class="waDocs-actions">';
            if ($this->public) {
                $html .= '<a class="webadminAction" target="_blank" rel="noopener noreferrer" href="'
                    . View::escape($store->publicLinks($row)['open']) . '">' . Ui::text('Abrir PDF', 'Ireki PDFa') . '</a>';
            }
            if ($write) {
                $fields = $common . View::hidden('year', (string) $row['year']);
                foreach (['id', 'version', 'type', 'level'] as $field) $fields .= View::hidden($field, $row[$field]);
                $retry = ($input['id'] ?? '') === $row['id'] ? $action : '';
                if ($row['type'] === 'document') {
                    $edit = $retry === $prefix . 'edit';
                    $html .= View::dialog(Ui::text('Editar', 'Editatu'), Ui::text('Editar documento', 'Editatu dokumentua'),
                        $this->form($path . '/' . $prefix . 'edit', $fields, $store, [], $row, $edit ? $input : [], true),
                        'secondary', $edit);
                }
                if (!$this->public && $store->audience) {
                    $access = $retry === 'family-access';
                    $html .= View::dialog(Ui::text('Acceso', 'Sarbidea'), $label,
                        '<form method="post" class="waDocs-form" action="' . $path . '/family-access">'
                        . $fields . View::hidden('confirm', '1') . $this->choices($labels, $access ? $input : [
                            'scope' => $target ? 'categories' : 'all', 'categories' => $target['categories'] ?? [],
                            'match' => $target['match'] ?? 'any',
                            'individual' => array_keys(array_filter($this->people, static fn($id) =>
                                isset($target['individual'][\App\Core\WebAdmin\Documents\DocumentAudience::person($id)]), ARRAY_FILTER_USE_KEY)),
                        ], $row['denied'] ?? []) . '<p>' . Ui::text('Se actualizarán los accesos y dejarán de funcionar los enlaces anteriores.',
                            'Sarbideak eguneratuko dira eta aurreko estekek ez dute funtzionatuko.') . '</p>'
                        . View::submit(Ui::text('Actualizar acceso', 'Eguneratu sarbidea')) . '</form>', 'secondary', $access);
                }
                $replace = $retry === $prefix . 'save';
                $html .= View::dialog(Ui::text('Sustituir PDF', 'Ordeztu PDFa'), $label,
                    $this->form($path . '/' . $prefix . 'save', $fields, $store, $labels, $row, $replace ? $input : []),
                    'secondary', $replace)
                    . View::withdraw($path . '/' . $prefix . 'remove', $fields, $label, $this->public, $this->public, $retry === $prefix . 'remove');
            }
            if ($write || $this->public) $html .= '</div>';
            if ($write && $this->people && $store->audience) {
                $html .= $this->access($store, $row, $labels, $fields, $path);
            }
            $html .= '</article>';
        }
        if ($pages > 1) {
            $tab = $this->type === 'timetable' ? 'school' : ($this->public ? 'public' : 'private');
            $url = $path . ($this->type === 'document' ? '?view=' : '?year=' . $year . '&amp;view=') . $tab . ($query !== '' ? '&amp;search=' . rawurlencode($query) : '')
                . ($where !== '' ? '&amp;placement=' . rawurlencode($where) : '') . '&amp;page=';
            $html .= '<nav class="waDocs-pages" aria-label="' . Ui::text('Páginas de documentos', 'Dokumentuen orriak') . '">';
            if ($page > 1) $html .= '<a class="webadminAction" href="' . $url . ($page - 1) . '">' . Ui::text('Anterior', 'Aurrekoa') . '</a>';
            $html .= '<span>' . $page . ' / ' . $pages . '</span>';
            if ($page < $pages) $html .= '<a class="webadminAction" href="' . $url . ($page + 1) . '">' . Ui::text('Siguiente', 'Hurrengoa') . '</a>';
            $html .= '</nav>';
        }
        return $html;
    }

    private function metadata(array $row): string
    {
        if ($row['type'] === 'timetable') return '<p>' . View::meta($row) . '</p>';
        $fixed = $row['placement'] === 'fixed';
        $html = '<p class="waDocs-meta"><span class="waDocs-placement' . ($fixed ? ' waDocs-placement--fixed' : '') . '">'
            . ($fixed ? Ui::text('Fijo', 'Finkoa') : Ui::text('Por fecha', 'Dataren arabera')) . '</span>';
        if ($row['date'] !== '') {
            $date = $row['date'];
            $html .= '<time datetime="' . View::escape($date) . '">'
                . View::escape(Ui::text(implode('/', array_reverse(explode('-', $date))), str_replace('-', '/', $date))) . '</time>';
        }
        return $html . '<span>PDF · ' . ceil($row['bytes'] / 1024) . ' KiB</span></p>';
    }

    private function placement(?array $row, array $input): string
    {
        $default = $this->public && $this->type === 'document' ? 'fixed' : 'dated';
        $fixed = ($input['placement'] ?? $row['placement'] ?? $default) === 'fixed';
        $date = $input['date'] ?? $row['date'] ?? ($fixed ? '' : (new DateTimeImmutable('today', new DateTimeZone('Europe/Madrid')))->format('Y-m-d'));
        return '<fieldset class="waDocs-location"><legend>' . Ui::text('Ubicación', 'Kokapena') . '</legend>'
            . '<div class="waDocs-pair"><label class="waDocs-choice"><input type="radio" name="placement" value="dated"'
            . ($fixed ? '' : ' checked') . '><span>' . Ui::text('Por fecha', 'Dataren arabera') . '<small>'
            . Ui::text('En el archivo, por año y mes.', 'Artxiboan, urtearen eta hilaren arabera.') . '</small></span></label>'
            . '<label class="waDocs-choice"><input type="radio" name="placement" value="fixed"' . ($fixed ? ' checked' : '')
            . '><span>' . Ui::text('Fijo', 'Finkoa') . '<small>'
            . Ui::text('En la sección de consulta, fuera del archivo.', 'Kontsultarako atalean, artxibotik kanpo.')
            . '</small></span></label></div>'
            . '<div class="waDocs-date"><label>' . Ui::text('Fecha del documento', 'Dokumentuaren data')
            . '<input type="date" name="date" value="' . View::escape(is_string($date) ? $date : '') . '"></label>'
            . '<p>' . Ui::text('La fecha ordena el archivo. Es opcional en los documentos fijos.',
                'Datak artxiboko ordena zehazten du. Dokumentu finkoetan aukerakoa da.') . '</p></div></fieldset>';
    }

    private function form(string $action, string $fields, FamilyDocumentStore $store, array $labels, ?array $row,
        array $input, bool $edit = false): string
    {
        $html = '<form method="post" class="waDocs-form" action="' . $action . '"'
            . ($edit ? '' : ' enctype="multipart/form-data"') . '>' . $fields;
        if ($this->public) {
            $html .= '<p class="waDocs-notice"><strong>' . Ui::text('Acceso público', 'Sarbide publikoa') . '</strong> '
                . Ui::text('Cualquier persona podrá abrir y descargar el PDF sin iniciar sesión.',
                    'Edonork ireki eta deskargatu ahal izango du PDFa saioa hasi gabe.') . '</p>';
        }
        if (!$row) {
            $html .= View::hidden('id', 'new') . View::hidden('version', 'initial');
            if ($this->type === 'timetable') {
                $html .= View::hidden('type', 'timetable')
                    . '<label>' . Ui::text('Nivel', 'Maila') . '<select name="level" required>'
                    . '<option value="">' . Ui::text('Elige el nivel', 'Aukeratu maila') . '</option>';
                foreach ($store->timetableLevels as $level) {
                    $html .= '<option value="' . $level . '"' . (($input['level'] ?? '') === $level ? ' selected' : '')
                        . '>' . strtoupper($level) . '</option>';
                }
                $html .= '</select></label>';
            } elseif ($this->type === null && !$this->public && $store->levels) {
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
                $html .= '</select></label></div><p class="waDocs-levelHint">' . Ui::text('El nivel da nombre al horario.',
                    'Mailak ematen dio izena ordutegiari.') . '</p>';
            } else {
                $html .= View::hidden('type', 'document') . View::hidden('level', 'general');
            }
        }
        if (($row['type'] ?? $this->type) === 'timetable') {
            $html .= View::hidden('title_eu', '') . View::hidden('title_es', '');
        } else {
            $html .= '<fieldset class="waDocs-titles"><legend>' . Ui::text('Título en al menos un idioma', 'Izenburua hizkuntza batean gutxienez')
                . '</legend><div class="waDocs-pair">';
            foreach (['eu' => 'Euskara', 'es' => 'Castellano'] as $lang => $text) {
                $value = $input['title_' . $lang] ?? $row['title'][$lang] ?? '';
                $html .= '<label>' . $text . '<input name="title_' . $lang . '" lang="' . $lang . '" maxlength="120" type="text" value="'
                    . View::escape(is_string($value) ? $value : '') . '"></label>';
            }
            $html .= '</div></fieldset>' . $this->placement($row, $input)
                . $this->contentCategories($store->documentCategories(), $row, $input);
        }
        if ($edit) {
            return $html . '<p>' . ($this->public ? Ui::text('Se conserva el PDF actual.', 'Oraingo PDFa mantenduko da.')
                : Ui::text('Se mantienen el PDF y los permisos de acceso.', 'PDFa eta sarbide-baimenak mantenduko dira.'))
                . '</p>' . View::submit(Ui::text('Guardar cambios', 'Gorde aldaketak')) . '</form>';
        }
        $html .= View::upload('pdf-' . ($row['id'] ?? 'new'));
        if (!$this->public && $store->audience) {
            $html .= $row ? View::hidden('scope', 'keep') . '<p>' . Ui::text('Se mantienen los mismos destinatarios.',
                'Hartzaileak ez dira aldatuko.') . '</p>' : $this->choices($labels, $input);
        }
        return $html . View::submit(match (true) {
            $row !== null => Ui::text('Sustituir PDF', 'Ordeztu PDFa'),
            $this->public => Ui::text('Publicar PDF', 'Argitaratu PDFa'),
            default => Ui::text('Compartir en el área privada', 'Partekatu gune pribatuan'),
        }) . '</form>';
    }

    private function contentCategories(array $options, ?array $row, array $input): string
    {
        if (!$options) return '';
        $selected = $input['document_categories'] ?? (isset($input['document_categories_present']) ? [] : ($row['categories'] ?? []));
        $html = '<fieldset class="waDocs-content"><legend>' . Ui::text('Categorías del documento', 'Dokumentuaren kategoriak')
            . '</legend><div class="waDocs-categories">' . View::hidden('document_categories_present', '1')
            . '<p>' . Ui::text('Elige las secciones donde se mostrará el documento. Los permisos se mantienen.',
                'Aukeratu dokumentua zer ataletan erakutsi. Baimenak mantenduko dira.') . '</p>';
        foreach ($options as $slug => $label) {
            $html .= '<label class="waDocs-choice"><input type="checkbox" name="document_categories[]" value="'
                . View::escape($slug) . '"' . (in_array($slug, $selected, true) ? ' checked' : '') . '>'
                . View::escape($label) . '</label>';
        }
        return $html . '</div></fieldset>';
    }

    private function choices(array $labels, array $values, array $denied = []): string
    {
        $people = array_filter($this->people, static fn($id) =>
            !isset($denied[\App\Core\WebAdmin\Documents\DocumentAudience::person($id)]), ARRAY_FILTER_USE_KEY);
        $scope = $values['scope'] ?? '';
        $html = '<fieldset class="waDocs-audience"><legend>' . Ui::text('¿Quién puede verlo?', 'Nork ikus dezake?') . '</legend>'
            . '<label class="waDocs-choice"><input type="radio" name="scope" value="all" required'
            . ($scope === 'all' ? ' checked' : '') . '>' . Ui::text('Todas las cuentas con acceso', 'Sarbidea duten kontu guztiek') . '</label>';
        if ($labels || $people) {
            $html .= '<label class="waDocs-choice"><input type="radio" name="scope" value="categories" required'
                . ($scope === 'categories' ? ' checked' : '') . '>' . Ui::text('Categorías y cuentas concretas', 'Kategoriak eta kontu jakinak') . '</label>'
                . '<div class="waDocs-categories"><select name="match" aria-label="' . Ui::text('Coincidencia','Bat etortzea') . '">'
                . '<option value="any">' . Ui::text('Cualquiera de las categorías','Kategorietako edozein') . '</option>'
                . '<option value="all"' . (($values['match'] ?? '') === 'all' ? ' selected' : '') . '>'
                . Ui::text('Todas las categorías elegidas','Hautatutako kategoria guztiak') . '</option></select>';
            $categories = is_array($values['categories'] ?? null) ? $values['categories'] : [];
            foreach ($labels as $key => $label) {
                $html .= '<label class="waDocs-choice"><input type="checkbox" name="categories[]" value="' . View::escape($key)
                    . '"' . (in_array($key, $categories, true) ? ' checked' : '') . '>' . View::escape($label) . '</label>';
            }
            if ($people) {
                $html .= '<details><summary>' . Ui::text('Añadir cuentas individuales', 'Gehitu banakako kontuak') . '</summary><div class="waDocs-people">';
                foreach ($people as $id => $person) {
                    $html .= '<label class="waDocs-choice"><input type="checkbox" name="individual[]" value="' . View::escape($id)
                        . '"' . (in_array($id, $values['individual'] ?? [], true) ? ' checked' : '') . '>' . View::escape($person['name']) . '</label>';
                }
                $html .= '</div></details>';
            }
            $html .= '</div>';
        }
        if ($people) $html .= '<details data-doc-review="' . View::escape(json_encode($people, JSON_THROW_ON_ERROR))
            . '"><summary>' . Ui::text('Revisar destinatarios', 'Berrikusi hartzaileak') . ' <output></output></summary><ul class="waDocs-people"></ul></details>';
        if ($denied) $html .= '<p>' . Ui::text('Se mantienen las revocaciones individuales.', 'Banakako ezeztapenei eutsiko zaie.') . '</p>';
        return $html . '</fieldset>';
    }

    private static function sections(): array
    {
        return ['' => Ui::text('Todas las ubicaciones', 'Kokaleku guztiak'), 'personal' => Ui::text('Para mí', 'Niretzat'),
            'fixed' => Ui::text('Documentos de consulta','Kontsultarako dokumentuak'), 'dated' => Ui::text('Archivo por años','Artxiboa urteka')];
    }

    private function preview(FamilyDocumentStore $store, array $rows): string
    {
        $title = Ui::text('Ver biblioteca como…', 'Ikusi liburutegia honela…');
        $content = '<label>' . Ui::text('Cuenta', 'Kontua') . '<select data-doc-preview><option value="">—</option>';
        foreach ($this->people as $id => $person) $content .= '<option value="' . View::escape($id) . '">' . View::escape($person['name']) . '</option>';
        $content .= '</select></label>';
        $groups = [];
        foreach ($rows as $row) {
            $show = [];
            foreach ($this->people as $id => $_) if ($store->audience->reasons($id, $row)) $show[] = $id;
            $section = isset($row['audience']) ? 'personal' : ($row['placement'] ?? 'fixed');
            $groups[$section][] = '<li hidden data-doc-ids="' . View::escape(implode(' ', $show)) . '">'
                . View::escape(trim(($row['date'] ?? '') . ' ' . $row['title'][Ui::language()])) . '</li>';
        }
        foreach (self::sections() as $key => $name) if ($key) $content .= '<section hidden><h3>' . $name . '</h3><ul>'
            . implode('', $groups[$key] ?? []) . '</ul></section>';
        $content .= '<p hidden>' . Ui::text('Sin documentos disponibles.', 'Ez dago dokumenturik eskuragarri.') . '</p>';
        return View::dialog($title, $title, '<div class="waDocs-preview">' . $content . '</div>');
    }

    private function access(FamilyDocumentStore $store, array $row, array $labels, string $fields, string $path): string
    {
        $names = $labels + ['general' => Ui::text('General', 'Orokorra'), 'individual' => Ui::text('Individual', 'Banakakoa')];
        $people = '';
        $total = 0;
        foreach ($this->people as $id => $person) {
            $why = $store->audience->reasons($id, $row);
            if (!$why) continue;
            $total++;
            $who = View::escape($person['name']);
            $reason = implode(' · ', array_map(static fn($key) => $names[$key] ?? '—', $why));
            $people .= '<li><span>' . $who . ' · ' . View::escape($reason) . '</span><details><summary>'
                . Ui::text('Retirar acceso','Kendu sarbidea') . '</summary><form method="post" action="' . $path . '/family-access">'
                . $fields . View::hidden('confirm', '1') . View::hidden('scope', 'revoke') . View::hidden('revoke', $id)
                . '<p>' . Ui::text('Esta cuenta dejará de ver el PDF incluso si vuelve a su grupo.', 'Kontu honek ez du PDFa ikusiko taldera itzuli arren.') . '</p>'
                . View::submit(Ui::text('Confirmar retirada','Berretsi kentzea'),'danger') . '</form></details></li>';
        }
        return '<details class="waDocs-access"><summary>' . Ui::text('Ver accesos', 'Ikusi sarbideak') . ' · ' . $total
            . '</summary><ul class="waDocs-people">' . $people . '</ul></details>';
    }
}
