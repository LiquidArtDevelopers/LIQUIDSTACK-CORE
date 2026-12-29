<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Http;

use App\Core\WebAdmin\Http\WebAdminDashboardCopy as Copy;
use App\Core\WebAdmin\Http\WebAdminUi as Ui;

/** Permission-filtered server-rendered overview. All links work without JavaScript. */
final class WebAdminDashboardHtmlRenderer
{
    /** @param list<\App\Core\WebAdmin\Navigation\WebAdminNavigationItem> $navigation */
    public function render(string $base, array $sections, bool $profileLink, ?string $name, string $zone, array $navigation = []): string
    {
        $html = '<section class="webadminDashboard" aria-labelledby="webadmin-title"><header class="webadminDashboard-header"><div>';
        if ($name !== null && trim($name) !== '') {
            $html .= '<p class="webadminDashboard-greeting">'.Ui::text('Hola, ', 'Kaixo, ').$this->e($name).'</p>';
        }
        $html .= '<h1 id="webadmin-title">'.Ui::text('Resumen', 'Laburpena').'</h1></div>';
        if ($profileLink) {
            $html .= '<a class="webadminAction webadminAction--secondary webadminAction--compact" href="'
                .$this->url($base, '/profile').'">'.$this->icon('profile').Ui::text('Mi perfil', 'Nire profila').'</a>';
        }
        $html .= '</header>';
        $pending = '';
        foreach ($navigation as $item) {
            if ($item->badge === null) continue;
            $pending .= '<div class="webadminDashboard-reminder"><a class="webadminDashboard-review" href="'.$this->url($base, $item->suffix()).'">'
                .'<strong class="webadminShell-badge" aria-hidden="true">'.$item->badge->count.'</strong>'
                .'<strong>'.$this->e($item->label()).'</strong><span>'.$this->e($item->badge->description).'</span>'
                .'<span class="webadminDashboard-open">'.Ui::text('Abrir', 'Ireki').'</span></a>'
                .($item->suffix() === '/schoolpress' ? Copy::help('schoolpress') : '').'</div>';
        }
        $html .= $pending;
        if ($sections === []) {
            if ($pending !== '') return $html.'</section>';
            return $html.'<p>'.Ui::text('Abre el menú para consultar las herramientas disponibles para tu cuenta.',
                'Ireki menua zure kontuan erabil ditzakezun tresnak ikusteko.').'</p></section>';
        }

        $cards = $activity = '';
        $actionStyle = 'primary';
        foreach ($sections as $section) {
            $canCreate = $section['available'] && $section['editable'] && $section['definition']['create_path'] !== null;
            $cards .= $this->card($base, $section, $canCreate ? $actionStyle : null);
            if ($canCreate) {
                $actionStyle = 'secondary';
            }
            if ($section['available']) {
                $activity .= $this->activity($base, $section, $zone);
            }
        }
        $html .= '<div class="webadminDashboard-metrics">'.$cards.'</div>';
        if ($activity !== '') {
            $html .= '<div class="webadminDashboard-panels">'.$activity.'</div>';
        }
        return $html.'</section>';
    }

    private function card(string $base, array $section, ?string $actionStyle): string
    {
        $definition = $section['definition'];
        $id = 'dashboard-'.$definition['id'].'-metric';
        $data = $section['data'];
        $html = '<section class="webadminDashboard-metric" aria-labelledby="'.$id.'">'
            .'<header><span class="webadminDashboard-icon">'.$this->icon($definition['id']).'</span>'
            .'<h2 id="'.$id.'">'.$this->label($definition['label']).'</h2>';
        if (!$section['available']) {
            return $html.'</header><p>'.Ui::text('Resumen no disponible', 'Laburpena ez dago erabilgarri').'</p></section>';
        }

        if ($data['total'] > 0) {
            $html .= '<span class="webadminDashboard-count">'.$this->number((int) $data['total']).'</span>';
        }
        $html .= Copy::help($definition['id']).'</header>';
        if ($data['total'] === 0) {
            $html .= '<p>'.$this->label($definition['empty_label'] ?? 'Aún no hay contenido.').'</p>';
        } elseif ($data['states'] !== []) {
            $html .= '<ul class="webadminDashboard-states">';
            foreach ($data['states'] as $state) {
                if ($state['value'] > 0) {
                    $html .= '<li>'.$this->dot($state['tone']).$this->label($state['label']).' <strong>'
                        .$this->number((int) $state['value']).'</strong></li>';
                }
            }
            $html .= '</ul>';
        }

        $html .= '<div class="webadminDashboard-actions">';
        if ($actionStyle !== null) {
            $html .= '<a '.(($definition['editor_dialog'] ?? false) ? 'data-webadmin-dialog-url ' : '')
                .'class="webadminAction webadminAction--'.$actionStyle.' webadminAction--compact" href="'
                .$this->url($base, $definition['create_path']).'"><span aria-hidden="true">+</span>'
                .$this->label($definition['create_label'] ?? 'Crear contenido').'</a>';
        }
        $html .= '<a class="webadminAction webadminAction--secondary webadminAction--compact" href="'
            .$this->url($base, $definition['path']).'">'
            .$this->label($definition['open_label'] ?? Ui::text('Ver ', 'Ikusi ').$definition['label']).' <span aria-hidden="true">→</span></a>';
        return $html.'</div></section>';
    }

    private function activity(string $base, array $section, string $zone): string
    {
        $data = $section['data'];
        $kind = $section['definition']['id'];
        $id = 'dashboard-'.$kind;
        $html = '';
        if ($data['recent'] !== []) {
            $html .= '<header class="webadminDashboard-heading"><h2 id="'.$id.'-recent">'.$this->label($data['recent_label']).'</h2>'
                .Copy::help($kind.'-recent', $section['editable']).'</header>'
                .'<ul class="webadminDashboard-recent" aria-labelledby="'.$id.'-recent">';
            foreach ($data['recent'] as $item) {
                $row = (($section['definition']['thumbnails'] ?? false) ? $this->thumbnail($base, $kind, $item['thumbnail'] ?? null) : '')
                    .'<span class="webadminDashboard-copy"><span>'.$this->e($item['title']).'</span>'
                    .$this->status($item['status'] ?? '', $item['meta']).'</span>';
                $html .= '<li>'.($section['editable']
                    ? '<a '.(($section['definition']['editor_dialog'] ?? false) ? 'data-webadmin-dialog-url ' : '')
                        .'class="webadminAction webadminAction--secondary webadminAction--compact" href="'
                        .$this->url($base, $item['path']).'">'.$row.'<span aria-hidden="true">→</span></a>'
                    : '<div>'.$row.'</div>').'</li>';
            }
            $html .= '</ul>';
        }
        $chart = $data['chart'] ?? null;
        if ($chart !== null && array_sum(array_column($chart['values'], 'value')) > 0) {
            $bars = $chart['kind'] === 'bars';
            $html .= '<details class="webadminDashboard-breakdown">'
                .'<summary class="webadminAction webadminAction--secondary webadminAction--compact">'
                .$this->label($chart['label']).'</summary>'
                .($bars ? $this->bars($id, $chart['values']) : $this->donut($id, $chart['values']))
                .'<p class="webadminDashboard-note">'.$this->label($data['hint'])
                .($bars ? Ui::text(' Zona horaria ', ' Ordu-eremua ').$this->e($zone).'.' : '').'</p></details>';
        }
        return $html === '' ? '' : '<div class="webadminDashboard-panel">'.$html.'</div>';
    }
    /** A private Media variant only. The adjacent title already names this link. */
    private function thumbnail(string $base, string $kind, ?array $image): string
    {
        $picture = '';
        $asset = $image['asset'] ?? null;
        $width = $image['width'] ?? null;
        if (is_string($asset) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $asset)
            && is_int($width) && $width > 0 && $width <= 2560) {
            $src = $this->url($base, '/media/file?asset='.$asset.'&width='.$width);
            $picture = '<img src="'.$src.'" width="64" height="48" alt="" loading="lazy" decoding="async">';
        }
        return '<span class="webadminDashboard-thumb" aria-hidden="true">'.$this->icon($kind).$picture.'</span>';
    }

    private function status(string $status, string $label): string
    {
        $tone = match ($status) {
            'published', 'active' => 'live',
            'draft', 'cancelled', 'archived', 'inactive' => 'attention',
            default => '',
        };
        $path = $tone === 'live' ? '<path d="m4 12 5 5L20 6"/>'
            : '<path d="M10.3 4a2 2 0 0 1 3.4 0l8 14a2 2 0 0 1-1.7 3H4a2 2 0 0 1-1.7-3Z"/><path d="M12 9v4m0 4h.01"/>';
        $icon = $tone === '' ? '' : '<svg class="webadminDashboard-status--'.$tone.'" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$path.'</svg>';
        return '<small>'.$icon.$this->label($label).'</small>';
    }

    private function bars(string $id, array $values): string
    {
        $max = max([1,...array_column($values,'value')]); $svg = ''; $labels = ''; $description = [];
        foreach ($values as $i=>$value) {
            $value['label'] = Copy::month($value['label']);
            $value['full'] = Copy::month($value['full']);
            $height = round((int)$value['value']/$max*100,2); $x = 24+$i*66;
            $svg .= '<rect class="webadminDashboard-chartTrack" x="'.$x.'" y="20" width="34" height="100" rx="6"/><rect class="webadminDashboard-chartBar" x="'.$x.'" y="'.(120-$height).'" width="34" height="'.$height.'" rx="6"/><text x="'.($x+17).'" y="'.max(13,112-$height).'" text-anchor="middle">'.(int)$value['value'].'</text><text class="webadminDashboard-chartLabel" x="'.($x+17).'" y="144" text-anchor="middle">'.$this->e($value['label']).'</text>';
            $description[] = $value['full'].': '.(int)$value['value'];
            $labels .= '<li><span>'.$this->e($value['full']).'</span><strong>'.(int)$value['value'].'</strong></li>';
        }
        return '<figure class="webadminDashboard-chart"><svg viewBox="0 0 430 155" role="img" aria-labelledby="'.$id.'-description"><title id="'.$id.'-description">'.$this->e(implode('; ',$description)).'</title>'.$svg.'</svg><figcaption><details class="webadminDashboard-data">'
            .'<summary class="webadminAction webadminAction--secondary webadminAction--compact">'.Ui::text('Ver los datos del gráfico', 'Ikusi grafikoaren datuak').'</summary>'
            .'<ul>'.$labels.'</ul></details></figcaption></figure>';
    }
    private function donut(string $id, array $values): string
    {
        $total = array_sum(array_column($values,'value')); $offset = 0; $circles = ''; $legend = '';
        foreach ($values as $value) {
            $length = $total>0 ? round((int)$value['value']/$total*263.894,3) : 0;
            if ($length>0) $circles .= '<circle class="webadminDashboard-ring webadminDashboard-ring--'.$this->tone($value['tone']).'" cx="60" cy="60" r="42" fill="none" stroke-width="13" stroke-dasharray="'.$length.' '.(263.894-$length).'" stroke-dashoffset="'.(-$offset).'" transform="rotate(-90 60 60)"/>';
            $offset += $length;
            $legend .= '<li><span>'.$this->dot($value['tone']).$this->label($value['label']).'</span><strong>'.(int)$value['value'].'</strong></li>';
        }
        $description = Ui::text('Distribución de '.$total.' eventos. Los valores se detallan en la leyenda.',
            $total.' ekitaldiren banaketa. Balioak legendan ikus ditzakezu.');
        return '<figure class="webadminDashboard-donut"><svg viewBox="0 0 120 120" role="img" aria-labelledby="'.$id.'-ring-description"><title id="'.$id.'-ring-description">'.$description.'</title><circle class="webadminDashboard-chartTrack" cx="60" cy="60" r="42" fill="none" stroke-width="13"/>'.$circles.'<text x="60" y="61" text-anchor="middle" class="webadminDashboard-ringTotal">'.$total.'</text><text x="60" y="76" text-anchor="middle" class="webadminDashboard-chartLabel">'.Ui::text('eventos','ekitaldi').'</text></svg><figcaption><ul class="webadminDashboard-stateList">'.$legend.'</ul></figcaption></figure>';
    }
    private function icon(string $kind): string
    {
        $path = match ($kind) {
            'profile' => '<circle cx="12" cy="8" r="4"/><path d="M4 21v-2a5 5 0 0 1 5-5h6a5 5 0 0 1 5 5v2"/>',
            'products' => '<path d="M12 2 3 7v10l9 5 9-5V7l-9-5ZM3 7l9 5 9-5m-9 5v10M7.5 4.5l9 5"/>',
            'inquiries' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
            'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 11h18M8 15h2m4 0h2"/>',
            default => '<path d="M14 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-9M16 3l5 5M16 3v5h5M7 13h10M7 17h6"/>',
        };
        return '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$path.'</svg>';
    }
    private function tone(string $tone): string { return in_array($tone,['blue','muted','amber','slate'],true)?$tone:'muted'; }
    private function dot(string $tone): string { return '<span class="webadminDashboard-dot webadminDashboard-dot--'.$this->tone($tone).'" aria-hidden="true"></span>'; }
    private function number(int $number): string { return number_format(max(0,$number),0,',','.'); }
    private function label(string $label): string { return $this->e(Copy::label($label)); }
    private function e(string $value): string { return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
    private function url(string $base,string $suffix): string
    {
        // Only provider-owned internal suffixes are accepted; content titles never become URLs.
        if (!preg_match('#^/[a-z0-9/_-]+(?:\?[A-Za-z0-9_%=&.-]+)?$#D',$suffix)) return $this->e(rtrim($base,'/'));
        return $this->e(rtrim($base,'/').$suffix);
    }
}
