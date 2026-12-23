<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Forms\Http;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;

final class FormsHtmlRenderer
{
    public function __construct(private readonly WebAdminShellRenderer $shell=new WebAdminShellRenderer()) {}
    public function index(string $base,string $csrf,array $records,bool $manage,WebAdminShellContext $shell): string
    {
        $h='<section class="formsAdmin"><header><h1>Formularios</h1><p>Un formulario, una fuente de contenido. Los borradores no cambian la web hasta que los publiques.</p></header>';
        if($manage)$h.='<p><a class="webadminAction webadminAction--primary" href="'.$this->e($base.'/forms/new').'">Crear formulario</a></p>';
        $h.='<div class="formsAdmin-table" role="region" aria-label="Lista de formularios" tabindex="0"><table><thead><tr><th scope="col">Formulario</th><th scope="col">Propietario</th><th scope="col">Publicación</th><th scope="col">Acciones</th></tr></thead><tbody>';
        foreach($records as $r){$d=$r['draft'];$c=$d['copy']['es']??reset($d['copy']);$h.='<tr><td>'.$this->e($c['title']??$r['key']).'<br><code>'.$this->e($r['key']).'</code></td><td>'.($r['owner']==='code'?'Archivo del proyecto':'Administración').'</td><td>'.($r['owner']==='code'?'Versión del archivo':($r['published']===null?'Sin publicar':'Versión '.$r['published_revision'].($r['dirty']?' · borrador pendiente':''))).'</td><td><a href="'.$this->e($base.'/forms/edit?'.http_build_query(['key'=>$r['key']])).'">Abrir</a> · <a href="'.$this->e($base.'/forms/export?'.http_build_query(['key'=>$r['key']])).'">Exportar</a></td></tr>';}
        if($records===[])$h.='<tr><td colspan="4">Todavía no hay formularios.</td></tr>';
        return $this->shell->render('Formularios',$h.'</tbody></table></div></section>',$shell);
    }
    public function editor(string $base,string $csrf,?array $record,array $locales,array $actions,bool $manage,bool $publish,array $history,WebAdminShellContext $shell): string
    {
        $code=($record['owner']??null)==='code';$h='<section class="formsAdmin"><header><h1>'.($record===null?'Crear formulario':'Formulario: '.$this->e($record['key'])).'</h1><p><a href="'.$this->e($base.'/forms').'">Volver a formularios</a></p></header>';
        if($code){$h.='<div class="formsAdmin-notice"><p>Este formulario se configura desde un archivo del proyecto. Sus campos y reglas se consultan aquí. La edición en línea de textos conserva el archivo como fuente.</p>';
            if($manage&&$publish)$h.='<form method="post" action="'.$this->e($base.'/forms/adopt').'">'.$this->hidden('csrf',$csrf).$this->hidden('key',$record['key']).$this->hidden('expected_hash',$record['fingerprint']).'<label><input type="checkbox" name="confirm" value="adopt" required> Trasladar explícitamente la gestión a Administración. El archivo dejará de ser la fuente de este formulario.</label><button type="submit">Adoptar manteniendo el contenido publicado</button></form>';
            $h.='</div>';}
        $h.='<form method="post" action="'.$this->e($base.'/forms/save').'" data-forms-editor data-base="'.$this->e($base.'/forms').'" data-readonly="'.(!$manage||$code?'1':'0').'" data-can-publish="'.($publish?'1':'0').'">'.$this->hidden('csrf',$csrf).$this->hidden('key',$record['key']??'').$this->hidden('lock_version',$record['lock_version']??0).$this->hidden('definition',json_encode($record['draft']??null,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)).$this->hidden('locales',json_encode($locales,JSON_THROW_ON_ERROR)).$this->hidden('actions',json_encode($actions,JSON_THROW_ON_ERROR));
        $h.='<noscript><p>El constructor necesita JavaScript. Los formularios públicos siguen funcionando con su contenido inicial sin JavaScript.</p></noscript><p role="status" aria-live="polite" data-forms-status></p><div data-forms-workspace></div>';
        if($manage&&!$code)$h.='<div class="formsAdmin-sticky"><button type="submit" data-forms-save>Guardar borrador</button>'.($publish?'<button type="button" data-forms-publish'.($record===null?' disabled':'').'>Publicar borrador guardado</button>':'').'<span data-forms-save-state>'.($record===null?'Aún no guardado':($record['dirty']?'Borrador pendiente de publicación':'Sin cambios pendientes')).'</span></div>';
        $h.='</form><section class="formsAdmin-preview"><h2>Simulador</h2><p>Comprueba reglas con fechas de referencia y datos ficticios. No envía solicitudes ni correos.</p><div data-forms-simulator></div></section>';
        $h.='<section data-forms-history><h2>Versiones publicadas</h2><ol>';foreach($history as $revision)$h.='<li>Versión '.(int)$revision['revision'].' · '.$this->e($revision['published_at']).' · <a href="'.$this->e($base.'/forms/export?'.http_build_query(['key'=>$record['key'],'revision'=>$revision['revision']])).'">Descargar esta versión</a></li>';$h.='</ol></section>';
        return $this->shell->render('Editor de formularios',$h.'</section>',$shell);
    }
    private function hidden(string $name,mixed $value): string { return '<input type="hidden" name="'.$this->e($name).'" value="'.$this->e((string)$value).'">'; }
    private function e(string $value): string { return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
}
