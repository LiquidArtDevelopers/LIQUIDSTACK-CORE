<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\SchoolDocuments;

final class FamilyDocumentView
{
    /** No private URL is rendered into the public calendar or replicated in the editor. */
    public function render(string $path, string $csrf, int $year, array $levels, array $records, bool $canPublish): string
    {
        $course = $year . '/' . ($year + 1);
        $html = '<div class="schoolDocs-private"><h2>Área privada de familias · ' . $course . '</h2>'
            . '<p>Todos los documentos de esta sección se comparten con las familias autorizadas. El nivel sirve para ordenarlos. Evita los nombres y los datos personales del alumnado.</p>';
        $common = self::hidden('csrf', $csrf) . self::hidden('year', (string) $year);
        if ($canPublish) {
            $html .= '<form method="post" class="schoolDocs-upload" action="' . $path . '/family-save" enctype="multipart/form-data">'
                . $common . self::hidden('id', 'new') . self::hidden('version', 'initial')
                . '<label>Nivel<select name="level" required><option value="">Elige un nivel</option>';
            foreach ($levels as $level) {
                $html .= '<option value="' . $level . '">' . strtoupper($level) . '</option>';
            }
            $html .= '</select></label><label>Tipo<select name="type"><option value="timetable">Horario</option>'
                . '<option value="document">Otro documento</option></select></label>'
                . '<p>El horario se identifica por el nivel y el curso. Para otros documentos añade un título en al menos un idioma.</p>'
                . '<details><summary>Título de otros documentos</summary>' . self::titles([]) . '</details>'
                . self::upload('Compartir con las familias') . '</form>';
        }
        foreach ($records as $record) {
            if ($record['year'] !== $year) {
                continue;
            }
            $label = $record['type'] === 'timetable' ? 'Horario' : 'Documento · ' . strtoupper($record['level']);
            $html .= '<section><div><p>' . $label . '</p><h3>' . self::escape($record['title']['es']) . '</h3>';
            if ($record['title']['eu'] !== $record['title']['es']) {
                $html .= '<p lang="eu">' . self::escape($record['title']['eu']) . '</p>';
            }
            $html .= '<p>PDF · ' . ceil($record['bytes'] / 1024) . ' KiB</p></div>';
            if ($canPublish) {
                $fields = $common;
                foreach (['id', 'version', 'type', 'level'] as $name) {
                    $fields .= self::hidden($name, $record[$name]);
                }
                $html .= '<form method="post" action="' . $path . '/family-save" enctype="multipart/form-data">' . $fields
                    . ($record['type'] === 'timetable'
                        ? self::hidden('title_eu', '') . self::hidden('title_es', '')
                        : self::titles($record['title']))
                    . self::upload('Sustituir PDF') . '</form>'
                    . '<details><summary>Retirar PDF privado</summary><form method="post" action="' . $path . '/family-remove">'
                    . $fields . '<label><input type="checkbox" name="confirm" value="1" required> Retirar el acceso de todas las familias.</label>'
                    . '<button>Confirmar retirada</button></form></details>';
            }
            $html .= '</section>';
        }
        return $html . '</div>';
    }

    private static function upload(string $button): string
    {
        return '<label>PDF privado · hasta 5 MiB<input name="pdf" type="file" accept="application/pdf,.pdf" required></label>'
            . '<button>' . $button . '</button>';
    }

    private static function titles(array $titles): string
    {
        return '<label>Título en euskera<input name="title_eu" maxlength="120" type="text" value="' . self::escape($titles['eu'] ?? '') . '"></label>'
            . '<label>Título en castellano<input name="title_es" maxlength="120" type="text" value="' . self::escape($titles['es'] ?? '') . '"></label>';
    }

    private static function hidden(string $name, string $value): string
    {
        return '<input type="hidden" name="' . $name . '" value="' . self::escape($value) . '">';
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
