<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Forms\Http;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;

final class FormsHtmlRenderer
{
    public function __construct(private readonly WebAdminShellRenderer $shell=new WebAdminShellRenderer()) {}

    public function index(string $base, string $csrf, array $records, bool $manage, WebAdminShellContext $shell, bool $hasActions = true): string
    {
        $create = $manage && $hasActions
            ? '<a class="webadminAction webadminAction--primary" data-webadmin-dialog-url href="' . $this->e($base . '/forms/new')
                . '"><span aria-hidden="true">+</span>Crear formulario</a>'
            : '';
        $html = '<section class="formsAdmin formsAdmin-index" aria-labelledby="forms-title">'
            . '<header><h1 id="forms-title">Formularios</h1>';
        if ($records === []) {
            $html .= '</header><p>Todavía no hay formularios.</p>';
            if ($create !== '') {
                $html .= '<p>Crea un borrador con campos, textos y reglas. Para mostrarlo en la web hay que publicarlo y vincularlo a una página.</p>' . $create;
            }
        } else {
            $html .= $create . '</header>';
        }
        if ($manage && !$hasActions) {
            $html .= '<p>Para crear formularios aquí falta configurar una acción de envío.</p>'
                . '<details data-webadmin-dialog><summary class="webadminAction">Cómo activar el alta</summary>'
                . '<div data-webadmin-dialog-body><h2>Cómo activar el alta de formularios</h2>'
                . '<p>El equipo técnico debe indicar qué hará la web al recibir los datos, por ejemplo, enviar un correo.</p>'
                . '<p>Una vez configurada la acción, podrás crear un borrador con los campos y las reglas de cada formulario.</p>'
                . '<p>Los formularios propios de la web pueden funcionar de forma independiente.</p></div></details>';
        }
        if ($records !== []) {
            $html .= '<ul class="formsAdmin-list" role="list" aria-label="Lista de formularios">';
            foreach ($records as $record) {
                $html .= $this->listingItem($base, $record);
            }
            $html .= '</ul>';
        }

        return $this->shell->render('Formularios', $html . '</section>', $shell);
    }

    private function listingItem(string $base, array $record): string
    {
        $copy = $record['draft']['copy'] ?? [];
        $localized = $copy['es'] ?? reset($copy);
        $key = $record['key'];
        $title = $this->e($localized['title'] ?? $key);
        $file = $record['owner'] === 'code';
        $publication = $file ? 'Versión del archivo' : 'Sin publicar';
        if (!$file && $record['published'] !== null) {
            $publication = 'Versión ' . (int) $record['published_revision']
                . ($record['dirty'] ? ' · borrador pendiente' : '');
        }
        $query = '?' . http_build_query(['key' => $key]);
        return '<li><div><h2>' . $title . '</h2><code>' . $this->e($key) . '</code></div>'
            . '<dl><div><dt>Propietario</dt><dd>' . ($file ? 'Archivo del proyecto' : 'Administración') . '</dd></div>'
            . '<div><dt>Publicación</dt><dd>' . $publication . '</dd></div></dl>'
            . '<div class="formsAdmin-listActions"><a class="webadminAction webadminAction--compact" href="'
            . $this->e($base . '/forms/edit' . $query) . '" aria-label="Abrir ' . $title . '">Abrir</a>'
            . '<a class="webadminAction webadminAction--compact" href="'
            . $this->e($base . '/forms/export' . $query) . '" aria-label="Exportar ' . $title . '">Exportar</a></div></li>';
    }

    public function editor(string $base,string $csrf,?array $record,array $locales,array $actions,bool $manage,bool $publish,array $history,WebAdminShellContext $shell): string
    {
        $code = ($record['owner'] ?? null) === 'code';
        $h = '<section class="formsAdmin formsAdmin-editor"' . ($record === null ? ' data-webadmin-dialog-content' : '') . '>'
            . '<header class="formsAdmin-editorHeader"><h1>'
            . ($record === null ? 'Crear formulario' : 'Formulario ' . $this->e($record['key']))
            . '</h1><a class="webadminAction webadminAction--compact" data-webadmin-return href="'
            . $this->e($base . '/forms') . '">Volver a formularios</a></header>';
        if ($code) {
            $h .= '<div class="formsAdmin-notice"><p>Los campos y las reglas de este formulario se gestionan desde un archivo del proyecto. Aquí puedes consultarlos.</p>';
            if ($manage && $publish) {
                $h .= '<details data-webadmin-dialog><summary class="webadminAction">Gestionar desde el panel</summary>'
                    . '<div data-webadmin-dialog-body><h2>Gestionar desde el panel</h2>'
                    . '<form method="post" action="' . $this->e($base . '/forms/adopt') . '">'
                    . $this->hidden('csrf', $csrf) . $this->hidden('key', $record['key'])
                    . $this->hidden('expected_hash', $record['fingerprint'])
                    . '<label><input type="checkbox" name="confirm" value="adopt" required> Trasladar explícitamente la gestión a Administración. El archivo dejará de ser la fuente de este formulario.</label>'
                    . '<button type="submit">Adoptar manteniendo el contenido publicado</button></form></div></details>';
            }
            $h .= '</div>';
        }
        $h.='<form method="post" action="'.$this->e($base.'/forms/save').'" data-forms-editor data-base="'.$this->e($base.'/forms').'" data-readonly="'.(!$manage||$code?'1':'0').'" data-can-publish="'.($publish?'1':'0').'">'.$this->hidden('csrf',$csrf).$this->hidden('key',$record['key']??'').$this->hidden('lock_version',$record['lock_version']??0).$this->hidden('definition',json_encode($record['draft']??null,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)).$this->hidden('locales',json_encode($locales,JSON_THROW_ON_ERROR)).$this->hidden('actions',json_encode($actions,JSON_THROW_ON_ERROR));
        $h.='<noscript><p>El constructor necesita JavaScript. Los formularios públicos siguen funcionando con su contenido inicial sin JavaScript.</p></noscript><p role="status" aria-live="polite" data-forms-status></p><div data-forms-workspace></div>';
        $initial = $record === null ? ' hidden' : '';
        if ($manage && !$code) {
            $h .= '<div class="formsAdmin-sticky"' . $initial . '><button class="webadminAction webadminAction--primary" type="submit" data-forms-save>Guardar borrador</button>'
                . ($publish ? '<button type="button" data-forms-publish' . ($record === null ? ' disabled' : '') . '>Publicar borrador guardado</button>' : '')
                . '<span data-forms-save-state>' . ($record === null ? 'Aún no guardado'
                    : ($record['dirty'] ? 'Borrador pendiente de publicación' : 'Sin cambios pendientes')) . '</span></div>';
        }
        $h .= '</form><section class="formsAdmin-preview"' . $initial . '><h2>Simulador</h2>'
            . '<p>Prueba las reglas con datos ficticios. El simulador no envía solicitudes ni correos.</p><div data-forms-simulator></div></section>';
        $h .= '<section data-forms-history' . ($history === [] ? ' hidden' : '') . '><h2>Versiones publicadas</h2><ol>';
        foreach ($history as $revision) {
            $number = (int) $revision['revision'];
            $query = http_build_query(['key' => $record['key'], 'revision' => $number]);
            $h .= '<li><span>Versión ' . $number . ' · ' . $this->e($revision['published_at']) . '</span>'
                . '<a class="webadminAction webadminAction--compact" href="' . $this->e($base . '/forms/export?' . $query)
                . '" aria-label="Descargar versión ' . $number . '">Descargar</a></li>';
        }
        $h .= '</ol></section>';
        return $this->shell->render('Editor de formularios',$h.'</section>',$shell);
    }
    private function hidden(string $name,mixed $value): string { return '<input type="hidden" name="'.$this->e($name).'" value="'.$this->e((string)$value).'">'; }
    private function e(string $value): string { return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
}
