<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Http;

/** Read-only overview. Charts also have visible values and accessible labels. */
final class WebAdminDashboardHtmlRenderer
{
    public function render(string $base, array $sections, bool $profileLink, ?string $name, string $zone): string
    {
        $actions = ''; $cards = ''; $panels = '';
        foreach ($sections as $section) {
            $d = $section['definition']; $data = $section['data'];
            $id = 'dashboard-'.$d['id']; $manage = $this->url($base, $d['path']);
            if ($section['editable'] && $d['create_path'] !== null) {
                $label = $d['id'] === 'blog' ? 'Nueva noticia' : ($d['id'] === 'calendar' ? 'Nuevo evento' : 'Crear contenido');
                $actions .= '<a class="webadminDashboard-action" href="'.$this->url($base,$d['create_path']).'">'.$this->icon($d['id']).'<span>'.$this->e($label).'</span><span aria-hidden="true">+</span></a>';
            }
            $cards .= '<article class="webadminDashboard-metric" aria-labelledby="'.$id.'-metric"><div class="webadminDashboard-metricTop"><span class="webadminDashboard-icon" aria-hidden="true">'.$this->icon($d['id']).'</span><a href="'.$manage.'" aria-label="Gestionar '.$this->e($d['label']).'">Ver todo <span aria-hidden="true">↗</span></a></div>'
                .'<h2 id="'.$id.'-metric">'.$this->e($d['label']).'</h2>';
            if (!$section['available']) {
                $cards .= '<p class="webadminDashboard-unavailable">Resumen no disponible</p><p>Puedes abrir la gestión e intentarlo de nuevo más tarde.</p></article>';
                continue;
            }
            $cards .= '<p class="webadminDashboard-number">'.$this->number((int)$data['total']).'<span>'.$this->e($data['unit']).'</span></p><ul class="webadminDashboard-stateList">';
            foreach ($data['states'] as $state) $cards .= '<li><span>'.$this->dot($state['tone']).$this->e($state['label']).'</span><strong>'.$this->number((int)$state['value']).'</strong></li>';
            $cards .= '</ul></article>';
            $panels .= '<div class="webadminDashboard-module"><section class="webadminDashboard-panel" aria-labelledby="'.$id.'-chart"><header><div><p class="webadminDashboard-eyebrow">'.$this->e($d['label']).'</p><h2 id="'.$id.'-chart">'.$this->e($data['chart']['label']).'</h2></div></header>'
                .($data['chart']['kind'] === 'bars' ? $this->bars($id,$data['chart']['values']) : $this->donut($id,$data['chart']['values']))
                .'<p class="webadminDashboard-note">'.$this->e($data['hint']).'</p></section>';
            $panels .= '<section class="webadminDashboard-panel" aria-labelledby="'.$id.'-recent"><header><h2 id="'.$id.'-recent">'.$this->e($data['recent_label']).'</h2><a href="'.$manage.'">Ver todo <span aria-hidden="true">→</span></a></header>';
            if ($data['recent'] === []) $panels .= '<div class="webadminDashboard-empty"><p>Aún no hay contenido en esta sección.</p><p>Cuando lo añadas, aparecerá aquí para que puedas retomarlo.</p></div>';
            else {
                $panels .= '<ul class="webadminDashboard-recent">';
                foreach ($data['recent'] as $item) $panels .= '<li><a href="'.($section['editable']?$this->url($base,$item['path']):$manage).'"><span>'.$this->e($item['title']).'</span><small>'.$this->e($item['meta']).'</small><span aria-hidden="true">↗</span></a></li>';
                $panels .= '</ul>';
            }
            $panels .= '</section></div>';
        }
        $greeting = $name === null || trim($name) === '' ? 'Tu espacio de gestión' : 'Hola, '.$name;
        $html = '<div class="webadminDashboard"><header class="webadminDashboard-header"><div><p class="webadminDashboard-eyebrow">'.$this->e($greeting).'</p><h1 id="webadmin-title">Vista general</h1><p>Tu contenido, tus próximas tareas y los accesos que necesitas para mantener la web al día.</p></div>'
            .($profileLink?'<a class="webadminDashboard-profile" href="'.$this->url($base,'/profile').'">Mi perfil <span aria-hidden="true">↗</span></a>':'').'</header>';
        if ($actions !== '') $html .= '<nav class="webadminDashboard-actions" aria-label="Crear contenido">'.$actions.'</nav>';
        if ($cards !== '') $html .= '<div class="webadminDashboard-metrics">'.$cards.'</div><div class="webadminDashboard-panels">'.$panels.'</div>';
        else $html .= '<section class="webadminDashboard-panel"><h2>Todo preparado para empezar</h2><p>Utiliza el menú para acceder a las herramientas disponibles con tu cuenta.</p></section>';
        return $html.'<p class="webadminDashboard-footer" id="webadmin-dashboard-description">La sesión segura está activa. Resumen de contenido actual · zona horaria '.$this->e($zone).'.</p></div>';
    }
    private function bars(string $id, array $values): string
    {
        $max = max([1,...array_column($values,'value')]); $svg = ''; $labels = ''; $description = [];
        foreach ($values as $i=>$value) {
            $height = round((int)$value['value']/$max*100,2); $x = 24+$i*66;
            $svg .= '<rect class="webadminDashboard-chartTrack" x="'.$x.'" y="20" width="34" height="100" rx="6"/><rect class="webadminDashboard-chartBar" x="'.$x.'" y="'.(120-$height).'" width="34" height="'.$height.'" rx="6"/><text x="'.($x+17).'" y="'.max(13,112-$height).'" text-anchor="middle">'.(int)$value['value'].'</text><text class="webadminDashboard-chartLabel" x="'.($x+17).'" y="144" text-anchor="middle">'.$this->e($value['label']).'</text>';
            $description[] = $value['full'].': '.(int)$value['value'];
            $labels .= '<li><span>'.$this->e($value['full']).'</span><strong>'.(int)$value['value'].'</strong></li>';
        }
        return '<figure class="webadminDashboard-chart"><svg viewBox="0 0 430 155" role="img" aria-labelledby="'.$id.'-description"><title id="'.$id.'-description">'.$this->e(implode('; ',$description)).'</title>'.$svg.'</svg><figcaption><details class="webadminDashboard-data"><summary>Ver los datos del gráfico</summary><ul>'.$labels.'</ul></details></figcaption></figure>';
    }
    private function donut(string $id, array $values): string
    {
        $total = array_sum(array_column($values,'value')); $offset = 0; $circles = ''; $legend = '';
        foreach ($values as $value) {
            $length = $total>0 ? round((int)$value['value']/$total*263.894,3) : 0;
            if ($length>0) $circles .= '<circle class="webadminDashboard-ring webadminDashboard-ring--'.$this->tone($value['tone']).'" cx="60" cy="60" r="42" fill="none" stroke-width="13" stroke-dasharray="'.$length.' '.(263.894-$length).'" stroke-dashoffset="'.(-$offset).'" transform="rotate(-90 60 60)"/>';
            $offset += $length;
            $legend .= '<li><span>'.$this->dot($value['tone']).$this->e($value['label']).'</span><strong>'.(int)$value['value'].'</strong></li>';
        }
        return '<figure class="webadminDashboard-donut"><svg viewBox="0 0 120 120" role="img" aria-labelledby="'.$id.'-ring-description"><title id="'.$id.'-ring-description">Distribución de '.$total.' eventos. Los valores se detallan en la leyenda.</title><circle class="webadminDashboard-chartTrack" cx="60" cy="60" r="42" fill="none" stroke-width="13"/>'.$circles.'<text x="60" y="61" text-anchor="middle" class="webadminDashboard-ringTotal">'.$total.'</text><text x="60" y="76" text-anchor="middle" class="webadminDashboard-chartLabel">eventos</text></svg><figcaption><ul class="webadminDashboard-stateList">'.$legend.'</ul></figcaption></figure>';
    }
    private function icon(string $kind): string
    {
        $path = $kind==='calendar' ? '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 11h18M8 15h2m4 0h2"/>' : '<path d="M14 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-9M16 3l5 5M16 3v5h5M7 13h10M7 17h6"/>';
        return '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$path.'</svg>';
    }
    private function tone(string $tone): string { return in_array($tone,['blue','muted','amber','slate'],true)?$tone:'muted'; }
    private function dot(string $tone): string { return '<span class="webadminDashboard-dot webadminDashboard-dot--'.$this->tone($tone).'" aria-hidden="true"></span>'; }
    private function number(int $number): string { return number_format(max(0,$number),0,',','.'); }
    private function e(string $value): string { return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
    private function url(string $base,string $suffix): string
    {
        // Only provider-owned internal suffixes are accepted; content titles never become URLs.
        if (!preg_match('#^/[a-z0-9/_-]+(?:\?[A-Za-z0-9_%=&.-]+)?$#D',$suffix)) return $this->e(rtrim($base,'/'));
        return $this->e(rtrim($base,'/').$suffix);
    }
}
