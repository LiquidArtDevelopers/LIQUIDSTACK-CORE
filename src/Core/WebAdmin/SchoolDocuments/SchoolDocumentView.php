<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\SchoolDocuments;

use App\Core\WebAdmin\Http\WebAdminContextHelp;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;
use App\Core\WebAdmin\Http\WebAdminUi as Ui;
use DateTimeImmutable;
use DateTimeZone;

/** Common document workspace. Public slots and teaching levels are opt-in. */
final class SchoolDocumentView
{
    public function render(WebAdminShellContext $shell, SchoolDocumentStore $store, string $csrf, int $year,
        int $current, bool $canPublish, string $message, bool $error, ?FamilyDocumentStore $families = null,
        ?string $view = null, int $page = 1, bool $canTarget = false, array $labels = [], array $input = [],
        ?FamilyDocumentStore $library = null, ?int $civilYear = null, array $people = [], array $filter = []): string
    {
        $path = self::escape($shell->basePath() . '/school-documents');
        $title = Ui::text('Documentos', 'Dokumentuak');
        $split = $library || $families?->audience;
        $timetables = $families?->audience && $families->levels;
        $tabs = [];
        if ($families) $tabs['private'] = Ui::text('Área privada', 'Gune pribatua');
        if ($library || (!$split && $store->kinds)) $tabs['public'] = Ui::text('Web pública', 'Webgune publikoa');
        if (!$store->generic && $split && ($store->kinds || $timetables)) $tabs['school'] = Ui::text('Calendario y horarios', 'Egutegia eta ordutegiak');
        $view = isset($tabs[$view]) ? $view : array_key_first($tabs);
        $school = $view === 'school';
        $public = $view === 'public';
        // Existing collections with levels and no audiences retain their complete course-based workflow.
        $general = $public ? (bool) $library : (!$school && (bool) $families?->audience);
        $collection = $public ? $library : ($school && !$timetables ? null : $families);
        $slots = !$general && ($school || $public) && $store->kinds;
        $period = static fn(int $y): string => "$y/" . ($y + 1);
        $help = [];
        if ($collection && !$public) $help[] = Ui::text('Los PDF privados requieren una cuenta activa con permiso de acceso.',
            'PDF pribatuak ikusteko, sarbide-baimena duen kontu aktiboa behar da.');
        if ($store->generic) $help[] = Ui::text('Las categorías del documento indican en qué secciones se muestra. Los permisos se eligen por separado.',
            'Dokumentuaren kategoriek zehazten dute zer ataletan agertzen den. Baimenak bereizita aukeratzen dira.');
        if ($collection?->audience) {
            $help[] = Ui::text('Al elegir categorías de cuentas, el PDF se comparte con las cuentas que pertenecen en ese momento a alguna de ellas.',
                'Kategoriak aukeratuz gero, une horretan kategoria horietako batean dauden kontuekin partekatuko da PDFa.');
            $help[] = Ui::text('Al salir de la categoría se pierde el acceso. Para incluir nuevas altas, vuelve a guardar la selección en Acceso.',
                'Kategoriatik irtetean, sarbidea galtzen da. Kontu berriak sartzeko, gorde berriro hautaketa Sarbidea atalean.');
        }
        if ($public || $slots) $help[] = Ui::text('Cualquier persona puede descargar los PDF de la web pública.',
            'Edonork deskarga ditzake webgune publikoko PDFak.');
        if ($slots && isset($store->kinds['calendar'])) $help[] = Ui::text('Cambiar el PDF del calendario no modifica las jornadas de la agenda.',
            'Egutegiaren PDFa aldatzeak ez ditu agendako jardunaldiak aldatzen.');
        $html = '<div class="waDocs"><header><div class="webadminHelpHeading"><h1>' . $title . '</h1>'
            . WebAdminContextHelp::steps(Ui::text('Quién puede ver los documentos', 'Nork ikus ditzake dokumentuak'), $help)
            . '</div></header>';
        if (!$view) {
            return (new WebAdminShellRenderer())->render($title, $html . '<p>'
                . Ui::text('La biblioteca no está disponible.', 'Liburutegia ez dago erabilgarri.') . '</p></div>', $shell);
        }
        $records = $collection?->records() ?? [];
        if ($split && $collection && ($school || $general)) {
            $type = $school ? 'timetable' : 'document';
            $records = array_values(array_filter($records, static fn(array $row): bool => $row['type'] === $type));
        }
        if (!$general || count($tabs) > 1) $html .= '<div class="waDocs-bar">';
        if (count($tabs) > 1) {
            $html .= '<nav class="waDocs-tabs" aria-label="' . $title . '">';
            foreach ($tabs as $tab => $text) {
                $html .= '<a href="' . $path . ($split ? '?view=' : '?year=' . $year . '&amp;view=') . $tab . '"'
                    . ($tab === $view ? ' aria-current="page"' : '') . '>' . $text . '</a>';
            }
            $html .= '</nav>';
        }
        if (!$general) {
            $years = array_unique([$year, $current, min($current + 1, 2099), ...$store->years(), ...array_column($records, 'year')]);
            rsort($years, SORT_NUMERIC);
            $html .= '<form method="get" action="' . $path . '" class="waDocs-period">'
                . self::hidden('view', $view) . '<label for="doc-year">' . Ui::text('Curso', 'Ikasturtea') . '</label>'
                . '<input type="number" id="doc-year" name="year" required min="2000" max="2099" list="doc-years" value="' . $year . '">'
                . '<datalist id="doc-years">';
            foreach ($years as $other) $html .= '<option value="' . $other . '">' . $period($other) . '</option>';
            $html .= '</datalist><button class="webadminAction webadminAction--compact">' . Ui::text('Ver', 'Ikusi') . '</button></form>';
        }
        if (!$general || count($tabs) > 1) $html .= '</div>';
        if ($message !== '') $html .= '<p role="' . ($error ? 'alert' : 'status') . '">' . self::escape($message) . '</p>';
        $common = self::hidden('csrf', $csrf);
        $course = Ui::text('Curso ', 'Ikasturtea · ') . $period($year);
        $notice = Ui::text('Estos PDF se pueden consultar sin iniciar sesión.', 'PDF hauek saioa hasi gabe ikus daitezke.');
        if ($slots) {
            $heading = $school ? Ui::text('Documentos públicos', 'Dokumentu publikoak') . ' · ' . $period($year) : $course;
            $html .= '<section class="waDocs-panel"><div class="waDocs-bar"><div><h2>' . $heading . '</h2><p>'
                . $notice . '</p></div></div>' . $this->publicFiles($path, $common . self::hidden('year', (string) $year),
                    $store, $year, $canPublish, $input) . '</section>';
        }
        if ($collection) {
            $heading = match (true) {
                $school => Ui::text('Horarios privados', 'Ordutegi pribatuak') . ' · ' . $period($year),
                $public => Ui::text('Biblioteca pública', 'Liburutegi publikoa'),
                $general => Ui::text('Biblioteca privada', 'Liburutegi pribatua'),
                default => $course,
            };
            $html .= '<section class="waDocs-panel"><div class="waDocs-bar"><div><h2>' . $heading . '</h2><p>'
                . ($public ? $notice : Ui::text('Solo las cuentas autorizadas pueden abrir estos PDF.',
                    'Baimendutako kontuek soilik ireki ditzakete PDF hauek.')) . '</p></div>';
            $mode = $general ? 'document' : ($school ? 'timetable' : null);
            $html .= (new FamilyDocumentView($public, $mode, $public ? [] : $people, $filter))->render($path, $common, $collection, $records,
                $general ? ($civilYear ?? (int) (new DateTimeImmutable('now', new DateTimeZone('Europe/Madrid')))->format('Y')) : $year,
                $page, $canPublish && ($public || !$collection->audience || $canTarget), $public ? [] : $labels, $input) . '</section>';
        }
        return (new WebAdminShellRenderer())->render($title, $html . '</div>', $shell);
    }

    private function publicFiles(string $path, string $fields, SchoolDocumentStore $store, int $year, bool $canPublish, array $input): string
    {
        $html = '';
        foreach ($store->kinds as $kind => $label) {
            $name = Ui::text($label, match ($kind) {
                'calendar' => 'Eskola-egutegia', 'hh' => 'Haur Hezkuntzako ordutegia (HH)', 'lh' => 'Lehen Hezkuntzako ordutegia (LH)'
            });
            $record = $store->read($year, $kind);
            $links = $store->links($year, $kind, $record);
            $html .= '<article class="waDocs-row">' . self::icon() . '<div><h3>' . self::escape($name) . '</h3><p>'
                . ($links ? self::meta($record) : Ui::text('Sin PDF en el panel. Si hay un original en la web, sigue disponible.',
                    'Ez dago PDFrik panelean. Webgunean jatorrizkoa badago, eskuragarri jarraitzen du.'))
                . '</p></div><div class="waDocs-actions">';
            if ($links) {
                $html .= '<a class="webadminAction" target="_blank" rel="noopener noreferrer" href="' . self::escape($links['open']) . '">'
                    . Ui::text('Abrir PDF', 'Ireki PDFa') . '</a><a class="webadminAction" href="' . self::escape($links['download']) . '" download>'
                    . Ui::text('Descargar', 'Deskargatu') . '</a>';
            }
            if ($canPublish) {
                $retry = ($input['kind'] ?? '') === $kind ? ($input['_action'] ?? '') : '';
                $common = $fields . self::hidden('kind', $kind) . self::hidden('version', $record['version']);
                $button = $links ? Ui::text('Sustituir PDF', 'Ordeztu PDFa') : Ui::text('Subir PDF', 'Igo PDFa');
                $html .= self::dialog($button, $name, '<form method="post" class="waDocs-form" action="' . $path
                    . '/save" enctype="multipart/form-data">' . $common . self::upload('pdf-' . $kind)
                    . '<p>' . Ui::text('El archivo será público.', 'Fitxategia publikoa izango da.') . '</p>'
                    . self::submit(Ui::text('Publicar PDF', 'Argitaratu PDFa')) . '</form>', 'primary', $retry === 'save');
                if ($links) $html .= self::withdraw($path . '/remove', $common, $name, true, false, $retry === 'remove');
            }
            $html .= '</div></article>';
        }
        return $html;
    }

    public static function hidden(string $name, string $value): string
    {
        return '<input type="hidden" name="' . $name . '" value="' . self::escape($value) . '">';
    }

    public static function dialog(string $button, string $title, string $html, string $style = 'secondary', bool $open = false): string
    {
        return '<details data-webadmin-dialog' . ($open ? ' open' : '') . '><summary class="webadminAction webadminAction--'
            . $style . '">' . $button . '</summary><div data-webadmin-dialog-body><h2>'
            . self::escape($title) . '</h2>' . $html . '</div></details>';
    }

    public static function icon(): string
    {
        return '<span class="waDocs-icon" aria-hidden="true"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"><path d="M5 3h9l5 5v13H5z M14 3v6h5 M8 13h8m-8 4h6"/></svg></span>';
    }

    public static function meta(array $record): string
    {
        return 'PDF · ' . ceil($record['bytes'] / 1024) . ' KiB · '
            . (new DateTimeImmutable('@' . $record['saved']))->setTimezone(new DateTimeZone('Europe/Madrid'))->format('d/m/Y');
    }

    public static function submit(string $text, string $variant = 'primary'): string
    {
        return '<div class="waDocs-buttons"><button type="submit" class="webadminAction webadminAction--' . $variant . '">'
            . $text . '</button></div>';
    }

    public static function upload(string $id): string
    {
        return '<label>' . Ui::text('Archivo PDF · máximo 5 MiB', 'PDF fitxategia · 5 MiB gehienez')
            . '<input id="' . $id . '" name="pdf" type="file" accept="application/pdf,.pdf" required></label>';
    }

    public static function withdraw(string $action, string $fields, string $name, bool $public, bool $library = false, bool $open = false): string
    {
        $label = Ui::text('Retirar', 'Kendu');
        $warning = match (true) {
            $library => Ui::text('Retirar el PDF de la web pública. El enlace dejará de funcionar.',
                'Kendu PDFa webgune publikotik. Estekak ez du funtzionatuko.'),
            $public => Ui::text('Retirar el PDF del panel y recuperar el original si existe.', 'Kendu PDFa paneletik eta berreskuratu jatorrizkoa, baldin badago.'),
            default => Ui::text('Retirar el PDF de todas las cuentas que tienen acceso.', 'Kendu PDFa sarbidea duten kontu guztiei.'),
        };
        return self::dialog($label, $label . ' · ' . $name, '<form method="post" action="' . $action . '" class="waDocs-form">'
            . $fields . '<label class="waDocs-choice"><input type="checkbox" name="confirm" value="1" required>'
            . $warning . '</label>' . self::submit(Ui::text('Confirmar retirada', 'Berretsi kentzea'), 'danger') . '</form>', 'danger', $open);
    }

    public static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
