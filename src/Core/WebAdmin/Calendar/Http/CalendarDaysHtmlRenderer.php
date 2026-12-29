<?php
declare(strict_types=1);

namespace App\Core\WebAdmin\Calendar\Http;

use App\Core\WebAdmin\Http\WebAdminUi;

use App\Core\WebAdmin\Calendar\CalendarDayPlan;

/** The published legend and date rules remain readable without the editor script. */
final class CalendarDaysHtmlRenderer
{
    private static function symbols(): array
    {
        return [
        'circle'=>WebAdminUi::text('Círculo', 'Zirkulua'), 'diamond'=>WebAdminUi::text('Rombo', 'Erronboa'), 'triangle'=>WebAdminUi::text('Triángulo', 'Triangelua'), 'star'=>WebAdminUi::text('Estrella', 'Izarra'),
        'cross'=>WebAdminUi::text('Cruz', 'Gurutzea'), 'bridge'=>WebAdminUi::text('Puente', 'Zubia'), 'bar'=>'Barra', 'bow'=>WebAdminUi::text('Lazo', 'Begizta'),
    ];
    }
    private static function days(): array
    {
        return [1=>WebAdminUi::text('Lun', 'Al.'), WebAdminUi::text('Mar', 'Ar.'), WebAdminUi::text('Mié', 'Az.'), WebAdminUi::text('Jue', 'Og.'), WebAdminUi::text('Vie', 'Or.'), WebAdminUi::text('Sáb', 'Lr.'), WebAdminUi::text('Dom', 'Ig.')];
    }

    public function render(string $base, string $csrf, array $workspace, array $languages): string
    {
        $url = $this->e($base.'/calendar/days');
        $plan = $workspace['plan'];
        $edit = $workspace['can_edit'];
        $scopes = $workspace['scopes'];
        // Only the standard agenda is interface copy. Collection titles belong to the site.
        if (($scopes[''] ?? null) === 'Agenda general') {
            $scopes[''] = WebAdminUi::text('Agenda general', 'Agenda orokorra');
        }
        $html = '<div class="calendarAdmin-editorMain" data-calendar-days>'
            . '<div class="calendarAdmin-toolbar"><div><h2>' . WebAdminUi::text('Jornadas · ', 'Jardunaldiak · ').$this->e($scopes[$plan['scope']]).'</h2>'
            . '<p class="calendarAdmin-help">' . WebAdminUi::text('Cada agenda tiene su propia leyenda. Los eventos se gestionan por separado.', 'Agenda bakoitzak bere legenda du. Ekitaldiak bereiz kudeatzen dira.') . '</p></div>';
        if (count($scopes) > 1) {
            $html .= '<form method="get" action="'.$url.'" data-days-scope><label>Agenda<select name="scope">';
            foreach ($scopes as $scope => $label) {
                $html .= '<option value="'.$this->e((string)$scope).'"'.((string)$scope === $plan['scope'] ? ' selected' : '').'>'.$this->e($label).'</option>';
            }
            $html .= '</select></label><button class="webadminAction" type="submit">' . WebAdminUi::text('Abrir', 'Ireki') . '</button></form>';
        }
        $html .= '</div>';
        if (!empty($workspace['template']) && $plan['lock_version'] === 0) {
            $html .= '<p class="calendarAdmin-readOnly" data-days-template>' . WebAdminUi::text('Esta plantilla aún no está publicada.', 'Txantiloi hau oraindik ez da argitaratu.')
                . ($edit ? WebAdminUi::text(' Revisa los tipos y las fechas. Al guardar las jornadas se publicarán en esta agenda.', ' Berrikusi motak eta datak. Jardunaldiak gordetzean agenda honetan argitaratuko dira.') : '').'</p>';
        }
        if (!$edit) {
            $html .= '<p class="calendarAdmin-readOnly">' . WebAdminUi::text('Solo lectura. Para cambiar las jornadas necesitas permisos de edición y publicación.', 'Irakurtzeko soilik. Jardunaldiak aldatzeko, editatzeko eta argitaratzeko baimenak behar dituzu.') . '</p>';
        } else {
            $html .= '<p class="calendarAdmin-readOnly" data-days-fallback>' . WebAdminUi::text('Activa JavaScript para editar las jornadas.', 'Gaitu JavaScript jardunaldiak editatzeko.') . '</p>';
        }
        $html .= $this->preview($languages, $edit ? null : $plan, $workspace['fallback'] ?? '');
        $types = array_column($plan['types'], null, 'id');
        foreach (['types'=>WebAdminUi::text('Tipos de jornada', 'Jardunaldi motak'), 'ranges'=>WebAdminUi::text('Fechas', 'Datak')] as $kind => $heading) {
            $isType = $kind === 'types';
            $html .= '<section class="calendarAdmin-panel" aria-labelledby="calendar-days-'.$kind.'">'
                . '<div class="calendarAdmin-sectionHeading"><div><h2 id="calendar-days-'.$kind.'">'.$heading.'</h2>'
                . '<p class="calendarAdmin-help">'.($isType
                    ? WebAdminUi::text('El color identifica el símbolo. El fondo se muestra más claro en el calendario.', 'Koloreak ikurra bereizten du. Egutegian, atzeko kolorea argiagoa da.')
                    : WebAdminUi::text('Cada tramo muestra los días asignados. Pulsa una fecha para verla en el calendario.', 'Tarte bakoitzean esleitutako egunak ageri dira. Sakatu data egutegian ikusteko.')).'</p></div>';
            if ($edit) {
                $limit = $isType ? CalendarDayPlan::MAX_TYPES : CalendarDayPlan::MAX_RANGES;
                $html .= '<button type="button" class="webadminAction webadminAction--primary" aria-haspopup="dialog" data-days-add="'.$kind.'" data-max="'.$limit.'" hidden>'
                    . ($isType ? WebAdminUi::text('Añadir tipo', 'Mota gehitu') : WebAdminUi::text('Añadir fechas', 'Datak gehitu')).'</button>';
            }
            $html .= '</div><p class="calendarAdmin-help" data-days-empty="'.$kind.'"'.($plan[$kind] ? ' hidden' : '').'>'
                . ($isType ? WebAdminUi::text('Aún no hay tipos de jornada.', 'Oraindik ez dago jardunaldi motarik.') : WebAdminUi::text('Aún no hay fechas asignadas.', 'Oraindik ez dago datarik esleituta.')).'</p>'
                . '<ol class="calendarAdmin-daysList" data-days-list="'.$kind.'">';
            foreach ($plan[$kind] as $item) {
                $type = $isType ? $item : ($types[$item['type']] ?? null);
                $title = $type ? implode(' · ', array_filter($type['labels'], 'strlen')) : WebAdminUi::text('Sin color', 'Kolorerik gabe');
                if ($isType) {
                    $detail = implode(' · ', array_map(static fn(array $pair): string => implode('–', $pair), $item['hours']));
                    $detail = implode(' · ', array_filter([$detail, ...array_values($type['notes'])], 'strlen'));
                } else {
                    $from = implode('/', array_reverse(explode('-', $item['start'])));
                    $to = implode('/', array_reverse(explode('-', $item['end'])));
                    $title = $from.($from === $to ? '' : ' – '.$to).' · '.$title;
                    $detail = $from === $to ? WebAdminUi::text('Solo este día', 'Egun hau bakarrik') : (count($item['weekdays']) === 7 ? WebAdminUi::text('Todos los días', 'Egunero')
                        : implode(' · ', array_map(static fn(int $day): string => self::days()[$day], $item['weekdays'])));
                }
                $html .= '<li>'.$this->marker($type).'<div><strong>'.$this->e($title).'</strong><small>'.$this->e($detail).'</small></div></li>';
            }
            $html .= '</ol></section>';
        }
        if ($edit) {
            $html .= '<form method="post" action="'.$url.'" class="calendarAdmin-saveBar" data-days-save hidden>'
                . '<input type="hidden" name="csrf" value="'.$this->e($csrf).'">'
                . '<input type="hidden" name="plan" value="'.$this->e(json_encode($plan, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)).'">'
                . '<div><strong role="status" tabindex="-1">' . WebAdminUi::text('Sin cambios pendientes', 'Ez dago gorde gabeko aldaketarik') . '</strong>'
                . '<p>' . WebAdminUi::text('Se publicarán los cambios en ', 'Aldaketak agenda honetan argitaratuko dira · ').$this->e($scopes[$plan['scope']]).'.</p>'
                . '<a target="_blank" rel="noopener" data-days-compare hidden href="'.$url.'?scope='.rawurlencode($plan['scope']).'">' . WebAdminUi::text('Ver la versión actual en otra pestaña', 'Uneko bertsioa beste fitxa batean ikusi') . '</a></div>'
                . '<a class="webadminAction" href="#calendar-days-preview" data-days-jump>' . WebAdminUi::text('Calendario', 'Egutegia') . '</a>'
                . '<button type="submit" class="webadminAction webadminAction--primary" disabled>' . WebAdminUi::text('Guardar jornadas', 'Jardunaldiak gorde') . '</button></form>'
                . $this->dialogs($languages);
        }
        return $html.'</div>';
    }

    private function preview(array $languages, ?array $plan, string $fallback): string
    {
        $html = '<section class="calendarAdmin-panel" id="calendar-days-preview" data-days-preview data-fallback="'.$this->e($fallback).'" hidden aria-labelledby="calendar-preview-heading"'
            . ($plan === null ? '' : ' data-read-plan="'.$this->e(json_encode($plan, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)).'"').'>'
            . '<div class="calendarAdmin-period"><div class="calendarAdmin-monthNav">';
        foreach ([-1 => WebAdminUi::text('Periodo anterior', 'Aurreko aldia'), 1 => WebAdminUi::text('Periodo siguiente', 'Hurrengo aldia')] as $step => $label) {
            if ($step === 1) $html .= '<h2 id="calendar-preview-heading" data-preview-month aria-live="polite"></h2>';
            $html .= '<button type="button" class="webadminAction" data-month-step="'.$step.'" aria-label="'.$label.'">'
                . '<svg width="20" height="20" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" aria-hidden="true">'
                . '<path d="'.($step === 1 ? 'M7 4l6 6-6 6' : 'M13 4l-6 6 6 6').'"/></svg></button>';
        }
        $html .= '</div><div class="calendarAdmin-periodOptions"><div class="calendarAdmin-views" role="group" aria-label="'.WebAdminUi::text('Vista del calendario', 'Egutegiaren ikuspegia').'">';
        foreach ([1 => WebAdminUi::text('Mes', 'Hilabetea'), 2 => WebAdminUi::text('2 meses', '2 hilabete'),
            12 => WebAdminUi::text('Año', 'Urtea'), 24 => WebAdminUi::text('2 años', '2 urte')] as $months => $label) {
            $html .= '<button type="button" data-view-months="'.$months.'">'.$label.'</button>';
        }
        $html .= '</div><select data-preview-language aria-label="'.WebAdminUi::text('Idioma del calendario', 'Egutegiaren hizkuntza').'"'.(count($languages) < 2 ? ' hidden' : '').'>';
        foreach ($languages as $locale) {
            $copy = \App\Core\WebAdmin\Calendar\Public\CalendarPublicText::labels($locale);
            $html .= '<option data-days="'.$this->e(implode('|', $copy['days'])).'" data-months="'.$this->e(implode('|', $copy['months'])).'"'
                . ' value="'.$this->e($locale).'"'.($locale === WebAdminUi::language() ? ' selected' : '').'>'.$this->e(strtoupper($locale)).'</option>';
        }
        $html .= '</select></div></div>';
        if ($plan === null) {
            $html .= '<p class="calendarAdmin-help">'.WebAdminUi::text(
                'Selecciona un día o arrastra sobre varias fechas. Después pulsa el tipo de jornada que quieres asignar.',
                'Hautatu egun bat edo arrastatu hainbat egun markatzeko. Ondoren, sakatu esleitu nahi duzun jardunaldi mota.'
            ).'</p>';
        }
        $html .= '<div class="calendarAdmin-tools" data-day-tools>'
            . '<div class="calendarAdmin-dayKey" role="group" aria-label="'.WebAdminUi::text('Tipos de jornada', 'Jardunaldi motak').'" data-preview-legend></div>'
            . '<div class="calendarAdmin-selection">';
        if ($plan === null) {
            $html .= '<button type="button" class="webadminAction" data-pick-dates aria-pressed="false">'.WebAdminUi::text('Marcar intervalo', 'Hautatu tartea').'</button>'
                . '<label><input type="checkbox" data-workweek>'.WebAdminUi::text('Solo lunes a viernes', 'Astelehenetik ostiralera soilik').'</label>';
        }
        $html .= '<span data-pick-status role="status" aria-atomic="true"></span>';
        if ($plan === null) {
            $html .= '<div class="calendarAdmin-history">';
            foreach (['undo' => WebAdminUi::text('Deshacer', 'Desegin'), 'redo' => WebAdminUi::text('Rehacer', 'Berregin')] as $action => $label) {
                $html .= '<button type="button" class="webadminAction" disabled data-days-'.$action.' title="'.$label.'" aria-label="'.$label.'">'
                    . '<svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
                    . '<path d="M7 3 2 8l5 5M3 8h9a5 5 0 0 1 0 10H9"/></svg><span>'.$label.'</span></button>';
            }
            $html .= '</div>';
        }
        return $html.'</div></div><div class="calendarAdmin-dateMap" data-preview-grid></div>'
            . '<template data-preview-mark>'.$this->marker(null).'</template></section>';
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
            . '<h2 id="days-type-title">' . WebAdminUi::text('Tipo de jornada', 'Jardunaldi mota') . '</h2><p class="calendarAdmin-help">' . WebAdminUi::text('Escribe el nombre en al menos un idioma.', 'Idatzi izena gutxienez hizkuntza batean.') . '</p>'
            . '<div class="calendarAdmin-editorGrid">';
        foreach ($languages as $locale) {
            $lang = $this->e($locale);
            $html .= '<div class="calendarAdmin-field"><label>' . WebAdminUi::text('Nombre (', 'Izena (').strtoupper($lang).')'
                . '<input name="labels['.$lang.']" data-days-label="'.$lang.'" maxlength="100" lang="'.$lang.'"></label>'
                . '<label>' . WebAdminUi::text('Nota opcional (', 'Aukerako oharra (').strtoupper($lang).')<input name="notes['.$lang.']" maxlength="300" lang="'.$lang.'"></label></div>';
        }
        $html .= '</div><div class="calendarAdmin-dayStyle"><label>' . WebAdminUi::text('Color', 'Kolorea') . '<input type="color" name="color" value="#28754f"></label>'
            . '<label>' . WebAdminUi::text('Símbolo', 'Ikurra') . '<select name="symbol">';
        foreach (self::symbols() as $value => $name) {
            $html .= '<option value="'.$value.'">'.$name.'</option>';
        }
        $html .= '</select></label><span class="calendarAdmin-daySample" aria-hidden="true">14'.$this->marker(null).'</span></div>'
            . '<fieldset><legend>' . WebAdminUi::text('Horario opcional', 'Aukerako ordutegia') . '</legend><div data-days-hours></div>'
            . '<button type="button" class="webadminAction webadminAction--compact" data-days-hour-add data-max="'.CalendarDayPlan::MAX_HOURS.'">' . WebAdminUi::text('Añadir franja', 'Ordu-tartea gehitu') . '</button></fieldset>'
            . '<template data-days-hour><div class="calendarAdmin-dayHour"><label>' . WebAdminUi::text('Desde', 'Noiztik') . '<input type="time" name="from" required></label>'
            . '<label>' . WebAdminUi::text('Hasta', 'Noiz arte') . '<input type="time" name="until" required></label>'
            . '<button class="webadminAction webadminAction--compact" type="button" data-days-hour-remove>' . WebAdminUi::text('Quitar franja', 'Ordu-tartea kendu') . '</button></div></template>'
            . $this->dialogActions()
            . '<dialog data-days-editor="ranges" aria-labelledby="days-range-title"><form method="dialog">'
            . '<h2 id="days-range-title">' . WebAdminUi::text('Fechas de la jornada', 'Jardunaldiaren datak') . '</h2>'
            . '<p class="calendarAdmin-help" data-range-hint hidden>'.WebAdminUi::text('Cambiará la jornada de los días marcados. Podrás revisar el resultado antes de guardar.',
                'Markatutako egunen jardunaldia aldatuko da. Emaitza gorde aurretik berrikusi ahal izango duzu.').'</p>'
            . '<label>' . WebAdminUi::text('Tipo de jornada', 'Jardunaldi mota') . '<select name="type"></select></label>'
            . '<div class="calendarAdmin-editorGrid"><label>' . WebAdminUi::text('Desde', 'Noiztik') . '<input type="date" name="start" max="9999-12-31" required></label>'
            . '<label>' . WebAdminUi::text('Hasta, incluido', 'Noiz arte, egun hori barne') . '<input type="date" name="end" max="9999-12-31"></label></div>'
            . '<p class="calendarAdmin-help">' . WebAdminUi::text('Para un solo día basta con indicar la fecha de inicio.', 'Egun bakarra bada, nahikoa da hasiera-data adieraztea.') . '</p>'
            . '<fieldset><legend>' . WebAdminUi::text('Días de la semana', 'Asteko egunak') . '</legend><div data-calendar-weekdays>';
        foreach (self::days() as $day => $name) {
            $html .= '<label><input type="checkbox" name="weekday" value="'.$day.'" checked>'.$name.'</label>';
        }
        return $html.'</div></fieldset>'.$this->dialogActions();
    }

    private function dialogActions(): string
    {
        return '<p role="alert" tabindex="-1" hidden></p><div class="calendarAdmin-actions">'
            . '<button type="button" class="webadminAction" data-days-remove>' . WebAdminUi::text('Eliminar', 'Ezabatu') . '</button>'
            . '<button type="button" class="webadminAction" data-days-cancel>' . WebAdminUi::text('Cancelar', 'Utzi') . '</button>'
            . '<button type="submit" class="webadminAction webadminAction--primary">' . WebAdminUi::text('Aplicar', 'Aplikatu') . '</button></div></form></dialog>';
    }

    private function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
