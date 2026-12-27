<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\SchoolDocuments;

use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;
use DateTimeImmutable;
use DateTimeZone;

final class SchoolDocumentView
{
    public function render(WebAdminShellContext $shell, SchoolDocumentStore $store, string $csrf, int $year,
        int $current, bool $canPublish, string $message, bool $error, ?FamilyDocumentStore $families = null): string
    {
        $path = self::escape($shell->basePath() . '/school-documents');
        $course = $year . '/' . ($year + 1);
        $html = '<div class="schoolDocs"><header><p>Calendario</p><h1>Documentos escolares</h1>'
            . '<p>Elige el año en que empieza el curso. Los documentos de otros cursos se conservan.</p></header>'
            . '<div class="schoolDocs-courses"><form action="' . $path . '" method="get">'
            . '<label for="school-doc-year">Año de inicio</label><input id="school-doc-year" type="number" min="2000" max="2099" name="year" required value="' . $year . '">'
            . '<button>Ver curso</button></form>';
        $private = $families?->records() ?? [];
        $years = array_unique([$current, $current + 1, ...$store->years(), ...array_column($private, 'year')]);
        foreach ($years as $other) {
            if ($other !== $year) {
                $html .= '<a href="' . $path . '?year=' . $other . '">' . $other . '/' . ($other + 1) . '</a>';
            }
        }
        $html .= '</div><h2>Curso ' . $course . '</h2>';
        if ($message !== '') {
            $html .= '<p role="' . ($error ? 'alert' : 'status') . '">' . self::escape($message) . '</p>';
        }
        if ($families) {
            $html .= '<h2>Web pública</h2>';
        }
        $html .= $canPublish
            ? '<p>Publica un PDF de hasta 5 MiB por apartado. Comprueba el curso y los datos antes de publicar. Las fechas de la agenda se actualizan por separado.</p>'
            : '<p>Puedes consultar los documentos. Para publicarlos necesitas permisos de edición y publicación del calendario y de subida de medios.</p>';
        foreach ($store->kinds as $kind => $label) {
            $record = $store->read($year, $kind);
            $links = $store->links($year, $kind, $record);
            $html .= '<section aria-labelledby="school-doc-' . $kind . '"><div><h3 id="school-doc-' . $kind . '">' . $label . '</h3>';
            if ($links) {
                $date = (new DateTimeImmutable('@' . $record['saved']))->setTimezone(new DateTimeZone('Europe/Madrid'));
                $html .= '<p>Publicado el ' . $date->format('d/m/Y H:i') . ' · ' . ceil($links['bytes'] / 1024) . ' KiB</p>'
                    . '<p class="schoolDocs-links"><a target="_blank" rel="noopener noreferrer" href="' . $links['open'] . '">Abrir PDF ↗</a>'
                    . '<a href="' . $links['download'] . '" download>Descargar PDF</a></p>';
            } else {
                $html .= '<p>Sin PDF subido desde el panel. Se mantiene la edición original de la web si existe.</p>';
            }
            $html .= '</div>';
            if ($canPublish) {
                $fields = '<input type="hidden" name="csrf" value="' . self::escape($csrf) . '">'
                    . '<input type="hidden" name="year" value="' . $year . '"><input type="hidden" name="kind" value="' . $kind . '">'
                    . '<input type="hidden" name="version" value="' . self::escape($record['version']) . '">';
                $html .= '<form method="post" action="' . $path . '/save" enctype="multipart/form-data">' . $fields
                    . '<label for="pdf-' . $kind . '">PDF de ' . $label . ' · ' . $course . '</label>'
                    . '<input id="pdf-' . $kind . '" type="file" name="pdf" accept="application/pdf,.pdf" required>'
                    . '<button>' . ($links ? 'Sustituir y publicar' : 'Publicar PDF') . '</button></form>';
                if ($links) {
                    $html .= '<details><summary>Retirar este PDF</summary><form method="post" action="' . $path . '/remove">' . $fields
                        . '<label><input type="checkbox" name="confirm" value="1" required> Retirar el PDF del panel y recuperar el original si existe.</label>'
                        . '<button>Confirmar retirada</button></form></details>';
                }
            }
            $html .= '</section>';
        }
        if ($families) {
            $html .= (new FamilyDocumentView())->render($path, $csrf, $year, $families->levels, $private, $canPublish);
        }
        return (new WebAdminShellRenderer())->render('Documentos escolares', $html . '</div>', $shell);
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
