<?php
declare(strict_types=1);

namespace App\Core\WebAdmin\Calendar\Http;

use App\Core\WebAdmin\Calendar\CalendarDayPlan;

/** The published legend and date rules remain readable without the editor script. */
final class CalendarDaysHtmlRenderer
{
    private const SYMBOLS = [
        'circle'=>'Círculo', 'diamond'=>'Rombo', 'triangle'=>'Triángulo', 'star'=>'Estrella',
        'cross'=>'Cruz', 'bridge'=>'Puente', 'bar'=>'Barra', 'bow'=>'Lazo',
    ];
    private const DAYS = [1=>'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];

    public function render(string $base, string $csrf, array $workspace, array $languages): string
    {
        $url = $this->e($base.'/calendar/days');
        $plan = $workspace['plan'];
        $edit = $workspace['can_edit'];
        $scopes = $workspace['scopes'];
        $html = '<div class="calendarAdmin-editorMain" data-calendar-days>'
            . '<div class="calendarAdmin-toolbar"><div><h2>Jornadas · '.$this->e($scopes[$plan['scope']]).'</h2>'
            . '<p class="calendarAdmin-help">Cada agenda tiene su propia leyenda. Los eventos se gestionan por separado.</p></div>';
        if (count($scopes) > 1) {
            $html .= '<form method="get" action="'.$url.'" data-days-scope><label>Agenda<select name="scope">';
            foreach ($scopes as $scope => $label) {
                $html .= '<option value="'.$this->e((string)$scope).'"'.((string)$scope === $plan['scope'] ? ' selected' : '').'>'.$this->e($label).'</option>';
            }
            $html .= '</select></label><button class="webadminAction" type="submit">Abrir</button></form>';
        }
        $html .= '</div>';
        if (!empty($workspace['template']) && $plan['lock_version'] === 0) {
            $html .= '<p class="calendarAdmin-readOnly" data-days-template>Esta plantilla aún no está publicada.'
                . ($edit ? ' Revisa los tipos y las fechas. Al guardar las jornadas se publicarán en esta agenda.' : '').'</p>';
        }
        if (!$edit) {
            $html .= '<p class="calendarAdmin-readOnly">Solo lectura. Para cambiar las jornadas necesitas permisos de edición y publicación.</p>';
        } else {
            $html .= '<p class="calendarAdmin-readOnly" data-days-fallback>Activa JavaScript para editar las jornadas.</p>';
        }
        $types = array_column($plan['types'], null, 'id');
        foreach (['types'=>'Tipos de jornada', 'ranges'=>'Fechas'] as $kind => $heading) {
            $isType = $kind === 'types';
            $html .= '<section class="calendarAdmin-panel" aria-labelledby="calendar-days-'.$kind.'">'
                . '<div class="calendarAdmin-sectionHeading"><div><h2 id="calendar-days-'.$kind.'">'.$heading.'</h2>'
                . '<p class="calendarAdmin-help">'.($isType
                    ? 'Elige un color y un símbolo para cada tipo. Puedes añadir horarios y notas.'
                    : 'Si coinciden varias reglas, se aplica la última de la lista. Ambas fechas están incluidas.').'</p></div>';
            if ($edit) {
                $limit = $isType ? CalendarDayPlan::MAX_TYPES : CalendarDayPlan::MAX_RANGES;
                $html .= '<button type="button" class="webadminAction webadminAction--primary" aria-haspopup="dialog" data-days-add="'.$kind.'" data-max="'.$limit.'" hidden>'
                    . ($isType ? 'Añadir tipo' : 'Añadir fechas').'</button>';
            }
            $html .= '</div><p class="calendarAdmin-help" data-days-empty="'.$kind.'"'.($plan[$kind] ? ' hidden' : '').'>'
                . ($isType ? 'Aún no hay tipos de jornada.' : 'Aún no hay fechas asignadas.').'</p>'
                . '<ol class="calendarAdmin-daysList" data-days-list="'.$kind.'">';
            foreach ($plan[$kind] as $i => $item) {
                $type = $isType ? $item : ($types[$item['type']] ?? null);
                $title = $type ? implode(' · ', array_filter($type['labels'], 'strlen')) : 'Sin color';
                if ($isType) {
                    $detail = implode(' · ', array_map(static fn(array $pair): string => implode('–', $pair), $item['hours']));
                    $detail = implode(' · ', array_filter([$detail, ...array_values($type['notes'])], 'strlen'));
                } else {
                    $from = implode('/', array_reverse(explode('-', $item['start'])));
                    $to = implode('/', array_reverse(explode('-', $item['end'])));
                    $title = ($i+1).'. '.$from.($from === $to ? '' : ' – '.$to).' · '.$title;
                    $detail = $from === $to ? 'Solo este día' : (count($item['weekdays']) === 7 ? 'Todos los días'
                        : implode(' · ', array_map(static fn(int $day): string => self::DAYS[$day], $item['weekdays'])));
                }
                $html .= '<li>'.$this->marker($type).'<div><strong>'.$this->e($title).'</strong><small>'.$this->e($detail).'</small></div></li>';
            }
            $html .= '</ol></section>';
        }
        if ($edit) {
            $html .= '<form method="post" action="'.$url.'" class="calendarAdmin-saveBar" data-days-save hidden>'
                . '<input type="hidden" name="csrf" value="'.$this->e($csrf).'">'
                . '<input type="hidden" name="plan" value="'.$this->e(json_encode($plan, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)).'">'
                . '<div><strong role="status" tabindex="-1">Sin cambios pendientes</strong>'
                . '<p>Se publicarán los cambios en '.$this->e($scopes[$plan['scope']]).'.</p>'
                . '<a target="_blank" rel="noopener" data-days-compare hidden href="'.$url.'?scope='.rawurlencode($plan['scope']).'">Ver la versión actual en otra pestaña</a></div>'
                . '<button type="submit" class="webadminAction webadminAction--primary" disabled>Guardar jornadas</button></form>'
                . $this->dialogs($languages);
        }
        return $html.'</div>';
    }

    private function marker(?array $type): string
    {
        $color = preg_match('/^#[a-f0-9]{6}$/iD', $type['color'] ?? '') ? $type['color'] : 'none';
        return '<svg class="calendarAdmin-dayMark" data-calendar-day-symbol="'.$this->e($type['symbol'] ?? '').'"'
            . ' viewBox="0 0 20 20" aria-hidden="true"><rect width="20" height="20" fill="'.$color.'"/></svg>';
    }

    private function dialogs(array $languages): string
    {
        $html = '<dialog data-days-editor="types" aria-labelledby="days-type-title"><form method="dialog">'
            . '<h2 id="days-type-title">Tipo de jornada</h2><p class="calendarAdmin-help">Escribe el nombre en al menos un idioma.</p>'
            . '<div class="calendarAdmin-editorGrid">';
        foreach ($languages as $locale) {
            $lang = $this->e($locale);
            $html .= '<div class="calendarAdmin-field"><label>Nombre ('.strtoupper($lang).')'
                . '<input name="labels['.$lang.']" data-days-label="'.$lang.'" maxlength="100" lang="'.$lang.'"></label>'
                . '<label>Nota opcional ('.strtoupper($lang).')<input name="notes['.$lang.']" maxlength="300" lang="'.$lang.'"></label></div>';
        }
        $html .= '</div><div class="calendarAdmin-dayStyle"><label>Color<input type="color" name="color" value="#28754f"></label>'
            . '<label>Símbolo<select name="symbol">';
        foreach (self::SYMBOLS as $value => $name) {
            $html .= '<option value="'.$value.'">'.$name.'</option>';
        }
        $html .= '</select></label>'.$this->marker(null).'</div>'
            . '<fieldset><legend>Horario opcional</legend><div data-days-hours></div>'
            . '<button type="button" class="webadminAction webadminAction--compact" data-days-hour-add data-max="'.CalendarDayPlan::MAX_HOURS.'">Añadir franja</button></fieldset>'
            . '<template data-days-hour><div class="calendarAdmin-dayHour"><label>Desde<input type="time" name="from" required></label>'
            . '<label>Hasta<input type="time" name="until" required></label>'
            . '<button class="webadminAction webadminAction--compact" type="button" data-days-hour-remove>Quitar franja</button></div></template>'
            . $this->dialogActions()
            . '<dialog data-days-editor="ranges" aria-labelledby="days-range-title"><form method="dialog">'
            . '<h2 id="days-range-title">Fechas de la jornada</h2>'
            . '<label>Tipo de jornada<select name="type"></select></label>'
            . '<div class="calendarAdmin-editorGrid"><label>Desde<input type="date" name="start" max="9999-12-31" required></label>'
            . '<label>Hasta, incluido<input type="date" name="end" max="9999-12-31"></label></div>'
            . '<p class="calendarAdmin-help">Para un solo día basta con indicar la fecha de inicio.</p>'
            . '<fieldset><legend>Días de la semana</legend><div data-calendar-weekdays>';
        foreach (self::DAYS as $day => $name) {
            $html .= '<label><input type="checkbox" name="weekday" value="'.$day.'" checked>'.$name.'</label>';
        }
        return $html.'</div></fieldset>'.$this->dialogActions();
    }

    private function dialogActions(): string
    {
        return '<p role="alert" tabindex="-1" hidden></p><div class="calendarAdmin-actions">'
            . '<button type="button" class="webadminAction" data-days-remove>Eliminar</button>'
            . '<button type="button" class="webadminAction" data-days-cancel>Cancelar</button>'
            . '<button type="submit" class="webadminAction webadminAction--primary">Aplicar</button></div></form></dialog>';
    }

    private function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
